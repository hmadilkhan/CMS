<?php

namespace App\Http\Controllers;

use App\Models\AccountTransaction;
use App\Models\FinanceOption;
use App\Models\Project;
use App\Models\ProjectInvoiceDetail;
use App\Models\TransactionPayment;
use App\Services\ProjectService;
use App\Services\TransactionImportService;
use App\Services\TransactionPortalService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Finance -> Transaction Portal: money in and out, week by week.
 *
 * The page draws itself from `data` (JSON for one period) and closes rows
 * through `settle` / `reopen`. Every row a request names is checked against
 * the permission of its own section, not just the page's.
 */
class TransactionPortalController extends Controller
{
    /** A period longer than this is not a week or a month. */
    private const MAX_RANGE_DAYS = 62;

    public function __construct(private TransactionPortalService $portal) {}

    public function index(Request $request)
    {
        $user = $request->user();
        $sections = $this->portal->sections($user);

        // The page has no sidebar, so it carries its own way back: the
        // dashboard, or Zones for a Funding Manager who has no dashboard.
        [$backUrl, $backLabel] = $user->can('Dashboard') || ! $user->isZoneOnlyUser()
            ? [route('dashboard'), 'Dashboard']
            : [route('projects.index', ['tab' => 'zones']), 'Zones'];

        return view('transaction-portal.index', [
            'sections' => $sections,
            'backUrl' => $backUrl,
            'backLabel' => $backLabel,
            'financeOptions' => FinanceOption::activeOrInUse()->orderBy('name')->pluck('name')->unique()->values(),
            // One variable: Blade's @json splits its argument on commas.
            'portalConfig' => [
                'sections' => $sections,
                'today' => now()->toDateString(),
                'dataUrl' => route('transaction-portal.data'),
                'settleUrl' => route('transaction-portal.settle'),
                'reopenUrl' => route('transaction-portal.reopen'),
                'removePaymentUrl' => route('transaction-portal.remove-payment'),
                'payRunUrl' => route('transaction-portal.pay-run'),
                'searchUrl' => route('transaction-portal.search'),
                'searchLimit' => TransactionPortalService::SEARCH_LIMIT,
                'duplicatesUrl' => route('transaction-portal.duplicates'),
                'duplicateLimit' => TransactionPortalService::DUPLICATE_LIMIT,
                'exportUrl' => route('transaction-portal.export'),
                'deleteUrl' => route('transaction-portal.delete-received'),
                // Received payments (Actual AR) can be ticked and deleted only with both permissions.
                'canDelete' => in_array('aar', $sections, true) && $user->can(TransactionPortalService::PERMISSION_DELETE),
                // Other Payables rows (open or paid) likewise.
                'canDeleteOther' => in_array('oth', $sections, true) && $user->can(TransactionPortalService::PERMISSION_DELETE),
                // "+ New": the sections this user may add to, and what the form needs.
                'creatable' => $this->portal->creatableSections($user),
                'createUrl' => route('transaction-portal.store'),
                'projectsUrl' => route('transaction-portal.projects'),
                'payees' => AccountTransaction::payeeChoices(),
                'ownSectionPayees' => TransactionPortalService::OWN_SECTION_PAYEES,
                'materialDueDays' => (int) config('transaction_portal.material_due_days', 30),
            ],
        ]);
    }

    public function data(Request $request)
    {
        [$start, $end] = $this->range($request);

        return response()->json([
            'start' => $start->toDateString(),
            'end' => $end->toDateString(),
            'rows' => $this->portal->rows($request->user(), $start, $end),
        ]);
    }

    /** Projects the user may add a transaction to, for the "+ New" form: [{id, name}]. */
    public function projects(Request $request)
    {
        abort_unless($this->portal->creatableSections($request->user()), 403);

        return response()->json(collect(app(TransactionImportService::class)->pickableProjectLabels($request->user()))
            ->map(fn ($name, $id) => ['id' => $id, 'name' => $name])
            ->values());
    }

