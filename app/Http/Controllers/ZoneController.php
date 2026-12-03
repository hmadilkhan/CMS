<?php

namespace App\Http\Controllers;

use App\Models\Department;
use App\Models\FinanceOption;
use App\Models\Project;
use App\Models\Zone;
use App\Services\DocumentFollowUpService;
use App\Services\FinanceMilestoneService;
use App\Services\ZoneAssignmentService;
use App\Services\ZoneService;
use Illuminate\Http\Request;

/**
 * The Zones board - the funding side's view of the pipeline.
 *
 * It lives inside the projects page as the "Zones" tab and is fetched into it,
 * so this controller returns a fragment, not a page. It reads projects and
 * writes nothing but zone rows.
 */
class ZoneController extends Controller
{
    /** The finance filter's value for projects whose deal has no finance option. */
    public const NO_FINANCE_OPTION = 'none';

    public function __construct(private ZoneService $zones) {}

    /**
     * The projects page owns the board now; the old standalone URL keeps
     * working by handing the user to that tab.
     */
    public function index()
    {
        return redirect()->route('projects.index', ['tab' => 'zones']);
    }

    /**
     * The board itself, as a fragment for the projects page's Zones tab.
     *
     * `archived=1` swaps the open lanes for the archive, which is otherwise kept
     * off the board entirely.
     */
    public function board(Request $request)
    {
        $showArchive = $request->boolean('archived');
        $archive = $this->zones->archiveZone();

        $lanes = $showArchive && $archive
            ? collect([$archive])
            : $this->zones->boardZones();

        return view('zones.partials.board', [
            'lanes' => $lanes,
            'projectsByZone' => $this->projectsFor($lanes->pluck('id')->all(), $request),
            'departments' => Department::all(),
            'departmentFilter' => $request->input('department', 'all'),
            'financeOptions' => $this->financeOptions(),
            'financeFilter' => (string) $request->input('finance', 'all'),
            'search' => (string) $request->input('search', ''),
            'archivedCount' => $this->archivedCount(),
            'movableZones' => $this->zones->movableZones(),
            'isArchiveView' => $showArchive,
        ]);
    }

    /**
     * Move one project to another zone. The only write this board makes.
     *
     * No zone move is gated on a project field. The NTP Approval Date is filed
     * from this side's NTP tab (`fields()` below), and filing it is what lets a
     * project out of Install Pending Document - see docs/follow-ups.md.
     */
    public function move(Request $request)
    {
        $validated = $request->validate([
            'project_id' => 'required|integer|exists:projects,id',
            'zone_id' => 'required|integer|exists:zones,id',
            'note' => 'nullable|string|max:2000',
        ]);

        $project = Project::findOrFail($validated['project_id']);

        $moved = $this->zones->move(
            $project,
            (int) $validated['zone_id'],
            $validated['note'] ?? null
        );

        if (! $moved) {
            return response()->json([
                'status' => 422,
                'message' => 'This project is already in that zone.',
            ], 422);
        }

        $zone = Zone::find($validated['zone_id']);

        return response()->json([
            'status' => 200,
            'message' => 'Project moved to '.$zone->name.'.',
        ]);
    }

    /**
     * Assign a project on the funding side: to a Funding Manager, with the note
     * its zone card shows and optionally a follow-up for the assignee's
     * dashboard. The department task - Operations' assignee and card note - is
     * never touched. Only a project on the board (with a zone) can be assigned.
     */
    public function assign(Request $request, ZoneAssignmentService $assignments)
    {
        $validated = $request->validate([
            'project_id' => 'required|integer|exists:projects,id',
            'employee_id' => 'required|integer',
            'note' => 'nullable|string|max:2000',
            'follow_up' => 'nullable|boolean',
            'follow_up_date' => 'nullable|required_if:follow_up,1|date',
        ]);

        $project = Project::findOrFail($validated['project_id']);

        if (! $project->zone_id) {
            return response()->json([
                'status' => 422,
                'message' => 'This project is not on the Zones board.',
            ], 422);
        }

        if (! $assignments->isCandidate((int) $validated['employee_id'])) {
            return response()->json([
                'status' => 422,
                'message' => 'A project can only be assigned to a Funding Manager here.',
            ], 422);
        }

        $followUpDate = ! empty($validated['follow_up']) && ! empty($validated['follow_up_date'])
            ? date('Y-m-d', strtotime($validated['follow_up_date']))
            : null;

        $assignment = $assignments->assign(
            $project,
            (int) $validated['employee_id'],
            $validated['note'] ?? null,
            $followUpDate,
            $request->user()
        );

        return response()->json([
            'status' => 200,
            'message' => 'Assigned to '.optional($assignment->employee)->name.'.',
        ]);
    }

