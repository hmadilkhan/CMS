<?php

namespace App\Services;

use App\Jobs\SendHtmlEmailJob;
use App\Models\AccountTransaction;
use App\Models\FinanceMilestoneEmailRecipient;
use App\Models\FinanceMilestoneSetting;
use App\Models\FinanceOption;
use App\Models\FinanceOptionMilestone;
use App\Models\Project;
use App\Models\ProjectFinanceMilestoneEvent;
use App\Models\ProjectInvoiceDetail;
use App\Models\ProjectZoneDate;
use App\Models\Zone;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Finance option milestones: the payments a finance option raises as a project
 * moves along. The rows are data, edited from Operations -> Finance Options;
 * this class fires them and keeps the editor honest.
 *
 * A milestone fires at most once per project (matched on its `key`), and an
 * account transaction it raised is never rewritten - editing a row only
 * changes what happens next.
 */
class FinanceMilestoneService
{
    public const MODE_TEST = 'test';
    public const MODE_PRODUCTION = 'production';

    public const TRIGGER_PROJECT_CREATED = 'project_created';
    public const TRIGGER_PROJECT_DATE = 'project_date';
    public const TRIGGER_ZONE_DATE = 'zone_date';
    public const TRIGGER_ZONE_ENTERED = 'zone_entered';
    public const TRIGGER_MILESTONE_CLOSED = 'milestone_closed';

    /** Email Trigger only: the project's first invoice of a type (`invoice:material`). */
    public const TRIGGER_INVOICE = 'invoice';

    /** Email Trigger "No email": the transaction is raised, no email ever goes. */
    public const EMAIL_NONE = 'none';

    /**
     * Which way the money goes: a Receivable raises a positive transaction
     * (Expected AR), a Payable a negative one (the payee's payable lane, e.g.
     * Commission Payable for the Sales Partner).
     */
    public const DIRECTIONS = [
        'in' => 'Receivable',
        'out' => 'Payable',
    ];

    public const AMOUNT_TYPES = [
        'fixed' => 'Fixed Amount',
        'percent' => 'Percent',
        'remaining' => 'Remaining Amount',
    ];

    /**
     * Give a brand-new finance option the four standard milestones. Only ever
     * for an option that has never had any: once the user has edited (or
     * deleted) its rows, those are the rows.
     */
    public function seedDefaultMilestones(FinanceOption $financeOption): void
    {
        if ($financeOption->milestones()->withTrashed()->exists()) {
            return;
        }

        foreach ($this->defaultMilestones() as $milestone) {
            $financeOption->milestones()->create($milestone);
        }
    }

    /**
     * Replace a finance option's milestones with the rows the editor posted.
     * A posted row with an id updates that row (its key - and so its fired
     * history - is kept); one without becomes a new row; a row no longer posted
     * is soft deleted, which leaves the transactions it raised alone.
     *
     * A "When milestones close" row names the rows it waits on by their `ref`
     * (a saved row's key, or a temporary one the editor gave a new row), so it
     * can wait on a row created in the same save. Refs become keys once every
     * row has one.
     *
     * Returns the active rows that are new, switched back on, or given another
     * trigger: existing projects do not get those by themselves (see
     * FinanceMilestoneCatchUp).
     *
     * @param  array<int, array<string, mixed>>  $rows  already validated
     * @return array<int, FinanceOptionMilestone>
     */
    public function syncMilestones(FinanceOption $financeOption, array $rows): array
    {
        return DB::transaction(function () use ($financeOption, $rows) {
            $existing = $financeOption->milestones()->get()->keyBy('id');
            $kept = [];
            $keyOfRef = [];
            $watching = [];
            $changed = [];

            foreach (array_values($rows) as $index => $row) {
                $attributes = array_merge($this->parseTrigger((string) $row['trigger']) ?? [], [
                    'label' => trim((string) $row['label']),
                    'amount_type' => $row['amount_type'],
                    'amount_value' => $row['amount_type'] === 'remaining' ? null : (float) $row['amount_value'],
                    'amount_base' => $row['amount_base'],
                    'payee' => $row['payee'],
                    'direction' => ($row['direction'] ?? 'in') === 'out' ? 'out' : 'in',
                    'email_trigger' => ($row['email_trigger'] ?? '') !== '' ? (string) $row['email_trigger'] : null,
                    'sort_order' => $index + 1,
                    'is_active' => (bool) ($row['is_active'] ?? true),
                ]);

                $milestone = ! empty($row['id']) ? $existing->get((int) $row['id']) : null;

                if ($milestone) {
                    // Existing projects only ever see a row fire when its
                    // trigger next comes round: a new trigger, or a row
                    // switched back on, leaves them without it (catch-up).
                    $before = [$milestone->trigger_type, $milestone->trigger_field, (int) $milestone->trigger_zone_id, (bool) $milestone->is_active];
                    $milestone->update($attributes);
                    if ($before !== [$milestone->trigger_type, $milestone->trigger_field, (int) $milestone->trigger_zone_id, (bool) $milestone->is_active]) {
                        $changed[] = $milestone;
                    }
                } else {
                    $milestone = $financeOption->milestones()->create($attributes + [
                        'key' => $this->newKey($financeOption, $attributes['label']),
                    ]);
                    $changed[] = $milestone;
                }

                $kept[] = $milestone->id;

                if (($ref = trim((string) ($row['ref'] ?? ''))) !== '') {
                    $keyOfRef[$ref] = $milestone->key;
                }

                $watching[] = [$milestone, $this->watchRefs($row)];
            }

            foreach ($watching as [$milestone, $refs]) {
                $keys = $milestone->trigger_type === self::TRIGGER_MILESTONE_CLOSED
                    ? array_values(array_unique(array_filter(array_map(fn ($ref) => $keyOfRef[$ref] ?? null, $refs))))
                    : null;

                $milestone->update(['trigger_milestone_keys' => $keys ?: null]);
            }

            $existing->except($kept)->each->delete();

            return array_values(array_filter($changed, fn (FinanceOptionMilestone $milestone) => $milestone->is_active
                && $milestone->trigger_type !== self::TRIGGER_MILESTONE_CLOSED));
        });
    }

