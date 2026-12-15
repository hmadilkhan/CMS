<?php

namespace App\Services;

use App\Models\Department;
use App\Models\FinanceOption;
use App\Models\FinanceOptionMilestone;
use App\Models\Project;
use App\Models\ProjectFinanceMilestoneEvent;
use App\Models\ProjectInvoiceDetail;
use App\Models\Zone;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Raises the finance milestones an EXISTING project never got.
 *
 * A milestone row fires when its trigger comes round. A row added, switched
 * back on, or moved to another trigger (Project Create, most of all) never
 * comes round again for a project that already passed it, so that project has
 * no transaction - and when the row's Email Trigger date is entered later,
 * there is nothing to email. Nothing says so. This is what went wrong after
 * the rows moved to Project Create on 2026-12-05.
 *
 * The key alone cannot tell a missing milestone from one already paid: money
 * is often recorded by hand under another name ("Milestone 1", "Full Payment",
 * Maxwell's "Solar Milestone 1"), a re-created row gets a new key, and a
 * project may change finance option. So a project is only caught up when its
 * money checks out; anything doubtful goes to a person (`reasons`).
 */
class FinanceMilestoneCatchUp
{
    /** Positive amounts to these payees are money OUT entered the old way, not money received. */
    private const MONEY_OUT_PAYEES = ['sub_contractor', 'sales_partner', 'supplier'];

    private const TPO_BASES = ['solar_tpo_credit', 'battery_tpo_credit', 'single_third_party_credit'];

    public function __construct(private FinanceMilestoneService $milestones)
    {
    }

    /**
     * Projects a catch-up may touch: not deleted, not archived (department or
     * zone), not cancelled, on a finance option with milestones on.
     */
    public function projects(array $optionIds = [], array $exceptOptionIds = [], array $codes = []): Builder
    {
        $archivedDepartments = Department::where('name', 'Archived')->pluck('id');
        $archivedZones = Zone::all()->filter->isArchive()->pluck('id');

        return Project::query()
            ->with('customer.finances.finance')
            ->whereNotIn('department_id', $archivedDepartments)
            ->where(fn ($query) => $query->whereNull('zone_id')->orWhereNotIn('zone_id', $archivedZones))
            ->whereHas('customer.finances.finance', function ($query) use ($optionIds, $exceptOptionIds) {
                $query->where('milestone_enabled', true)
                    ->when($optionIds, fn ($q) => $q->whereIn('finance_options.id', $optionIds))
                    ->when($exceptOptionIds, fn ($q) => $q->whereNotIn('finance_options.id', $exceptOptionIds));
            })
            ->when($codes, fn ($query) => $query->whereIn('code', $codes))
            ->orderBy('code');
    }

    /**
     * What a catch-up would raise on this project, and why it should not.
     *
     * Each row: milestone, amount, date, `email` (sent at once / held / none).
     * `reasons` empty = safe to raise. A row whose email would go at once
     * counts only when its Email Trigger date was entered AFTER the row
     * changed (`$since`, default the row's last save): one entered before
     * belongs to the old setup and is a person's call.
     *
     * @return array{project: Project, rows: array<int, array<string, mixed>>, reasons: array<int, string>, emails_now: int}
     */
    public function plan(Project $project, ?Carbon $since = null): array
    {
        $option = $project->customer?->finances?->finance;
        $plan = ['project' => $project, 'rows' => [], 'reasons' => [], 'emails_now' => 0];

        if (! $option || ! $option->milestone_enabled) {
            return $plan;
        }

        if ($this->latestTaskStatus($project) === 'Cancelled') {
            return $plan;
        }

        $raised = ProjectFinanceMilestoneEvent::where('project_id', $project->id)->pluck('key')->all();
        $onBase = [];

        foreach ($option->milestones()->where('is_active', true)->get() as $milestone) {
            if (in_array($milestone->key, $raised, true)) {
                continue;
            }

            $date = $this->milestones->happenedOn($project, $milestone);
            if ($date === null) {
                continue; // Not due yet: it fires the normal way when it is.
            }

            $base = $milestone->amount_base ?: 'contract_amount';
            $amount = $this->milestones->amountFor($project, $milestone, $onBase[$base] ?? 0);
            if ($amount <= 0) {
                continue; // The system itself raises nothing here.
            }
            $onBase[$base] = ($onBase[$base] ?? 0) + $amount;

            $emailTrigger = (string) $milestone->email_trigger;
            $email = match (true) {
                $emailTrigger === FinanceMilestoneService::EMAIL_NONE => 'none',
                $this->milestones->emailDueOn($project, $milestone, $date) !== null => 'now',
                default => 'held',
            };

            $row = [
                'milestone' => $milestone,
                'label' => $milestone->label,
                'payee' => $milestone->payee ?: 'customer',
                'base' => $base,
                'amount' => $amount,
                'date' => $date,
                'email' => $email,
            ];

            if ($emailTrigger === '') {
                $plan['reasons'][] = "{$milestone->label}: has no Email Trigger of its own, so it would be due and emailed at once on an existing project";
            } elseif ($email === 'now') {
                $plan['emails_now']++;
                $cutoff = $since ?? $milestone->updated_at;
                $entered = $this->emailTriggerEnteredAt($project, $emailTrigger);
                if ($entered === null) {
                    $plan['reasons'][] = "{$milestone->label}: its Email Trigger date is filled, but when it was entered is unknown";
                } elseif ($cutoff && Carbon::parse($entered)->lt($cutoff)) {
                    $plan['reasons'][] = "{$milestone->label}: its Email Trigger date was entered {$entered}, before the row changed ({$cutoff})";
                }
            }

            $plan['rows'][] = $row;
        }

        if ($plan['rows'] !== []) {
            $plan['reasons'] = array_merge($plan['reasons'], $this->moneyReasons($project, $plan['rows']));
        }

        return $plan;
    }

    /**
     * Raise a safe plan's rows, all or none, in order. Refuses a plan with
     * reasons, and one that would email unless `$allowEmails`.
     *
     * @return array<int, array{label: string, event_id: int, transaction_id: ?int, amount: float, emailed: bool}>
     */
    public function run(array $plan, bool $allowEmails = false): array
    {
        if ($plan['reasons'] !== []) {
            throw new RuntimeException('Not safe to raise: '.implode('; ', $plan['reasons']));
        }

        if ($plan['emails_now'] > 0 && ! $allowEmails) {
            throw new RuntimeException('It would email accounting at once; allow emails to raise it.');
        }

        return DB::transaction(function () use ($plan) {
            $project = $plan['project'];
            $created = [];
            $started = now()->subSecond();

            foreach ($plan['rows'] as $row) {
                $event = $this->milestones->raiseMissed($project, $row['milestone'], $row['date']);

                // Raised now, by this run, for the amount planned - or nothing at all.
                if (! $event || $event->created_at->lt($started) || abs((float) $event->amount - $row['amount']) > 0.01) {
                    throw new RuntimeException("{$row['label']}: not raised as planned");
                }

                $created[] = [
                    'label' => $row['label'],
                    'event_id' => $event->id,
                    'transaction_id' => $event->account_transaction_id,
                    'amount' => (float) $event->amount,
                    'emailed' => $event->email_sent_at !== null,
                ];
            }

            return $created;
        });
    }

    /**
     * How many projects on the option are missing any of these rows although
     * their trigger already happened - what the editor warns about after a
     * save that changed them.
     *
     * @param  array<int, FinanceOptionMilestone>  $milestones
     */
    public function projectsMissing(FinanceOption $option, array $milestones): int
    {
        if ($milestones === [] || ! $option->milestone_enabled) {
            return 0;
        }

        $missing = 0;

        foreach ($this->projects([$option->id])->get() as $project) {
            if ($this->latestTaskStatus($project) === 'Cancelled') {
                continue;
            }

            $raised = ProjectFinanceMilestoneEvent::where('project_id', $project->id)->pluck('key')->all();

            foreach ($milestones as $milestone) {
                if (! in_array($milestone->key, $raised, true) && $this->milestones->happenedOn($project, $milestone) !== null) {
                    $missing++;

                    break;
                }
            }
        }

        return $missing;
    }

    /**
     * Why the money on the project does not leave room for these rows. Money
     * received is every live positive transaction except money out entered
     * the old way; the TPO payers (Maxwell, Others) are checked against the
     * third party credit and everyone else against the customer's side.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, string>
     */
    private function moneyReasons(Project $project, array $rows): array
    {
        $finances = $project->customer->finances;
        $contract = (float) $finances->contract_amount;
        $credit = (float) $finances->third_party_credit;

        $live = DB::table('account_transactions')->where('project_id', $project->id)->whereNull('deleted_at')->get();
        $received = $live->where('amount', '>', 0)->whereNotIn('payee', self::MONEY_OUT_PAYEES);

        $tpoPayees = collect($rows)->whereIn('base', self::TPO_BASES)->pluck('payee')->push('maxwell_power')->unique()->all();
        $receivedTpo = (float) $received->whereIn('payee', $tpoPayees)->sum('amount');
        $receivedAll = (float) $received->sum('amount');
        $newTpo = (float) collect($rows)->whereIn('base', self::TPO_BASES)->sum('amount');
        $newAll = (float) collect($rows)->sum('amount');

        $reasons = [];
        $money = fn (float $value) => number_format($value, 2);

        if ($receivedAll + $newAll > $contract + 1) {
            $reasons[] = "received {$money($receivedAll)} + new {$money($newAll)} is more than the contract {$money($contract)}";
        }

        if ($newTpo > 0 && $receivedTpo + $newTpo > $credit + 1) {
            $reasons[] = "third party credit: received {$money($receivedTpo)} + new {$money($newTpo)} is more than the credit {$money($credit)}";
        }

        if ($newAll - $newTpo > 0 && ($receivedAll - $receivedTpo) + ($newAll - $newTpo) > $contract - $credit + 1) {
            $reasons[] = 'customer side: received '.$money($receivedAll - $receivedTpo).' + new '.$money($newAll - $newTpo).' is more than '.$money($contract - $credit);
        }

        foreach ($rows as $row) {
            $name = mb_strtolower(trim($row['label']));

            if ($live->first(fn ($t) => mb_strtolower(trim((string) $t->milestone)) === $name)) {
                $reasons[] = "{$row['label']}: a transaction with that name is already on the project";
            } elseif ($live->first(fn ($t) => $t->payee === $row['payee'] && abs(abs((float) $t->amount) - $row['amount']) <= 1)) {
                $reasons[] = "{$row['label']}: a transaction of the same amount to the same payee is already on the project";
            }
        }

        // No money recorded at all on a project older than the rows: it was
        // most likely paid before payments were tracked here.
        $oldestRow = collect($rows)->min(fn ($row) => $row['milestone']->created_at);
        if ($receivedAll <= 0 && $oldestRow && $project->created_at && $project->created_at->lt($oldestRow)) {
            $reasons[] = 'no payment is recorded on this project and it is older than the milestone rows; it may have been paid outside the CRM';
        }

        return $reasons;
    }

    /** When the Email Trigger's date was entered (not the date it holds), or null when that cannot be told. */
    private function emailTriggerEnteredAt(Project $project, string $emailTrigger): ?string
    {
        [$type, $target] = array_pad(explode(':', $emailTrigger, 2), 2, null);

        return match ($type) {
            // Department fields log every posted value on each save, so the
            // first log holding a value for the field is when it was entered.
            FinanceMilestoneService::TRIGGER_PROJECT_DATE => DB::table('activity_log')
                ->where('subject_type', Project::class)->where('subject_id', $project->id)
                // A non-empty value, written with or without a space after the colon.
                ->whereRaw('properties REGEXP ?', ['"'.preg_quote((string) $target).'": ?"[^"]'])
                ->orderBy('id')->value('created_at'),
            FinanceMilestoneService::TRIGGER_ZONE_DATE => DB::table('project_zone_dates')
                ->where('project_id', $project->id)->where('zone_id', (int) $target)
                ->whereNotNull('approval_date')->value('updated_at'),
            FinanceMilestoneService::TRIGGER_INVOICE => ProjectInvoiceDetail::where('project_id', $project->id)
                ->where('invoice_type', (string) $target)->min('created_at'),
            FinanceMilestoneService::TRIGGER_ZONE_ENTERED => DB::table('project_zone_movements')
                ->where('project_id', $project->id)->where('to_zone_id', (int) $target)->min('created_at'),
            default => null,
        };
    }

    private function latestTaskStatus(Project $project): ?string
    {
        return DB::table('tasks')->where('project_id', $project->id)->whereNull('deleted_at')->orderByDesc('id')->value('status');
    }
}
