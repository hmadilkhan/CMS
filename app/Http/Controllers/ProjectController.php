<?php

namespace App\Http\Controllers;

use App\Jobs\AcceptanceEmailJob;
use App\Mail\AcceptanceEmail;
use App\Models\Adder;
use App\Models\AdderType;
use App\Models\AdderUnit;
use App\Models\Call;
use App\Models\CallScript;
use App\Models\Customer;
use App\Models\Department;
use App\Models\DepartmentNote;
use App\Models\Email;
use App\Models\EmailScript;
use App\Models\EmailType;
use App\Models\Employee;
use App\Models\EmployeeDepartment;
use App\Models\FinanceOption;
use App\Models\Project;
use App\Models\ProjectAcceptance;
use App\Models\ProjectAddersLock;
use App\Models\ProjectCallLog;
use App\Models\ProjectDesignDetail;
use App\Models\ProjectFile;
use App\Models\ProjectFollowUp;
use App\Models\SubDepartment;
use App\Models\Task;
use App\Models\Tool;
use App\Services\AhjRegistryService;
use App\Services\DocumentFollowUpService;
use App\Services\FinanceMilestoneService;
use App\Services\NotificationTemplateService;
use App\Services\ProjectAssignmentService;
use App\Services\ProjectDateChangeNotifier;
use App\Services\ProjectService;
use App\Services\ZoneService;
use App\Traits\MediaTrait;
use Carbon\Carbon;
use FPDF;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Spatie\Activitylog\Models\Activity;

class ProjectController extends Controller
{
    use MediaTrait;

    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        $departments = $this->departmentQuery();
        $selectedDepartment = $departments->count() === 1 ? $departments->first()->id : 'all';