    /**
     * The refs a posted row waits on. The editor posts them comma separated;
     * an array is accepted too.
     *
     * @return array<int, string>
     */
    private function watchRefs(array $row): array
    {
        $watch = $row['watch'] ?? [];
        $watch = is_array($watch) ? $watch : explode(',', (string) $watch);

        return array_values(array_filter(array_map(fn ($ref) => trim((string) $ref), $watch), fn ($ref) => $ref !== ''));
    }

    /**
     * What the field-by-field rules cannot see: the rows taken together. Keyed
     * like validator errors so the form can show them.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<string, string>
     */
    public function rowErrors(array $rows): array
    {
        $errors = [];
        $bases = config('finance_milestones.amount_bases', []);
        $remaining = [];
        $percent = [];

        foreach ($rows as $index => $row) {
            if (! (bool) ($row['is_active'] ?? true)) {
                continue;
            }

            $base = (string) ($row['amount_base'] ?? '');
            $baseLabel = $bases[$base] ?? $base;

            if (($row['amount_type'] ?? null) === 'remaining') {
                if (isset($remaining[$base])) {
                    $errors["milestones.{$index}.amount_type"] = "Only one active Remaining Amount milestone is allowed on {$baseLabel}.";
                }

                $remaining[$base] = true;
            }

            if (($row['amount_type'] ?? null) === 'percent') {
                $percent[$base] = ($percent[$base] ?? 0) + (float) ($row['amount_value'] ?? 0);
            }
        }

        foreach ($percent as $base => $total) {
            if ($total > 100) {
                $errors['milestones'] = 'Percent milestones on '.($bases[$base] ?? $base).' add up to '.round($total, 2).'%, more than 100%.';
            }
        }

        return $errors + $this->watchErrors($rows);
    }

    /**
     * "When milestones close" rows: each must wait on at least one OTHER row of
     * this schedule, and no chain of them may lead back to itself - a row
     * waiting on itself, however indirectly, could never fire.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<string, string>
     */
    private function watchErrors(array $rows): array
    {
        $errors = [];
        $refs = [];
        $graph = [];

        foreach ($rows as $index => $row) {
            if (($ref = trim((string) ($row['ref'] ?? ''))) !== '') {
                $refs[$ref] = $index;
            }
        }

        foreach ($rows as $index => $row) {
            if (($row['trigger'] ?? null) !== self::TRIGGER_MILESTONE_CLOSED) {
                continue;
            }

            $ref = trim((string) ($row['ref'] ?? ''));
            $watch = $this->watchRefs($row);

            if ($watch === []) {
                $errors["milestones.{$index}.watch"] = 'Pick the milestones this one waits for.';

                continue;
            }

            foreach ($watch as $watched) {
                if (! array_key_exists($watched, $refs)) {
                    $errors["milestones.{$index}.watch"] = 'A milestone it waits for is no longer in this schedule.';
                } elseif ($watched === $ref) {
                    $errors["milestones.{$index}.watch"] = 'A milestone cannot wait for itself.';
                }
            }

            if ($ref !== '') {
                $graph[$ref] = $watch;
            }
        }

        foreach (array_keys($graph) as $start) {
            $index = $refs[$start];

            if (! isset($errors["milestones.{$index}.watch"]) && $this->waitsOnItself($start, $graph)) {
                $errors["milestones.{$index}.watch"] = 'These milestones wait for each other in a circle, so none of them could ever fire.';
            }
        }

        return $errors;
    }

    /** @param  array<string, array<int, string>>  $graph */
    private function waitsOnItself(string $start, array $graph): bool
    {
        $seen = [];
        $stack = $graph[$start] ?? [];

        while ($stack !== []) {
            $ref = array_pop($stack);

            if ($ref === $start) {
                return true;
            }

            if (isset($seen[$ref])) {
                continue;
            }

            $seen[$ref] = true;
            array_push($stack, ...($graph[$ref] ?? []));
        }

        return false;
    }