    /**
     * "+ New" from a section: add a transaction (or a material invoice) with
     * the fields that section needs. Needs the section's own permission and
     * what adding takes elsewhere (see creatableSections()), and a project
     * the user may see.
     */
    public function store(Request $request)
    {
        $user = $request->user();
        $section = (string) $request->input('section');

        abort_unless(in_array($section, $this->portal->creatableSections($user), true), 403);

        $payees = array_keys(AccountTransaction::payeeChoices());
        // Any section may take a row that belongs to no project: a miscellaneous
        // payment (a lender's bonus, office costs...).
        $misc = $request->input('project_id') === 'misc';
        $rules = ['project_id' => $misc ? 'required|in:misc' : 'required|integer'];

        if ($section === 'mat') {
            $rules += [
                'invoice_date' => 'required|date',
                'amount' => 'required|numeric|min:0.01',
                'file' => 'required|file|max:20480|mimes:pdf,jpg,jpeg,png,doc,docx,xls,xlsx,csv',
                'notes' => 'nullable|string|max:5000',
            ];
        } else {
            $rules += [
                'milestone' => 'required|string|max:255',
                'amount' => 'required|numeric|min:0.01',
                'transaction_date' => 'required|date',
                'transaction_details' => 'required|string|max:1000',
            ];
            $rules += match ($section) {
                'ear', 'aar' => [
                    'payee' => ['required', Rule::in($payees)],
                    'deduction_amount' => 'nullable|numeric|min:0|lte:amount',
                ],
                'oth' => [
                    'payee' => ['required', Rule::in(array_diff($payees, TransactionPortalService::OWN_SECTION_PAYEES))],
                    'due_date' => 'nullable|date',
                ],
                'com', 'lab' => ['due_date' => 'nullable|date'],
                default => [],
            };

            if ($section === 'aar') {
                $rules += ['received_amount' => 'required|numeric|min:0.01', 'received_date' => 'required|date'];
            }
        }

        $data = $request->validate($rules, [
            'project_id.required' => 'Choose a project from the list.',
        ], [
            'transaction_date' => match ($section) {
                'ear', 'aar' => 'expected date',
                'com' => 'payment received date',
                'lab' => 'inspection approval date',
                default => 'date',
            },
            'transaction_details' => 'details',
            'deduction_amount' => 'deduction',
            'received_amount' => 'amount received',
            'received_date' => 'date received',
        ]);

        if ($misc) {
            $data['project_id'] = null;
        } else {
            abort_unless(Project::whereKey($data['project_id'])->exists(), 422, 'Choose a project from the list.');
            abort_unless(app(ProjectService::class)->canAccessProject($user, (int) $data['project_id']), 403);
        }

        $result = $this->portal->create($section, $data, $request->file('file'));
        $commission = $result['commission'];

        return response()->json([
            'item' => $result['item'],
            'commission' => $commission ? [
                'amount' => abs((float) $commission->amount),
                'due' => $commission->due_date ? Carbon::parse($commission->due_date)->toDateString() : null,
            ] : null,
        ]);
    }

    /** The Duplicates filter: every possible duplicate, of any date, newest first. */
    public function duplicates(Request $request)
    {
        return response()->json($this->portal->duplicates($request->user()));
    }

    /** The "All time" search: matching rows of every period, newest first. */
    public function search(Request $request)
    {
        $validated = $request->validate(['q' => 'required|string|min:2|max:100']);

        return response()->json($this->portal->search($request->user(), $validated['q']));
    }