        return view('projects.index', [
            'customers' => Customer::all(),
            'departments' => $departments,
            'selectedDepartment' => $selectedDepartment,
        ]);
    }

    public function departmentQuery()
    {
        $query = Department::query();

        // Alternative if you want to prioritize roles (e.g., Admin overrides Manager):
        // $roles = auth()->user()->getRoleNames();
        // if (!$roles->contains('Manager') && $roles->intersect(['Employee'])->isNotEmpty()) {
        //     $query->whereIn("id", EmployeeDepartment::whereIn("employee_id", Employee::where("user_id", auth()->user()->id)->pluck("id"))->pluck("department_id"));
        // }

        if (auth()->user()->hasAnyRole(['Manager', 'Employee', 'Sub-Contractor Manager', 'Service Manager']) && ! auth()->user()->hasRole('Super Admin')) {
            $query->whereIn('id', EmployeeDepartment::whereIn('employee_id', Employee::where('user_id', auth()->user()->id)->pluck('id'))->pluck('department_id'));
        }

        // if (auth()->user()->getRoleNames()[0] == "Manager" || auth()->user()->getRoleNames()[0] == "Employee") {
        //     $query->whereIn("id", EmployeeDepartment::whereIn("employee_id", Employee::where("user_id", auth()->user()->id)->pluck("id"))->pluck("department_id"));
        // }
        $query->where('id', '!=', 9);

        return $query->get();
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        return view('projects.form', [
            'project' => [],
            'customers' => Customer::all(),
            'employees' => Employee::getUser(1, ['Manager', 'Employee'])->get(),
        ]);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'project_name' => 'required',
            'budget' => 'required',
            'customer_id' => ['required'],
            'start_date' => ['required'],
            'end_date' => ['required'],
        ]);
        try {
            DB::beginTransaction();
            $code = Project::orderBy('id', 'DESC')->first('code');
            $subdepartment = SubDepartment::firstOpenLane(1);
            // Built from the validated fields only: Project::$guarded is empty, so
            // creating from the raw request would let the caller set any column —
            // department, costs, anything — on the way in.
            $project = Project::create(array_merge(
                $validated,
                [
                    'description' => $request->input('description'),
                    'department_id' => 1,
                    'sub_department_id' => $subdepartment->id,
                ]
            ));
            $assignedEmployee = app(ProjectAssignmentService::class)->employeeForDepartment(1)
                ?? Employee::with('user')->find($request->assigntask);
            $task = Task::create([
                'project_id' => $project->id,
                'employee_id' => $assignedEmployee?->id ?? $request->assigntask,
                'department_id' => 1,
                'sub_department_id' => $subdepartment->id,
                'user_id' => auth()->user()->id,
            ]);
            app(ProjectAssignmentService::class)->notifyAssignedEmployee($assignedEmployee, $project, $task);
            DB::commit();
            $project->load('customer');
            app(AhjRegistryService::class)->assignToProject($project);
            app(FinanceMilestoneService::class)->triggerProjectCreated($project);
            // No zone yet: a project enters Zones only once Engineering is
            // done (Engineering -> Permitting) - see moveProject().

            return response()->json(['status' => 200, 'messsage' => 'Project created successfully']);
        } catch (\Throwable $th) {
            DB::rollBack();

            return response()->json(['status' => 500, 'messsage' => $th->getMessage()]);
        }
    }

    /**
     * Display the specified resource.
     */
    public function show(Project $project, Request $request)
    {
        $this->authorizeProjectAccess($project);

        $alertClass = '';
        $alertStatus = false;
        $message = '';
        if ($request->route('ghost') == 'ghost') {
            $routeProject = $request->route('project');
            $projectId = $routeProject instanceof Project ? $routeProject->id : $routeProject;
            $project = Project::findOrFail($projectId);
        }
        $projectLogs = Task::with('employee', 'user', 'department', 'subdepartment')->where('project_id', $project->id)->get();
        // Carry the SECONDS all the way to the view and convert once there:
        // rounding each stint to a tenth of a day first and adding those up
        // drifts by up to half a day over a long history.
        $totalSecondsByDepartment = $projectLogs->groupBy('department_id')->map(function ($group) {
            return (int) $group->sum(function ($item) {
                return Task::stintSeconds(
                    $item->created_at,
                    Task::exitDate($item->status, $item->completed_at, $item->updated_at)
                );
            });
        });
        // Get department names and their place in the sequence
        $departments = Department::withTrashed()->get(['id', 'name', 'sort_order'])->keyBy('id');

        // Merge department names with total days
        $results = collect($totalSecondsByDepartment)->map(function ($seconds, $id) use ($departments) {
            return [
                'department_id' => (int) $id,  // Ensure ID is an integer
                'department' => $departments[$id]->name ?? 'Unknown',
                'sort_order' => $departments[$id]->sort_order ?? PHP_INT_MAX,
                'seconds' => $seconds,
                'days' => Task::daysFromSeconds($seconds),
            ];
        })->sortBy([['sort_order', 'asc'], ['department_id', 'asc']])->values();

        // Every stint the project has had. Both Department Logs tables foot with
        // this, and they must agree: one sums the stints, the other sums the
        // departments those same stints were grouped into.
        $projectTotalSeconds = (int) $totalSecondsByDepartment->sum();

        $project = Project::with('task', 'customer', 'customer.finances', 'customer.finances.finance', 'department', 'logs', 'logs.call', 'logs.user', 'subdepartment', 'assignedPerson', 'assignedPerson.employee', 'departmentnotes', 'departmentnotes.user', 'salesPartnerUser', 'projectAcceptance', 'emails', 'emails.attachments', 'emails.user')
            ->withCount(['emails as viewed_emails_count' => function ($query) {
                $query->where('is_view', 1);
            }])
            ->where('id', $project->id)
            ->firstOrFail();
        $financeOption = data_get($project, 'customer.finances.finance');
        $days = (int) data_get($financeOption, 'no_of_days', 0);
        $alertStatus = data_get($financeOption, 'pto_restriction');
        $ntpApprovalDate = $project->ntp_approval_date;
        if ($ntpApprovalDate != '' && $days > 0) {
            $finalDate = Carbon::parse($ntpApprovalDate)->addDays($days)->format('Y-m-d');

            if (date('Y-m-d') >= $finalDate) {
                $message = 'PTO Greenlight approved';
                $alertClass = 'success';
            } else {
                $message = 'PTO Greenlight not approved. Expected date is '.$finalDate;
                $alertClass = 'warning';
            }
        }
        $task = Task::with('employee')
            ->whereIn('status', ['In-Progress', 'Hold', 'Cancelled'])
            ->where('project_id', $project->id)
            ->latest('id')
            ->first();
        $departments = Department::whereIn('id', Task::where('project_id', $project->id)->whereNotIn('department_id', Department::after($task->department_id)->take(1)->pluck('id'))->where('id', '!=', 9)->groupBy('department_id')->orderBy('department_id')->pluck('department_id'))->get();
        $fwdDepartments = array_merge($departments->toArray(), Department::after($task->department_id)->take(1)->get()->toArray());
        $fwdIds = collect($fwdDepartments)->pluck('id');
        $nextSubDepartments = SubDepartment::whereIn('department_id', $fwdIds)->selectableForMove()->orderby('order', 'asc')->get();
        $addersLock = ProjectAddersLock::where('project_id', $project->id)->latest()->first();
        $isAddersLocked = $addersLock && $addersLock->status === 'locked' && $project->projectAcceptance && $project->projectAcceptance->status == 1;

        Email::where('project_id', $project->id)->update(['is_view' => 0]); // ->where("department_id", $project->department_id)

        $serviceManagers = \App\Models\User::role('Service Manager')->get();
        $serviceTickets = \App\Models\ServiceTicket::with(['assignedUser'])->where('project_id', $project->id)->orderBy('created_at', 'desc')->get();
        $designDetail = ProjectDesignDetail::with(['employee.user', 'creator'])
            ->where('project_id', $project->id)
            ->latest('id')
            ->first();

        $view = 'projects.show'; // $request->routeIs('projects.show-redesign') ? "projects.show-redesign" : "projects.show";

        return view($view, [
            'project' => $project,
            'task' => $task,
            'backdepartments' => Department::before($task->department_id)->get(),
            'forwarddepartments' => (object) $fwdDepartments, // Department::whereIn("id", Task::where("project_id", $project->id)->pluck("department_id"))->get(),
            'nextSubDepartments' => $nextSubDepartments,
            'filesCount' => ProjectFile::where('project_id', $project->id)->where('department_id', $project->department_id)->ungrouped()->get(),
            'departments' => Department::all(),
            'employees' => $this->getEmployees($project->department_id),
            'adders' => AdderType::all(),
            'uoms' => AdderUnit::all(),
            'tools' => Tool::where('department_id', $project->department_id)->get(),
            'calls' => Call::all(),
            'emailTypes' => EmailType::all(),
            'projectLogs' => $projectLogs,
            'totalDaysOfDepartments' => $results,
            'projectTotalSeconds' => $projectTotalSeconds,
            'interactions' => Activity::where('log_name', 'project')->where('subject_id', $project->id)->orderBy('id', 'desc')->get(),
            'ghost' => $request->ghost,
            'message' => $message,
            'alertStatus' => $alertStatus,
            'alertClass' => $alertClass,
            'isAddersLocked' => $isAddersLocked,
            'addersLock' => $addersLock,
            'serviceManagers' => $serviceManagers,
            'serviceTickets' => $serviceTickets,
            'designDetail' => $designDetail,
            // Opened from a mention link (?mention=<id>): what it lends, or that it expired.
            'mentionLinkNotice' => app(\App\Services\MentionLaneEditService::class)
                ->noticeFor($request->query('mention'), $request->user(), $project->id),
            // Guest links of this project, for the Share guest link window.
            'guestLinks' => $request->user()?->can('Project Guest Links')
                ? \App\Models\ProjectGuestLink::with('creator:id,name')->where('project_id', $project->id)->latest('id')->get()
                : collect(),
            // The paperwork chases still open, shown under the move bar.
            'openFollowUps' => app(DocumentFollowUpService::class)->openFollowUpsFor($project),
            // Zones section. Every zone gets a tab - the ones the project has
            // been through simply have content in them. The section itself is
            // hidden for a project that was never enrolled ($project->zone_id).
            'zoneTabs' => app(ZoneService::class)->movableZones(),
            'zoneHistory' => app(ZoneService::class)->history($project),
            'movableZones' => app(ZoneService::class)->movableZones(),
            // Other projects with this customer name that this user may open.
            'sameNameProjects' => app(\App\Services\ProjectSiteLabelService::class)
                ->sameName($project->customer?->first_name, $project->customer?->last_name, $project->id)
                ->filter(fn (Project $other) => app(ProjectService::class)->canAccessProject($request->user(), (int) $other->id))
                ->values(),
        ]);
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(Project $project)
    {
        $this->authorizeProjectAccess($project);

        // projects.form iterates $employees for the assignment dropdown; without
        // it the edit screen died with "Undefined variable $employees" every time.
        return view('projects.form', [
            'project' => $project,
            'customers' => Customer::all(),
            'employees' => Employee::getUser(1, ['Manager', 'Employee'])->get(),
        ]);
    }

    /**
     * Refuse a project the signed-in user would not see in their own list.
     *
     * Route-model binding hands the controller whatever id the request names, so
     * without this an Employee could open — and write to — any project in the
     * company by typing a different number in the URL.
     */
    private function authorizeProjectAccess(Project $project): void
    {
        abort_unless(
            app(ProjectService::class)->canAccessProject(auth()->user(), (int) $project->id),
            403
        );
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, Project $project)
    {
        $this->authorizeProjectAccess($project);

        // Only the fields the edit form actually offers. Project::$guarded is
        // empty, so handing update() the whole request let any signed-in user
        // write ANY column — jumping a project into another department past every
        // move gate, or rewriting its cost figures — just by adding the field to
        // the request.
        $validated = $request->validate([
            'project_name' => ['required', 'string', 'max:255'],
            'budget' => ['required', 'numeric', 'min:0'],
            'customer_id' => ['required', 'exists:customers,id'],
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after_or_equal:start_date'],
            'description' => ['nullable', 'string'],
        ]);

        try {
            $project->update($validated);
            $project->refresh();
            app(FinanceMilestoneService::class)->triggerDateMilestones($project, array_keys($request->toArray()));

            return response()->json(['status' => 200, 'messsage' => 'Project updated successfully']);
        } catch (\Throwable $th) {
            return response()->json(['status' => 500, 'messsage' => $th->getMessage()]);
        }
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Project $project)
    {
        //
    }

    public function getProjectList(Request $request)
    {
        $result = $this->projectQuery($request);
        // Deleted options a customer still carries stay in the filter.
        $financeOption = FinanceOption::activeOrInUse()->get();

        $canAssignCards = auth()->user()->canAssignProjects();

        return view('projects.project-list', [
            'projects' => $result['projects'],
            'subdepartments' => $result['subdepartments'],
            'departments' => $result['departments'],
            'value' => $request->id,
            'ghostProjects' => $result['ghostProjects'],
            'financeOptions' => $financeOption,
            'hiddenNewConstruction' => $result['hiddenNewConstruction'],
            // Cards are dragged only between the lanes of one department tab.
            'canDragCards' => $request->id !== 'all' && ! auth()->user()->isZoneOnlyUser(),
            'canAssignCards' => $canAssignCards,
            // Who the card popup may assign, per department on screen: the same
            // list as the project page's "Assigned:" control.
            'boardAssignees' => $canAssignCards
                ? $result['projects']->pluck('department_id')->unique()->filter()->values()
                    ->mapWithKeys(fn ($departmentId) => [
                        $departmentId => $this->getEmployees($departmentId)
                            ->map(fn ($employee) => ['id' => $employee->id, 'name' => $employee->name])
                            ->values(),
                    ])
                : collect(),
        ]);
    }

    public function getSubDepartments(Request $request)
    {
        try {
            $subdepartments = SubDepartment::where('department_id', $request->id)->selectableForMove()->get();

            return response()->json(['status' => 200, 'subdepartments' => $subdepartments]);
        } catch (\Throwable $th) {
            return response()->json(['status' => 200, 'message' => $th->getMessage()]);
        }
    }

    /**
     * Return a sub-department id guaranteed to belong to the given department.
     * If the requested sub-department already belongs to the department it is
     * kept; otherwise it falls back to the department's first sub-department
     * (by order). Returns null when the department has no sub-departments.
     *
     * The fallback only ever lands on an open lane - a closed one (Install
     * Pending Document, order 0) would otherwise silently swallow every move
     * whose selected lane did not match the target department.
     */
    protected function resolveSubDepartmentForDepartment($departmentId, $subDepartmentId)
    {
        if (! $departmentId) {
            return null;
        }

        $belongs = $subDepartmentId
            && SubDepartment::where('id', $subDepartmentId)
                ->where('department_id', $departmentId)
                ->exists();

        if ($belongs) {
            return $subDepartmentId;
        }

        return SubDepartment::where('department_id', $departmentId)
            ->selectableForMove()
            ->orderBy('order', 'asc')
            ->value('id');
    }

    public function projectMove(Request $request)
    {
        $project = Project::findOrFail($request->id);
        $filesArray = [];
        $validationArray = [
            'stage' => 'required',
            'forward' => 'required_if:stage,forward|integer',
            'back' => 'required_if:stage,back|integer',
            'sub_department' => 'required',
        ];

        if ($request->stage == 'forward' && $request->forward != $project->department_id) {

            $validationArray = array_merge($validationArray, [
                'utility_company' => 'required_if:forward,2',
                'hoa' => 'required_if:forward,2',
                'hoa_phone_number' => Rule::requiredIf(function () use ($request) {
                    return $request->forward == 2 && ! $request->hoa == 'yes';
                }),
                'site_survey_link' => 'required_if:forward,3',
                'adders_approve_checkbox' => 'required_if:forward,4',
                'mpu_required' => 'required_if:forward,4',
                'meter_spot_request_date' => 'required_if:mpu_required,yes',
                'meter_spot_request_number' => 'required_if:mpu_required,yes',
                // 'meter_spot_result' => 'required_if:forward,4',
                'permitting_submittion_date' => 'required_if:forward,5',
                'permitting_approval_date' => 'required_if:forward,5',
                'hoa_approval_request_date' => 'required_if:projecthoa,yes',
                'hoa_approval_date' => 'required_if:projecthoa,yes',
                'solar_install_date' => 'required_if:forward,6',
                'battery_install_date' => 'required_if:forward,6',
                'mpu_install_date' => Rule::requiredIf(function () use ($request) {
                    return $request->forward == 6 && ! $request->projectmpu == 'yes';
                }),
                'meter_spot_result' => Rule::requiredIf(function () use ($request) {
                    return $request->forward == 6 && ! $request->projectmpu == 'yes';
                }),
                'rough_inspection_date' => 'required_if:forward,7',
                'final_inspection_date' => 'required_if:forward,7',
                'inspection_approval_date' => 'nullable|date',
                'pto_submission_date' => 'required_if:forward,8',
                'pto_approval_date' => 'required_if:forward,8',
                'coc_packet_mailed_out_date' => 'required_if:forward,9',
            ]);
        }

        $validated = $request->validate($validationArray);

        $targetDepartmentIdForSub = $request->stage == 'forward' ? $request->forward : $request->back;
        // Ensure the sub-department belongs to the target department (avoids a
        // mismatched department/sub_department pair being persisted).
        $resolvedSubDepartmentId = $this->resolveSubDepartmentForDepartment($targetDepartmentIdForSub, $request->sub_department);

        // The move a paperwork chase intercepts (Permitting -> Installation for
        // MPU, Inspection -> PTO for the utility bill): the project is parked
        // in that chase's lane whatever lane was picked, and only this move
        // skips the assignment e-mail.
        $documentFollowUpService = app(DocumentFollowUpService::class);
        $forcedFollowUpType = $documentFollowUpService->forcedTypeForMove($project, $targetDepartmentIdForSub);
        $selectedSubDepartmentId = $resolvedSubDepartmentId;

        if ($forcedFollowUpType) {
            $resolvedSubDepartmentId = $documentFollowUpService->parkedSubDepartmentId($forcedFollowUpType);
        }

        try {
            DB::beginTransaction();
            if ($request->stage == 'forward' && $request->forward == $project->department_id) {
                $project->department_id = $request->forward;
                $project->sub_department_id = $resolvedSubDepartmentId;
                $project->save();
                $task = Task::findOrFail($request->taskid);
                Task::where('id', $request->taskid)->update(['status' => 'Completed', 'completed_at' => now(), 'notes' => $request->notes]);
                $newTask = Task::create([
                    'project_id' => $request->id,
                    'employee_id' => $task->employee_id,
                    'department_id' => $request->forward,
                    'sub_department_id' => $resolvedSubDepartmentId,
                    'assign_to_notes' => $request->notes,
                    'status' => 'In-Progress',
                    'user_id' => auth()->user()->id,
                ]);
                app(ProjectAssignmentService::class)->notifyAssignedEmployee(
                    Employee::with('user')->find($task->employee_id),
                    $project,
                    $newTask
                );
                DB::commit();

                return redirect()->route('projects.index');
            }
            $updateItems = [
                'department_id' => ($request->stage == 'forward' ? $request->forward : $request->back),
                'sub_department_id' => $resolvedSubDepartmentId,
            ];
            if ($request->forward == 2) {
                // AHJ / AHJ website URL are auto-fetched and not user-editable.
                $updateItems = array_merge($updateItems, [
                    'utility_company' => $request->utility_company,
                    'ntp_approval_date' => $request->ntp_approval_date,
                    'hoa' => $request->hoa,
                    'hoa_phone_number' => $request->hoa_phone_number,
                ]);
            }
            if ($request->forward == 3) {
                $updateItems = array_merge($updateItems, [
                    'site_survey_link' => $request->site_survey_link,
                    // "hoa" => $request->hoa,
                    // "hoa_phone_number" => $request->hoa_phone_number,
                ]);
            }

            if ($request->forward == 4) {
                $updateItems = array_merge($updateItems, [
                    'adders_approve_checkbox' => $request->adders_approve_checkbox,
                    'mpu_required' => $request->mpu_required,
                    'meter_spot_request_date' => $request->meter_spot_request_date,
                    'meter_spot_request_number' => $request->meter_spot_request_number,
                    'meter_spot_result' => $request->meter_spot_result,
                ]);
            }

            if ($request->forward == 5) {
                $updateItems = array_merge($updateItems, [
                    'permitting_submittion_date' => $request->permitting_submittion_date,
                    'actual_permit_fee' => $request->actual_permit_fee,
                    'permitting_approval_date' => $request->permitting_approval_date,
                    'hoa_approval_request_date' => $request->hoa_approval_request_date,
                    'hoa_approval_date' => $request->hoa_approval_date,
                ]);
            }

            if ($request->forward == 6) {
                $updateItems = array_merge($updateItems, [
                    'solar_install_date' => $request->solar_install_date,
                    'actual_labor_cost' => $request->actual_labor_cost,
                    'actual_material_cost' => $request->actual_material_cost,
                    'battery_install_date' => $request->battery_install_date,
                    'mpu_install_date' => $request->mpu_install_date,
                ]);
            }

            if ($request->forward == 7) {
                $updateItems = array_merge($updateItems, [
                    'rough_inspection_date' => $request->rough_inspection_date,
                    'final_inspection_date' => $request->final_inspection_date,
                    'inspection_approval_date' => $request->inspection_approval_date,
                ]);
            }

            if ($request->forward == 8) {
                $updateItems = array_merge($updateItems, [
                    'pto_submission_date' => $request->pto_submission_date,
                    'pto_approval_date' => $request->pto_approval_date,
                ]);
            }

            if ($request->forward == 9) {
                $updateItems = array_merge($updateItems, [
                    'coc_packet_mailed_out_date' => $request->coc_packet_mailed_out_date,
                ]);
            }

            $targetDepartmentId = ($request->stage == 'forward' ? $request->forward : $request->back);
            // Read before the write: the update below is a query-builder mass
            // update, so the model never sees the previous values.
            $previousDates = $project->only(ProjectDateChangeNotifier::watchedFields());
            Project::where('id', $request->id)->update($updateItems);
            $project->refresh();
            app(ProjectDateChangeNotifier::class)->notify($project, $previousDates, $updateItems);
            $emp = app(ProjectAssignmentService::class)->employeeForDepartment($targetDepartmentId);

            if (! $emp) {
                throw new \RuntimeException('No employee assignment found for this department.');
            }

            Task::where('id', $request->taskid)->update(['status' => 'Completed', 'completed_at' => now(), 'notes' => $request->notes]);
            $newTask = Task::create([
                'project_id' => $request->id,
                'employee_id' => $emp->id,
                'department_id' => $targetDepartmentId,
                'sub_department_id' => $resolvedSubDepartmentId,
                'user_id' => auth()->user()->id,
            ]);
            $project->refresh();
            app(ProjectAssignmentService::class)->notifyAssignedEmployee($emp, $project, $newTask, true, ! $forcedFollowUpType);

            if ($forcedFollowUpType) {
                $documentFollowUpService->logForcedParkedLane($project, $forcedFollowUpType, $selectedSubDepartmentId);
            }

            // The chase fields may have just been written above, so open or
            // clear the follow ups to match.
            $documentFollowUpService->sync($project);
            DB::commit();
            app(FinanceMilestoneService::class)->triggerDateMilestones($project, array_keys($updateItems));

            return redirect()->route('projects.index');
        } catch (\Throwable $th) {
            DB::rollBack();

            return $th->getMessage();
        }
    }

    /** The one move that cannot happen without the NTP approval date. */
    /**
     * The label the CRM shows for a project field, so a move refusal can name
     * the field the way the user sees it on the project form instead of
     * printing a raw column name like "permitting_submittion_date".
     *
     * Anything not listed falls back to a title-cased column name, which reads
     * well enough for plainly named fields and keeps a new required field from
     * ever showing up as gibberish.
     */
    private const PROJECT_FIELD_LABELS = [
        'utility_company' => 'Utility Company',
        'utility_bill_required' => 'Utility Bill Uploaded',
        'ntp_approval_date' => 'NTP Approval Date',
        'hoa' => 'HOA',
        'hoa_phone_number' => 'HOA Phone Number',
        'ahj' => 'AHJ',
        'site_survey_link' => 'Site Survey Link',
        'adders_approve_checkbox' => 'Adders Approved',
        'mpu_required' => 'MPU Required',
        'meter_spot_request_date' => 'Meter Spot Request Date',
        'meter_spot_request_number' => 'Meter Spot Request Number',
        'meter_spot_result' => 'Meter Spot Result',
        'production_value_achieved' => 'Production Value Achieved',
        'permitting_submittion_date' => 'Permit Submission Date',
        'permitting_approval_date' => 'Permit Approval Date',
        'actual_permit_fee' => 'Actual Permit Fee',
        'fire_review_required' => 'Fire Review Required',
        'hoa_approval_request_date' => 'HOA Approval Request Date',
        'hoa_approval_date' => 'HOA Approval Date',
        'solar_install_date' => 'Solar Install Date',
        'battery_install_date' => 'Battery Install Date',
        'mpu_install_date' => 'MPU Install Date',
        'sub_contractor_id' => 'Sub-Contractor',
        'sub_contractor_user_id' => 'Sub-Contractor User',
        'monitoring_link' => 'Monitoring Link',
        'rough_inspection_date' => 'Rough Inspection Date',
        'final_inspection_date' => 'Final Inspection Date',
        'fire_inspection_date' => 'Fire Inspection Date',
        'inspection_approval_date' => 'Inspection Approval Date',
        'pto_submission_date' => 'PTO Submission Date',
        'pto_approval_date' => 'PTO Approval Date',
        'coc_packet_mailed_out_date' => 'COC Packet Mailed Out Date',
        'system_activation_date' => 'System Activation Date',
    ];

    /**
     * The one move that needs the Monitoring Link (departments matched by
     * name, like Project::INVOICE_GATES). Until 2026-12-10 it was needed to
     * leave Installation instead.
     */
    private const MONITORING_LINK_GATE = ['from' => 'Activation', 'to' => 'Archived'];

    private function projectFieldLabel(string $field): string
    {
        return self::PROJECT_FIELD_LABELS[$field] ?? Str::headline($field);
    }

    /**
     * Of a group of fields that are required together, the ones that are
     * actually empty. The move gate checks such a group as a whole, but the
     * refusal must list only the fields the user still has to fill in.
     *
     * @param  array<int, string>  $fields
     * @return array<int, string>
     */
    private function emptyFieldsOf(Project $project, array $fields): array
    {
        return array_values(array_filter(
            $fields,
            fn ($field) => empty($project->$field)
        ));
    }
    public function moveProject(Request $request)
    {
        $project = Project::findOrFail($request->projectId);

        $this->authorizeProjectAccess($project);

        if (! $project) {
            return response()->json(['error' => 'Project not found'], 404);
        }

        // A card dragged to another lane on the projects board may carry the
        // popup's assignee, card note and follow-up with it. Checked before
        // anything is written, so a refused assignment never moves the project
        // and a refused move never saves the assignment.
        $boardAssignment = null;

        if ($request->boolean('with_assignment')) {
            $boardAssignment = $this->boardAssignmentFrom($request, $project);

            if ($boardAssignment instanceof \Illuminate\Http\JsonResponse) {
                return $boardAssignment;
            }
        }

        // A closed lane is a dead end for manual moves in every direction but
        // one: BACKWARDS. A project parked there is waiting for paperwork, and
        // without a way back it is simply stuck - the work that has to happen
        // before the document can arrive (a design change, a permit revision)
        // belongs to an earlier department, and the only ways out used to be
        // filing a document that is not in yet or editing the lane by hand.
        //
        // Forward and sideways stay shut: those are the moves the chase exists
        // to hold. Nothing may be moved INTO a closed lane in any direction -
        // the system puts projects there, people do not.
        $targetDepartment = Department::find($request->departmentId);
        $movingBackwards = $targetDepartment && $targetDepartment->comesBefore($project->department);

        $currentSubDepartment = SubDepartment::find($project->sub_department_id);

        if ($currentSubDepartment && $currentSubDepartment->isClosedForMovement() && ! $movingBackwards) {
            return response()->json([
                'status' => 422,
                'error' => 'This project cannot be moved while it is in '.$currentSubDepartment->name
                    .'. It can only be moved back to an earlier department.',
            ], 422);
        }

        $requestedSubDepartment = SubDepartment::find($request->subDepartmentId);

        if ($requestedSubDepartment && $requestedSubDepartment->isClosedForMovement()) {
            return response()->json([
                'status' => 422,
                'error' => $requestedSubDepartment->name.' is not available as a move destination.',
            ], 422);
        }

        // The lane being left, read before the move writes over it.
        $leavingClosedLane = $movingBackwards
            && $currentSubDepartment
            && $currentSubDepartment->isClosedForMovement();

        // THIS WILL CHECK THE PROJECT EITHER PROJECT IS FORWARD OR BACKWARD
        $checkProject = Task::where('project_id', $request->projectId)->where('department_id', $request->departmentId)->count();

        $currentDepartmentId = $project->department_id;

        // A move to another lane of the department the project is already in is
        // not a hand-over: the employee and the note on the card stay, nobody is
        // told they were assigned, and the department-arrival rules do not run.
        $sameDepartment = (int) $request->departmentId === (int) $currentDepartmentId;

        // IF COUNT IS 0 THEN IT THE CASE IS FORWARD
        if ($checkProject == 0) {
            // CHECK FIELDS ARE FILLED OR NOT

            // Fetch required fields for the current department
            $requiredFields = DB::table('project_department_fields')
                ->where('department_id', $currentDepartmentId)
                ->pluck('field_name');

            // Check for missing required fields
            $missingFields = [];

            foreach ($requiredFields as $field) {

                // Check if 'hoa_phone_number' depends on 'hoa'
                // if ($currentDepartmentId == 1 && $field === 'hoa_phone_number' && $project->hoa === 'yes' && empty($project->hoa_phone_number)) {
                //     $missingFields[] = $field;
                // } elseif ($currentDepartmentId == 3 &&  $project->mpu_required === 'yes' && ( $field === 'meter_spot_request_date' or $field === 'meter_spot_request_number' or $field === 'meter_spot_result') && ($project->mpu_required === 'yes' && (empty($project->meter_spot_request_date) or empty($project->meter_spot_request_number)  or empty($project->meter_spot_result) ))) {
                //     $missingFields[] = $field;
                // } elseif ($currentDepartmentId == 4 && ($field === 'hoa_approval_request_date' or $field === 'hoa_approval_date') && $project->hoa === 'yes' && (empty($project->hoa_approval_request_date) or empty($project->hoa_approval_date))) {
                //     $missingFields[] = $field;
                // } elseif ($currentDepartmentId == 5 && $field === 'mpu_install_date' && $project->mpu_required === 'yes' && empty($project->mpu_install_date)) {
                //     $missingFields[] = $field;
                // } elseif ( ($field !== 'hoa_phone_number' or $field === 'meter_spot_request_date' or $field === 'meter_spot_request_number' or $field === 'meter_spot_result' or $field === 'hoa_approval_request_date' or $field === 'hoa_approval_date' or $field === 'mpu_install_date') && empty($project->$field)) {
                //     // Standard required field check
                //     $missingFields[] = $field;
                // }
                // Department 1: Check if 'hoa_phone_number' is required
                if ($currentDepartmentId == 1 && $field === 'hoa_phone_number' && $project->hoa === 'yes' && empty($project->hoa_phone_number)) {
                    $missingFields[] = $field;
                }

                // Department 3: Check if MPU-related fields are required
                elseif (
                    $currentDepartmentId == 3 && $project->mpu_required === 'yes'
                    && in_array($field, ['meter_spot_request_date', 'meter_spot_request_number'])
                    && (empty($project->meter_spot_request_date) || empty($project->meter_spot_request_number))
                ) {
                    // Name the field that is actually empty, not the whole pair -
                    // the user has to be told WHICH one to fill in.
                    $missingFields = array_merge($missingFields, $this->emptyFieldsOf($project, ['meter_spot_request_date', 'meter_spot_request_number']));
                }

                // Department 5: Check if HOA approval fields are required
                elseif (
                    $currentDepartmentId == 5 && $project->hoa === 'yes'
                    && in_array($field, ['hoa_approval_request_date', 'hoa_approval_date'])
                    && (empty($project->hoa_approval_request_date) || empty($project->hoa_approval_date))
                ) {
                    $missingFields = array_merge($missingFields, $this->emptyFieldsOf($project, ['hoa_approval_request_date', 'hoa_approval_date']));
                }

                // Department 5: Check if MPU install date is required
                elseif ($currentDepartmentId == 5 && in_array($field, ['mpu_install_date', 'meter_spot_result']) && $project->mpu_required === 'yes' && (empty($project->mpu_install_date) || empty($project->meter_spot_result))) {
                    $missingFields = array_merge($missingFields, $this->emptyFieldsOf($project, ['mpu_install_date', 'meter_spot_result']));
                }

                // Department 5: Check sub_contractor_id from customer table
                elseif ($currentDepartmentId == 5 && $field === 'sub_contractor_id' && empty($project->customer->sub_contractor_id)) {
                    $missingFields[] = $field;
                }

                // Department 4: Fire Review Required only has to be answered -
                // and "No" is stored as 0, which empty() would call missing.
                elseif ($field === 'fire_review_required') {
                    if ($project->fire_review_required === null) {
                        $missingFields[] = $field;
                    }
                }

                // Standard required field check for other fields
                elseif (
                    ! in_array($field, ['hoa_phone_number', 'meter_spot_request_date', 'meter_spot_request_number', 'meter_spot_result', 'hoa_approval_request_date', 'hoa_approval_date', 'mpu_install_date', 'sub_contractor_id', 'fire_review_required'])
                    && empty($project->$field)
                ) {
                    $missingFields[] = $field;
                }
            }

            if (! empty($missingFields)) {
                $missingFields = array_values(array_unique($missingFields));
                $missingLabels = array_map(fn ($field) => $this->projectFieldLabel($field), $missingFields);
                $departmentName = optional($project->department)->name;

                // The message has to name the fields: the old one said only
                // "missing required fields" (plus a raw department id), which
                // left the user guessing what to go and fill in.
                return response()->json([
                    'status' => 422,
                    'error' => 'This project cannot leave '.($departmentName ?: 'its current department').' until these fields are filled in: '.implode(', ', $missingLabels).'.',
                    'requires' => 'department_fields',
                    'department_name' => $departmentName,
                    'missing_fields' => $missingFields,
                    'missing_field_labels' => $missingLabels,
                    'requiredFields' => $requiredFields,
                ], 422);
            }
        }

        $targetName = Department::whereKey($request->departmentId)->value('name');

        // Activation -> Archived needs the Monitoring Link. Checked on its own
        // rather than as an Activation row in project_department_fields: that
        // check skips any department the project has been in before, so a
        // project archived once, brought back and archived again would pass.
        // The refusal says why and where to enter the link: once the project
        // has left Installation, only the current (Activation) tab is editable,
        // so the field is on Activation's form as well.
        $currentDepartmentName = Department::whereKey($currentDepartmentId)->value('name');

        if ($currentDepartmentName === self::MONITORING_LINK_GATE['from']
            && $targetName === self::MONITORING_LINK_GATE['to']
            && trim((string) $project->monitoring_link) === '') {
            return response()->json([
                'status' => 422,
                'error' => 'This project cannot be moved to Archived because its Monitoring Link is empty. '
                    .'Open the Activation tab of this project, enter the Monitoring Link under Department Fields and click Save, then move it again.',
                'requires' => 'monitoring_link',
                'title' => 'Monitoring Link required',
                'reason' => 'A project can only be archived once its Monitoring Link is filled in, and this project does not have one yet.',
                'steps' => [
                    'Open the Activation tab on this project page.',
                    'Under Department Fields, enter the Monitoring Link.',
                    'Click Save.',
                    'Move the project to Archived again.',
                ],
            ], 422);
        }

        // Installation -> Inspection waits for the Material invoice, Inspection ->
        // PTO for the Labor one (Project::INVOICE_GATES). Checked before the Fire
        // Review chase can park the move, so that lane is never a way around it.
        $gate = Project::INVOICE_GATES[$targetName] ?? null;

        if ($gate && (int) $currentDepartmentId === (int) Department::where('name', $gate['from'])->value('id')) {
            $missingInvoices = $project->missingInvoiceTypeLabels($gate['types']);

            if (! empty($missingInvoices)) {
                $named = implode(' and ', array_map(fn ($label) => $label.' invoice', $missingInvoices));

                return response()->json([
                    'status' => 422,
                    'error' => "This project cannot be moved to {$targetName} until the {$named} is created. "
                        .'Add it in the Invoice Details section of the project, then move it again.',
                    'requires' => 'invoices',
                    'missing_invoices' => $missingInvoices,
                ], 422);
            }
        }

        // Ensure the sub-department actually belongs to the target department.
        // Prevents a mismatched pair (e.g. department 3 + sub_department 1) from
        // being saved, which would hide the project from its department tab.
        $subDepartmentId = $this->resolveSubDepartmentForDepartment($request->departmentId, $request->subDepartmentId);

        if (! $subDepartmentId) {
            return response()->json([
                'status' => 422,
                'error' => 'No valid sub-department found for the selected department.',
            ], 422);
        }

        // The move a paperwork chase intercepts (Permitting -> Installation for
        // MPU, Inspection -> PTO for the utility bill): the project is parked
        // in that chase's lane whatever lane was picked, and only this move
        // skips the assignment e-mail.
        $documentFollowUpService = app(DocumentFollowUpService::class);

        // The NTP approval date is chased, not demanded: Permitting ->
        // Installation used to be refused while the date was missing, and now
        // the move goes through and parks the project in Install Pending
        // Document until the funding side files the date from the Zones M1
        // tab. Opening it here - before the interception below reads it - is
        // what keeps the chase from starting on every dateless project.
        $documentFollowUpService->openChasesForMove($project, $request->departmentId);

        $forcedFollowUpType = $documentFollowUpService->forcedTypeForMove($project, $request->departmentId);
        $selectedSubDepartmentId = $subDepartmentId;

        if ($forcedFollowUpType) {
            $subDepartmentId = $documentFollowUpService->parkedSubDepartmentId($forcedFollowUpType);
        }

        try {
            DB::beginTransaction();

            $pendingFollowUps = ProjectFollowUp::where('project_id', $request->projectId)
                ->where('department_id', $currentDepartmentId)
                ->where('status', 'Pending');

            if ($sameDepartment) {
                // The reminder is still wanted - same department, same employee. It
                // follows the project to the new lane so a follow-up scheduled there
                // later still replaces it instead of sitting beside it.
                $pendingFollowUps->update(['sub_department_id' => $subDepartmentId]);
            } else {
                // Auto-resolve pending follow-ups for the old department
                $pendingFollowUps->update([
                    'status' => 'Resolved',
                    'resolved_date' => now(),
                ]);
            }

            // Moving back out of a parked lane ends the chases that were holding
            // the project there. Done before the move is written, so the record
            // closes against the lane it was actually parked in.
            if ($leavingClosedLane) {
                $documentFollowUpService->cancelChasesParkedIn(
                    $project,
                    $currentSubDepartment->id,
                    auth()->user()
                );
            }

            $project->update([
                'department_id' => $request->departmentId,
                'sub_department_id' => $subDepartmentId,
            ]);

            $emp = $sameDepartment
                ? null
                : app(ProjectAssignmentService::class)->employeeForDepartment((int) $request->departmentId);

            if (! $sameDepartment && ! $emp) {
                throw new \RuntimeException('No employee assignment found for this department.');
            }

            $activeStatuses = ['In-Progress', 'Hold', 'Cancelled'];
            $currentTask = Task::where('id', $request->taskId)
                ->where('project_id', $request->projectId)
                ->first();

            if (! $currentTask || ! in_array($currentTask->status, $activeStatuses)) {
                $currentTask = Task::where('project_id', $request->projectId)
                    ->whereIn('status', $activeStatuses)
                    ->latest('id')
                    ->firstOrFail();
            }

            $newEmployeeId = $sameDepartment ? $currentTask->employee_id : $emp->id;
            // The card shows the latest task's note: a lane change inside the
            // department carries it over, a department change starts clean.
            $newCardNote = $sameDepartment ? $currentTask->assign_to_notes : null;

            // The board's popup: its assignee and note go on the new lane's
            // task itself, so the move is one stint, not a move plus a re-assign.
            if ($boardAssignment) {
                $newEmployeeId = $boardAssignment['employee_id'] ?? $newEmployeeId;
                $newCardNote = $boardAssignment['notes'];
            }

            Task::where('id', $currentTask->id)->update(['status' => 'Completed', 'completed_at' => now(), 'notes' => $request->notes]);
            $newTask = Task::create([
                'project_id' => $request->projectId,
                'employee_id' => $newEmployeeId,
                'department_id' => $request->departmentId,
                'sub_department_id' => $subDepartmentId,
                'assign_to_notes' => $newCardNote,
                'user_id' => auth()->user()->id,
            ]);

            if (! $sameDepartment) {
                app(ProjectAssignmentService::class)->notifyAssignedEmployee($emp, $project, $newTask, true, ! $forcedFollowUpType);
            }

            if ($boardAssignment) {
                // Told only when the card really changed hands, as the project
                // page's own "Assigned:" control does.
                if ((int) $newEmployeeId !== (int) $currentTask->employee_id) {
                    app(ProjectAssignmentService::class)->notifyAssignedEmployee(
                        Employee::with('user')->find($newEmployeeId),
                        $project,
                        $newTask
                    );
                }

                if ($boardAssignment['follow_up_date']) {
                    $this->scheduleDepartmentFollowUp(
                        $newTask,
                        $boardAssignment['follow_up_date'],
                        $boardAssignment['follow_up_notes'] ?: $newCardNote
                    );
                }
            }
            // Log the custom message
            $oldLane = Department::findOrFail($currentDepartmentId);
            $newLane = Department::findOrFail($request->departmentId);
            $username = auth()->user()->name;
            activity('project')
                ->performedOn($project)
                ->causedBy(auth()->user()) // Log who did the action
                ->withProperties([
                    'old_lane' => $oldLane->name,
                    'new_lane' => $newLane->name,
                ])
                ->setEvent('move')
                ->log("{$username} moved the project from {$oldLane->name} to {$newLane->name}.");

            if ($forcedFollowUpType) {
                $project->refresh();
                $documentFollowUpService->logForcedParkedLane($project, $forcedFollowUpType, $selectedSubDepartmentId);
            }
            DB::commit();

            // The zone side only ever reacts to a department arrival; it never
            // writes back. Arriving in Engineering enrolls a project with no
            // zone at Pre NTP; no other department move changes a zone - not
            // even a chase parking the project (the NTP date is filed from the
            // M1 tab whatever zone the project is in).
            if (! $sameDepartment) {
                app(ZoneService::class)->handleDepartmentArrival($project->refresh(), (int) $request->departmentId);
            }

            return response()->json(['status' => 200, 'message' => 'Project Moved Successfully']);
        } catch (\Throwable $th) {
            DB::rollBack();

            return response()->json(['status' => 500, 'message' => 'Some Error Occured'.$th->getMessage()]);
        }
    }

    public function saveCallLogs(Request $request)
    {
        try {
            DB::beginTransaction();
            $project = Project::findOrFail($request->id);
            $logsCount = ProjectCallLog::where('project_id', $project->id)->where('department_id', $project->department_id)->count();
            // if ($request->forward != 1 && $request->forward != 8 && $logsCount == 0) {
            ProjectCallLog::create([
                'project_id' => $project->id,
                'department_id' => $project->department_id,
                'call_no' => $request->call_no,
                'notes' => $request->notes_1,
                'user_id' => auth()->user()->id,
            ]);
            // }
            DB::commit();

            return redirect()->route('projects.show', $project->id);
        } catch (\Throwable $th) {
            DB::rollBack();

            return $th->getMessage();
        }
    }

    public function saveProjectFiles(Request $request)
    {
        $filesArray = [];
        try {
            DB::beginTransaction();
            $project = Project::findOrFail($request->id);
            if (! empty($request->file)) {
                foreach ($request->file as $key => $file) {
                    $result = $this->uploads($file, 'projects/');
                    array_push($filesArray, $result);
                }
            }
            $task = Task::findOrFail($request->taskid);
            if (! empty($request->file)) {
                foreach ($filesArray as $key => $file) {
                    ProjectFile::create([
                        'project_id' => $project->id,
                        'task_id' => $task->id,
                        'department_id' => $project->department_id,
                        'filename' => $file['fileName'],
                    ]);
                }
            }
            DB::commit();

            return redirect()->route('projects.show', $project->id);
        } catch (\Throwable $th) {
            DB::rollBack();

            return $th->getMessage();
        }
    }

    public function assignTaskToEmployee(Request $request)
    {
        $project = Project::findOrFail($request->project_id);

        $this->authorizeProjectAccess($project);

        // The project page only ever showed this to these roles; the board's
        // cards put it one click away, so the server says it too.
        abort_unless(auth()->user()->canAssignProjects(), 403);

        $request->validate([
            'employee' => 'nullable|integer',
            'notes' => 'nullable|string|max:2000',
            'follow_up_date' => 'nullable|date',
            'follow_up_notes' => 'nullable|string|max:2000',
        ]);

        DB::beginTransaction();
        try {
            $activeStatuses = ['In-Progress', 'Hold', 'Cancelled'];
            $currentTask = Task::where('id', $request->task_id)
                ->where('project_id', $project->id)
                ->first();

            if (! $currentTask || ! in_array($currentTask->status, $activeStatuses)) {
                $currentTask = Task::where('project_id', $project->id)
                    ->whereIn('status', $activeStatuses)
                    ->latest('id')
                    ->firstOrFail();
            }

            if ($request->employee != ''
                && (int) $request->employee !== (int) $currentTask->employee_id
                && ! $this->isAssignableEmployee((int) $request->employee, (int) $currentTask->department_id)) {
                DB::rollBack();

                return response()->json([
                    'status' => 422,
                    'message' => 'That employee does not work in this project\'s department.',
                ], 422);
            }

            if ($request->employee != '') {
                Task::where('id', $currentTask->id)->update(['status' => 'Completed', 'completed_at' => now(), 'notes' => 'Task Assigned to Employee']);
                $newTask = Task::create([
                    'project_id' => $project->id,
                    'employee_id' => $request->employee,
                    'department_id' => $currentTask->department_id,
                    'sub_department_id' => $currentTask->sub_department_id,
                    'assign_to_notes' => $request->notes,
                    'status' => 'In-Progress',
                    'user_id' => auth()->user()->id,
                ]);

                $assignedEmployee = Employee::with('user')->find($request->employee);
                $shouldNotifyAssignedEmployee = (int) $currentTask->employee_id !== (int) $request->employee;
                app(ProjectAssignmentService::class)->notifyAssignedEmployee($assignedEmployee, $project, $newTask, $shouldNotifyAssignedEmployee);
            } else {
                Task::where('id', $currentTask->id)->update(['status' => 'Completed', 'completed_at' => now(), 'notes' => 'New assign to notes added']);
                $newTask = Task::create([
                    'project_id' => $currentTask->project_id,
                    'employee_id' => $currentTask->employee_id,
                    'department_id' => $currentTask->department_id,
                    'sub_department_id' => $currentTask->sub_department_id,
                    'assign_to_notes' => $request->notes,
                    'status' => 'In-Progress',
                    'user_id' => auth()->user()->id,
                ]);
            }

            // Handle follow-up if checkbox is checked. The board's popup has a
            // note of its own for it; the project page sends only the card note.
            if ($request->boolean('follow_up') && $request->follow_up_date) {
                $this->scheduleDepartmentFollowUp(
                    $newTask,
                    $request->follow_up_date,
                    $request->follow_up_notes ?: $request->notes
                );
            }

            DB::commit();

            return response()->json([
                'status' => 200,
                'message' => 'Employee assigned successfully',
                'task_id' => $newTask->id,
                'department_id' => $newTask->department_id,
                'sub_department_id' => $newTask->sub_department_id,
            ]);
        } catch (\Throwable $th) {
            DB::rollBack();

            return response()->json(['status' => 500, 'message' => 'Error: '.$th->getMessage()]);
        }
    }

    /**
     * A follow-up for the employee on a department task, replacing the one
     * still pending in that same lane: one open reminder per lane.
     */
    private function scheduleDepartmentFollowUp(Task $task, string $date, ?string $notes): void
    {
        ProjectFollowUp::where('project_id', $task->project_id)
            ->where('department_id', $task->department_id)
            ->where('sub_department_id', $task->sub_department_id)
            ->where('status', 'Pending')
            ->update([
                'status' => 'Resolved',
                'resolved_date' => now(),
            ]);

        ProjectFollowUp::create([
            'project_id' => $task->project_id,
            'employee_id' => $task->employee_id,
            'created_by' => auth()->id(),
            'department_id' => $task->department_id,
            'sub_department_id' => $task->sub_department_id,
            'follow_up_date' => date('Y-m-d', strtotime($date)),
            'notes' => trim((string) $notes) !== '' ? $notes : 'Follow-up scheduled',
            'status' => 'Pending',
        ]);
    }

    /** One of the people the project page's "Assigned:" list offers for a department. */
    private function isAssignableEmployee(int $employeeId, int $departmentId): bool
    {
        return $this->getEmployees($departmentId)->contains('id', $employeeId);
    }

    /**
     * The assignment a card dragged on the projects board brings to its new
     * lane (moveProject's `with_assignment`), or the refusal to send back.
     *
     * Only a lane change inside the project's own department carries one - the
     * board drags nothing else, and a department change picks its own employee.
     *
     * @return array{employee_id: ?int, notes: ?string, follow_up_date: ?string, follow_up_notes: ?string}|\Illuminate\Http\JsonResponse
     */
    private function boardAssignmentFrom(Request $request, Project $project)
    {
        abort_unless(auth()->user()->canAssignProjects(), 403);

        if ((int) $request->departmentId !== (int) $project->department_id) {
            return response()->json([
                'status' => 422,
                'error' => 'Only a move to another lane of the same department can change the assignment.',
            ], 422);
        }

        $validator = \Illuminate\Support\Facades\Validator::make($request->all(), [
            'employee' => 'nullable|integer',
            'assign_notes' => 'nullable|string|max:2000',
            'follow_up' => 'nullable|boolean',
            'follow_up_date' => 'nullable|required_if:follow_up,1|date',
            'follow_up_notes' => 'nullable|string|max:2000',
        ], [
            'follow_up_date.required_if' => 'Pick a follow-up date, or untick Set Follow-up Date.',
        ]);

        if ($validator->fails()) {
            return response()->json(['status' => 422, 'error' => $validator->errors()->first()], 422);
        }

        $currentEmployeeId = (int) Task::where('project_id', $project->id)
            ->whereIn('status', ['In-Progress', 'Hold', 'Cancelled'])
            ->latest('id')
            ->value('employee_id');

        $employeeId = $request->filled('employee') ? (int) $request->employee : null;

        if ($employeeId && $employeeId !== $currentEmployeeId
            && ! $this->isAssignableEmployee($employeeId, (int) $project->department_id)) {
            return response()->json([
                'status' => 422,
                'error' => 'That employee does not work in this project\'s department.',
            ], 422);
        }

        $notes = trim((string) $request->assign_notes);

        return [
            'employee_id' => $employeeId,
            'notes' => $notes !== '' ? $notes : null,
            'follow_up_date' => $request->boolean('follow_up') ? $request->follow_up_date : null,
            'follow_up_notes' => trim((string) $request->follow_up_notes) ?: null,
        ];
    }

    public function storeDesignDetails(Request $request)
    {
        $validated = $request->validate([
            'project_id' => 'required|exists:projects,id',
            'task_id' => 'nullable|exists:tasks,id',
            'design_detail_id' => 'nullable|exists:project_design_details,id',
            'employee_id' => 'required|exists:employees,id',
            'name' => 'nullable|string|max:255',
            'phone' => 'nullable|string|max:255',
            'address' => 'nullable|string',
            'ahj' => 'nullable|string|max:255',
            'roof_area' => 'nullable|string|max:255',
            'mod' => 'nullable|string|max:255',
            'array_area' => 'nullable|string|max:255',
            'inv' => 'nullable|string|max:255',
            'utility_meter' => 'nullable|string|max:255',
            'kw_rating' => 'nullable|string|max:255',
            'ac_cec' => 'nullable|string|max:255',
            'apn' => 'nullable|string|max:255',
            'stories' => 'nullable|string|max:255',
            'roof_type' => 'nullable|string|max:255',
            'rafter' => 'nullable|string|max:255',
            'slope' => 'nullable|string|max:255',
            'msp' => 'nullable|string|max:255',
            'array_azi' => 'nullable|string|max:255',
            'design_notes' => 'nullable|string',
            'assign_notes' => 'nullable|string',
            'follow_up' => 'nullable|boolean',
            'follow_up_date' => 'nullable|required_if:follow_up,1|date',
        ]);

        $project = Project::with('department')->findOrFail($validated['project_id']);

        if (! auth()->user()->hasAnyRole(['Super Admin', 'Manager'])) {
            return response()->json(['status' => 403, 'message' => 'You are not allowed to generate design details.'], 403);
        }

        if (empty($validated['design_detail_id']) && strcasecmp(optional($project->department)->name ?? '', 'Engineering') !== 0) {
            return response()->json(['status' => 422, 'message' => 'Design details can only be generated in Engineering.'], 422);
        }

        DB::beginTransaction();
        try {
            $activeStatuses = ['In-Progress', 'Hold', 'Cancelled'];
            $currentTask = Task::where('id', $request->task_id)
                ->where('project_id', $project->id)
                ->first();

            if (! $currentTask || ! in_array($currentTask->status, $activeStatuses)) {
                $currentTask = Task::where('project_id', $project->id)
                    ->whereIn('status', $activeStatuses)
                    ->latest('id')
                    ->firstOrFail();
            }

            $designPayload = [
                'project_id' => $project->id,
                'task_id' => $currentTask->id,
                'employee_id' => $validated['employee_id'],
                'department_id' => $currentTask->department_id,
                'sub_department_id' => $currentTask->sub_department_id,
                'name' => $validated['name'] ?? null,
                'phone' => $validated['phone'] ?? null,
                'address' => $validated['address'] ?? null,
                'ahj' => $validated['ahj'] ?? null,
                'roof_area' => $validated['roof_area'] ?? null,
                'mod' => $validated['mod'] ?? null,
                'array_area' => $validated['array_area'] ?? null,
                'inv' => $validated['inv'] ?? null,
                'utility_meter' => $validated['utility_meter'] ?? null,
                'kw_rating' => $validated['kw_rating'] ?? null,
                'ac_cec' => $validated['ac_cec'] ?? null,
                'apn' => $validated['apn'] ?? null,
                'stories' => $validated['stories'] ?? null,
                'roof_type' => $validated['roof_type'] ?? null,
                'rafter' => $validated['rafter'] ?? null,
                'slope' => $validated['slope'] ?? null,
                'msp' => $validated['msp'] ?? null,
                'array_azi' => $validated['array_azi'] ?? null,
                'design_notes' => $validated['design_notes'] ?? null,
                'assign_notes' => $validated['assign_notes'] ?? null,
                'follow_up' => (bool) ($validated['follow_up'] ?? false),
                'follow_up_date' => $validated['follow_up_date'] ?? null,
            ];

            if (! empty($validated['design_detail_id'])) {
                $designDetail = ProjectDesignDetail::where('project_id', $project->id)
                    ->findOrFail($validated['design_detail_id']);
                $designPayload['task_id'] = $designDetail->task_id;
                $designPayload['department_id'] = $designDetail->department_id;
                $designPayload['sub_department_id'] = $designDetail->sub_department_id;

                $previousAssignNotes = trim((string) $designDetail->assign_notes);
                $previousFollowUp = (bool) $designDetail->follow_up;
                $previousFollowUpDate = $designDetail->follow_up_date?->toDateString();

                $designDetail->update($designPayload);

                // The assignee and the "assign to" note shown on the project
                // card live on the project's current task, not on the design
                // detail row - so changing them here has to move the task the
                // same way the Assign Employee box does, or the card, the
                // assignee and the notification never change. Only while the
                // project is still in the lane the design detail belongs to,
                // and only when one of them actually changed, so a plain edit
                // does not start a new stint in the Department Logs.
                $assignTask = $currentTask;
                $stillInDesignLane = (int) $assignTask->department_id === (int) $designDetail->department_id
                    && (int) $project->department_id === (int) $designDetail->department_id
                    && in_array($assignTask->status, $activeStatuses);
                $employeeChanged = (int) $assignTask->employee_id !== (int) $validated['employee_id'];
                $notesChanged = $previousAssignNotes !== trim((string) ($validated['assign_notes'] ?? ''));

                if ($stillInDesignLane && ($employeeChanged || $notesChanged)) {
                    Task::where('id', $assignTask->id)->update([
                        'status' => 'Completed',
                        'completed_at' => now(),
                        'notes' => $employeeChanged ? 'Task Assigned to Employee' : 'New assign to notes added',
                    ]);

                    $currentTask = Task::create([
                        'project_id' => $project->id,
                        'employee_id' => $validated['employee_id'],
                        'department_id' => $assignTask->department_id,
                        'sub_department_id' => $assignTask->sub_department_id,
                        'assign_to_notes' => $validated['assign_notes'] ?? null,
                        'status' => 'In-Progress',
                        'user_id' => auth()->id(),
                    ]);

                    if ($employeeChanged) {
                        $assignedEmployee = Employee::with('user')->find($validated['employee_id']);
                        app(ProjectAssignmentService::class)->notifyAssignedEmployee($assignedEmployee, $project, $currentTask, true);
                    }
                }

                $followUpChanged = ! empty($validated['follow_up']) && ! empty($validated['follow_up_date'])
                    && (! $previousFollowUp || $previousFollowUpDate !== $designDetail->follow_up_date?->toDateString());

                if ($followUpChanged) {
                    ProjectFollowUp::where('project_id', $project->id)
                        ->where('department_id', $designDetail->department_id)
                        ->where('sub_department_id', $designDetail->sub_department_id)
                        ->where('status', 'Pending')
                        ->update([
                            'status' => 'Resolved',
                            'resolved_date' => now(),
                        ]);

                    ProjectFollowUp::create([
                        'project_id' => $project->id,
                        'employee_id' => $validated['employee_id'],
                        'created_by' => auth()->id(),
                        'department_id' => $designDetail->department_id,
                        'sub_department_id' => $designDetail->sub_department_id,
                        'follow_up_date' => $validated['follow_up_date'],
                        'notes' => $validated['assign_notes'] ?? 'Design details follow-up scheduled',
                        'status' => 'Pending',
                    ]);
                }

                activity('project')
                    ->performedOn($project)
                    ->causedBy(auth()->user())
                    ->setEvent('updated')
                    ->withProperties(['project_design_detail_id' => $designDetail->id])
                    ->log(auth()->user()->name.' updated design details.');

                DB::commit();

                return response()->json([
                    'status' => 200,
                    'message' => 'Design details updated successfully',
                    'task_id' => $currentTask->id,
                    'department_id' => $currentTask->department_id,
                    'sub_department_id' => $currentTask->sub_department_id,
                ]);
            }

            $designDetail = ProjectDesignDetail::create([
                ...$designPayload,
                'created_by' => auth()->id(),
            ]);

            Task::where('id', $currentTask->id)->update([
                'status' => 'Completed',
                'completed_at' => now(),
                'notes' => 'Design details generated',
            ]);

            $newTask = Task::create([
                'project_id' => $project->id,
                'employee_id' => $validated['employee_id'],
                'department_id' => $currentTask->department_id,
                'sub_department_id' => $currentTask->sub_department_id,
                'assign_to_notes' => $validated['assign_notes'] ?? null,
                'status' => 'In-Progress',
                'user_id' => auth()->id(),
            ]);

            $assignedEmployee = Employee::with('user')->find($validated['employee_id']);
            $shouldNotifyAssignedEmployee = (int) $currentTask->employee_id !== (int) $validated['employee_id'];
            app(ProjectAssignmentService::class)->notifyAssignedEmployee($assignedEmployee, $project, $newTask, $shouldNotifyAssignedEmployee);

            if (! empty($validated['follow_up']) && ! empty($validated['follow_up_date'])) {
                ProjectFollowUp::where('project_id', $project->id)
                    ->where('department_id', $currentTask->department_id)
                    ->where('sub_department_id', $currentTask->sub_department_id)
                    ->where('status', 'Pending')
                    ->update([
                        'status' => 'Resolved',
                        'resolved_date' => now(),
                    ]);

                ProjectFollowUp::create([
                    'project_id' => $project->id,
                    'employee_id' => $validated['employee_id'],
                    'created_by' => auth()->id(),
                    'department_id' => $currentTask->department_id,
                    'sub_department_id' => $currentTask->sub_department_id,
                    'follow_up_date' => $validated['follow_up_date'],
                    'notes' => $validated['assign_notes'] ?? 'Design details follow-up scheduled',
                    'status' => 'Pending',
                ]);
            }

            activity('project')
                ->performedOn($project)
                ->causedBy(auth()->user())
                ->setEvent('created')
                ->withProperties(['project_design_detail_id' => $designDetail->id])
                ->log(auth()->user()->name.' generated design details.');

            DB::commit();

            return response()->json([
                'status' => 200,
                'message' => 'Design details generated successfully',
                'task_id' => $newTask->id,
                'department_id' => $newTask->department_id,
                'sub_department_id' => $newTask->sub_department_id,
            ]);
        } catch (\Throwable $th) {
            DB::rollBack();

            return response()->json(['status' => 500, 'message' => 'Error: '.$th->getMessage()], 500);
        }
    }

    public function projectStatus(Request $request)
    {
        $validated = $request->validate([
            'status' => 'required',
            // 'reason' => 'required_if:status,Cancelled',
        ]);
        DB::beginTransaction();
        try {
            // Only the stint the project is sitting in right now. This used to
            // write EVERY task row the project ever had, which rewrote the
            // status of lanes it left months ago and - worse - overwrote each
            // of their `notes` with this reason, destroying the note recorded
            // at every past move. Status is read as the LATEST task's anyway
            // (ProjectService::projectQuery, the ghost lane, the assistant's
            // status counts), so the older rows were never the ones answering.
            $activeStatuses = ['In-Progress', 'Hold', 'Cancelled'];
            $currentTask = Task::where('project_id', $request->project_id)
                ->whereIn('status', $activeStatuses)
                ->latest('id')
                ->first()
                ?? Task::where('project_id', $request->project_id)->latest('id')->first();

            if (! $currentTask) {
                DB::rollBack();

                return response()->json(['status' => 422, 'message' => 'This project has no task to set a status on.'], 422);
            }

            $statusUpdate = ['status' => $request->status, 'notes' => $request->reason];

            // Cancelling ends the stint. COALESCE still guards the fallback
            // above: if the only row left is one the project already left, its
            // recorded exit is kept rather than dragged forward to now.
            if ($request->status === 'Cancelled') {
                $statusUpdate['completed_at'] = DB::raw('COALESCE(completed_at, '.DB::getPdo()->quote(now()->toDateTimeString()).')');
            }

            Task::where('id', $currentTask->id)->update($statusUpdate);
            if ($request->status == 'Cancelled') {
                $project = Project::findOrFail($request->project_id);
                $username = auth()->user()->name;
                $project->update(['department_id' => 9, 'sub_department_id' => 20]);
                // Project::where("id", $request->project_id)->update(["department_id" => 9, "sub_department_id" => 20]);
                activity('project')
                    ->performedOn($project)
                    ->causedBy(auth()->user()) // Log who did the action
                    ->setEvent('move')
                    ->log("{$username} change the status to cancel and project is archived. ");
            }
            DB::commit();

            return response()->json(['status' => 200, 'message' => 'Status changed successfully']);
            // return redirect()->route("projects.show", $request->project_id);
        } catch (\Throwable $th) {
            DB::rollBack();

            return response()->json(['status' => 500, 'message' => 'Error: '.$th->getMessage()]);
        }
    }

    /** How many projects the last ghostProjects() call hid ("Hide New Construction"). */
    private int $ghostHiddenNewConstruction = 0;

    public function projectQuery(Request $request)
    {
        $query = Project::with('customer', 'customer.salespartner', 'customer.finances', 'department', 'subdepartment', 'assignedPerson', 'assignedPerson.employee', 'task', 'notes', 'projectAcceptance');
        $query->withCount(['emails as viewed_emails_count' => function ($query) {
            $query->where('is_view', 1);
        }]);
        $hasDepartmentNineAssigned = EmployeeDepartment::whereIn('employee_id', Employee::where('user_id', auth()->id())->pluck('id'))
            ->where('department_id', 9)
            ->exists();

        if (! auth()->user()->hasRole('Super Admin') && ! $hasDepartmentNineAssigned) {
            $query->where('department_id', '!=', 9);
        }
        // Switched-off lanes (the retired New Construction lanes) are not drawn.
        $subdepartmentsQuery = SubDepartment::with('department')->active();
        if (in_array('Sales Manager', auth()->user()->getRoleNames()->toArray())) {
            $query->whereHas('customer', function ($q) {
                return $q->where('sales_partner_id', auth()->user()->sales_partner_id);
            });
        } elseif (in_array('Sales Person', auth()->user()->getRoleNames()->toArray())) {
            $query->where('sales_partner_user_id', auth()->user()->id);
        } elseif (in_array('Sub-Contractor User', auth()->user()->getRoleNames()->toArray()) or in_array('Sub-Contractor Manager', auth()->user()->getRoleNames()->toArray())) {
            $query->where('sub_contractor_user_id', auth()->user()->id);
        } elseif (auth()->user()->getRoleNames()[0] == 'Manager') {
            $query->whereIn('department_id', EmployeeDepartment::whereIn('employee_id', Employee::where('user_id', auth()->user()->id)->pluck('id'))->pluck('department_id'));
            $subdepartmentsQuery->whereIn('department_id', EmployeeDepartment::whereIn('employee_id', Employee::where('user_id', auth()->user()->id)->pluck('id'))->pluck('department_id'));
        } elseif (auth()->user()->getRoleNames()[0] == 'Employee') {
            $latestActiveTaskIds = Task::selectRaw('MAX(id)')
                ->whereIn('status', ['In-Progress', 'Hold', 'Cancelled'])
                ->groupBy('project_id');

            $query->whereIn('id', Task::whereIn('id', $latestActiveTaskIds)
                ->whereIn('employee_id', Employee::where('user_id', auth()->user()->id)->pluck('id'))
                ->pluck('project_id'));
            $subdepartmentsQuery->whereIn('department_id', EmployeeDepartment::whereIn('employee_id', Employee::where('user_id', auth()->user()->id)->pluck('id'))->pluck('department_id'));
        }
        if ($request->id != '' && $request->id != 'all') {
            $query->where('department_id', $request->id);
            $subdepartmentsQuery->where('department_id', $request->id);
        }
        $this->applyProjectSearch($query, $request->search);

        // "Hide New Construction" (remembered in the browser). Applied after
        // the search, so a hidden project stays hidden when searched for too
        // (client decision). The count of what it hid is shown by the box.
        $hiddenNewConstruction = 0;

        if (Project::hidesNewConstruction($request)) {
            $hiddenNewConstruction = (clone $query)->where('projects.is_adu', 1)->count();
            $query->withoutNewConstruction();
        }
        if ($request->id == 'all') {
            $subdepartmentsQuery->groupBy('department_id');
        }
        if (auth()->user()->hasAnyRole(['Super Admin', 'Sales Manager', 'Sales Person', 'Sub-Contractor User', 'Sub-Contractor Manager'])) {
            $departments = Department::with('subdepartments')->where('id', '!=', 9)->get();
        } else {
            $departments = Department::with('subdepartments')->whereIN('id', EmployeeDepartment::whereIn('employee_id', Employee::where('user_id', auth()->user()->id)->pluck('id'))->pluck('department_id'))->get();
        }

        return [
            'projects' => $query->get(),
            'subdepartments' => $subdepartmentsQuery->orderBy('order', 'asc')->get(),
            'departments' => $departments,
            'ghostProjects' => $this->ghostProjects($request),
            // Read after ghostProjects(), which sets it.
            'hiddenNewConstruction' => $hiddenNewConstruction + $this->ghostHiddenNewConstruction,
        ];
    }

    /**
     * The projects board's search box, in one place.
     *
     * The Pre-Inspection (ghost) lane is filled by its own query
     * (ghostProjects()), so while this lived inline in projectQuery() that lane
     * answered no search at all: searching for a project sitting in it returned
     * nothing, while every other lane answered normally.
     *
     * $customersJoined says the caller has already joined `customers` (the ghost
     * query has, for its age ordering) - the customer fields are then matched on
     * that join instead of through the relation.
     */
    protected function applyProjectSearch($query, $term, bool $customersJoined = false)
    {
        $term = trim((string) $term);

        if ($term === '') {
            return $query;
        }

        // Projects are shown as "#1590": let the number be typed that way too.
        if (preg_match('/^#\s*(\d+)$/', $term, $m)) {
            $term = $m[1];
        }

        $search = '%'.$term.'%';
        $customerColumns = ['first_name', 'last_name', 'email', 'phone', 'street', 'city', 'state', 'zipcode'];

        // Phones are stored as "(123) 123-9090", so "1231239090" or "123-123-9090"
        // would never match by LIKE alone: compare the digits as well.
        $phoneDigits = preg_match('/^[\d\s().+-]+$/', $term) ? preg_replace('/\D/', '', $term) : '';
        $phoneDigits = strlen($phoneDigits) >= 3 ? '%'.$phoneDigits.'%' : null;
        $digitsOnly = fn ($column) => "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE({$column}, '(', ''), ')', ''), '-', ''), ' ', ''), '+', '')";

        return $query->where(function ($projectQuery) use ($search, $customersJoined, $customerColumns, $phoneDigits, $digitsOnly) {
            $projectQuery->where('projects.project_name', 'like', $search)
                ->orWhere('projects.code', 'like', $search);

            if ($customersJoined) {
                foreach ($customerColumns as $column) {
                    $projectQuery->orWhere('customers.'.$column, 'like', $search);
                }

                if ($phoneDigits !== null) {
                    $projectQuery->orWhereRaw($digitsOnly('customers.phone').' like ?', [$phoneDigits]);
                }

                return;
            }

            $projectQuery->orWhereHas('customer', function ($q) use ($search, $customerColumns, $phoneDigits, $digitsOnly) {
                $q->where(function ($customerQuery) use ($search, $customerColumns, $phoneDigits, $digitsOnly) {
                    foreach ($customerColumns as $column) {
                        $customerQuery->orWhere($column, 'like', $search);
                    }

                    if ($phoneDigits !== null) {
                        $customerQuery->orWhereRaw($digitsOnly('phone').' like ?', [$phoneDigits]);
                    }
                });
            });
        });
    }

    public function ghostProjects(?Request $request = null)
    {
        // Fetch the project IDs that meet your condition
        $projectIds = Task::where('department_id', 4) // Ensure it was in department 4 at least once
            ->whereNotExists(function ($query) {
                $query->select(DB::raw(1))
                    ->from('tasks as t')
                    ->whereColumn('t.project_id', 'tasks.project_id')
                    ->whereIn('t.department_id', Department::withTrashed()->after(7, true)->pluck('id'))
                    ->where('t.department_id', '!=', 9); // Exclude if moved to department 7 or beyond (in the department sequence), but ignore archived department 9
            })
            ->groupBy('project_id')
            ->pluck('project_id'); // Get the relevant project IDs

        $query = Project::with('customer', 'customer.salespartner', 'department', 'subdepartment', 'assignedPerson', 'assignedPerson.employee', 'task', 'notes')
            ->join('customers', 'customers.id', '=', 'projects.customer_id')
            ->select('projects.*');

        if (DB::connection()->getDriverName() === 'sqlite') {
            $query->orderByRaw("julianday(COALESCE(projects.pto_approval_date, date('now'))) - julianday(customers.sold_date) DESC");
        } else {
            $query->orderByRaw('DATEDIFF(COALESCE(projects.pto_approval_date, CURDATE()), customers.sold_date) DESC');
        }

        $query->withCount(['emails as viewed_emails_count' => function ($query) {
            $query->where('is_view', 1);
        }]);
        $query->whereIn('projects.id', $projectIds);

        // Same search box as every other lane - `customers` is already joined
        // above, so the customer fields are matched on that join.
        $this->applyProjectSearch($query, $request?->search, true);

        // The board's "Hide New Construction" box - this lane is a query of
        // its own, so it has to be filtered here too (as the search is).
        $hidden = 0;

        if (Project::hidesNewConstruction($request)) {
            $hidden = (clone $query)->where('projects.is_adu', 1)->count();
            $query->withoutNewConstruction();
        }

        $this->ghostHiddenNewConstruction = $hidden;

        return $query->get();
        // Fetch all tasks for those projects that match your conditions
        // $result = Task::whereIn('project_id', $projects)
        // ->whereIn('department_id', [1, 2, 3, 4]) // Allow movement back to departments 1, 2, 3, or stay in 4
        // ->get();
        // return $result;
    }

    public function getEmployees($departmentId)
    {
        $employees = Employee::with('user')
            ->whereHas('user.roles', function ($query) {
                $query->whereIn('name', ['Employee']);
            })
            ->whereHas('department', function ($query) use ($departmentId) {
                $query->whereIn('department_id', [$departmentId]);
            })
            ->get();

        return $employees;
    }

    public function getProjects(Request $request)
    {
        $result = $this->projectQuery($request);

        return view('projects.list', [
            'projects' => $result['projects'],
            'ghostProjects' => $result['ghostProjects'],
        ]);
    }

    public function projectAdders(Request $request)
    {
        $customer = Customer::findOrFail($request->customer_id);

        DB::beginTransaction();
        try {
            if (! empty($request->uom)) {
                $customer->adders()->delete();
                $count = count($request->uom);
                if ($count > 0) {
                    for ($i = 0; $i < $count; $i++) {
                        $customer->adders()->create([
                            'customer_id' => $customer->id,
                            'adder_type_id' => $request->adders[$i],
                            // Rows rendered on page load carry no subadders[].
                            'adder_sub_type_id' => $request->subadders[$i] ?? null,
                            'adder_unit_id' => $request->uom[$i],
                            'amount' => $request->amount[$i],
                        ]);
                    }
                }
            }
            // The project page's adders form carries only the adders - the finance
            // boxes above it are display-only and sit outside the form - yet Enter
            // in its Amount box submits it. Writing every finance column regardless
            // stored 0 (strict mode is off) over the contract, redline, commission
            // and dealer fee, so only the fields actually sent are written.
            $finance = array_filter([
                'finance_option_id' => $request->finance_option_id,
                'loan_term_id' => $request->loan_term_id,
                'loan_apr_id' => $request->loan_apr_id,
                'contract_amount' => $request->contract_amount,
                'redline_costs' => $request->redline_costs,
                'adders' => $request->adders_amount,
                'commission' => $request->commission,
                'dealer_fee' => $request->dealer_fee,
                'dealer_fee_amount' => $request->dealer_fee_amount,
            ], fn ($value) => $value !== null);

            if (isset($finance['contract_amount']) && $customer->finances?->finance?->usesCustomerPortion()) {
                $finance['customer_portion'] = (float) $finance['contract_amount'] - (float) $customer->finances->third_party_credit;
            }

            $customer->finances()->update($finance);
            DB::commit();

            return redirect()->route('projects.show', $request->project_id);
        } catch (\Throwable $th) {
            DB::rollBack();

            return $th->getMessage();

            return redirect()->route('projects.show', $request->project_id);
        }
    }

    public function getDepartmentFields(Request $request)
    {
        try {
            // code...
            if ($request->id) {
                $project = Project::findOrFail($request->projectId);

                return view('projects.partial.department-fields', [
                    'department' => $request->id,
                    'project' => $project,
                ]);
            }
        } catch (\Throwable $th) {
            return $th->getMessage();
        }
    }

    public function checkWebsiteProject(Request $request)
    {
        try {
            $project = Project::with('customer')
                ->whereHas('customer', function ($query) use ($request) {
                    $query->where('email', $request->email);
                })
                ->where('code', $request->code)->first();
            $url = URL::to('/track-your-project/'.Crypt::encrypt($project->code));

            return response()->json(['status' => 200, 'url' => $url])
                ->header('Access-Control-Allow-Origin', 'https://solenenergyco.com')
                ->header('Access-Control-Allow-Methods', 'GET, POST, PUT, DELETE, OPTIONS')
                ->header('Access-Control-Allow-Headers', 'Content-Type, Authorization')
                ->header('Access-Control-Allow-Credentials', 'true');
        } catch (\Throwable $th) {
            return response()->json(['status' => 500, 'error' => $th->getMessage()]);
        }
    }

    public function trackYourProject(Request $request)
    {
        $request->project_id = Crypt::decrypt($request->project_id);
        $project = Project::where('code', $request->project_id)->first();
        $task = Task::whereIn('status', ['In-Progress', 'Hold'])->where('project_id', $project->id)->latest('id')->first();
        $departments = Department::whereIn('id', Task::where('project_id', $project->id)->whereNotIn('department_id', Department::after($task->department_id)->take(1)->pluck('id'))->groupBy('department_id')->orderBy('department_id')->pluck('department_id'))->get();
        $fwdDepartments = array_merge($departments->toArray(), Department::after($task->department_id)->take(1)->get()->toArray());
        $departments = Department::whereIn('id', Task::where('project_id', $project->id)->whereNotIn('department_id', Department::after($task->department_id)->take(1)->pluck('id'))->where('id', '!=', 9)->groupBy('department_id')->orderBy('department_id')->pluck('department_id'))->get();
        $fwdIds = collect($fwdDepartments)->pluck('id');
        $nextSubDepartments = SubDepartment::whereIn('department_id', $fwdIds)->selectableForMove()->orderby('order', 'asc')->get();
        try {
            if ($request->project_id) {
                return view('projects.partial.website-project-details', [
                    'project' => Project::with('task', 'customer', 'department', 'logs', 'subdepartment', 'assignedPerson', 'assignedPerson.employee')->where('code', $request->project_id)->first(),
                    'task' => $task,
                    'backdepartments' => Department::before($task->department_id)->get(),
                    'forwarddepartments' => (object) $fwdDepartments,
                    'filesCount' => ProjectFile::where('project_id', $project->id)->where('department_id', $project->department_id)->get(),
                    'departments' => Department::all(),
                    'employees' => $this->getEmployees($project->department_id),
                    'adders' => AdderType::all(),
                    'uoms' => AdderUnit::all(),
                    'tools' => Tool::where('department_id', $project->department_id)->get(),
                    'ghost' => [],
                    'nextSubDepartments' => [],
                ]);
            }
        } catch (\Throwable $th) {
            return $th->getMessage();
        }
    }

    public function saveDepartmentNotes(Request $request)
    {
        $validated = $request->validate([
            'department_notes' => 'required',
        ]);
        try {
            DepartmentNote::create([
                'project_id' => $request->project_id,
                'task_id' => $request->taskid,
                'department_id' => $request->department_id,
                'notes' => $request->department_notes,
                'user_id' => auth()->user()->id,
            ]);

            return redirect()->route('projects.show', $request->project_id);
        } catch (\Throwable $th) {
            return $th->getMessage();

            return redirect()->route('projects.show', $request->project_id);
        }
    }

    public function getCallScript(Request $request)
    {
        $project = Project::with('task', 'customer', 'customer.salespartner', 'department', 'logs', 'subdepartment', 'assignedPerson', 'assignedPerson.employee')->where('id', $request->project)->first();

        $count = CallScript::where('call_id', $request->call)->where('department_id', $request->department)->where('extra_filter', 'hoa')->count();
        $script = CallScript::query();
        $script->where('call_id', $request->call)->where('department_id', $request->department);
        if ($project->hoa == 'yes' && $count > 0) {
            $script->where('extra_filter', 'hoa');
        }

        return view('projects.partial.call_script', [
            'callScript' => $script->first(),
            'department' => $request->department,
            'callId' => $request->call,
            'project' => $project,
        ]);
    }

    public function getEmailScript(Request $request)
    {
        $project = Project::where('id', $request->project)->first();

        $count = EmailScript::where('email_type_id', $request->emailType)->where('department_id', $request->department)->where('extra_filter', 'hoa')->count();
        $script = EmailScript::query();
        $script->where('email_type_id', $request->emailType)->where('department_id', $request->department);
        if ($project->hoa == 'yes' && $count > 0) {
            $script->where('extra_filter', 'hoa');
        }

        return view('projects.partial.email_script', [
            'emailScript' => $script->first(),
            // "department" => $request->department,
            // "emailTypeId" => $request->email_type,
            // "project" => $project
        ]);
    }

    public function deleteFile(Request $request)
    {
        if ($request->id != '') {
            try {
                $file = ProjectFile::findOrFail($request->id);
                $this->removeImage('projects/', $file->filename);
                $file->delete();

                // A chase's document leaving the project takes its answer with
                // it: the field the files write follows them back and the chase
                // re-opens - see docs/follow-ups.md.
                if ($file->category && ($project = Project::find($file->project_id))) {
                    app(DocumentFollowUpService::class)->sync($project, auth()->user());
                }

                return response()->json(['status' => 200, 'message' => 'File delete successfully']);
            } catch (\Throwable $th) {
                return response()->json(['status' => 500, 'message' => 'File not found']);
            }
        } else {
            return response()->json(['status' => 500, 'message' => 'File not found']);
        }
    }

    public function projectAcceptance(Request $request)
    {
        if ($request->mode == 'post') {
            $request->validate([
                'file' => 'required|file|mimes:png,jpg,jpeg,pdf|max:10240',
                'project_id' => 'required|exists:projects,id',
                'sales_partner_id' => 'required',
                'notes' => 'nullable|string',
            ]);
            $result = $this->uploads($request->file, 'project-acceptance/');
            if (! empty($result)) {
                $project = Project::with('task', 'customer', 'customer.salespartner', 'customer.adders', 'customer.finances', 'customer.inverter', 'salesPartnerUser')->where('id', $request->project_id)->first();

                if (! $project?->customer?->finances || ! $project->customer?->inverter || ! $project->salesPartnerUser) {
                    return response('Project acceptance cannot be submitted because required financial, inverter, or sales partner user data is missing.', 422);
                }

                // Calculate financial values (same logic as in blade)
                $basePrice = $project->customer->finances->inverter_base_cost + $project->overwrite_base_price;
                $moduleQtyPrice = $project->customer->finances->module_type_cost + $project->overwrite_panel_price;
                $modulesAmount = $project->customer->panel_qty * $moduleQtyPrice;

                // The adders as they are now: names, and name + price of each.
                $adderSnapshot = ProjectAcceptance::adderSnapshot($project->customer->adders);

                $projectAcceptance = ProjectAcceptance::create([
                    'project_id' => $request->project_id,
                    'sales_partner_id' => $request->sales_partner_id,
                    'image' => $result['fileName'],
                    'action_by' => 0,
                    'status' => 0,
                    'notes' => $request->notes,

                    // Save calculated financial snapshot
                    'inverter_base_price' => $basePrice,
                    'dealer_fee_amount' => $project->customer->finances->dealer_fee_amount,
                    'module_qty_price' => $moduleQtyPrice,
                    'modules_amount' => $modulesAmount,
                    'panel_qty' => $project->customer->panel_qty,
                    'contract_amount' => $project->customer->finances->contract_amount,
                    'redline_costs' => $project->customer->finances->redline_costs,
                    'adders_amount' => $project->customer->finances->adders,
                    'commission_amount' => $project->customer->finances->commission,
                    'inverter_name' => $project->customer->inverter->name,
                    'adders_list' => $adderSnapshot['adders_list'],
                    'adders_detail' => $adderSnapshot['adders_detail'],
                ]);
                // The review itself is recorded above; only the email follows the sales person's switch.
                if ($project->salesPartnerUser->wantsEmail('acceptance_review_sent')) {
                    $mail = app(NotificationTemplateService::class)->render('acceptance_review_sent', [
                        'recipient_name' => $project->salesPartnerUser->name,
                        'customer_name' => trim($project->customer->first_name.' '.$project->customer->last_name),
                        'project_name' => $project->project_name,
                        'project_url' => url('/projects/'.$project->id),
                        'support_email' => 'engineering@solenenergyco.com',
                    ], ['project' => $project]);
                    $this->sendEmailForProjectAcceptance($project, $mail['subject'], $mail['body'], $project->salesPartnerUser->email);
                }
                // Log the custom message
                $username = auth()->user()->name;
                activity('project')
                    ->performedOn($project)
                    ->causedBy(auth()->user()) // Log who did the action
                    ->setEvent('move')
                    ->log("{$username} send the Project Acceptance Review to the Sales Partner. ");
                $projectAcceptance = ProjectAcceptance::with('user')->where('project_id', $request->project_id)->latest()->first();
                $rejectedAcceptances = ProjectAcceptance::where('project_id', $request->project_id)
                    ->where('status', '!=', 1)
                    ->where('id', '!=', $projectAcceptance->id)
                    ->with('user')
                    ->orderBy('created_at', 'desc')
                    ->get();
                if (! empty($projectAcceptance)) {
                    return view('projects.project-acceptance', [
                        'image' => $result['fileName'],
                        'project' => $project,
                        'mode' => 'view',
                        'projectAcceptance' => $projectAcceptance,
                        'rejectedAcceptances' => $rejectedAcceptances,
                    ]);
                }
            }
        } else {
            $projectAcceptance = ProjectAcceptance::with('user')->where('project_id', $request->project_id)->latest()->first();
            if (! empty($projectAcceptance)) {
                $rejectedAcceptances = ProjectAcceptance::where('project_id', $request->project_id)
                    ->where('status', '!=', 1)
                    ->where('id', '!=', $projectAcceptance->id)
                    ->with('user')
                    ->orderBy('created_at', 'desc')
                    ->get();

                return view('projects.project-acceptance', [
                    'projectAcceptance' => $projectAcceptance,
                    'project' => Project::with('task', 'customer', 'customer.salespartner', 'customer.adders')->where('id', $request->project_id)->first(),
                    'rejectedAcceptances' => $rejectedAcceptances,
                    'mode' => 'view',
                ]);
            }
        }
    }

    public function generatePDF(Request $request)
    {
        $image = ProjectAcceptance::with('user')->where('project_id', $request->id)->first();
        $project = Project::with('task', 'customer', 'customer.salespartner', 'customer.adders')->where('id', $request->id)->first();

        $modulesAmount = $project->customer->panel_qty * $project->customer->module->amount;

        // Initialize FPDF
        $pdf = new FPDF;
        $pdf->AddPage();

        $pdf->ln(5);
        // Add the Solen logo at the top (50x40 image dimensions)
        $pdf->Image(public_path('storage/solen_logo.png'), 80, -10, 50, 40); // X: 10, Y: 10, width: 50, height: 40

        // Move the cursor down for the title
        $pdf->Ln(5); // Adjust the line break to give enough space after the image

        // Set font for the title
        $pdf->SetFont('Arial', 'B', 16);

        // Add project title
        $pdf->Cell(190, 10, 'Project Acceptance Review', 0, 1, 'C');

        // Add line break
        $pdf->Ln(5);

        // Homeowner details
        $pdf->SetFont('Arial', '', 12);
        $pdf->Cell(0, 8, 'Homeowner Name: '.$project->customer->first_name.' '.$project->customer->last_name, 0, 1);
        $pdf->Cell(0, 8, 'Address: '.$project->customer->address, 0, 1);
        $pdf->Cell(0, 8, 'Phone: '.$project->customer->phone, 0, 1);

        // Add Image
        if (! empty($image)) {
            $pdf->Image(public_path('storage/project-acceptance/'.$image->image), 10, 60, 190, 100);
        }

        // Line break
        $pdf->Ln(105);

        // Total Adder Cost Title
        $pdf->SetFont('Arial', 'B', 14);
        $pdf->Cell(0, 10, 'Total Adder Cost', 0, 1, 'C');

        // Add table for the financial details
        $pdf->SetFont('Arial', '', 12);
        $pdf->Cell(70, 10, 'Base Price', 1);
        $pdf->Cell(70, 10, $project->customer->inverter->name, 1);
        $pdf->Cell(50, 10, number_format($project->customer->inverter->invertertyperates->base_cost, 2), 1, 1);

        $pdf->Cell(70, 10, 'Module Price', 1);
        $pdf->Cell(70, 10, $project->customer->panel_qty.' x '.$project->customer->module->amount, 1);
        $pdf->Cell(50, 10, number_format($modulesAmount, 2), 1, 1);

        $pdf->Cell(70, 10, 'System Cost', 1);
        $pdf->Cell(70, 10, '-', 1);
        $pdf->Cell(50, 10, number_format($project->customer->finances->redline_costs, 2), 1, 1);

        $pdf->Cell(70, 10, 'Adder Total', 1);
        $pdf->Cell(70, 10, '-', 1);
        $pdf->Cell(50, 10, number_format($project->customer->finances->adders, 2), 1, 1);

        $pdf->Cell(70, 10, 'Dealer Fee', 1);
        $pdf->Cell(70, 10, '-', 1);
        $pdf->Cell(50, 10, number_format($project->customer->finances->dealer_fee_amount, 2), 1, 1);

        $pdf->Cell(70, 10, 'Commission', 1);
        $pdf->Cell(70, 10, '-', 1);
        $pdf->Cell(50, 10, number_format($project->customer->finances->commission, 2), 1, 1);

        $pdf->Cell(70, 10, 'Contract Price', 1);
        $pdf->Cell(70, 10, '-', 1);
        $pdf->Cell(50, 10, number_format($project->customer->finances->contract_amount, 2), 1, 1);
        // Each adder with its price, as on the acceptance page.
        $addersName = implode(', ', array_map(
            fn ($adder) => ProjectAcceptance::adderLabel($adder['name'], $adder['amount']),
            ProjectAcceptance::adderSnapshot($project->customer->adders)['adders_detail']
        ));

        $pdf->ln(5);
        // Total Adder Cost Title
        $pdf->SetFont('Arial', 'B', 14);
        $pdf->Cell(0, 10, 'Adders : ', 0, 1, 'L');
        $pdf->SetFont('Arial', '', 12);
        // Wraps: with prices the list no longer fits one line.
        $pdf->MultiCell(0, 8, $addersName, 0, 'L');

        // Set the file path where you want to save the PDF in the 'storage/app/public/pdfs' folder
        $filePath = storage_path('app/public/pdfs/project_acceptance_review-'.$project->id.'.pdf');

        // Ensure the 'pdfs' folder exists, if not, create it
        if (! file_exists(storage_path('app/public/pdfs'))) {
            mkdir(storage_path('app/public/pdfs'), 0777, true);
        }

        // Save the PDF to the specified path
        $pdf->Output('F', $filePath); // 'F' option saves the file to the given pat

        // Output the PDF
        // $pdf->Output('I', 'project_acceptance_review.pdf'); // 'D' for download, 'I' for inline
        $ccEmails = '';
        $attachments = [];
        $details = [
            'subject' => 'Project Acceptance Review',
            'body' => 'Hi, Project Acceptance Review PDf is attached. Please check the attachment. ',
            'project_id' => $project->id,
            'department_id' => 3,
            'customer_id' => $project->customer_id,
            'customer_email' => 'hmadilkhan@gmail.com',
        ];
        array_push($attachments, 'project_acceptance_review-'.$project->id.'.pdf');

        // dispatch(new AcceptanceEmailJob($details, $attachments, $ccEmails));
        // Mail::mailer("dealreview")->to($details['customer_email'])->send(new AcceptanceEmail($details, $attachments,$ccEmails));
        // return Mail::mailer("dealreview")->to($details['customer_email'])->send(new AcceptanceEmail($details, $attachments, $ccEmails));
        return response()->json(['status' => 200, 'message' => 'Email has been sent']);
        exit;
    }

    public function actionProjectAcceptance(Request $request)
    {
        try {
            $projectAcceptance = ProjectAcceptance::with('user')->where('project_id', $request->projectId)->latest()->first();
            $project = Project::with('customer', 'assignedPerson', 'assignedPerson.employee')->where('id', $projectAcceptance->project_id)->first();
            ProjectAcceptance::where('id', $request->id)->update([
                'action_by' => auth()->user()->id,
                'status' => $request->mode,
                'approved_date' => date('Y-m-d H:i:s'),
                'reason' => $request->reason,
            ]);

            if ($request->mode == 1) {
                ProjectAddersLock::create([
                    'project_id' => $project->id,
                    'user_id' => auth()->id(),
                    'status' => 'locked',
                ]);
            }

            $mail = app(NotificationTemplateService::class)->render('acceptance_review_status', [
                'recipient_name' => $project->assignedPerson->first()?->employee?->name ?? 'Team',
                'customer_name' => trim($project->customer->first_name.' '.$project->customer->last_name),
                'project_name' => $project->project_name,
                'status' => $request->mode == 1 ? 'approved' : 'rejected',
                'project_url' => url('/projects/'.$project->id),
            ], ['project' => $project]);
            $this->sendEmailForProjectAcceptance($project, $mail['subject'], $mail['body'], 'engineering@solenenergyco.com');
            // Log the custom message
            $username = auth()->user()->name;
            activity('project')
                ->performedOn($project)
                ->causedBy(auth()->user()) // Log who did the action
                ->setEvent('move')
                ->log('The Project Acceptance Review for '.$project->customer->first_name.' '.$project->customer->last_name.' has been '.($request->mode == 1 ? 'approved' : 'rejected')." by {$username}  ");

            return response()->json(['status' => 200, 'message' => 'Project Acceptance Approved']);
        } catch (\Throwable $th) {
            return response()->json(['status' => 500, 'message' => 'Error: '.$th->getMessage()]);
        }
    }

    public function sendEmailForProjectAcceptance($project, $subject, $body, $emailTo)
    {
        $ccEmails = '';
        $attachments = [];
        $details = [
            'subject' => $subject,
            'body' => $body,
            'project_id' => $project->id,
            'department_id' => 3,
            'customer_id' => $project->customer_id,
            'customer_email' => $emailTo,
        ];
        dispatch(new AcceptanceEmailJob($details, $attachments, $ccEmails));
    }

    public function toggleAddersLock(Request $request)
    {
        try {
            $project = Project::findOrFail($request->project_id);

            ProjectAddersLock::create([
                'project_id' => $request->project_id,
                'user_id' => auth()->id(),
                'status' => $request->status,
            ]);

            $username = auth()->user()->name;

            activity('project')
                ->performedOn($project)
                ->causedBy(auth()->user())
                ->withProperties(['status' => $request->status])
                ->setEvent('adders_lock')
                ->log("{$username} {$request->status} the adders section.");

            return response()->json(['status' => 200, 'message' => 'Adders '.$request->status.' successfully']);
        } catch (\Throwable $th) {
            return response()->json(['status' => 500, 'message' => $th->getMessage()]);
        }
    }

    public function updateFollowUpStatus(Request $request)
    {
        try {
            $followUp = ProjectFollowUp::findOrFail($request->followup_id);

            // Prevent changing status if already resolved
            if ($followUp->status === 'Resolved') {
                return response()->json(['status' => 400, 'message' => 'Cannot change status of resolved follow-up']);
            }

            $updateData = ['status' => $request->status];

            // Set resolved_date when status changes to Resolved
            if ($request->status === 'Resolved') {
                $updateData['resolved_date'] = now();
            }

            $followUp->update($updateData);

            return response()->json(['status' => 200, 'message' => 'Follow-up status updated successfully']);
        } catch (\Throwable $th) {
            return response()->json(['status' => 500, 'message' => $th->getMessage()]);
        }
    }
}