    /**
     * Every trigger a milestone may use, grouped for the dropdown and keyed by
     * the value the form posts. Zone triggers come from the `zones` table, so a
     * new zone shows up here without a code change.
     *
     * @return array<string, array<string, string>>
     */
    public function triggerOptions(): array
    {
        $zones = Zone::ordered()->get();

        return array_filter([
            'General' => [self::TRIGGER_PROJECT_CREATED => 'Project Create'],
            'Project Dates' => collect(config('finance_milestones.project_dates', []))
                ->mapWithKeys(fn ($label, $column) => [self::TRIGGER_PROJECT_DATE.':'.$column => $label])
                ->all(),
            'Zone Dates' => $zones->filter(fn (Zone $zone) => $zone->collectsApprovalDate())
                ->mapWithKeys(fn (Zone $zone) => [self::TRIGGER_ZONE_DATE.':'.$zone->id => $zone->approvalDateLabel()])
                ->all(),
            'Zone Moves' => $zones->reject(fn (Zone $zone) => $zone->isArchive())
                ->mapWithKeys(fn (Zone $zone) => [self::TRIGGER_ZONE_ENTERED.':'.$zone->id => 'Moved into '.$zone->name])
                ->all(),
            'Other Milestones' => [self::TRIGGER_MILESTONE_CLOSED => 'When milestones close'],
        ]);
    }

    /** @return array<int, string> */
    public function triggerValues(): array
    {
        return collect($this->triggerOptions())->flatMap(fn ($group) => array_keys($group))->values()->all();
    }

    /**
     * What a milestone's accounting EMAIL may wait for (the "Email Trigger"
     * column), grouped like triggerOptions(). The empty value - "With the
     * transaction" - sends it the moment the transaction is raised; "No
     * email" never sends one.
     *
     * @return array<string, array<string, string>>
     */
    public function emailTriggerOptions(): array
    {
        $zones = Zone::ordered()->get();

        return array_filter([
            'General' => ['' => 'With the transaction', self::EMAIL_NONE => 'No email'],
            'Project Dates' => collect(config('finance_milestones.email_project_dates', []))
                ->mapWithKeys(fn ($label, $column) => [self::TRIGGER_PROJECT_DATE.':'.$column => $label])
                ->all(),
            'Zone Dates' => $zones->filter(fn (Zone $zone) => $zone->collectsApprovalDate())
                ->mapWithKeys(fn (Zone $zone) => [self::TRIGGER_ZONE_DATE.':'.$zone->id => $zone->approvalDateLabel()])
                ->all(),
            'Zone Moves' => $zones->reject(fn (Zone $zone) => $zone->isArchive())
                ->mapWithKeys(fn (Zone $zone) => [self::TRIGGER_ZONE_ENTERED.':'.$zone->id => 'Moved into '.$zone->name])
                ->all(),
            'Invoices' => collect(ProjectInvoiceDetail::REQUIRED_TYPES)
                ->mapWithKeys(fn ($label, $type) => [self::TRIGGER_INVOICE.':'.$type => $label.' Invoice Date'])
                ->all(),
        ]);
    }

    /** @return array<int, string> the non-empty email trigger values */
    public function emailTriggerValues(): array
    {
        return collect($this->emailTriggerOptions())->flatMap(fn ($group) => array_keys($group))
            ->map(fn ($value) => (string) $value)
            ->filter(fn ($value) => $value !== '')
            ->values()->all();
    }

    /**
     * A posted trigger value as the columns it is stored in, or null when it is
     * not one of the offered triggers.
     *
     * @return array{trigger_type: string, trigger_field: ?string, trigger_zone_id: ?int}|null
     */
    public function parseTrigger(string $value): ?array
    {
        if (! in_array($value, $this->triggerValues(), true)) {
            return null;
        }

        [$type, $target] = array_pad(explode(':', $value, 2), 2, null);

        return [
            'trigger_type' => $type,
            'trigger_field' => $type === self::TRIGGER_PROJECT_DATE ? $target : null,
            'trigger_zone_id' => in_array($type, [self::TRIGGER_ZONE_DATE, self::TRIGGER_ZONE_ENTERED], true) ? (int) $target : null,
        ];
    }