    /**
     * Record money received / paid on open rows. One row may carry the amount
     * actually received / paid: less than its balance is a part payment and the
     * row stays Open with what is left, unless `final` (the rest is not
     * coming). Several (the bulk bar) are each received / paid in full - their
     * balance - except a payable in a batch, which pays the batch's part of it
     * and stays open for the rest.
     */
    public function settle(Request $request)
    {
        $validated = $request->validate([
            'items' => 'required|array|min:1|max:200',
            'items.*' => 'required|string|max:20',
            'date' => 'required|date',
            'amount' => 'nullable|numeric|min:0.01',
            'final' => 'sometimes|boolean',
        ]);

        $single = count($validated['items']) === 1 && isset($validated['amount']);
        $closed = 0;
        $partial = [];
        $commissions = [];

        foreach ($validated['items'] as $item) {
            [$record, $section] = $this->resolve($request, $item);

            if ($record instanceof TransactionPayment || $record->status !== AccountTransaction::STATUS_OPEN) {
                continue;
            }

            $balance = $this->portal->balanceOf($record);
            $amount = $single ? (float) $validated['amount'] : $this->portal->payNowAmount($record);
            // The bulk bar closes what it pays in full; a batch's part leaves the rest open.
            $final = $single ? $request->boolean('final') : $amount >= $balance - 0.005;

            if ($amount <= 0) {
                // Nothing left to receive / pay: it only needed closing.
                $this->portal->closePaid($record);
                $closed++;

                continue;
            }

            if ($record instanceof ProjectInvoiceDetail) {
                $this->portal->settleInvoice($record, $amount, $validated['date'], $final);
            } else {
                $commission = $this->portal->settleTransaction($record, $amount, $validated['date'], $final);

                if ($commission) {
                    $commissions[] = [
                        'amount' => abs((float) $commission->amount),
                        'due' => $commission->due_date ? Carbon::parse($commission->due_date)->toDateString() : null,
                    ];
                }
            }

            $record->refresh();

            if ($record->status === AccountTransaction::STATUS_CLOSED) {
                $closed++;
            } else {
                $partial[] = [
                    'item' => $item,
                    'paid' => round((float) $record->settled_amount, 2),
                    'balance' => $this->portal->balanceOf($record),
                ];
            }
        }

        return response()->json(['closed' => $closed, 'partial' => $partial, 'commissions' => $commissions]);
    }

    /**
     * Undo one payment from a row's payment history (recorded by mistake). The
     * row is expected / payable again for what is left. Needs the permission
     * of the section the row is in.
     */
    public function removePayment(Request $request)
    {
        $validated = $request->validate(['payment' => 'required|integer']);
        $payment = TransactionPayment::findOrFail($validated['payment']);
        $user = $request->user();

        if ($payment->account_transaction_id) {
            $record = AccountTransaction::filterByRole($user)->findOrFail($payment->account_transaction_id);
            $section = $this->portal->sectionOf($record);
        } else {
            ProjectInvoiceDetail::where('invoice_type', 'material')->findOrFail($payment->project_invoice_detail_id);
            $section = 'mat';
        }

        abort_unless($section && $user->can($this->portal->permissionFor($section)), 403);

        $this->portal->removePayment($payment);

        return response()->json(['removed' => true]);
    }

    /**
     * Put open payables in the batch for `date` (the day they are to be paid)
     * or take them out (`date` empty). Nothing else on the board moves; the
     * Batch filter shows the picked ones. Expected AR has no batch.
     *
     * `amount` (one payable only, from the drawer) puts just that part of its
     * balance in the batch; without it the whole balance goes in.
     */
    public function payRun(Request $request)
    {
        $validated = $request->validate([
            'items' => 'required|array|min:1|max:200',
            'items.*' => 'required|string|max:20',
            'date' => 'nullable|date|after_or_equal:today',
            'amount' => 'nullable|numeric|min:0.01',
        ], [
            'date.after_or_equal' => 'A batch cannot be planned for a day that has passed.',
        ]);

        abort_if(isset($validated['amount']) && count($validated['items']) > 1, 422, 'A batch amount is for one payable at a time.');

        $updated = 0;

        foreach ($validated['items'] as $item) {
            [$record, $section] = $this->resolve($request, $item);

            abort_unless(in_array($section, TransactionPortalService::PAYABLE_SECTIONS, true), 422, 'Only payables (money out) go in a batch.');

            $amount = isset($validated['amount']) ? (float) $validated['amount'] : null;

            if ($this->portal->setPayRun($record, $validated['date'] ?? null, $amount)) {
                $updated++;
            }
        }

        return response()->json(['updated' => $updated]);
    }