    /**
     * Save the fields a zone's own tab collects on the project.
     *
     * Only the zone the project is actually in may be written - every other
     * zone tab is read-only, exactly as its notes and files are - and only the
     * columns that zone declares in `config('zones.zone_fields')`, so this
     * endpoint can never be talked into writing an arbitrary project column.
     *
     * A zone with `has_approval_date` also takes its own approval date
     * (`zone_approval_date`), stored in `project_zone_dates` rather than on the
     * project, so a new zone needs no new column.
     */
    public function fields(Request $request)
    {
        $validated = $request->validate([
            'project_id' => 'required|integer|exists:projects,id',
            'zone_id' => 'required|integer|exists:zones,id',
        ]);

        $project = Project::findOrFail($validated['project_id']);
        $zone = Zone::findOrFail($validated['zone_id']);

        $fields = $this->zones->fieldsFor($zone);
        $collectsApprovalDate = $zone->collectsApprovalDate();

        if (empty($fields) && ! $collectsApprovalDate) {
            return $this->fieldsResponse($request, 422, 'This zone has no fields to fill in.');
        }

        $followUps = app(DocumentFollowUpService::class);
        $isCurrentZone = (int) $project->zone_id === (int) $zone->id;

        // Every other zone tab is read-only - except for a field a paperwork
        // chase is actually waiting on. That field is what releases the project
        // from its parked lane and only this side can file it, so refusing it
        // because the project sits in another zone would strand the project.
        $writable = array_filter(
            array_keys($fields),
            fn ($column) => $isCurrentZone || $followUps->isAwaitingColumn($project, $column)
        );

        // The zone's own approval date follows the plain rule: no chase waits
        // on it, so only the zone the project is in may file it.
        $approvalDateWritable = $collectsApprovalDate && $isCurrentZone;

        if ($writable === [] && ! $approvalDateWritable) {
            return $this->fieldsResponse($request, 422, 'Only the zone the project is in can be edited.');
        }

        $updates = [];

        foreach ($fields as $column => $field) {
            if (! $request->has($column) || ! in_array($column, $writable, true)) {
                continue;
            }

            $value = $this->normalisedFieldValue($request->input($column), $field);

            if ($value === null && $request->filled($column)) {
                return $this->fieldsResponse($request, 422, 'Please enter a valid '.$field['label'].'.', $column);
            }

            $updates[$column] = $value;
        }

        $approvalDateSubmitted = $approvalDateWritable && $request->has(ZoneService::APPROVAL_DATE_INPUT);
        $approvalDate = null;

        if ($approvalDateSubmitted) {
            $approvalDate = $this->normalisedFieldValue($request->input(ZoneService::APPROVAL_DATE_INPUT), ['type' => 'date']);

            if ($approvalDate === null && $request->filled(ZoneService::APPROVAL_DATE_INPUT)) {
                return $this->fieldsResponse($request, 422, 'Please enter a valid '.$zone->approvalDateLabel().'.', ZoneService::APPROVAL_DATE_INPUT);
            }
        }

        if (empty($updates) && ! $approvalDateSubmitted) {
            return $this->fieldsResponse($request, 422, 'Nothing to save.');
        }

        if (! empty($updates)) {
            $project->forceFill($updates)->save();

            foreach ($updates as $column => $value) {
                $this->logFieldChange($project, $fields[$column]['label'], $value, 'from the '.$zone->name.' zone');
            }
        }

        // Written on every save, like the project dates: a milestone added after
        // the date was filed fires on the next save of it. Logged only when the
        // date actually changed.
        if ($approvalDateSubmitted) {
            $changed = $approvalDate !== $this->zones->approvalDate($project, $zone);
            $this->zones->setApprovalDate($project, $zone, $approvalDate);

            if ($changed) {
                $this->logFieldChange($project, $zone->approvalDateLabel(), $approvalDate, 'from the '.$zone->name.' zone');
            }
        }

        // Filing the NTP Approval Date here is what releases a project waiting
        // in Install Pending Document: Operations no longer refuses that move,
        // it parks the project until the funding side answers. See
        // docs/follow-ups.md.
        app(DocumentFollowUpService::class)->sync($project->refresh());

        // A finance milestone may wait on one of these dates.
        app(FinanceMilestoneService::class)->triggerDateMilestones($project, array_keys($updates));

        return $this->fieldsResponse($request, 200, $zone->name.' fields saved.');
    }

    /**
     * The same answer in both shapes. The tab saves with fetch and reads JSON,
     * but the form is a real form with a real action, so a browser that posts it
     * without JavaScript - a stale page, a blocked script, an extension - still
     * saves and lands back on the project with a message, instead of appearing
     * to do nothing at all. That silence is what this endpoint was reported for.
     */
    private function fieldsResponse(Request $request, int $status, string $message, ?string $field = null)
    {
        if ($request->expectsJson()) {
            return response()->json(array_filter([
                'status' => $status,
                'message' => $message,
                'field' => $field,
            ]), $status);
        }

        return back()->with($status === 200 ? 'success' : 'error', $message);
    }