    /**
     * A milestone (stored row or default) as the editor's form row.
     *
     * @param  FinanceOptionMilestone|array<string, mixed>  $milestone
     * @return array<string, mixed>
     */
    public function formRow($milestone): array
    {
        $milestone = $milestone instanceof FinanceOptionMilestone ? $milestone->getAttributes() + ['id' => $milestone->id] : $milestone;

        $trigger = match ($milestone['trigger_type'] ?? null) {
            self::TRIGGER_PROJECT_DATE => self::TRIGGER_PROJECT_DATE.':'.$milestone['trigger_field'],
            self::TRIGGER_ZONE_DATE, self::TRIGGER_ZONE_ENTERED => $milestone['trigger_type'].':'.$milestone['trigger_zone_id'],
            self::TRIGGER_MILESTONE_CLOSED => self::TRIGGER_MILESTONE_CLOSED,
            default => self::TRIGGER_PROJECT_CREATED,
        };

        $watch = $milestone['trigger_milestone_keys'] ?? [];
        $watch = is_string($watch) ? (array) json_decode($watch, true) : (array) $watch;

        return [
            'id' => $milestone['id'] ?? null,
            'ref' => $milestone['key'] ?? '',
            'watch' => implode(',', $watch),
            'label' => $milestone['label'] ?? '',
            'trigger' => $trigger,
            'amount_type' => $milestone['amount_type'] ?? 'percent',
            'amount_value' => $milestone['amount_value'] ?? null,
            'amount_base' => $milestone['amount_base'] ?? 'contract_amount',
            'payee' => $milestone['payee'] ?? 'customer',
            'direction' => ($milestone['direction'] ?? 'in') === 'out' ? 'out' : 'in',
            'email_trigger' => (string) ($milestone['email_trigger'] ?? ''),
            'is_active' => (bool) ($milestone['is_active'] ?? true),
        ];
    }

    /**
     * The rows the editor opens with: the option's own, or the standard four
     * for an option that has never had any.
     *
     * @return array<int, array<string, mixed>>
     */
    public function editorRows(?FinanceOption $financeOption): array
    {
        if ($financeOption && $financeOption->milestones()->withTrashed()->exists()) {
            return $financeOption->milestones()->get()->map(fn ($milestone) => $this->formRow($milestone))->all();
        }

        return array_map(fn ($milestone) => $this->formRow($milestone), $this->defaultMilestones());
    }

    /**
     * A new project: its Project Create milestones, and any date milestone whose
     * date the project was created with already filled in.
     */
    public function triggerProjectCreated(Project $project): void
    {
        $this->fireMatching($project, self::TRIGGER_PROJECT_CREATED);
        $this->triggerDateMilestones($project, array_keys(config('finance_milestones.project_dates', [])));
    }

    /**
     * Project date columns were just saved. Callers pass every column they
     * wrote; only the ones a milestone may watch are looked at.
     */
    public function triggerDateMilestones(Project $project, array $fields): void
    {
        $milestoneFields = array_values(array_intersect($fields, array_keys(config('finance_milestones.project_dates', []))));

        if ($milestoneFields !== []) {
            $this->fireMatching($project, self::TRIGGER_PROJECT_DATE, $milestoneFields);
        }

        $emailFields = array_values(array_intersect($fields, array_keys(config('finance_milestones.email_project_dates', []))));

        if ($emailFields !== []) {
            $this->sendWaitingEmails($project, array_map(fn ($field) => self::TRIGGER_PROJECT_DATE.':'.$field, $emailFields));
        }
    }

    /**
     * When the row's own trigger happened on this project, as the transaction
     * date it would be booked on - or null while it has not. A Project Create
     * row has always happened (today). Used by the catch-up, which raises rows
     * an existing project never got.
     */
    public function happenedOn(Project $project, FinanceOptionMilestone $milestone): ?string
    {
        if ($milestone->trigger_type === self::TRIGGER_MILESTONE_CLOSED) {
            return null;
        }

        if ($milestone->trigger_type === self::TRIGGER_ZONE_ENTERED) {
            $entered = DB::table('project_zone_movements')->where('project_id', $project->id)
                ->where('to_zone_id', $milestone->trigger_zone_id)->min('created_at')
                ?? ((int) $project->zone_id === (int) $milestone->trigger_zone_id ? ($project->zone_entered_at ?? now()) : null);

            return $entered ? Carbon::parse($entered)->toDateString() : null;
        }

        $date = $this->triggerDate($project, $milestone);

        if ($date === null) {
            return null;
        }

        try {
            return Carbon::parse($date)->toDateString();
        } catch (\Throwable) {
            // Filled with text that is not a date: it happened, call it today.
            return now()->toDateString();
        }
    }

    /**
     * The amount the row would raise now. `$alsoOnBase` is what rows raised
     * earlier in the same catch-up add to the base, which a "Remaining" row
     * must leave out exactly as it leaves out the ones already raised.
     */
    public function amountFor(Project $project, FinanceOptionMilestone $milestone, float $alsoOnBase = 0): float
    {
        $base = $milestone->amount_base ?: 'contract_amount';
        $baseAmount = $this->baseAmount($project, $base);

        if ($baseAmount <= 0) {
            return 0;
        }

        $amount = $this->calculateAmount($project, $milestone, $base, $baseAmount);

        return $milestone->amount_type === 'remaining' ? round(max($amount - $alsoOnBase, 0), 2) : $amount;
    }

    /** The day the row's Email Trigger happened on this project, or null while it has not (and for "No email"). */
    public function emailDueOn(Project $project, FinanceOptionMilestone $milestone, string $transactionDate): ?string
    {
        return $this->emailTriggerDate($project, (string) $milestone->email_trigger, $transactionDate);
    }