    /**
     * Delete received payments (Actual AR rows), e.g. duplicates, and Other
     * Payables rows (open or paid). Needs the row's section permission (checked
     * per row) AND Account Transactions Edit; no other section's rows qualify.
     * Soft delete, logged.
     */
    public function deleteReceived(Request $request)
    {
        $validated = $request->validate([
            'items' => 'required|array|min:1|max:200',
            'items.*' => 'required|string|max:20',
        ]);

        abort_unless($request->user()->can(TransactionPortalService::PERMISSION_DELETE), 403);

        // Check every row before deleting any, so a bad one stops the whole batch.
        $records = collect($validated['items'])->unique()->map(function ($item) use ($request) {
            [$record, $section] = $this->resolve($request, $item);

            abort_unless(in_array($section, TransactionPortalService::DELETABLE_SECTIONS, true), 422, 'Only received payments (Actual AR) and Other Payables can be deleted here.');

            return [$record, $section];
        });

        $records->each(fn ($pair) => $pair[1] === 'oth'
            ? $this->portal->deletePayable($pair[0])
            : $this->portal->deleteReceived($pair[0]));

        return response()->json(['deleted' => $records->count()]);
    }

    /** Put a paid payable back to Open (a mistake undone). */
    public function reopen(Request $request)
    {
        $validated = $request->validate(['item' => 'required|string|max:20']);

        [$record, $section] = $this->resolve($request, $validated['item']);

        abort_unless(in_array($section, TransactionPortalService::PAYABLE_SECTIONS, true), 422, 'Only a paid payable can be reopened.');

        if ($record instanceof ProjectInvoiceDetail) {
            $this->portal->reopenInvoice($record);
        } else {
            $this->portal->reopenTransaction($record);
        }

        return response()->json(['reopened' => true]);
    }

    /** The period's rows as a CSV (opens in Excel), the sections the user may see only. */
    public function export(Request $request)
    {
        [$start, $end] = $this->range($request);
        $rows = $this->portal->rows($request->user(), $start, $end);

        $titles = [
            'ear' => 'Expected Accounts Receivable',
            'aar' => 'Actual Accounts Receivable',
            'com' => 'Commission Payable',
            'lab' => 'Labor Payable',
            'mat' => 'Material Invoices Payable',
            'oth' => 'Other Payables',
        ];
        $dateOf = fn ($r) => $r['expected'] ?? $r['received'] ?? $r['paymentReceived'] ?? $r['inspection'] ?? $r['invoiceDate'] ?? $r['date'] ?? '';

        // A cell starting with = + - @ (or a tab / CR) would run as a formula in Excel.
        $safe = fn ($value) => is_string($value) && $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)
            ? "'".$value
            : $value;

        $filename = 'transaction-portal-'.$start->toDateString().'-to-'.$end->toDateString().'.csv';