    /**
     * A submitted zone field as it should be stored: NULL when it was left
     * empty (the tab stores that as "cleared") and NULL when a date cannot be
     * read at all, which the caller turns into a 422.
     *
     * @param  array{label?: string, type?: string}  $field
     */
    private function normalisedFieldValue($value, array $field): ?string
    {
        $value = is_string($value) ? trim($value) : $value;

        if ($value === null || $value === '') {
            return null;
        }

        if (($field['type'] ?? 'text') !== 'date') {
            return (string) $value;
        }

        $timestamp = strtotime((string) $value);

        return $timestamp === false ? null : date('Y-m-d', $timestamp);
    }

    /** One activity line per zone field written, named the way the user sees it. */
    private function logFieldChange(Project $project, string $label, ?string $value, string $context): void
    {
        $actor = optional(auth()->user())->name ?? 'A user';

        activity('project')
            ->performedOn($project)
            ->causedBy(auth()->user())
            ->setEvent('updated')
            ->withProperties([$label => $value])
            ->log($value === null
                ? "{$actor} cleared the {$label} {$context}."
                : "{$actor} set the {$label} to {$value} {$context}.");
    }

    /**
     * Projects grouped by zone, carrying everything the card draws. The search
     * and the department filter are applied here so a lane's count always
     * matches the cards under it.
     *
     * Every lane is ordered by the customer's sold date, oldest first: the
     * funding side works its backlog from the oldest deal down, so the card that
     * has been waiting longest sits at the top of its lane. `customers` is
     * joined for it - left joined, so a project whose customer row is gone still
     * appears - and the select is pinned to `projects.*` so the join cannot
     * overwrite the model's own columns.
     */
    private function projectsFor(array $zoneIds, Request $request)
    {
        $search = trim((string) $request->input('search', ''));
        $department = $request->input('department', 'all');
        $finance = (string) $request->input('finance', 'all');

        return Project::with([
            'customer:id,first_name,last_name,sales_partner_id,sold_date',
            'customer.salespartner:id,name,image',
            'customer.finances:id,customer_id,finance_option_id',
            'customer.finances.finance:id,name',
            'department:id,name',
            'zone:id,name,slug',
            'assignedPerson.employee:id,name',
            'notes',
            'zoneAssignment.employee:id,name',
            'projectAcceptance',
        ])
            ->withCount(['emails as viewed_emails_count' => function ($query) {
                $query->where('is_view', 1);
            }])
            ->leftJoin('customers', 'customers.id', '=', 'projects.customer_id')
            ->select('projects.*')
            ->whereIn('projects.zone_id', $zoneIds)
            ->when($department !== 'all' && $department !== null && $department !== '', function ($query) use ($department) {
                $query->where('projects.department_id', $department);
            })
            ->when($finance === self::NO_FINANCE_OPTION, function ($query) {
                $query->whereDoesntHave('customer.finances', fn ($finances) => $finances->whereNotNull('finance_option_id'));
            })
            ->when(ctype_digit($finance), function ($query) use ($finance) {
                $query->whereHas('customer.finances', fn ($finances) => $finances->where('finance_option_id', (int) $finance));
            })
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($inner) use ($search) {
                    $inner->where('projects.project_name', 'like', '%'.$search.'%')
                        ->orWhere('projects.code', 'like', '%'.$search.'%')
                        ->orWhereHas('customer', function ($customer) use ($search) {
                            $customer->where('first_name', 'like', '%'.$search.'%')
                                ->orWhere('last_name', 'like', '%'.$search.'%')
                                ->orWhereRaw("concat(first_name, ' ', last_name) like ?", ['%'.$search.'%']);
                        });
                });
            })
            // Oldest sold date first. A project with no sold date has no place
            // in that queue, so it goes to the end of the lane instead of the
            // front - both MySQL and SQLite sort NULL first on a plain ASC.
            ->orderByRaw('customers.sold_date is null')
            ->orderBy('customers.sold_date')
            ->orderBy('projects.id')
            ->get()
            ->groupBy('zone_id');
    }

    /**
     * The finance filter's choices: every live finance option, plus any removed
     * one a project on the board still carries - otherwise those projects could
     * never be filtered to.
     */
    private function financeOptions()
    {
        $inUse = Project::query()
            ->whereNotNull('projects.zone_id')
            ->join('customer_finances', 'customer_finances.customer_id', '=', 'projects.customer_id')
            ->whereNotNull('customer_finances.finance_option_id')
            ->whereNull('customer_finances.deleted_at')
            ->distinct()
            ->pluck('customer_finances.finance_option_id');

        return FinanceOption::withTrashed()
            ->where(fn ($query) => $query->whereNull('deleted_at')->orWhereIn('id', $inUse))
            ->orderBy('name')
            ->get(['id', 'name']);
    }

    private function archivedCount(): int
    {
        $archive = $this->zones->archiveZone();

        return $archive ? Project::where('zone_id', $archive->id)->count() : 0;
    }
}