    /**
     * Raise a row this project never got, the way its trigger would have:
     * the transaction, the event, and - when its Email Trigger already
     * happened - the email. Returns the event, or null when nothing was raised
     * (already raised, or nothing to take a share of).
     */
    public function raiseMissed(Project $project, FinanceOptionMilestone $milestone, string $date): ?ProjectFinanceMilestoneEvent
    {
        $this->triggerMilestone($project, $milestone, $date);

        return ProjectFinanceMilestoneEvent::where('project_id', $project->id)->where('key', $milestone->key)->first();
    }

    /** A zone's approval date was just filed. */
    public function triggerZoneDate(Project $project, Zone $zone): void
    {
        $this->fireMatching($project, self::TRIGGER_ZONE_DATE, [], $zone->id);
        $this->sendWaitingEmails($project, [self::TRIGGER_ZONE_DATE.':'.$zone->id]);
    }

    /** An invoice was just added to a project (Invoices tab or Transaction Portal). */
    public function triggerInvoice(ProjectInvoiceDetail $invoice): void
    {
        $project = $invoice->project_id ? Project::find($invoice->project_id) : null;

        if ($project) {
            $this->sendWaitingEmails($project, [self::TRIGGER_INVOICE.':'.$invoice->invoice_type]);
        }
    }

    /** The project just entered a zone, by hand or automatically. */
    public function triggerZoneEntered(Project $project, Zone $zone): void
    {
        $this->fireMatching($project, self::TRIGGER_ZONE_ENTERED, [], $zone->id);
        $this->sendWaitingEmails($project, [self::TRIGGER_ZONE_ENTERED.':'.$zone->id]);
    }

    /**
     * The emails of this project's raised milestones that were waiting for one
     * of `$emailTriggers` (e.g. `project_date:permitting_approval_date`) and
     * whose trigger has now really happened (the date is filled in).
     *
     * @param  array<int, string>  $emailTriggers
     */
    private function sendWaitingEmails(Project $project, array $emailTriggers): void
    {
        try {
            $events = ProjectFinanceMilestoneEvent::where('project_id', $project->id)
                ->whereNull('email_sent_at')
                // A row removed since still has its transaction to collect.
                ->whereHas('milestone', fn ($query) => $query->withTrashed()->whereIn('email_trigger', $emailTriggers))
                ->with(['milestone' => fn ($query) => $query->withTrashed()])
                ->get();

            foreach ($events as $event) {
                $emailTrigger = (string) $event->milestone->email_trigger;
                $triggerDate = $this->emailTriggerDate($project, $emailTrigger, now()->toDateString());

                if ($triggerDate !== null) {
                    $this->releaseMilestone($project, $event, $emailTrigger, $triggerDate);
                }
            }
        } catch (\Throwable $throwable) {
            Log::error('Finance milestone email failed', [
                'project_id' => $project->id ?? null,
                'email_triggers' => $emailTriggers,
                'error' => $throwable->getMessage(),
            ]);
        }
    }

    /**
     * The date an Email Trigger happened on, or null while it has not (the
     * date is still empty, the zone not reached) - and always for "No email".
     * "With the transaction" happens with the transaction, on `$transactionDate`.
     */
    private function emailTriggerDate(Project $project, string $emailTrigger, string $transactionDate): ?string
    {
        if ($emailTrigger === '') {
            return $transactionDate;
        }

        [$type, $target] = array_pad(explode(':', $emailTrigger, 2), 2, null);

        $date = match ($type) {
            self::TRIGGER_PROJECT_DATE => array_key_exists((string) $target, config('finance_milestones.email_project_dates', []))
                ? Project::whereKey($project->id)->value($target)
                : null,
            self::TRIGGER_ZONE_DATE => ProjectZoneDate::where('project_id', $project->id)
                ->where('zone_id', (int) $target)
                ->whereNotNull('approval_date')
                ->value('approval_date'),
            // The project's FIRST invoice of the type: a second one never moves it.
            self::TRIGGER_INVOICE => ProjectInvoiceDetail::where('project_id', $project->id)
                ->where('invoice_type', (string) $target)
                ->min('invoice_date'),
            self::TRIGGER_ZONE_ENTERED => DB::table('project_zone_movements')
                ->where('project_id', $project->id)
                ->where('to_zone_id', (int) $target)
                ->max('created_at')
                ?? ((int) Project::whereKey($project->id)->value('zone_id') === (int) $target
                    ? (Project::whereKey($project->id)->value('zone_entered_at') ?? now())
                    : null),
            default => null,
        };

        if (empty($date)) {
            return null;
        }

        try {
            return Carbon::parse($date)->toDateString();
        } catch (\Throwable) {
            // A date column holding text that is not a date: it is filled in,
            // so the trigger happened - today.
            return now()->toDateString();
        }
    }

    /** The Email Trigger as the editor names it ("Permit Approval Date", "With the transaction"). */
    private function emailTriggerLabel(string $emailTrigger): string
    {
        return (string) (collect($this->emailTriggerOptions())->collapse()->get($emailTrigger) ?? $emailTrigger);
    }