        return response()->streamDownload(function () use ($rows, $titles, $dateOf, $safe) {
            $out = fopen('php://output', 'w');
            // Payee last, so the columns people already use keep their place.
            // Full Amount / Paid So Far last too: an open row's Amount is its balance once part paid.
            // Same Amount (a possible duplicate) last as well.
            // Batch Amount (what the open batch is to pay) and Paid in Batches
            // (each batch payment: day, amount) last, after the columns above.
            fputcsv($out, ['Section', 'Project Name', 'Finance Option', 'Sales Partner', 'Sub-Contractor', 'Date', 'Due Date', 'Amount', 'Status', 'Received / Paid On', 'Batch', 'Payee', 'Full Amount', 'Paid So Far', 'Same Amount', 'Batch Amount', 'Paid in Batches']);

            foreach ($rows as $r) {
                // Listed only for the Batch filter's history; the board's lanes do not show it.
                if (! empty($r['batchOnly'])) {
                    continue;
                }

                $batchPaid = collect($r['payments'] ?? [])->filter(fn ($p) => ! empty($p['batch']))
                    ->map(fn ($p) => Carbon::parse($p['batch'])->format('m/d/Y').': '.number_format((float) $p['amount'], 2, '.', ''))
                    ->implode('; ');

                fputcsv($out, array_map($safe, [
                    $titles[$r['b']],
                    $r['project'],
                    $r['finance'],
                    $r['partner'],
                    $r['sub'],
                    $dateOf($r),
                    $r['due'] ?? '',
                    number_format((float) $r['amount'], 2, '.', ''),
                    $r['status'],
                    $r['received'] ?? $r['paidOn'] ?? '',
                    $r['payRun'] ?? '',
                    $r['payee'] ?? '',
                    isset($r['total']) ? number_format((float) $r['total'], 2, '.', '') : '',
                    isset($r['paid']) ? number_format((float) $r['paid'], 2, '.', '') : '',
                    ! empty($r['twin']) ? 'Yes' : '',
                    isset($r['batchAmount']) ? number_format((float) $r['batchAmount'], 2, '.', '') : '',
                    $batchPaid,
                ]));
            }

            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv']);
    }

    /** @return array{0: Carbon, 1: Carbon} the requested period, this week by default */
    private function range(Request $request): array
    {
        $request->validate([
            'start' => 'nullable|date',
            'end' => 'nullable|date|after_or_equal:start',
        ]);

        $start = $request->filled('start')
            ? Carbon::parse($request->input('start'))->startOfDay()
            : now()->startOfWeek((int) config('transaction_portal.week_starts_on', Carbon::SUNDAY))->startOfDay();
        $end = $request->filled('end') ? Carbon::parse($request->input('end'))->startOfDay() : $start->copy()->addDays(6);

        abort_if($start->diffInDays($end) > self::MAX_RANGE_DAYS, 422, 'Choose a week or a month.');

        return [$start, $end];
    }

    /**
     * The record behind a board id ("t12" = transaction 12, "i5" = invoice 5,
     * "p7" = payment 7 received on a customer payment, an Actual AR item),
     * refused unless the user holds the permission of the section it is in.
     *
     * @return array{0: AccountTransaction|ProjectInvoiceDetail|TransactionPayment, 1: string}
     */
    private function resolve(Request $request, string $item): array
    {
        $user = $request->user();

        if (preg_match('/^t(\d+)$/', $item, $match)) {
            // The Supplier rows of material invoice payments are not on the board;
            // they change with the invoice, never on their own.
            $record = AccountTransaction::filterByRole($user)->whereNull('transaction_payment_id')->findOrFail((int) $match[1]);
            $section = $this->portal->sectionOf($record);
        } elseif (preg_match('/^p(\d+)$/', $item, $match)) {
            $record = TransactionPayment::whereNotNull('account_transaction_id')->findOrFail((int) $match[1]);
            $transaction = AccountTransaction::filterByRole($user)->findOrFail($record->account_transaction_id);
            $section = (float) $transaction->amount > 0 ? 'aar' : null;
        } elseif (preg_match('/^i(\d+)$/', $item, $match)) {
            $record = ProjectInvoiceDetail::where('invoice_type', 'material')->findOrFail((int) $match[1]);
            $section = 'mat';
        } else {
            abort(404);
        }

        abort_unless($section, 404);
        abort_unless($user->can($this->portal->permissionFor($section)), 403);

        return [$record, $section];
    }
}
