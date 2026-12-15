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
use Illuminate\Support\Facades\DB;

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
     * The columns are the `show_in_list` zones (NTP, M1, M2). Pre NTP and
     * Archived are boxes: `box=<slug>` swaps the columns for that one zone.
     * `archived=1` is the older spelling of `box=archived` and still works.
     */
    public function board(Request $request)
    {
        $boxes = $this->zones->boxedZones();
        $boxSlug = $request->boolean('archived')
            ? config('zones.archived_zone', 'archived')
            : (string) $request->input('box', '');
        $openBox = $boxes->firstWhere('slug', $boxSlug);

        $lanes = $openBox ? collect([$openBox]) : $this->zones->boardZones();

        return view('zones.partials.board', [
            'lanes' => $lanes,
            'projectsByZone' => $this->projectsFor($lanes->pluck('id')->all(), $request),
            'departments' => Department::all(),
            'departmentFilter' => $request->input('department', 'all'),
            'financeOptions' => $this->financeOptions(),
            'financeFilter' => (string) $request->input('finance', 'all'),
            'search' => (string) $request->input('search', ''),
            'boxes' => $boxes,
            'boxCounts' => $this->boxCounts($boxes, $request),
            'hideNewConstruction' => Project::hidesNewConstruction($request),
            // What the box left out of the lanes on screen, for the count beside it.
            'hiddenNewConstruction' => Project::hidesNewConstruction($request)
                ? $this->filteredProjects($lanes->pluck('id')->all(), $request, applyHideNc: false)->where('projects.is_adu', 1)->count()
                : 0,
            'openBox' => $openBox,
            'movableZones' => $this->zones->movableZones(),
        ]);
    }

    /**
     * Move one project to another zone. The only write this board makes.
     *
     * No zone move is gated on a project field. The NTP Approval Date is filed
     * from this side's M1 tab (`fields()` below), and filing it is what lets a
     * project out of Install Pending Document - see docs/follow-ups.md.
     */
    public function move(Request $request, ZoneAssignmentService $assignments)
    {
        $validated = $request->validate([
            'project_id' => 'required|integer|exists:projects,id',
            'zone_id' => 'required|integer|exists:zones,id',
            'note' => 'nullable|string|max:2000',
            // A card dragged on the board brings the popup's zone assignment
            // with it: Funding Manager, card note and an optional follow-up.
            'with_assignment' => 'nullable|boolean',
            'employee_id' => 'nullable|required_if:with_assignment,1|integer',
            'card_note' => 'nullable|string|max:2000',
            'follow_up' => 'nullable|boolean',
            'follow_up_date' => 'nullable|required_if:follow_up,1|date',
            'follow_up_note' => 'nullable|string|max:2000',
            // The board popup's fields of the zone being left (fieldsNeededToMove).
            'fields' => 'nullable|array',
        ], [
            'employee_id.required_if' => 'Choose a Funding Manager for the card.',
            'follow_up_date.required_if' => 'Pick a follow-up date, or untick Set Follow-up Date.',
        ]);

        $project = Project::findOrFail($validated['project_id']);
        $withAssignment = ! empty($validated['with_assignment']);

        // Moving forward needs the zone being left to have its fields filled
        // (client, 2026-12-15). The popup may send them with the move; whatever
        // is still empty refuses the move, before anything is written.
        $leaving = $project->zone_id ? Zone::find($project->zone_id) : null;
        $needed = $this->zones->fieldsNeededToMove($project, Zone::findOrFail($validated['zone_id']));
        $fieldValues = [];

        foreach ($needed as $input => $field) {
            $raw = $request->input('fields.'.$input);
            $value = $this->normalisedFieldValue($raw, $field);

            if ($value === null && filled($raw)) {
                return response()->json([
                    'status' => 422,
                    'message' => 'Please enter a valid '.$field['label'].'.',
                ], 422);
            }

            if ($value !== null) {
                $fieldValues[$input] = $value;
            }
        }

        $stillMissing = array_diff_key($needed, $fieldValues);

        if ($stillMissing !== []) {
            return response()->json([
                'status' => 422,
                'requires' => 'zone_fields',
                'message' => 'This project cannot move on from '.$leaving->name.' until these fields are filled in: '
                    .implode(', ', array_column($stillMissing, 'label')).'.',
                'missing_fields' => $this->fieldList($stillMissing),
            ], 422);
        }

        // Checked before the move, so a refused assignment never moves the project.
        if ($withAssignment && ! $assignments->isCandidate((int) $validated['employee_id'])) {
            return response()->json([
                'status' => 422,
                'message' => 'A project can only be assigned to a Funding Manager here.',
            ], 422);
        }

        $moved = DB::transaction(function () use ($project, $validated, $withAssignment, $assignments, $request, $leaving, $needed, $fieldValues) {
            if ($fieldValues !== []) {
                $this->saveTabFields($project, $leaving, $needed, $fieldValues);
            }

            $moved = $this->zones->move(
                $project,
                (int) $validated['zone_id'],
                $validated['note'] ?? null
            );

            if ($moved && $withAssignment) {
                // Read again so the assignment is recorded against the new zone.
                $assignments->assign(
                    $project->refresh(),
                    (int) $validated['employee_id'],
                    $validated['card_note'] ?? null,
                    $this->followUpDate($validated),
                    $request->user(),
                    $validated['follow_up_note'] ?? null
                );
            }

            return $moved;
        });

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
     * What a move from the board needs filled first: the board popup asks on
     * drop and shows these as inputs. Empty for a move back or to the archive.
     */
    public function moveFields(Request $request)
    {
        $validated = $request->validate([
            'project_id' => 'required|integer|exists:projects,id',
            'zone_id' => 'required|integer|exists:zones,id',
        ]);

        $project = Project::findOrFail($validated['project_id']);

        return response()->json([
            'fields' => $this->fieldList(
                $this->zones->fieldsNeededToMove($project, Zone::findOrFail($validated['zone_id']))
            ),
        ]);
    }

    /** Tab fields as the browser needs them: input name, label and type. */
    private function fieldList(array $fields): array
    {
        return collect($fields)
            ->map(fn (array $field, string $input) => [
                'input' => $input,
                'label' => $field['label'],
                'type' => $field['type'] ?? 'text',
            ])
            ->values()
            ->all();
    }

    /** The follow-up date a move or assignment asked for, as Y-m-d, or null. */
    private function followUpDate(array $validated): ?string
    {
        return ! empty($validated['follow_up']) && ! empty($validated['follow_up_date'])
            ? date('Y-m-d', strtotime($validated['follow_up_date']))
            : null;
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
            // The board's popup has a note of its own for the follow-up;
            // without one the card note is used, as before.
            'follow_up_note' => 'nullable|string|max:2000',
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

        $assignment = $assignments->assign(
            $project,
            (int) $validated['employee_id'],
            $validated['note'] ?? null,
            $this->followUpDate($validated),
            $request->user(),
            $validated['follow_up_note'] ?? null
        );

        return response()->json([
            'status' => 200,
            'message' => 'Assigned to '.optional($assignment->employee)->name.'.',
        ]);
    }

    /**
     * Save the fields a zone's own tab collects (ZoneService::tabFields): a
     * `projects` column from `zones.zone_fields` (M1: NTP Approval Date), a
     * zone's approval date (M2: M1 and M2 Approval Date) and the zone's own
     * submittal date. The zone dates live in `project_zone_dates`, keyed by the
     * zone they are named after - not the tab - so the M1 Approval Date filed
     * from the M2 tab fires the M1 milestones exactly as before.
     *
     * Only the tab of the zone the project is actually in may be written - every
     * other tab is read-only, exactly as its notes and files are - and only the
     * fields that tab declares, so this endpoint can never be talked into
     * writing an arbitrary project column.
     */
    public function fields(Request $request)
    {
        $validated = $request->validate([
            'project_id' => 'required|integer|exists:projects,id',
            'zone_id' => 'required|integer|exists:zones,id',
        ]);

        $project = Project::findOrFail($validated['project_id']);
        $zone = Zone::findOrFail($validated['zone_id']);

        $fields = $this->zones->tabFields($zone);

        if (empty($fields)) {
            return $this->fieldsResponse($request, 422, 'This zone has no fields to fill in.');
        }

        $followUps = app(DocumentFollowUpService::class);
        $isCurrentZone = (int) $project->zone_id === (int) $zone->id;

        // Every other zone tab is read-only - except for a project field a
        // paperwork chase is actually waiting on. That field is what releases the
        // project from its parked lane and only this side can file it, so
        // refusing it because the project sits in another zone would strand the
        // project. Zone dates follow the plain rule: no chase waits on them.
        $writable = array_values(array_filter(
            array_keys($fields),
            fn ($input) => $isCurrentZone
                || ($fields[$input]['kind'] === ZoneService::FIELD_COLUMN
                    && $followUps->isAwaitingColumn($project, $fields[$input]['column']))
        ));

        if ($writable === []) {
            return $this->fieldsResponse($request, 422, 'Only the zone the project is in can be edited.');
        }

        $values = [];

        foreach ($writable as $input) {
            if (! $request->has($input)) {
                continue;
            }

            $value = $this->normalisedFieldValue($request->input($input), $fields[$input]);

            if ($value === null && $request->filled($input)) {
                return $this->fieldsResponse($request, 422, 'Please enter a valid '.$fields[$input]['label'].'.', $input);
            }

            $values[$input] = $value;
        }

        if ($values === []) {
            return $this->fieldsResponse($request, 422, 'Nothing to save.');
        }

        $this->saveTabFields($project, $zone, $fields, $values);

        return $this->fieldsResponse($request, 200, $zone->name.' fields saved.');
    }

    /**
     * Write a zone tab's fields (already checked and normalised, keyed by input
     * name) - from the tab's Save, or from the board popup's "Save & Move".
     */
    private function saveTabFields(Project $project, Zone $zone, array $fields, array $values): void
    {
        $context = 'from the '.$zone->name.' zone';
        $columnUpdates = [];

        foreach ($values as $input => $value) {
            if ($fields[$input]['kind'] === ZoneService::FIELD_COLUMN) {
                $columnUpdates[$fields[$input]['column']] = $value;
            }
        }

        if ($columnUpdates !== []) {
            $project->forceFill($columnUpdates)->save();

            foreach ($values as $input => $value) {
                if ($fields[$input]['kind'] === ZoneService::FIELD_COLUMN) {
                    $this->logFieldChange($project, $fields[$input]['label'], $value, $context);
                }
            }
        }

        foreach ($values as $input => $value) {
            $field = $fields[$input];

            if ($field['kind'] === ZoneService::FIELD_COLUMN) {
                continue;
            }

            $changed = $value !== $this->zones->tabFieldValue($project, $field);

            // An approval date is written on every save, like the project dates:
            // a milestone added after the date was filed fires on the next save
            // of it. Either date is logged only when it actually changed.
            if ($field['kind'] === ZoneService::FIELD_APPROVAL) {
                $this->zones->setApprovalDate($project, $field['zone'], $value);
            } else {
                $this->zones->setSubmittalDate($project, $field['zone'], $value);
            }

            if ($changed) {
                $this->logFieldChange($project, $field['label'], $value, $context);
            }
        }

        // Filing the NTP Approval Date here is what releases a project waiting
        // in Install Pending Document: Operations no longer refuses that move,
        // it parks the project until the funding side answers. See
        // docs/follow-ups.md.
        app(DocumentFollowUpService::class)->sync($project->refresh());

        // A finance milestone may wait on one of these dates.
        app(FinanceMilestoneService::class)->triggerDateMilestones($project, array_keys($columnUpdates));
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
        return $this->filteredProjects($zoneIds, $request)
            ->with([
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
     * The projects in these zones that pass the board's filters - search,
     * department, finance option. The lanes and the box badges both read it, so
     * a badge always counts what its box shows when opened: searching "Shu"
     * badges Pre NTP with 1 when that is where the project sits.
     */
    private function filteredProjects(array $zoneIds, Request $request, bool $applyHideNc = true)
    {
        $search = trim((string) $request->input('search', ''));
        $department = $request->input('department', 'all');
        $finance = (string) $request->input('finance', 'all');

        return Project::query()
            ->whereIn('projects.zone_id', $zoneIds)
            // A finance option with "Show in Zones" = No (Cash) is never on
            // the board, even for a project that still carries a zone.
            ->shownInZones()
            ->when($department !== 'all' && $department !== null && $department !== '', function ($query) use ($department) {
                $query->where('projects.department_id', $department);
            })
            ->when($finance === self::NO_FINANCE_OPTION, function ($query) {
                $query->whereDoesntHave('customer.finances', fn ($finances) => $finances->whereNotNull('finance_option_id'));
            })
            ->when(ctype_digit($finance), function ($query) use ($finance) {
                $query->whereHas('customer.finances', fn ($finances) => $finances->where('finance_option_id', (int) $finance));
            })
            // "Hide New Construction" (remembered in the browser); hides from
            // the search too, and from the Pre NTP / Archived counts.
            ->when($applyHideNc && Project::hidesNewConstruction($request), fn ($query) => $query->withoutNewConstruction())
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($inner) use ($search) {
                    $inner->where('projects.project_name', 'like', '%'.$search.'%')
                        ->orWhere('projects.code', 'like', '%'.$search.'%')
                        ->orWhereHas('customer', function ($customer) use ($search) {
                            $like = '%'.$search.'%';

                            $customer->where('first_name', 'like', $like)
                                ->orWhere('last_name', 'like', $like)
                                ->orWhereRaw("concat(first_name, ' ', last_name) like ?", [$like])
                                // The address, field by field and as it is
                                // usually typed - "12 Oak St, Fresno, CA 93722"
                                // or the same without the commas. concat_ws
                                // skips an empty (null) part instead of nulling
                                // the whole string.
                                ->orWhere('street', 'like', $like)
                                ->orWhere('city', 'like', $like)
                                ->orWhere('state', 'like', $like)
                                ->orWhere('zipcode', 'like', $like)
                                ->orWhereRaw("concat_ws(', ', street, city, concat_ws(' ', state, zipcode)) like ?", [$like])
                                ->orWhereRaw("concat_ws(' ', street, city, state, zipcode) like ?", [$like]);
                        });
                });
            });
    }

    /**
     * The finance filter's choices: every live finance option, plus any removed
     * one a project on the board still carries - otherwise those projects could
     * never be filtered to. Options kept off the board (Cash) are not offered.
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
            ->where('show_in_zones', true)
            ->orderBy('name')
            ->get(['id', 'name']);
    }

    /**
     * How many projects each box holds, keyed by zone id - the badge on its
     * button. Under the board's filters, so a search finds a project sitting in
     * a box too: the badge shows how many match instead of the box's total.
     */
    private function boxCounts($boxes, Request $request): array
    {
        return $this->filteredProjects($boxes->pluck('id')->all(), $request)
            ->selectRaw('projects.zone_id, count(*) as total')
            ->groupBy('projects.zone_id')
            ->pluck('total', 'zone_id')
            ->map(fn ($total) => (int) $total)
            ->all();
    }
}