    /**
     * A raised milestone's Email Trigger happened: once only, it becomes
     * expected (back in Expected AR), due on the trigger's date, and the
     * accounting recipients are mailed. The transaction keeps the record the
     * client may ask for - when the email went, what triggered it, its date.
     *
     * A transaction already closed by then is not mailed ("please collect"
     * would be wrong); its trigger is still recorded.
     */
    private function releaseMilestone(Project $project, ProjectFinanceMilestoneEvent $event, string $emailTrigger, string $triggerDate): void
    {
        $claimed = ProjectFinanceMilestoneEvent::whereKey($event->id)->whereNull('email_sent_at')
            ->update(['email_sent_at' => now(), 'email_trigger_date' => $triggerDate]);

        if ($claimed === 0) {
            return;
        }

        $transaction = $event->account_transaction_id ? AccountTransaction::find($event->account_transaction_id) : null;
        $mail = $transaction === null || $transaction->status === AccountTransaction::STATUS_OPEN;

        $transaction?->forceFill([
            'awaiting_email_trigger' => false,
            'email_sent_at' => $mail ? now() : null,
            'email_trigger_label' => $this->emailTriggerLabel($emailTrigger),
            'email_trigger_date' => $triggerDate,
            // A commission is paid on the pay run after its trigger.
            'due_date' => $transaction->paidOnPayRun()
                ? AccountTransaction::payRunDueDate($triggerDate)->toDateString()
                : $triggerDate,
        ])->save();

        if (! $mail) {
            return;
        }

        $recipients = $this->activeRecipientEmails();
        $event->forceFill(['email_recipients' => $recipients])->save();

        // Money out is "please pay", not "please collect".
        $payable = $transaction ? (float) $transaction->amount < 0 : $event->milestone?->direction === 'out';
        $payee = $transaction?->payee ?? $event->milestone?->payee;

        $rendered = app(NotificationTemplateService::class)->render($payable ? 'finance_milestone_payable' : 'finance_milestone_triggered', [
            'project_name' => $project->project_name,
            'milestone_label' => $transaction?->milestone ?: ($event->milestone?->label ?? $event->key),
            'customer_name' => $this->customerName($project),
            'payee_name' => $this->payeeName($project, $payee),
            'amount' => number_format(abs((float) ($transaction?->amount ?? $event->amount)), 2),
            'project_url' => route('projects.show', $project->id),
        ], ['project' => $project]);

        foreach ($recipients as $recipient) {
            SendHtmlEmailJob::dispatch($recipient, $rendered['subject'], $rendered['body']);
        }
    }

    /**
     * An account transaction was just closed. If a finance milestone raised
     * it, every "When milestones close" row waiting on that milestone fires -
     * once ALL the milestones it waits on are closed, so it fires on whichever
     * of them closes last, dated the day that one was settled.
     *
     * A watched milestone that has not raised a transaction and never will for
     * this project (switched off, removed, or nothing to take a share of - e.g.
     * a Battery TPO milestone on a customer with no battery credit) is not
     * waited for. One that still can raise one is.
     */
    public function triggerMilestoneClosed(AccountTransaction $transaction): void
    {
        try {
            if ($transaction->status !== AccountTransaction::STATUS_CLOSED || ! $transaction->project_id) {
                return;
            }

            $event = ProjectFinanceMilestoneEvent::where('account_transaction_id', $transaction->id)->first();

            if (! $event) {
                return;
            }

            $project = Project::find($transaction->project_id);
            $project?->loadMissing('customer.finances.finance');
            $financeOption = $project?->customer?->finances?->finance;

            if (! $financeOption || ! (bool) $financeOption->milestone_enabled) {
                return;
            }

            $milestones = $financeOption->milestones()
                ->where('is_active', true)
                ->where('trigger_type', self::TRIGGER_MILESTONE_CLOSED)
                ->get()
                ->filter(fn (FinanceOptionMilestone $milestone) => in_array($event->key, (array) $milestone->trigger_milestone_keys, true));

            $date = $transaction->settled_date
                ? Carbon::parse($transaction->settled_date)->toDateString()
                : now()->toDateString();

            foreach ($milestones as $milestone) {
                if ($this->watchedMilestonesClosed($project, $financeOption, $milestone)) {
                    $this->triggerMilestone($project, $milestone, $date);
                }
            }
        } catch (\Throwable $throwable) {
            Log::error('Finance milestone trigger failed', [
                'project_id' => $transaction->project_id ?? null,
                'trigger_type' => self::TRIGGER_MILESTONE_CLOSED,
                'account_transaction_id' => $transaction->id ?? null,
                'error' => $throwable->getMessage(),
            ]);
        }
    }

