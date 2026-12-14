<?php

namespace App\Http\Controllers;

use App\Jobs\SendEmailJob;
use App\Models\Adder;
use App\Models\AdderSubType;
use App\Models\AdderType;
use App\Models\AdderUnit;
use App\Models\BatteryType;
use App\Models\Customer;
use App\Models\CustomerFinance;
use App\Models\Employee;
use App\Models\FinanceOption;
use App\Models\InverterType;
use App\Models\InverterTypeRate;
use App\Models\LoanApr;
use App\Models\LoanTerm;
use App\Models\ModuleType;
use App\Models\OfficeCost;
use App\Models\Project;
use App\Models\SalesPartner;
use App\Models\SubContractor;
use App\Models\SubDepartment;
use App\Models\Task;
use App\Models\User;
use App\Services\AhjRegistryService;
use App\Services\FinanceMilestoneService;
use App\Services\ProjectAssignmentService;
use App\Services\ProjectSiteLabelService;
use App\Support\PhoneNumber;
use App\Traits\MediaTrait;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CustomerController extends Controller
{
    use MediaTrait;

    protected function financeOptionRequiresLoanId(?int $financeOptionId): bool
    {
        if (empty($financeOptionId)) {
            return false;
        }

        return (int) FinanceOption::withTrashed()->where('id', $financeOptionId)->value('loan_id') === 1;
    }

    protected function financeOptionUsesCustomerPortion(?int $financeOptionId): bool
    {
        if (empty($financeOptionId)) {
            return false;
        }

        $financeOption = FinanceOption::withTrashed()->find($financeOptionId);

        // Which options expose the Third Party Credit + Customer Portion pair
        // (customer_portion = contract_amount - third_party_credit) is the model's
        // to answer - the project's Financial Ledger asks it the same question.
        return ! empty($financeOption) && $financeOption->usesCustomerPortion();
    }

    /**
     * Is this an edit of a customer saved before Third Party Credit was split
     * into Solar + Battery TPO credits? Decided from the stored row, never from
     * which fields the form happened to send.
     */
    protected function keepsSingleThirdPartyCredit(Request $request): bool
    {
        $customer = $request->route('customer');

        return $customer instanceof Customer
            && (bool) $customer->finances?->keepsSingleThirdPartyCredit();
    }

    /** The finance option the customer being edited already carries (null on create). */
    protected function currentFinanceOptionId(Request $request): ?int
    {
        $customer = $request->route('customer');

        return $customer instanceof Customer ? $customer->finances?->finance_option_id : null;
    }

    protected function customerValidationRules(Request $request): array
    {
        $usesCustomerPortion = $this->financeOptionUsesCustomerPortion((int) $request->finance_option_id);
        $keepsSingleCredit = $usesCustomerPortion && $this->keepsSingleThirdPartyCredit($request);

        return [
            'first_name' => 'required',
            'last_name' => 'required',
            'street' => 'required',
            'city' => 'required',
            'state' => 'required',
            'zipcode' => 'required',
            'phone' => ['required', function ($attribute, $value, $fail) use ($request) {
                // A customer saved before the format rule keeps editing as long as
                // the phone itself is left alone; changing it must meet the rule.
                $current = $request->route('customer');

                if ($current instanceof Customer && $current->phone === $value) {
                    return;
                }

                if (PhoneNumber::format($value) === null) {
                    $fail('Enter a 10-digit US phone number, e.g. (123) 123-9090.');
                }
            }],
            'email' => 'required|email',
            'site_label' => 'nullable|string|max:'.ProjectSiteLabelService::MAX_LENGTH,
            'panel_qty' => 'required|numeric',
            'sold_date' => 'required|date',
            'sales_partner_id' => 'required|exists:sales_partners,id',
            'sales_partner_user_id' => 'required|exists:users,id',
            'inverter_type_id' => 'required|exists:inverter_types,id',
            'module_type_id' => 'required|exists:module_types,id',
            'module_qty' => 'required|numeric',
            'inverter_qty' => 'required|numeric',
            // A deleted option stays valid only for the customer who already has it.
            'finance_option_id' => ['required', FinanceOption::selectableRule($this->currentFinanceOptionId($request))],
            'loan_term_id' => 'nullable|exists:loan_terms,id',
            'loan_apr_id' => 'nullable|exists:loan_aprs,id',
            'contract_amount' => 'required|numeric',
            'redline_costs' => 'required|numeric',
            'adders_amount' => 'nullable|numeric',
            'commission' => 'required|numeric',
            'dealer_fee' => 'required|numeric',
            'dealer_fee_amount' => 'nullable|numeric',
            'overwrite_base_price' => 'nullable|numeric',
            'overwrite_panel_price' => 'nullable|numeric',
            'third_party_credit' => ['nullable', 'numeric', Rule::requiredIf($keepsSingleCredit)],
            'solar_tpo_credit' => ['nullable', 'numeric', Rule::requiredIf($usesCustomerPortion && ! $keepsSingleCredit)],
            'battery_tpo_credit' => ['nullable', 'numeric', Rule::requiredIf($usesCustomerPortion && ! $keepsSingleCredit)],
            // Worked out on the server from the contract and the credit (financeData).
            'customer_portion' => 'nullable|numeric',
            'loanId' => [
                Rule::requiredIf(function () use ($request) {
                    return $this->financeOptionRequiresLoanId((int) $request->finance_option_id);
                }),
            ],
            'adders' => 'nullable|array',
            'adders.*' => 'required_with:uom.*|exists:adder_types,id',
            'uom' => 'nullable|array',
            'uom.*' => 'required_with:adders.*|exists:adder_units,id',
            'amount' => 'nullable|array',
            'amount.*' => 'required_with:adders.*|numeric',
        ];
    }

    protected function resolveCustomerCosts(Request $request): array
    {
        $inverterBaseCost = InverterTypeRate::where('inverter_type_id', $request->inverter_type_id)->first();
        $moduleCost = ModuleType::where('inverter_type_id', $request->inverter_type_id)
            ->where('id', $request->module_type_id)
            ->first();
        // Validation already refused a deleted option unless it is this customer's own.
        $financeOption = FinanceOption::withTrashed()->find($request->finance_option_id);

        if (empty($inverterBaseCost)) {
            throw ValidationException::withMessages([
                'inverter_type_id' => 'No base cost is configured for the selected inverter type.',
            ]);
        }

        if (empty($moduleCost)) {
            throw ValidationException::withMessages([
                'module_type_id' => 'The selected module type is not configured for this inverter type.',
            ]);
        }

        if (empty($financeOption)) {
            throw ValidationException::withMessages([
                'finance_option_id' => 'The selected finance option is invalid.',
            ]);
        }

        return [$inverterBaseCost, $moduleCost, $financeOption];
    }

    /**
     * The lane a new project starts in: Deal Review's first open lane (New
     * Deals). New Construction is a flag on the project now, not a lane, so the
     * choice no longer depends on it.
     */
    protected function resolveInitialSubDepartment(Request $request): SubDepartment
    {
        $subDepartment = SubDepartment::firstOpenLane(1);

        if (empty($subDepartment)) {
            throw ValidationException::withMessages([
                'adu' => 'No starting lane is configured for Deal Review.',
            ]);
        }

        return $subDepartment;
    }

    /**
     * The form's New Construction choice as the stored 0 / 1. A request without
     * the field (not from the form) keeps the value on file.
     */
    protected function newConstructionFlag(Request $request, ?int $current = null): int
    {
        if (! $request->has('adu') && $current !== null) {
            return $current;
        }

        return (int) $request->adu === 1 ? 1 : 0;
    }

    protected function holdBackAmount(Request $request, FinanceOption $financeOption): float
    {
        if ((int) $financeOption->holdback !== 1) {
            return 0;
        }

        return (float) $request->module_qty * (float) $financeOption->dollar_watt_value;
    }

    protected function customerData(Request $request): array
    {
        return [
            'first_name' => $request->first_name,
            'last_name' => $request->last_name,
            'street' => $request->street,
            'city' => $request->city,
            'state' => $request->state,
            'zipcode' => $request->zipcode,
            'phone' => PhoneNumber::formatOrKeep($request->phone),
            'email' => $request->email,
            'sales_partner_id' => $request->sales_partner_id,
            'sub_contractor_id' => $request->sub_contractor_id,
            'sold_date' => $request->sold_date,
            'panel_qty' => $request->panel_qty,
            'inverter_type_id' => $request->inverter_type_id,
            'module_type_id' => $request->module_type_id,
            'inverter_qty' => $request->inverter_qty,
            'module_value' => $request->module_qty,
            'notes' => $request->notes,
            // Kept in step for a rollback; the project's own flag is the one read.
            'is_adu' => $this->newConstructionFlag($request),
            'loan_id' => $request->loanId,
            'sold_production_value' => $request->sold_production_value,
            'preferred_language' => $request->preferred_language,
        ];
    }

    protected function financeData(Request $request, ModuleType $moduleCost, InverterTypeRate $inverterBaseCost, float $holdBackAmount): array
    {
        $usesCustomerPortion = $this->financeOptionUsesCustomerPortion((int) $request->finance_option_id);
        $keepsSingleCredit = $usesCustomerPortion && $this->keepsSingleThirdPartyCredit($request);

        $solarCredit = 0;
        $batteryCredit = 0;
        $credit = 0;

        if ($keepsSingleCredit) {
            $credit = (float) $request->third_party_credit;
        } elseif ($usesCustomerPortion) {
            $solarCredit = (float) $request->solar_tpo_credit;
            $batteryCredit = (float) $request->battery_tpo_credit;
            $credit = $solarCredit + $batteryCredit;
        }

        return [
            'finance_option_id' => $request->finance_option_id,
            'loan_term_id' => $request->loan_term_id,
            'loan_apr_id' => $request->loan_apr_id,
            'contract_amount' => $request->contract_amount,
            'redline_costs' => $request->redline_costs,
            'adders' => $request->adders_amount ?? 0,
            'commission' => $request->commission,
            'dealer_fee' => $request->dealer_fee,
            'dealer_fee_amount' => $request->dealer_fee_amount ?? 0,
            // The total, so reports and the ledger keep reading one credit figure.
            'third_party_credit' => $credit,
            'solar_tpo_credit' => $solarCredit,
            'battery_tpo_credit' => $batteryCredit,
            'tpo_split' => ! $keepsSingleCredit,
            'customer_portion' => $usesCustomerPortion ? (float) $request->contract_amount - $credit : 0,
            'total_overwrite_base_price' => $request->overwrite_base_price ?? 0,
            'total_overwrite_panel_price' => (($request->overwrite_panel_price ?? 0) * $request->panel_qty),
            'module_type_cost' => $moduleCost->amount,
            'inverter_base_cost' => $inverterBaseCost->base_cost,
            'holdback_amount' => $holdBackAmount,
        ];
    }

    protected function syncCustomerAdders(Customer $customer, Request $request): void
    {
        $customer->adders()->delete();

        foreach ($request->uom ?? [] as $index => $uomId) {
            $customer->adders()->create([
                'adder_type_id' => $request->adders[$index],
                'adder_unit_id' => $uomId,
                'amount' => $request->amount[$index],
            ]);
        }
    }

    protected function ajaxError(\Throwable $th)
    {
        return response()->json(['status' => 500, 'message' => $th->getMessage()], 500);
    }

    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        return view('customer.index', [
            'customers' => Customer::getCustomers()->latest()->get(),
        ]);
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        return view('customer.create', [
            'financeoptions' => FinanceOption::all(),
            'partners' => SalesPartner::all(), // User::filterByRole('Sales Person')->get(),
            'inverter_types' => InverterType::all(),
            'battery_types' => BatteryType::all(),
            'modules' => ModuleType::all(),
            'adders' => AdderType::all(),
            'uoms' => AdderUnit::all(),
            'contractors' => SubContractor::all(),
        ]);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $officeCost = OfficeCost::first();
        $request->validate($this->customerValidationRules($request));
        $labels = app(ProjectSiteLabelService::class);
        $siteLabel = $labels->labelForNewProject($request->first_name, $request->last_name, $request->site_label, $request->street);
        $labels->validateLabel($request->first_name, $request->last_name, $siteLabel);

        try {
            DB::beginTransaction();

            [$inverterBaseCost, $moduleCost, $financeOption] = $this->resolveCustomerCosts($request);
            $subdepartment = $this->resolveInitialSubDepartment($request);
            $holdBackAmount = $this->holdBackAmount($request, $financeOption);

            $customer = Customer::create($this->customerData($request));

            CustomerFinance::create($this->financeData($request, $moduleCost, $inverterBaseCost, $holdBackAmount) + [
                'customer_id' => $customer->id,
            ]);

            $this->syncCustomerAdders($customer, $request);

            $avgPermitFee = DB::table('projects')
                ->selectRaw('AVG(actual_permit_fee) as avg_permit_fee')
                ->whereNotNull('actual_permit_fee')
                ->first();

            $project = Project::create([
                'customer_id' => $customer->id,
                'project_name' => ProjectSiteLabelService::projectName($request->first_name, $request->last_name, $siteLabel),
                'site_label' => $siteLabel !== '' ? $siteLabel : null,
                'is_adu' => $this->newConstructionFlag($request),
                'department_id' => 1,
                'sub_department_id' => $subdepartment->id,
                'description' => $request->notes,
                'office_cost' => (! empty($officeCost) ? $officeCost->cost : ''),
                'sales_partner_user_id' => $request->sales_partner_user_id,
                'sub_contractor_user_id' => $request->sub_contractor_user_id,
                'code' => $this->generateProjectCode(),
                'overwrite_base_price' => $request->overwrite_base_price ?? 0,
                'overwrite_panel_price' => $request->overwrite_panel_price ?? 0,
                'pre_estimated_permit_costs' => $avgPermitFee->avg_permit_fee ?? 0,
            ]);
            $username = auth()->user()->name;
            activity('project')
                ->performedOn($project)
                ->causedBy(auth()->user()) // Log who did the action
                ->setEvent('update')
                ->log("{$username} created the project.");

            $assignedEmployee = app(ProjectAssignmentService::class)->employeeForDepartment(1) ?? Employee::with('user')->find(1);
            $task = Task::create([
                'project_id' => $project->id,
                'employee_id' => $assignedEmployee?->id ?? 1,
                'department_id' => 1,
                'sub_department_id' => $subdepartment->id,
            ]);
            app(ProjectAssignmentService::class)->notifyAssignedEmployee($assignedEmployee, $project, $task);
            DB::commit();
            app(AhjRegistryService::class)->assignToProject($project, $customer);
            app(FinanceMilestoneService::class)->triggerProjectCreated($project);
            // No zone yet: a project enters Zones only once Engineering is
            // done (Engineering -> Permitting) - see ProjectController::moveProject().

            return redirect()->route('customers.index');
        } catch (\Throwable $th) {
            DB::rollBack();
            if ($th instanceof ValidationException) {
                throw $th;
            }

            return redirect()->route('customers.create')->withInput()->with('error', $th->getMessage());
        }
    }

    /**
     * Display the specified resource.
     */
    public function show(Customer $customer)
    {
        //
    }

    public function generateProjectCode()
    {
        $project = Project::lockForUpdate()->orderBy('id', 'DESC')->first('code');

        if (empty($project)) {
            $code = '1001';

            return $code;
        } else {
            return $project->code + 1;
        }
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(Customer $customer)
    {
        $this->authorizeCustomerAccess((int) $customer->id);

        return view('customer.edit', [
            'customer' => $customer,
            'financeoptions' => FinanceOption::selectableFor($customer->finances?->finance_option_id)->get(),
            'partners' => SalesPartner::all(),
            'inverter_types' => InverterType::all(),
            'battery_types' => BatteryType::all(),
            'modules' => ModuleType::all(),
            'adders' => AdderType::all(),
            'uoms' => AdderUnit::all(),
            'users' => User::where('sales_partner_id', $customer->sales_partner_id)->get(),
            'contractors' => SubContractor::all(),
        ]);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, Customer $customer)
    {
        $this->authorizeCustomerAccess((int) $customer->id);

        $request->validate($this->customerValidationRules($request));
        $labels = app(ProjectSiteLabelService::class);
        $currentProject = $customer->project()->first();
        $currentProjectId = $currentProject?->id;
        // A request without the field (not from the edit form) keeps the label.
        $siteLabel = trim((string) ($request->has('site_label') ? $request->site_label : $currentProject?->site_label));
        // Editing never forces a label on an existing project (client decision).
        $labels->validateLabel($request->first_name, $request->last_name, $siteLabel, $currentProjectId, required: false);

        try {
            DB::beginTransaction();

            [$inverterBaseCost, $moduleCost, $financeOption] = $this->resolveCustomerCosts($request);
            $subdepartment = $this->resolveInitialSubDepartment($request);
            $holdBackAmount = $this->holdBackAmount($request, $financeOption);
            $project = $customer->project()->first();

            if (empty($project)) {
                throw ValidationException::withMessages([
                    'project' => 'This customer does not have a project record to update.',
                ]);
            }

            $customer->update(['is_adu' => $this->newConstructionFlag($request, (int) $project->is_adu)] + $this->customerData($request));

            $projectUpdate = [
                'project_name' => ProjectSiteLabelService::projectName($request->first_name, $request->last_name, $siteLabel),
                'site_label' => $siteLabel !== '' ? $siteLabel : null,
                'description' => $request->notes,
                'sales_partner_user_id' => $request->sales_partner_user_id,
                'sub_contractor_user_id' => $request->sub_contractor_user_id,
                'overwrite_base_price' => $request->overwrite_base_price ?? 0,
                'overwrite_panel_price' => $request->overwrite_panel_price ?? 0,
            ];

            $projectUpdate['is_adu'] = $this->newConstructionFlag($request, (int) $project->is_adu);

            // Editing the customer no longer picks a lane: the ADU choice used to
            // switch a Deal Review project between New Deals and the New
            // Construction lane, and with the lanes retired it would only ever
            // throw a project out of the lane it was put in (Sales Holds From
            // Engineering back to New Deals). The one case still handled is a
            // Deal Review project sitting in a switched-off lane: it goes to the
            // first open lane, and so does the task it is in now - never the
            // older task rows, which are its history.
            $currentLane = SubDepartment::find($project->sub_department_id);
            $laneChanged = (int) $project->department_id === (int) $subdepartment->department_id
                && (! $currentLane || ! $currentLane->is_active);

            if ($laneChanged) {
                $projectUpdate['sub_department_id'] = $subdepartment->id;
            }

            $project->update($projectUpdate);

            if ($laneChanged) {
                Task::where('project_id', $project->id)
                    ->where('department_id', $project->department_id)
                    ->orderByDesc('id')
                    ->limit(1)
                    ->update(['sub_department_id' => $subdepartment->id]);
            }

            $this->syncCustomerAdders($customer, $request);

            CustomerFinance::updateOrCreate(
                ['customer_id' => $customer->id],
                $this->financeData($request, $moduleCost, $inverterBaseCost, $holdBackAmount)
            );

            DB::commit();

            return redirect()->route('customers.index');
        } catch (\Throwable $th) {
            DB::rollBack();
            if ($th instanceof ValidationException) {
                throw $th;
            }

            return redirect()->route('customers.edit', $customer->id)->withInput()->with('error', $th->getMessage());
        }
    }

    /**
     * Remove the specified resource from storage.
     */
    /**
     * Refuse a customer the signed-in user is not shown in their own list.
     */
    private function authorizeCustomerAccess(int $customerId): void
    {
        abort_unless(Customer::accessibleBy(auth()->user(), $customerId), 403);
    }

    public function destroy(Request $request)
    {
        // This deletes the customer AND every project of theirs, off an id taken
        // straight from the request — it had neither a validation rule nor an
        // access check.
        $validated = $request->validate([
            'id' => ['required', 'exists:customers,id'],
        ]);

        $this->authorizeCustomerAccess((int) $validated['id']);

        try {
            DB::beginTransaction();
            Project::where('customer_id', $validated['id'])->delete();
            Customer::where('id', $validated['id'])->delete();
            DB::commit();

            return response()->json(['status' => 200, 'message' => 'Customer Deleted Successfully.']);
        } catch (\Throwable $th) {
            DB::rollBack();

            return response()->json(['status' => 500, 'message' => 'Error. '.$th->getMessage()]);
        }
    }

    public function getLoanTerms(Request $request)
    {
        try {
            // A deleted option's terms were deleted with it; show them to the
            // old customer who still carries that option.
            $terms = LoanTerm::query()
                ->when(FinanceOption::onlyTrashed()->whereKey($request->id)->exists(), fn ($q) => $q->withTrashed())
                ->where('finance_option_id', $request->id)
                ->get();

            return response()->json(['status' => 200, 'terms' => $terms]);
        } catch (\Throwable $th) {
            return $this->ajaxError($th);
        }
    }

    public function getFinanceOptionById(Request $request)
    {
        try {
            $financeOptions = FinanceOption::withTrashed()->where('id', $request->id)->first();
            if (empty($financeOptions)) {
                return response()->json(['status' => 404, 'message' => 'Finance option not found.'], 404);
            }

            return response()->json(['status' => 200, 'finance_options' => $financeOptions]);
        } catch (\Throwable $th) {
            return $this->ajaxError($th);
        }
    }

    public function getLoanAprs(Request $request)
    {
        try {
            $aprs = LoanApr::query()
                ->when(FinanceOption::onlyTrashed()->whereKey($request->finance_option_id)->exists(), fn ($q) => $q->withTrashed())
                ->where('loan_term_id', $request->id)
                ->where('finance_option_id', $request->finance_option_id)
                ->get();

            return response()->json(['status' => 200, 'aprs' => $aprs]);
        } catch (\Throwable $th) {
            return $this->ajaxError($th);
        }
    }

    public function getDealerFee(Request $request)
    {
        try {
            // Includes the APRs deleted together with their finance option.
            $dealer_fee = LoanApr::withTrashed()
                ->where('id', $request->id)
                ->where(fn ($q) => $q->whereNull('loan_aprs.deleted_at')
                    ->orWhereIn('loan_aprs.finance_option_id', FinanceOption::onlyTrashed()->select('id')))
                ->first('dealer_fee');
            if (empty($dealer_fee)) {
                return response()->json(['status' => 404, 'message' => 'Dealer fee not found.'], 404);
            }

            return response()->json(['status' => 200, 'dealerfee' => $dealer_fee->dealer_fee]);
        } catch (\Throwable $th) {
            return $this->ajaxError($th);
        }
    }

    public function getRedlineCost(Request $request)
    {
        try {
            // $cost = InverterTypeRate::where("inverter_type_id", $request->inverterType)->where("panels_qty", $request->qty)->first("redline_cost");
            $cost = InverterTypeRate::where('inverter_type_id', $request->inverterType)->first('base_cost');
            $modules = ModuleType::where('inverter_type_id', $request->inverterType)->get();
            if (empty($cost)) {
                return response()->json(['status' => 404, 'message' => 'Redline cost not found for this inverter type.'], 404);
            }

            return response()->json(['status' => 200, 'redlinecost' => $cost->base_cost, 'modules' => $modules]);
        } catch (\Throwable $th) {
            return $this->ajaxError($th);
        }
    }

    public function getSubAdders(Request $request)
    {
        try {
            $subadders = AdderSubType::where('adder_type_id', $request->id)->get();

            return response()->json(['status' => 200, 'subadders' => $subadders]);
        } catch (\Throwable $th) {
            return $this->ajaxError($th);
        }
    }

    public function getAdderDetails(Request $request)
    {
        try {
            $adders = Adder::where('adder_type_id', $request->adder)
                //  ->where("adder_sub_type_id", $request->subadder)
                ->first();
            if (empty($adders)) {
                return response()->json(['status' => 404, 'message' => 'Adder details not found.'], 404);
            }

            return response()->json(['status' => 200, 'adders' => $adders]);
        } catch (\Throwable $th) {
            return $this->ajaxError($th);
        }
    }

    public function getModulTypevalue(Request $request)
    {
        try {
            $types = ModuleType::where('id', $request->id)->where('inverter_type_id', $request->inverterTypeId)->first();
            if (empty($types)) {
                return response()->json(['status' => 404, 'message' => 'Module type not found for this inverter type.'], 404);
            }

            return response()->json(['status' => 200, 'types' => $types]);
        } catch (\Throwable $th) {
            return $this->ajaxError($th);
        }
    }

    public function getSalesPartnerUsers(Request $request)
    {
        try {
            $users = User::where('sales_partner_id', $request->id)->where('user_type_id', 3)->get();

            return response()->json(['status' => 200, 'users' => $users]);
        } catch (\Throwable $th) {
            return $this->ajaxError($th);
        }
    }

    public function getSubContractorUsers(Request $request)
    {
        try {
            $users = User::where('sales_partner_id', $request->id)->where('user_type_id', 4)->get();

            return response()->json(['status' => 200, 'users' => $users]);
        } catch (\Throwable $th) {
            return $this->ajaxError($th);
        }
    }

    public function sendEmail(Request $request)
    {
        try {
            $validated = $request->validate([
                'project_id' => ['required', 'exists:projects,id'],
                'department_id' => ['required', 'exists:departments,id'],
                'customer_id' => ['required', 'exists:customers,id'],
                'subject' => ['required', 'string', 'max:255'],
                'content' => ['required', 'string'],
                'ccEmails' => ['nullable', 'string'],
                'images' => ['nullable', 'array'],
                'images.*' => ['file', 'max:10240'],
            ]);

            $project = Project::with(['customer', 'salesPartnerUser'])
                ->where('id', $validated['project_id'])
                ->where('customer_id', $validated['customer_id'])
                ->firstOrFail();

            if (empty($project->customer?->email)) {
                return response()->json(['status' => 422, 'message' => 'Customer email is missing.'], 422);
            }

            $attachments = [];
            $ccEmails = [];
            $subject = $validated['subject'];
            if (! empty($project->code) && stripos($subject, $project->code) === false) {
                $subject .= ' ['.$project->code.']';
            }

            $details = [
                'subject' => $subject,
                'body' => $validated['content'],
                'project_id' => $project->id,
                'department_id' => $validated['department_id'],
                'customer_id' => $project->customer_id,
                'customer_email' => $project->customer->email,
                'user_id' => auth()->user()->id,
                'message_id' => $this->makeProjectMessageId($project),
            ];

            if (! empty($validated['ccEmails'])) {
                $ccEmails = array_filter($this->handleCommaSeparatedValues($validated['ccEmails']));
            }

            foreach ($ccEmails as $email) {
                if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    return response()->json(['status' => 422, 'message' => "Invalid CC email: {$email}"], 422);
                }
            }

            if (! empty($project->salesPartnerUser?->email)) {
                $ccEmails[] = $project->salesPartnerUser->email;
            }

            $ccEmails = array_values(array_unique($ccEmails));

            if ($request->hasFile('images')) {
                foreach ($request->file('images') as $file) {
                    $savedFile = $this->uploads($file, 'emails/');
                    array_push($attachments, $savedFile['fileName']);
                }
            }

            SendEmailJob::dispatchSync($details, $attachments, $ccEmails);

            return response()->json(['status' => 200, 'message' => 'Email has been sent', 'ccEmails' => $ccEmails]);
        } catch (ValidationException $th) {
            return response()->json([
                'status' => 422,
                'message' => $th->validator->errors()->first(),
                'errors' => $th->errors(),
            ], 422);
        } catch (\Throwable $th) {
            return response()->json(['status' => 500, 'message' => 'Error : '.$th->getMessage()]);
        }
    }

    public function handleCommaSeparatedValues($input)
    {
        // Check if the input contains a comma
        if (strpos($input, ',') !== false) {
            // Explode the string into an array of values
            $values = explode(',', $input);

            // Trim whitespace around each value
            $values = array_map('trim', $values);
        } else {
            // If no comma, treat it as a normal string
            $values = [$input];
        }

        return $values;
    }

    private function makeProjectMessageId(Project $project): string
    {
        $host = parse_url(config('app.url'), PHP_URL_HOST) ?: 'solaroperations.info';

        return 'crm-project-'.$project->id.'-'.Str::uuid().'@'.$host;
    }
}