    /**
     * Are all the milestones this row waits on closed for the project? At
     * least one must have raised a transaction - a row whose watched
     * milestones all raised nothing has nothing to follow.
     */
    private function watchedMilestonesClosed(Project $project, FinanceOption $financeOption, FinanceOptionMilestone $milestone): bool
    {
        $closedAny = false;

        foreach ((array) $milestone->trigger_milestone_keys as $key) {
            $event = ProjectFinanceMilestoneEvent::where('project_id', $project->id)->where('key', $key)->first();
            $transaction = $event?->account_transaction_id ? AccountTransaction::find($event->account_transaction_id) : null;

            if ($transaction) {
                if ($transaction->status !== AccountTransaction::STATUS_CLOSED) {
                    return false;
                }

                $closedAny = true;

                continue;
            }

            if ($event) {
                // Raised once, its transaction since deleted: nothing to wait for.
                continue;
            }

            $watched = $financeOption->milestones()->where('key', $key)->first();

            if ($watched && $watched->is_active && $this->baseAmount($project, $watched->amount_base ?: 'contract_amount') > 0) {
                return false;
            }
        }

        return $closedAny;
    }

    private function fireMatching(Project $project, string $triggerType, array $fields = [], ?int $zoneId = null): void
    {
        try {
            $project->loadMissing('customer.finances.finance');
            $financeOption = $project->customer?->finances?->finance;

            if (! $financeOption || ! (bool) $financeOption->milestone_enabled) {
                return;
            }

            $milestones = $financeOption->milestones()
                ->where('is_active', true)
                ->where('trigger_type', $triggerType)
                ->when($triggerType === self::TRIGGER_PROJECT_DATE, fn ($query) => $query->whereIn('trigger_field', $fields))
                ->when($zoneId !== null, fn ($query) => $query->where('trigger_zone_id', $zoneId))
                ->get();

            foreach ($milestones as $milestone) {
                $date = $this->triggerDate($project, $milestone);

                if ($date === null) {
                    continue;
                }

                $this->triggerMilestone($project, $milestone, $date);
            }
        } catch (\Throwable $throwable) {
            Log::error('Finance milestone trigger failed', [
                'project_id' => $project->id ?? null,
                'trigger_type' => $triggerType,
                'error' => $throwable->getMessage(),
            ]);
        }
    }

    private function triggerMilestone(Project $project, FinanceOptionMilestone $milestone, string $date): void
    {
        if (ProjectFinanceMilestoneEvent::where('project_id', $project->id)->where('key', $milestone->key)->exists()) {
            return;
        }

        DB::transaction(function () use ($project, $milestone, $date) {
            if (ProjectFinanceMilestoneEvent::where('project_id', $project->id)->where('key', $milestone->key)->exists()) {
                return;
            }

            $base = $milestone->amount_base ?: 'contract_amount';
            $baseAmount = $this->baseAmount($project, $base);

            // Nothing to take a share of - e.g. a TPO credit milestone on a
            // customer saved before the credit was split. Not recorded, so it
            // fires once the figure is there and its trigger comes round again.
            if ($baseAmount <= 0) {
                return;
            }

            $amount = $this->calculateAmount($project, $milestone, $base, $baseAmount);
            if ($amount <= 0) {
                return;
            }

            // Raised now, but only EXPECTED once its Email Trigger happens:
            // until then it is held out of Expected AR. "No email" is never
            // held - nothing is coming to release it.
            $emailTrigger = (string) $milestone->email_trigger;
            $triggerDate = $this->emailTriggerDate($project, $emailTrigger, $date);

            // A Payable goes out: negative, so the portal lists it under the
            // payee's payable lane. The event keeps the positive figure, which
            // is what "Remaining" adds up.
            $payable = $milestone->direction === 'out';

            $transaction = AccountTransaction::create([
                'project_id' => $project->id,
                'payee' => $milestone->payee ?: 'customer',
                'milestone' => $milestone->label,
                'amount' => $payable ? -$amount : $amount,
                'deduction_amount' => 0,
                'transaction_date' => $date,
                'transaction_details' => ($payable ? 'Finance milestone payable: ' : 'Finance milestone payment: ') . $milestone->label,
                'awaiting_email_trigger' => $emailTrigger !== self::EMAIL_NONE && $triggerDate === null,
                'email_trigger_label' => $this->emailTriggerLabel($emailTrigger),
            ]);

            $event = ProjectFinanceMilestoneEvent::create([
                'project_id' => $project->id,
                'finance_option_milestone_id' => $milestone->id,
                'key' => $milestone->key,
                'amount_base' => $base,
                'base_amount' => $baseAmount,
                'amount' => $amount,
                'triggered_at' => now(),
                'account_transaction_id' => $transaction->id,
            ]);

            // Released (emailed, due) now unless the row's Email Trigger has
            // not happened yet - then it waits for it (sendWaitingEmails).
            if ($triggerDate !== null) {
                $this->releaseMilestone($project, $event, $emailTrigger, $triggerDate);
            }
        });
    }

    /**
     * "Remaining" is the base minus what this project's milestones on the SAME
     * base already raised - a TPO credit payment never comes off the customer's
     * last instalment.
     */
    private function calculateAmount(Project $project, FinanceOptionMilestone $milestone, string $base, float $baseAmount): float
    {
        if ($milestone->amount_type === 'fixed') {
            return round((float) $milestone->amount_value, 2);
        }

        if ($milestone->amount_type === 'percent') {
            return round($baseAmount * ((float) $milestone->amount_value / 100), 2);
        }

        $alreadyRaised = ProjectFinanceMilestoneEvent::where('project_id', $project->id)
            ->where('amount_base', $base)
            ->sum('amount');

        return round(max($baseAmount - (float) $alreadyRaised, 0), 2);
    }

    private function baseAmount(Project $project, string $base): float
    {
        if (! array_key_exists($base, config('finance_milestones.amount_bases', []))) {
            return 0;
        }

        $finances = $project->customer?->finances;

        if (! $finances) {
            return 0;
        }

        // The TPO bases are mutually exclusive, decided by the stored row and
        // never by which figure happens to be filled: third_party_credit is
        // filled on split customers too (it holds Solar + Battery), so reading
        // it there would pay the credit twice.
        if ($base === 'single_third_party_credit') {
            return $finances->keepsSingleThirdPartyCredit() ? (float) $finances->third_party_credit : 0;
        }

        if (in_array($base, ['solar_tpo_credit', 'battery_tpo_credit'], true) && ! $finances->tpo_split) {
            return 0;
        }

        return (float) ($finances->{$base} ?? 0);
    }

    /**
     * The date the transaction is booked on, or null when the milestone's
     * trigger has not actually happened (its date is still empty).
     */
    private function triggerDate(Project $project, FinanceOptionMilestone $milestone): ?string
    {
        return match ($milestone->trigger_type) {
            self::TRIGGER_PROJECT_DATE => ! empty($milestone->trigger_field) && ! empty($project->{$milestone->trigger_field})
                ? (string) $project->{$milestone->trigger_field}
                : null,
            self::TRIGGER_ZONE_DATE => ProjectZoneDate::where('project_id', $project->id)
                ->where('zone_id', $milestone->trigger_zone_id)
                ->whereNotNull('approval_date')
                ->value('approval_date'),
            default => now()->toDateString(),
        };
    }

    private function newKey(FinanceOption $financeOption, string $label): string
    {
        $stem = Str::limit(Str::slug($label, '_') ?: 'milestone', 40, '');

        do {
            $key = $stem.'_'.Str::lower(Str::random(6));
        } while ($financeOption->milestones()->withTrashed()->where('key', $key)->exists());

        return $key;
    }

    private function activeRecipientEmails(): array
    {
        $mode = FinanceMilestoneSetting::where('key', 'email_mode')->value('value') ?: self::MODE_TEST;

        return FinanceMilestoneEmailRecipient::where('mode', $mode)
            ->where('is_active', true)
            ->pluck('email')
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    /** Who a payable goes to: the project's sales partner by name, else the payee's label. */
    private function payeeName(Project $project, ?string $payee): string
    {
        if ($payee === 'sales_partner') {
            $project->loadMissing('customer.salespartner');

            if ($name = $project->customer?->salespartner?->name) {
                return $name;
            }
        }

        return (string) (AccountTransaction::payeeOptions()[$payee] ?? $payee ?? '');
    }

    private function customerName(Project $project): string
    {
        $customerName = trim(($project->customer?->first_name ?? '') . ' ' . ($project->customer?->last_name ?? ''));

        return $customerName !== '' ? $customerName : $project->project_name;
    }

    private function defaultMilestones(): array
    {
        return [
            [
                'key' => 'deal_review',
                'label' => 'Deal Review',
                'trigger_type' => self::TRIGGER_PROJECT_CREATED,
                'trigger_field' => null,
                'trigger_zone_id' => null,
                'amount_type' => 'fixed',
                'amount_value' => 1000,
                'amount_base' => 'contract_amount',
                'payee' => 'customer',
                'sort_order' => 1,
                'is_active' => true,
            ],
            [
                'key' => 'permit_approval',
                'label' => 'Permit Approval Date',
                'trigger_type' => self::TRIGGER_PROJECT_DATE,
                'trigger_field' => 'permitting_approval_date',
                'trigger_zone_id' => null,
                'amount_type' => 'percent',
                'amount_value' => 50,
                'amount_base' => 'contract_amount',
                'payee' => 'customer',
                'sort_order' => 2,
                'is_active' => true,
            ],
            [
                'key' => 'solar_install',
                'label' => 'Solar Install Date',
                'trigger_type' => self::TRIGGER_PROJECT_DATE,
                'trigger_field' => 'solar_install_date',
                'trigger_zone_id' => null,
                'amount_type' => 'percent',
                'amount_value' => 35,
                'amount_base' => 'contract_amount',
                'payee' => 'customer',
                'sort_order' => 3,
                'is_active' => true,
            ],
            [
                'key' => 'inspection_approval',
                'label' => 'Inspection Approval Date',
                'trigger_type' => self::TRIGGER_PROJECT_DATE,
                'trigger_field' => 'inspection_approval_date',
                'trigger_zone_id' => null,
                'amount_type' => 'remaining',
                'amount_value' => null,
                'amount_base' => 'contract_amount',
                'payee' => 'customer',
                'sort_order' => 4,
                'is_active' => true,
            ],
        ];
    }
}
