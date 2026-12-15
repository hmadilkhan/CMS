<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ReturnsToOperationsConsole;
use App\Models\AccountTransaction;
use App\Models\Adder;
use App\Models\AdderSubType;
use App\Models\AdderType;
use App\Models\Call;
use App\Models\CallScript;
use App\Models\Department;
use App\Models\EmailScript;
use App\Models\EmailType;
use App\Models\FinanceMilestoneEmailRecipient;
use App\Models\FinanceMilestoneSetting;
use App\Models\FinanceOption;
use App\Models\InverterTypeRate;
use App\Models\LoanApr;
use App\Models\LoanTerm;
use App\Models\NotificationTemplate;
use App\Models\Payee;
use App\Models\SalesPartner;
use App\Models\SubContractor;
use App\Models\SubDepartment;
use App\Models\User;
use App\Models\UtilityCompany;
use App\Services\FinanceMilestoneCatchUp;
use App\Services\FinanceMilestoneService;
use App\Services\NotificationTemplateService;
use App\Services\Operations\AddersPanel;
use App\Services\Operations\AdderTypesPanel;
use App\Services\Operations\CallScriptsPanel;
use App\Services\Operations\CallTypesPanel;
use App\Services\Operations\DealerFeePanel;
use App\Services\Operations\DepartmentsPanel;
use App\Services\Operations\EmailScriptsPanel;
use App\Services\Operations\EmailTypesPanel;
use App\Services\Operations\FinanceOptionsPanel;
use App\Services\Operations\InverterBaseCostPanel;
use App\Services\Operations\LoanTermsPanel;
use App\Services\Operations\SalesPartnersPanel;
use App\Services\Operations\SubContractorsPanel;
use App\Services\Operations\SubDepartmentsPanel;
use App\Services\Operations\UtilityCompanyPanel;
use App\Traits\MediaTrait;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class OperationController extends Controller
{
    use MediaTrait;
    use ReturnsToOperationsConsole;
    public function changeRedlineCostView(Request $request)
    {
        return view("operations.redline.redlinecostchange", app(InverterBaseCostPanel::class)->data($request));
    }

    public function getRedlineCostByInverter(Request $request)
    {
        if ($request->inverter_type_id != "") {
            $inverters = InverterTypeRate::with("inverter")->where("inverter_type_id", $request->inverter_type_id)->get();
            return response()->json(["redlinecostlist" => $inverters]);
        }
    }

    public function redlineUpdate(Request $request)
    {
        $validated = $this->validateRedline($request, $request->id);

        try {
            $inverterTypeRate = InverterTypeRate::findOrFail($validated["id"]);
            $inverterTypeRate->inverter_type_id = $validated["inverter_type_id"];
            $inverterTypeRate->base_cost = $validated["base_cost"];
            $inverterTypeRate->internal_base_cost = $validated["internal_base_cost"];
            $inverterTypeRate->internal_labor_cost = $validated["internal_labor_cost"];
            $inverterTypeRate->save();
            return $this->backToOperations($request, "view-redline-cost");
        } catch (\Throwable $th) {
            return $this->backToOperations($request, "view-redline-cost")->with('error', $th->getMessage());
        }
    }

    public function redlineStore(Request $request)
    {
        $validated = $this->validateRedline($request);

        try {
            InverterTypeRate::create([
                "inverter_type_id" => $validated["inverter_type_id"],
                "base_cost" => $validated["base_cost"],
                "internal_base_cost" => $validated["internal_base_cost"],
                "internal_labor_cost" => $validated["internal_labor_cost"],
            ]);
            return $this->backToOperations($request, "view-redline-cost")->with("success", "Data Saved Successfully");
        } catch (\Throwable $th) {
            return $this->backToOperations($request, "view-redline-cost")->with("error", $th->getMessage());
        }
    }

    public function redlineDelete(Request $request)
    {
        $request->validate([
            "id" => ["required", "exists:inverter_type_rates,id"],
        ]);

        try {
            InverterTypeRate::where("id", $request->id)->delete();
            return response()->json(["status" => 200]);
        } catch (\Throwable $th) {
            return response()->json(["status" => 500]);
        }
    }

    public function dealerFeeView(Request $request)
    {
        return view("operations.dealerfee.index", app(DealerFeePanel::class)->data($request));
    }

    public function dealerFeeUpdate(Request $request)
    {
        $validated = $this->validateDealerFee($request, $request->id);

        try {
            $loanTerm = $this->resolveDealerFeeLoanTerm($validated["loan_term_id"], $validated["finance_option_id"]);
            if (empty($loanTerm)) {
                return $this->backToOperations($request, "view-dealer-fee")->with("error", "Selected finance option does not have this loan term.");
            }

            if ($this->dealerFeeExists($loanTerm->id, $validated["finance_option_id"], $validated["id"])) {
                return $this->backToOperations($request, "view-dealer-fee")->with("error", "Loan term already exists. Please update");
            }

            $loanApr = LoanApr::findOrFail($validated["id"]);
            $loanApr->loan_term_id = $loanTerm->id;
            $loanApr->finance_option_id = $validated["finance_option_id"];
            $loanApr->apr = $validated["apr"];
            $loanApr->dealer_fee = $validated["dealer_fee"];
            $loanApr->save();
            return $this->backToOperations($request, "view-dealer-fee");
        } catch (\Throwable $th) {
            return $this->backToOperations($request, "view-dealer-fee")->with('error', $th->getMessage());
        }
    }

    public function dealerFeeStore(Request $request)
    {
        $validated = $this->validateDealerFee($request);

        try {
            $loanTerm = $this->resolveDealerFeeLoanTerm($validated["loan_term_id"], $validated["finance_option_id"]);
            if (empty($loanTerm)) {
                return $this->backToOperations($request, "view-dealer-fee")->with("error", "Selected finance option does not have this loan term.");
            }

            if ($this->dealerFeeExists($loanTerm->id, $validated["finance_option_id"])) {
                return $this->backToOperations($request, "view-dealer-fee")->with("error", "Loan term already exists. Please update");
            }

            LoanApr::create([
                "loan_term_id" => $loanTerm->id,
                "finance_option_id" => $validated["finance_option_id"],
                "apr" => $validated["apr"],
                "dealer_fee" => $validated["dealer_fee"],
            ]);
            return $this->backToOperations($request, "view-dealer-fee")->with("success", "Data Saved Successfully");
        } catch (\Throwable $th) {
            return $this->backToOperations($request, "view-dealer-fee")->with("error", $th->getMessage());
        }
    }

    public function dealerFeeDelete(Request $request)
    {
        $request->validate([
            "id" => ["required", "exists:loan_aprs,id"],
        ]);

        try {
            LoanApr::where("id", $request->id)->delete();
            return response()->json(["status" => 200]);
        } catch (\Throwable $th) {
            return response()->json(["status" => 500]);
        }
    }

    public function getFinanceOption(Request $request)
    {
        $validated = $request->validate([
            "id" => ["required", "exists:loan_terms,id"],
        ]);

        $year = LoanTerm::findOrFail($validated["id"]);
        $finances = FinanceOption::whereIn("id", LoanTerm::where("year", $year->year)->pluck("finance_option_id"))->get();
        return response()->json(["status" => 200, "finances" => $finances]);
    }

    public function addersView(Request $request)
    {
        return view("operations.adders.index", app(AddersPanel::class)->data($request));
    }

    public function addersStore(Request $request)
    {
        $validated = $this->validateAdder($request);

        try {
            $count = Adder::where("adder_type_id", $validated["adder_type_id"])
                ->where("adder_unit_id", $validated["adder_unit_id"])
                ->where("price", $validated["price"])
                ->count();
            if ($count == 0) {
                Adder::create([
                    "adder_type_id" => $validated["adder_type_id"],
                    "adder_unit_id" => $validated["adder_unit_id"],
                    "price" => $validated["price"],
                ]);
                return $this->backToOperations($request, "view-adders")->with("success", "Data Saved Successfully");
            } else {
                return $this->backToOperations($request, "view-adders")->with("error", "Data already exists");
            }
        } catch (\Throwable $th) {
            return $this->backToOperations($request, "view-adders")->with("error", $th->getMessage());
        }
    }

    public function addersUpdate(Request $request)
    {
        $validated = $this->validateAdder($request, $request->id);

        try {
            $count = Adder::where("adder_type_id", $validated["adder_type_id"])
                ->where("adder_unit_id", $validated["adder_unit_id"])
                ->where("price", $validated["price"])
                ->where("id", "!=", $validated["id"])
                ->count();
            if ($count > 0) {
                return $this->backToOperations($request, "view-adders")->with("error", "Data already exists");
            }

            $adder = Adder::findOrFail($validated["id"]);
            $adder->adder_type_id = $validated["adder_type_id"];
            $adder->adder_unit_id = $validated["adder_unit_id"];
            $adder->price = $validated["price"];
            $adder->save();
            return $this->backToOperations($request, "view-adders");
        } catch (\Throwable $th) {
            return $this->backToOperations($request, "view-adders")->with('error', $th->getMessage());
        }
    }

    public function addersDelete(Request $request)
    {
        $request->validate([
            "id" => ["required", "exists:adders,id"],
        ]);

        try {
            Adder::where("id", $request->id)->delete();
            return response()->json(["status" => 200]);
        } catch (\Throwable $th) {
            return response()->json(["status" => 500]);
        }
    }

    public function financeOptionView(Request $request)
    {
        return view("operations.finance-options.index", app(FinanceOptionsPanel::class)->data($request));
    }

    public function financeOptionStore(Request $request)
    {
        $validated = $this->validateFinanceOption($request);

        try {
            DB::transaction(function () use ($request, $validated) {
                $finance = FinanceOption::create([
                    "name" => $validated["name"],
                    "loan_id" => $validated["loan_id"],
                    "production_requirements" => $validated["production_requirements"],
                    "positive_variance" => ($validated["production_requirements"] == 0 ? 0 : $validated["positive_variance"]),
                    "negative_variance" => ($validated["production_requirements"] == 0 ? 0 : $validated["negative_variance"]),
                    "dealer_fee" => $validated["dealer_fee"],
                    "pto_restriction" => $validated["pto_restriction"],
                    "no_of_days" => ($validated["pto_restriction"] == 0 ? 0 : $validated["no_of_days"]),
                    "holdback" => $validated["holdback"],
                    "dollar_watt_value" => ($validated["holdback"] == 0 ? 0 : $validated["dollar_watt_value"]),
                    "milestone_enabled" => $validated["milestone_enabled"],
                    "uses_tpo_split" => $validated["uses_tpo_split"] ?? 0,
                    "dealer_fee_base" => $validated["dealer_fee_base"] ?? "contract_amount",
                    "show_in_zones" => $validated["show_in_zones"] ?? 1,
                ]);
                // The editor's rows when it sent them; otherwise the standard
                // four, so turning milestones on later has a schedule to edit.
                if ($this->milestonesSubmitted($request)) {
                    app(FinanceMilestoneService::class)->syncMilestones($finance, $validated["milestones"] ?? []);
                } else {
                    app(FinanceMilestoneService::class)->seedDefaultMilestones($finance);
                }
                LoanTerm::create([
                    "finance_option_id" => $finance->id,
                    "year" => '10 Years',
                ]);
                LoanTerm::create([
                    "finance_option_id" => $finance->id,
                    "year" => '25 Years',
                ]);
            });

            return $this->backToOperations($request, "finance.option.types")->with("success", "Data Saved Successfully");
        } catch (\Throwable $th) {
            return $this->backToOperations($request, "finance.option.types")->with("error", $th->getMessage());
        }
    }

    public function financeOptionUpdate(Request $request)
    {
        $validated = $this->validateFinanceOption($request, $request->id);

        try {
            $adder = FinanceOption::findOrFail($validated["id"]);
            $adder->name = $validated["name"];
            $adder->loan_id = $validated["loan_id"];
            $adder->production_requirements = $validated["production_requirements"];
            $adder->positive_variance = ($validated["production_requirements"] == 0 ? 0 : $validated["positive_variance"]);
            $adder->negative_variance = ($validated["production_requirements"] == 0 ? 0 : $validated["negative_variance"]);
            $adder->dealer_fee = $validated["dealer_fee"];
            $adder->pto_restriction = $validated["pto_restriction"];
            $adder->no_of_days = ($validated["pto_restriction"] == 0 ? 0 : $validated["no_of_days"]);
            $adder->holdback = $validated["holdback"];
            $adder->dollar_watt_value = ($validated["holdback"] == 0 ? 0 : $validated["dollar_watt_value"]);
            $adder->milestone_enabled = $validated["milestone_enabled"];
            // Absent (a sender without the dropdown) = leave it as it was.
            if (array_key_exists("uses_tpo_split", $validated)) {
                $adder->uses_tpo_split = $validated["uses_tpo_split"];
            }
            if (array_key_exists("dealer_fee_base", $validated)) {
                $adder->dealer_fee_base = $validated["dealer_fee_base"];
            }
            if (array_key_exists("show_in_zones", $validated)) {
                $adder->show_in_zones = $validated["show_in_zones"];
            }
            $changed = DB::transaction(function () use ($request, $validated, $adder) {
                $adder->save();
                // Rows are only rewritten while milestones are on: switched
                // off, the editor is hidden and its rows are left as they were.
                if ($this->milestonesSubmitted($request)) {
                    return app(FinanceMilestoneService::class)->syncMilestones($adder, $validated["milestones"] ?? []);
                }

                return [];
            });

            // A new row, or one switched on or given another trigger, never
            // reaches projects that already passed its trigger - say so, or
            // their emails go missing without a word (Dec 2026).
            $missing = app(FinanceMilestoneCatchUp::class)->projectsMissing($adder, $changed);
            if ($missing > 0) {
                return $this->backToOperations($request, "finance.option.types")->with("warning",
                    "Saved. Existing projects do not get new or changed milestone rows by themselves: {$missing} "
                    .($missing === 1 ? "project" : "projects")." on {$adder->name} "
                    .($missing === 1 ? "is" : "are")." missing them, so their transactions and emails will not happen. "
                    ."Ask your CRM developer to run the milestone catch-up for this finance option.");
            }

            return $this->backToOperations($request, "finance.option.types");
        } catch (\Throwable $th) {
            return $this->backToOperations($request, "finance.option.types")->with('error', $th->getMessage());
        }
    }

    /**
     * Adds a payee from the milestone editor's Payee dropdown and returns it,
     * so the editor can offer it at once. An existing name returns that payee.
     */
    public function financeMilestonePayeeStore(Request $request)
    {
        $validated = $request->validate([
            "label" => ["required", "string", "max:100", "regex:/[\pL\pN]/u"],
        ], [
            "label.regex" => "The payee name needs at least one letter or number.",
        ]);

        $payee = Payee::findOrCreateByLabel($validated["label"]);

        return response()->json([
            "key" => $payee->key,
            "label" => $payee->label,
            "created" => $payee->wasRecentlyCreated,
        ]);
    }

    public function financeMilestoneRecipientStore(Request $request)
    {
        $validated = $request->validate([
            "email" => ["required", "email", "max:255"],
            "mode" => ["required", Rule::in([FinanceMilestoneService::MODE_TEST, FinanceMilestoneService::MODE_PRODUCTION])],
            "is_active" => ["nullable", Rule::in([0, 1])],
        ]);

        FinanceMilestoneEmailRecipient::create([
            "email" => $validated["email"],
            "mode" => $validated["mode"],
            "is_active" => $request->boolean("is_active", true),
        ]);

        return $this->backToOperations($request, "finance.option.types")->with("success", "Milestone recipient added successfully");
    }

    public function financeMilestoneRecipientUpdate(Request $request)
    {
        $validated = $request->validate([
            "id" => ["required", "exists:finance_milestone_email_recipients,id"],
            "email" => ["required", "email", "max:255"],
            "mode" => ["required", Rule::in([FinanceMilestoneService::MODE_TEST, FinanceMilestoneService::MODE_PRODUCTION])],
            "is_active" => ["nullable", Rule::in([0, 1])],
        ]);

        FinanceMilestoneEmailRecipient::where("id", $validated["id"])->update([
            "email" => $validated["email"],
            "mode" => $validated["mode"],
            "is_active" => $request->boolean("is_active"),
        ]);

        return $this->backToOperations($request, "finance.option.types")->with("success", "Milestone recipient updated successfully");
    }

    public function financeMilestoneRecipientDelete(Request $request)
    {
        $request->validate([
            "id" => ["required", "exists:finance_milestone_email_recipients,id"],
        ]);

        FinanceMilestoneEmailRecipient::where("id", $request->id)->delete();

        return response()->json(["status" => 200]);
    }

    public function financeMilestoneEmailModeUpdate(Request $request)
    {
        $validated = $request->validate([
            "email_mode" => ["required", Rule::in([FinanceMilestoneService::MODE_TEST, FinanceMilestoneService::MODE_PRODUCTION])],
        ]);

        FinanceMilestoneSetting::updateOrCreate(
            ["key" => "email_mode"],
            ["value" => $validated["email_mode"]]
        );

        return $this->backToOperations($request, "finance.option.types")->with("success", "Milestone email mode updated successfully");
    }

    public function financeOptionDelete(Request $request)
    {
        $request->validate([
            "id" => ["required", "exists:finance_options,id"],
        ]);

        try {
            DB::beginTransaction();
            LoanApr::where("finance_option_id", $request->id)->delete();
            LoanTerm::where("finance_option_id", $request->id)->delete();
            FinanceOption::where("id", $request->id)->delete();
            DB::commit();
            return response()->json(["status" => 200]);
        } catch (\Throwable $th) {
            DB::rollBack();
            return response()->json(["status" => 500]);
        }
    }

    public function addersTypeView(Request $request)
    {
        return view("operations.adder-type.index", app(AdderTypesPanel::class)->data($request));
    }

    public function addersTypeStore(Request $request)
    {
        $validated = $request->validate([
            "name" => ["required", "string", "max:255", Rule::unique("adder_types", "name")->whereNull("deleted_at")],
            "tag" => ["nullable", "string", "max:255"],
        ]);

        try {
            AdderType::create([
                "name" => $validated["name"],
                "tag" => $validated["tag"] ?? null,
            ]);
            return $this->backToOperations($request, "view.adder.types")->with("success", "Data Saved Successfully");
        } catch (\Throwable $th) {
            return $this->backToOperations($request, "view.adder.types")->with("error", $th->getMessage());
        }
    }

    public function addersTypeUpdate(Request $request)
    {
        $validated = $request->validate([
            "id" => ["required", "exists:adder_types,id"],
            "name" => ["required", "string", "max:255", Rule::unique("adder_types", "name")->ignore($request->id)->whereNull("deleted_at")],
            "tag" => ["nullable", "string", "max:255"],
        ]);

        try {
            $adder = AdderType::findOrFail($validated["id"]);
            $adder->name = $validated["name"];
            $adder->tag = $validated["tag"] ?? null;
            $adder->save();
            return $this->backToOperations($request, "view.adder.types");
        } catch (\Throwable $th) {
            return $this->backToOperations($request, "view.adder.types")->with('error', $th->getMessage());
        }
    }

    public function addersTypeDelete(Request $request)
    {
        $request->validate([
            "id" => ["required", "exists:adder_types,id"],
        ]);

        try {
            DB::beginTransaction();
            AdderType::where("id", $request->id)->delete();
            Adder::where("adder_type_id", $request->id)->delete();
            DB::commit();
            return response()->json(["status" => 200, "message" => "Adder Type deleted successfully"]);
        } catch (\Throwable $th) {
            DB::rollBack();
            return response()->json(["status" => 500, "message" => $th->getMessage()]);
        }
    }

    public function getSubTypes(Request $request)
    {
        $validated = $request->validate([
            "id" => ["required", "exists:adder_types,id"],
        ]);

        $subtypes = AdderSubType::where("adder_type_id", $validated["id"])->get();
        return response()->json(["status" => 200, "subtypes" => $subtypes]);
    }

    public function salesPartnerView(Request $request)
    {
        return view("operations.sales-partner.index", app(SalesPartnersPanel::class)->data($request));
    }

    public function salesPartnerStore(Request $request)
    {
        $validated = $this->validatePartner($request, SalesPartner::class);

        try {
            $result = $this->uploads($request->file, 'salespartners/', "");
            SalesPartner::create([
                "name" => $validated["name"],
                'image' => (!empty($result) ? $result["fileName"] : ""),
                "email" => $validated["email"] ?? null,
                "phone" => $validated["phone"] ?? null,
            ]);
            return $this->backToOperations($request, "sales.partner.types")->with("success", "Data Saved Successfully");
        } catch (\Throwable $th) {
            return $this->backToOperations($request, "sales.partner.types")->with("error", $th->getMessage());
        }
    }

    public function salesPartnerUpdate(Request $request)
    {
        $validated = $this->validatePartner($request, SalesPartner::class, $request->id);

        try {
            $result = $this->uploads($request->file, 'salespartners/', $request->previous_logo);
            $salesPartner = SalesPartner::findOrFail($validated["id"]);
            $salesPartner->name = $validated["name"];
            $salesPartner->email = $validated["email"] ?? null;
            $salesPartner->phone = $validated["phone"] ?? null;
            $salesPartner->image = (!empty($result) ? $result["fileName"] : ($validated["previous_logo"] ?? ""));
            $salesPartner->save();
            return $this->backToOperations($request, "sales.partner.types");
        } catch (\Throwable $th) {
            return $this->backToOperations($request, "sales.partner.types")->with('error', $th->getMessage());
        }
    }

    public function salesPartnerDelete(Request $request)
    {
        $request->validate([
            "id" => ["required", "exists:sales_partners,id"],
        ]);

        try {
            SalesPartner::where("id", $request->id)->delete();
            return response()->json(["status" => 200]);
        } catch (\Throwable $th) {
            return response()->json(["status" => 500]);
        }
    }

    public function salesPartnerOverwriteCost(Request $request)
    {
        $request->validate([
            "id" => ["required", "exists:users,id"],
        ]);

        $overwrites = [];
        try {

            $salesPartnerUser = User::where("id", $request->id)->first();

            if (!empty($salesPartnerUser)) {
                $overwrites = [
                    "overwrite_base_price" => $salesPartnerUser->overwrite_base_price,
                    "overwrite_panel_price" => $salesPartnerUser->overwrite_panel_price,
                ];
            }
            return response()->json(["overwrites" => $overwrites, "status" => 200]);
        } catch (\Throwable $th) {
            return response()->json(["status" => 500, "error" => $th->getMessage()]);
        }
    }

    /************************************CALL SCRIPTS STARTS **************************************************************/

    public function callTypeList(Request $request)
    {
        return view("operations.call-types.index", app(CallTypesPanel::class)->data($request));
    }

    public function callTypeStore(Request $request)
    {
        $validated = $request->validate([
            "name" => ["required", "string", "max:255", Rule::unique("calls", "name")->whereNull("deleted_at")],
        ], [
            "name.unique" => "The record already exists.",
        ]);

        try {
            Call::create([
                "name" => $validated["name"],
            ]);

            return $this->backToOperations($request, "call.types.list")->with("success", "Data Saved Successfully");
        } catch (\Throwable $th) {
            return $this->backToOperations($request, "call.types.list")->with("error", $th->getMessage());
        }
    }

    public function callTypeUpdate(Request $request)
    {
        $validated = $request->validate([
            "id" => ["required", "exists:calls,id"],
            "name" => ["required", "string", "max:255", Rule::unique("calls", "name")->ignore($request->id)->whereNull("deleted_at")],
        ], [
            "name.unique" => "The record already exists.",
        ]);

        try {
            $callType = Call::findOrFail($validated["id"]);
            $callType->name = $validated["name"];
            $callType->save();

            return $this->backToOperations($request, "call.types.list")->with("success", "Data Updated Successfully");
        } catch (\Throwable $th) {
            return $this->backToOperations($request, "call.types.list")->with("error", $th->getMessage());
        }
    }

    public function callTypeDelete(Request $request)
    {
        $request->validate([
            "id" => ["required", "exists:calls,id"],
        ]);

        try {
            Call::where("id", $request->id)->delete();
            return response()->json(["status" => 200, "message" => "Call Type deleted successfully"]);
        } catch (\Throwable $th) {
            return response()->json(["status" => 500, "message" => $th->getMessage()]);
        }
    }

    public function callScriptList(Request $request)
    {
        return view("operations.call-scripts.index", app(CallScriptsPanel::class)->data($request));
    }

    public function callScriptStore(Request $request)
    {
        $validated = $this->validateCallScript($request);

        try {
            $count = CallScript::where("call_id", $validated["call"])
                ->where("department_id", $validated["department"])
                ->count();
            if ($count == 0) {
                CallScript::create([
                    "call_id" => $validated["call"],
                    "department_id" => $validated["department"],
                    "extra_filter" => $validated["extra"] ?? null,
                    "script" => $validated["script"],
                ]);
                return $this->backToOperations($request, "call.scripts.list")->with("success", "Data Saved Successfully");
            } else {
                return $this->backToOperations($request, "call.scripts.list")->with("error", "Data already exists");
            }
        } catch (\Throwable $th) {
            return $this->backToOperations($request, "call.scripts.list")->with("error", $th->getMessage());
        }
    }

    public function callScriptUpdate(Request $request)
    {
        $validated = $this->validateCallScript($request, $request->id);

        try {
            $count = CallScript::where("call_id", $validated["call"])
                ->where("department_id", $validated["department"])
                ->where("id", "!=", $validated["id"])
                ->count();
            if ($count > 0) {
                return $this->backToOperations($request, "call.scripts.list")->with("error", "Data already exists");
            }

            $callScript = CallScript::findOrFail($validated["id"]);
            $callScript->call_id = $validated["call"];
            $callScript->department_id = $validated["department"];
            $callScript->extra_filter = $validated["extra"] ?? null;
            $callScript->script = $validated["script"];
            $callScript->save();
            return $this->backToOperations($request, "call.scripts.list");
        } catch (\Throwable $th) {
            return $this->backToOperations($request, "call.scripts.list")->with('error', $th->getMessage());
        }
    }

    public function callScriptDelete(Request $request)
    {
        $request->validate([
            "id" => ["required", "exists:call_scripts,id"],
        ]);

        try {
            CallScript::where("id", $request->id)->delete();
            return response()->json(["status" => 200]);
        } catch (\Throwable $th) {
            return response()->json(["status" => 500]);
        }
    }

    /************************************ CALL SCRIPTS ENDS **************************************************************/

    /************************************ EMAIL SCRIPTS STARTS **************************************************************/

    public function emailTypeList(Request $request)
    {
        return view("operations.email-types.index", app(EmailTypesPanel::class)->data($request));
    }

    public function emailTypeStore(Request $request)
    {
        $validated = $request->validate([
            "name" => ["required", "string", "max:255", Rule::unique("email_types", "name")],
        ], [
            "name.unique" => "The record already exists.",
        ]);

        try {
            EmailType::create([
                "name" => $validated["name"],
            ]);

            return $this->backToOperations($request, "email.types.list")->with("success", "Data Saved Successfully");
        } catch (\Throwable $th) {
            return $this->backToOperations($request, "email.types.list")->with("error", $th->getMessage());
        }
    }

    public function emailTypeUpdate(Request $request)
    {
        $validated = $request->validate([
            "id" => ["required", "exists:email_types,id"],
            "name" => ["required", "string", "max:255", Rule::unique("email_types", "name")->ignore($request->id)],
        ], [
            "name.unique" => "The record already exists.",
        ]);

        try {
            $emailType = EmailType::findOrFail($validated["id"]);
            $emailType->name = $validated["name"];
            $emailType->save();

            return $this->backToOperations($request, "email.types.list")->with("success", "Data Updated Successfully");
        } catch (\Throwable $th) {
            return $this->backToOperations($request, "email.types.list")->with("error", $th->getMessage());
        }
    }

    public function emailTypeDelete(Request $request)
    {
        $request->validate([
            "id" => ["required", "exists:email_types,id"],
        ]);

        try {
            EmailType::where("id", $request->id)->delete();
            return response()->json(["status" => 200, "message" => "Email Type deleted successfully"]);
        } catch (\Throwable $th) {
            return response()->json(["status" => 500, "message" => $th->getMessage()]);
        }
    }

    public function emailScriptList(Request $request)
    {
        return view("operations.email-scripts.index", app(EmailScriptsPanel::class)->data($request));
    }

    /**
     * Save an admin edit of one system email template. Templates are declared
     * in config/notification_templates.php; only the subject and body are
     * editable, and only with placeholders that template actually supplies.
     */
    public function notificationTemplateUpdate(Request $request)
    {
        $service = app(NotificationTemplateService::class);

        $validated = $request->validate([
            "key" => ["required", "string"],
            "subject" => ["required", "string", "max:255"],
            "body" => ["required", "string"],
        ]);

        if (!$service->find($validated["key"])) {
            return $this->backToOperations($request, "email.scripts.list", ["tab" => "templates"])->with("error", "Unknown email template.");
        }

        $unknown = $service->unknownPlaceholders($validated["key"], $validated["subject"], $validated["body"]);

        if (!empty($unknown)) {
            return $this->backToOperations($request, "email.scripts.list", ["template" => $validated["key"]])
                ->withInput()
                ->with("error", "Unknown placeholder: {" . implode("}, {", $unknown) . "}. Use only the tags listed under the editor.");
        }

        try {
            NotificationTemplate::updateOrCreate(
                ["key" => $validated["key"]],
                [
                    "subject" => $validated["subject"],
                    "body" => $validated["body"],
                    "is_active" => $request->boolean("is_active", true),
                    "updated_by" => auth()->id(),
                ]
            );

            return $this->backToOperations($request, "email.scripts.list", ["tab" => "templates"])->with("success", "Email template saved successfully");
        } catch (\Throwable $th) {
            return $this->backToOperations($request, "email.scripts.list")->with("error", $th->getMessage());
        }
    }

    /**
     * Drop the admin edit so the template falls back to the shipped default.
     */
    public function notificationTemplateReset(Request $request)
    {
        try {
            NotificationTemplate::where("key", $request->key)->forceDelete();

            return $this->backToOperations($request, "email.scripts.list", ["tab" => "templates"])->with("success", "Template reset to the default content");
        } catch (\Throwable $th) {
            return $this->backToOperations($request, "email.scripts.list")->with("error", $th->getMessage());
        }
    }

    public function emailScriptStore(Request $request)
    {
        $validated = $this->validateEmailScript($request);

        try {
            $count = EmailScript::where("email_type_id", $validated["email_type_id"])
                ->where("department_id", $validated["department"])
                ->count();
            if ($count == 0) {
                EmailScript::create([
                    "email_type_id" => $validated["email_type_id"],
                    "department_id" => $validated["department"],
                    "extra_filter" => $validated["extra"] ?? null,
                    "script" => $validated["script"],
                ]);
                return $this->backToOperations($request, "email.scripts.list")->with("success", "Data Saved Successfully");
            } else {
                return $this->backToOperations($request, "email.scripts.list")->with("error", "Data already exists");
            }
        } catch (\Throwable $th) {
            return $this->backToOperations($request, "email.scripts.list")->with("error", $th->getMessage());
        }
    }

    public function emailScriptUpdate(Request $request)
    {
        $validated = $this->validateEmailScript($request, $request->id);

        try {
            $count = EmailScript::where("email_type_id", $validated["email_type_id"])
                ->where("department_id", $validated["department"])
                ->where("id", "!=", $validated["id"])
                ->count();
            if ($count > 0) {
                return $this->backToOperations($request, "email.scripts.list")->with("error", "Data already exists");
            }

            $emailScript = EmailScript::findOrFail($validated["id"]);
            $emailScript->email_type_id = $validated["email_type_id"];
            $emailScript->department_id = $validated["department"];
            $emailScript->extra_filter = $validated["extra"] ?? null;
            $emailScript->script = $validated["script"];
            $emailScript->save();
            return $this->backToOperations($request, "email.scripts.list");
        } catch (\Throwable $th) {
            return $this->backToOperations($request, "email.scripts.list")->with('error', $th->getMessage());
        }
    }

    public function emailScriptDelete(Request $request)
    {
        $request->validate([
            "id" => ["required", "exists:email_scripts,id"],
        ]);

        try {
            EmailScript::where("id", $request->id)->delete();
            return response()->json(["status" => 200]);
        } catch (\Throwable $th) {
            return response()->json(["status" => 500]);
        }
    }

    /************************************ EMAIL SCRIPTS ENDS **************************************************************/

    public function loanTermView(Request $request)
    {
        return view("operations.loan-term.index", app(LoanTermsPanel::class)->data($request));
    }

    public function loanTermStore(Request $request)
    {
        $validated = $this->validateLoanTerm($request);

        try {
            LoanTerm::create([
                "finance_option_id" => $validated["finance_option_id"],
                "year" => $validated["year"],
            ]);
            return $this->backToOperations($request, "loan.term")->with("success", "Data Saved Successfully");
        } catch (\Throwable $th) {

            return $this->backToOperations($request, "loan.term")->with("error", $th->getMessage());
        }
    }

    public function loanTermUpdate(Request $request)
    {
        $validated = $this->validateLoanTerm($request, $request->id);

        try {
            $loanTerm = LoanTerm::findOrFail($validated["id"]);
            $loanTerm->finance_option_id = $validated["finance_option_id"];
            $loanTerm->year = $validated["year"];
            $loanTerm->save();
            return $this->backToOperations($request, "loan.term");
        } catch (\Throwable $th) {
            return $this->backToOperations($request, "loan.term")->with('error', $th->getMessage());
        }
    }

    public function loanTermDelete(Request $request)
    {
        $request->validate([
            "id" => ["required", "exists:loan_terms,id"],
        ]);

        try {
            DB::beginTransaction();
            LoanApr::where("loan_term_id", $request->id)->delete();
            LoanTerm::where("id", $request->id)->delete();
            DB::commit();
            return response()->json(["status" => 200]);
        } catch (\Throwable $th) {
            DB::rollBack();
            return response()->json(["status" => 500]);
        }
    }

    public function utilityCompanyView(Request $request)
    {
        return view("operations.utility-company.index", app(UtilityCompanyPanel::class)->data($request));
    }

    public function utilityCompanyStore(Request $request)
    {
        $validated = $request->validate([
            "name" => ["required", "string", "max:255", Rule::unique("utility_companies", "name")->whereNull("deleted_at")],
        ]);

        try {
            UtilityCompany::create([
                "name" => $validated["name"],
            ]);
            return $this->backToOperations($request, "view.utility.types")->with("success", "Data Saved Successfully");
        } catch (\Throwable $th) {
            return $this->backToOperations($request, "view.utility.types")->with("error", $th->getMessage());
        }
    }

    public function utilityCompanyUpdate(Request $request)
    {
        $validated = $request->validate([
            "id" => ["required", "exists:utility_companies,id"],
            "name" => ["required", "string", "max:255", Rule::unique("utility_companies", "name")->ignore($request->id)->whereNull("deleted_at")],
        ]);

        try {
            $adder = UtilityCompany::findOrFail($validated["id"]);
            $adder->name = $validated["name"];
            $adder->save();
            return $this->backToOperations($request, "view.utility.types");
        } catch (\Throwable $th) {
            return $this->backToOperations($request, "view.utility.types")->with('error', $th->getMessage());
        }
    }

    public function utilityCompanyDelete(Request $request)
    {
        $request->validate([
            "id" => ["required", "exists:utility_companies,id"],
        ]);

        try {
            UtilityCompany::where("id", $request->id)->delete();
            return response()->json(["status" => 200]);
        } catch (\Throwable $th) {
            return response()->json(["status" => 500]);
        }
    }

    public function departmentList(Request $request)
    {
        return view("operations.departments.index", app(DepartmentsPanel::class)->data($request));
    }

    public function departmentStore(Request $request)
    {
        $validated = $request->validate([
            "name" => ["required", "string", "max:255", Rule::unique("departments", "name")->whereNull("deleted_at")],
            "document_length" => ["required", "integer", "min:0"],
            "sort_order" => ["nullable", "integer", "min:1"],
        ], [
            "name.unique" => "The record already exists.",
        ]);

        try {
            Department::create([
                "name" => $validated["name"],
                "document_length" => $validated["document_length"],
                // Left blank, a new department goes to the end of the sequence.
                "sort_order" => $validated["sort_order"] ?? Department::nextSortOrder(),
            ]);

            return $this->backToOperations($request, "departments.list")->with("success", "Data Saved Successfully");
        } catch (\Throwable $th) {
            return $this->backToOperations($request, "departments.list")->with("error", $th->getMessage());
        }
    }

    public function departmentUpdate(Request $request)
    {
        $validated = $request->validate([
            "id" => ["required", "exists:departments,id"],
            "name" => ["required", "string", "max:255", Rule::unique("departments", "name")->ignore($request->id)->whereNull("deleted_at")],
            "document_length" => ["required", "integer", "min:0"],
            "sort_order" => ["nullable", "integer", "min:1"],
        ], [
            "name.unique" => "The record already exists.",
        ]);

        try {
            $department = Department::findOrFail($validated["id"]);
            $department->name = $validated["name"];
            $department->document_length = $validated["document_length"];
            if (isset($validated["sort_order"])) {
                $department->sort_order = $validated["sort_order"];
            }
            $department->save();

            return $this->backToOperations($request, "departments.list")->with("success", "Data Updated Successfully");
        } catch (\Throwable $th) {
            return $this->backToOperations($request, "departments.list")->with("error", $th->getMessage());
        }
    }

    public function departmentDelete(Request $request)
    {
        $request->validate([
            "id" => ["required", "exists:departments,id"],
        ]);

        try {
            DB::beginTransaction();
            SubDepartment::where("department_id", $request->id)->delete();
            Department::where("id", $request->id)->delete();
            DB::commit();

            return response()->json(["status" => 200, "message" => "Department deleted successfully"]);
        } catch (\Throwable $th) {
            DB::rollBack();
            return response()->json(["status" => 500, "message" => $th->getMessage()]);
        }
    }

    public function subDepartmentList(Request $request)
    {
        return view("operations.sub-departments.index", app(SubDepartmentsPanel::class)->data($request));
    }

    public function subDepartmentStore(Request $request)
    {
        $validated = $request->validate([
            "department_id" => ["required", "exists:departments,id"],
            "name" => ["required", "string", "max:255", Rule::unique("sub_departments", "name")->where("department_id", $request->department_id)->whereNull("deleted_at")],
            "order" => ["required", "integer", "min:0"],
            "show_in_move_list" => ["nullable", "boolean"],
        ], [
            "name.unique" => "The record already exists.",
        ]);

        try {
            SubDepartment::create([
                "department_id" => $validated["department_id"],
                "name" => $validated["name"],
                "order" => $validated["order"],
                "show_in_move_list" => (bool) ($validated["show_in_move_list"] ?? false),
            ]);

            return $this->backToOperations($request, "sub.departments.list")->with("success", "Data Saved Successfully");
        } catch (\Throwable $th) {
            return $this->backToOperations($request, "sub.departments.list")->with("error", $th->getMessage());
        }
    }

    public function subDepartmentUpdate(Request $request)
    {
        $validated = $request->validate([
            "id" => ["required", "exists:sub_departments,id"],
            "department_id" => ["required", "exists:departments,id"],
            "name" => ["required", "string", "max:255", Rule::unique("sub_departments", "name")->ignore($request->id)->where("department_id", $request->department_id)->whereNull("deleted_at")],
            "order" => ["required", "integer", "min:0"],
            "show_in_move_list" => ["nullable", "boolean"],
        ], [
            "name.unique" => "The record already exists.",
        ]);

        try {
            $subDepartment = SubDepartment::findOrFail($validated["id"]);
            $subDepartment->department_id = $validated["department_id"];
            $subDepartment->name = $validated["name"];
            $subDepartment->order = $validated["order"];
            $subDepartment->show_in_move_list = (bool) ($validated["show_in_move_list"] ?? false);
            $subDepartment->save();

            return $this->backToOperations($request, "sub.departments.list")->with("success", "Data Updated Successfully");
        } catch (\Throwable $th) {
            return $this->backToOperations($request, "sub.departments.list")->with("error", $th->getMessage());
        }
    }

    public function subDepartmentDelete(Request $request)
    {
        $request->validate([
            "id" => ["required", "exists:sub_departments,id"],
        ]);

        try {
            SubDepartment::where("id", $request->id)->delete();
            return response()->json(["status" => 200, "message" => "Sub Department deleted successfully"]);
        } catch (\Throwable $th) {
            return response()->json(["status" => 500, "message" => $th->getMessage()]);
        }
    }

    public function subContractorView(Request $request)
    {
        return view("operations.sub-contractor.index", app(SubContractorsPanel::class)->data($request));
    }

    public function subContractorStore(Request $request)
    {
        $validated = $this->validatePartner($request, SubContractor::class);

        try {
            $result = $this->uploads($request->file, 'subcontractors/', "");
            SubContractor::create([
                "name" => $validated["name"],
                'image' => (!empty($result) ? $result["fileName"] : ""),
                "email" => $validated["email"] ?? null,
                "phone" => $validated["phone"] ?? null,
            ]);
            return $this->backToOperations($request, "sub.contractor")->with("success", "Data Saved Successfully");
        } catch (\Throwable $th) {
            return $this->backToOperations($request, "sub.contractor")->with("error", $th->getMessage());
        }
    }

    public function subContractorUpdate(Request $request)
    {
        $validated = $this->validatePartner($request, SubContractor::class, $request->id);

        try {
            $result = $this->uploads($request->file, 'subcontractors/', $request->previous_logo);
            $subContractor = SubContractor::findOrFail($validated["id"]);
            $subContractor->name = $validated["name"];
            $subContractor->email = $validated["email"] ?? null;
            $subContractor->phone = $validated["phone"] ?? null;
            $subContractor->image = (!empty($result) ? $result["fileName"] : ($validated["previous_logo"] ?? ""));
            $subContractor->save();
            return $this->backToOperations($request, "sub.contractor");
        } catch (\Throwable $th) {
            return $this->backToOperations($request, "sub.contractor")->with('error', $th->getMessage());
        }
    }

    public function subContractorDelete(Request $request)
    {
        $request->validate([
            "id" => ["required", "exists:sub_contractors,id"],
        ]);

        try {
            SubContractor::where("id", $request->id)->delete();
            return response()->json(["status" => 200, "message" => "Sub Contractor deleted successfully"]);
        } catch (\Throwable $th) {
            return response()->json(["status" => 500, "message" => $th->getMessage()]);
        }
    }

    private function validateRedline(Request $request, $ignoreId = null): array
    {
        $uniqueInverterType = Rule::unique("inverter_type_rates", "inverter_type_id")->whereNull("deleted_at");
        if (!empty($ignoreId)) {
            $uniqueInverterType->ignore($ignoreId);
        }

        $rules = [
            "inverter_type_id" => [
                "required",
                "exists:inverter_types,id",
                $uniqueInverterType,
            ],
            "base_cost" => ["required", "numeric", "min:0"],
            "internal_base_cost" => ["required", "numeric", "min:0"],
            "internal_labor_cost" => ["required", "numeric", "min:0"],
        ];

        if (!empty($ignoreId)) {
            $rules["id"] = ["required", "exists:inverter_type_rates,id"];
        }

        return $request->validate($rules);
    }

    private function validateDealerFee(Request $request, $ignoreId = null): array
    {
        $rules = [
            "loan_term_id" => ["required", "exists:loan_terms,id"],
            "finance_option_id" => ["required", "exists:finance_options,id"],
            "apr" => ["required", "numeric", "min:0"],
            "dealer_fee" => ["required", "numeric", "min:0"],
        ];

        if (!empty($ignoreId)) {
            $rules["id"] = ["required", "exists:loan_aprs,id"];
        }

        return $request->validate($rules);
    }

    private function resolveDealerFeeLoanTerm($loanTermId, $financeOptionId): ?LoanTerm
    {
        $selectedTerm = LoanTerm::find($loanTermId);
        if (empty($selectedTerm)) {
            return null;
        }

        return LoanTerm::where("finance_option_id", $financeOptionId)
            ->where("year", $selectedTerm->year)
            ->first();
    }

    private function dealerFeeExists($loanTermId, $financeOptionId, $ignoreId = null): bool
    {
        return LoanApr::where("loan_term_id", $loanTermId)
            ->where("finance_option_id", $financeOptionId)
            ->when($ignoreId, function ($query) use ($ignoreId) {
                $query->where("id", "!=", $ignoreId);
            })
            ->exists();
    }

    private function validateAdder(Request $request, $ignoreId = null): array
    {
        $rules = [
            "adder_type_id" => ["required", "exists:adder_types,id"],
            "adder_unit_id" => ["required", "exists:adder_units,id"],
            "price" => ["required", "numeric", "min:0"],
        ];

        if (!empty($ignoreId)) {
            $rules["id"] = ["required", "exists:adders,id"];
        }

        return $request->validate($rules);
    }

    private function validateFinanceOption(Request $request, $ignoreId = null): array
    {
        $uniqueName = Rule::unique("finance_options", "name")->whereNull("deleted_at");
        if (!empty($ignoreId)) {
            $uniqueName->ignore($ignoreId);
        }

        $rules = [
            "name" => ["required", "string", "max:255", $uniqueName],
            "loan_id" => ["required", Rule::in([0, 1])],
            "production_requirements" => ["required", Rule::in([0, 1])],
            "positive_variance" => ["required_if:production_requirements,1", "nullable", "numeric", "min:0"],
            "negative_variance" => ["required_if:production_requirements,1", "nullable", "numeric", "min:0"],
            "dealer_fee" => ["required", Rule::in([0, 1])],
            "pto_restriction" => ["required", Rule::in([0, 1])],
            "no_of_days" => ["required_if:pto_restriction,1", "nullable", "integer", "min:0"],
            "holdback" => ["required", Rule::in([0, 1])],
            "dollar_watt_value" => ["required_if:holdback,1", "nullable", "numeric", "min:0"],
            "milestone_enabled" => ["required", Rule::in([0, 1])],
            "uses_tpo_split" => ["sometimes", "required", Rule::in([0, 1])],
            "dealer_fee_base" => ["sometimes", "required", Rule::in(array_keys(FinanceOption::DEALER_FEE_BASES))],
            "show_in_zones" => ["sometimes", "required", Rule::in([0, 1])],
        ];

        if (!empty($ignoreId)) {
            $rules["id"] = ["required", "exists:finance_options,id"];
        }

        $milestones = app(FinanceMilestoneService::class);

        if ($this->milestonesSubmitted($request)) {
            $rules += [
                "milestones" => ["nullable", "array"],
                "milestones.*.id" => ["nullable", "integer"],
                "milestones.*.ref" => ["nullable", "string", "max:64"],
                "milestones.*.watch" => ["nullable", "string", "max:2000"],
                "milestones.*.label" => ["required", "string", "max:255"],
                "milestones.*.trigger" => ["required", Rule::in($milestones->triggerValues())],
                "milestones.*.email_trigger" => ["nullable", Rule::in($milestones->emailTriggerValues())],
                "milestones.*.direction" => ["nullable", Rule::in(array_keys(FinanceMilestoneService::DIRECTIONS))],
                "milestones.*.amount_type" => ["required", Rule::in(array_keys(FinanceMilestoneService::AMOUNT_TYPES))],
                "milestones.*.amount_value" => ["nullable", "required_unless:milestones.*.amount_type,remaining", "numeric", "min:0"],
                "milestones.*.amount_base" => ["required", Rule::in(array_keys(config("finance_milestones.amount_bases", [])))],
                "milestones.*.payee" => ["required", Rule::in(array_keys(AccountTransaction::payeeOptions()))],
                "milestones.*.is_active" => ["required", Rule::in([0, 1])],
            ];
        }

        $validator = Validator::make($request->all(), $rules, [
            "milestones.*.label.required" => "Every milestone needs a name.",
            "milestones.*.amount_value.required_unless" => "Enter an amount for every Fixed or Percent milestone.",
        ]);

        // There is no Customer Portion without the TPO credits, so the fee
        // cannot be charged on it. Judged on the split as it will be saved: the
        // value sent, else the one on file.
        $validator->after(function ($validator) use ($request, $ignoreId) {
            if ($request->input("dealer_fee_base") !== "customer_portion") {
                return;
            }
            $splits = $request->has("uses_tpo_split")
                ? (int) $request->input("uses_tpo_split") === 1
                : (!empty($ignoreId) && (bool) FinanceOption::whereKey($ignoreId)->value("uses_tpo_split"));
            if (!$splits) {
                $validator->errors()->add("dealer_fee_base", "Dealer Fee on Customer Portion needs TPO Credit Split set to Yes.");
            }
        });

        $validator->after(function ($validator) use ($request, $milestones) {
            if (!$this->milestonesSubmitted($request) || $validator->errors()->isNotEmpty()) {
                return;
            }

            $rows = (array) $request->input("milestones", []);

            foreach ($rows as $index => $row) {
                if (($row["amount_type"] ?? null) === "percent" && (float) ($row["amount_value"] ?? 0) > 100) {
                    $validator->errors()->add("milestones.{$index}.amount_value", "A percent milestone cannot be more than 100%.");
                }
            }

            foreach ($milestones->rowErrors($rows) as $key => $message) {
                $validator->errors()->add($key, $message);
            }
        });

        return $validator->validate();
    }

    /**
     * Did the form send its milestone schedule? Only while milestones are on -
     * switched off, the editor is hidden and its rows are not touched.
     */
    private function milestonesSubmitted(Request $request): bool
    {
        return $request->boolean("milestones_submitted") && (int) $request->input("milestone_enabled") === 1;
    }

    private function validatePartner(Request $request, string $modelClass, $ignoreId = null): array
    {
        $model = new $modelClass;
        $uniqueName = Rule::unique($model->getTable(), "name")->whereNull("deleted_at");
        if (!empty($ignoreId)) {
            $uniqueName->ignore($ignoreId);
        }

        $rules = [
            "name" => ["required", "string", "max:255", $uniqueName],
            "email" => ["nullable", "email", "max:255"],
            "phone" => ["nullable", "string", "max:50"],
            "file" => ["nullable", "image", "max:2048"],
        ];

        if (!empty($ignoreId)) {
            $rules["id"] = ["required", "exists:" . $model->getTable() . ",id"];
            $rules["previous_logo"] = ["nullable", "string", "max:255"];
        }

        return $request->validate($rules);
    }

    private function validateCallScript(Request $request, $ignoreId = null): array
    {
        $rules = [
            "call" => ["required", "exists:calls,id"],
            "department" => ["required", "exists:departments,id"],
            "extra" => ["nullable", "string", "max:255"],
            "script" => ["required", "string"],
        ];

        if (!empty($ignoreId)) {
            $rules["id"] = ["required", "exists:call_scripts,id"];
        }

        return $request->validate($rules);
    }

    private function validateEmailScript(Request $request, $ignoreId = null): array
    {
        $rules = [
            "email_type_id" => ["required", "exists:email_types,id"],
            "department" => ["required", "exists:departments,id"],
            "extra" => ["nullable", "string", "max:255"],
            "script" => ["required", "string"],
        ];

        if (!empty($ignoreId)) {
            $rules["id"] = ["required", "exists:email_scripts,id"];
        }

        return $request->validate($rules);
    }

    private function validateLoanTerm(Request $request, $ignoreId = null): array
    {
        $uniqueYear = Rule::unique("loan_terms", "year")
            ->where(fn ($query) => $query->where("finance_option_id", $request->finance_option_id))
            ->whereNull("deleted_at");
        if (!empty($ignoreId)) {
            $uniqueYear->ignore($ignoreId);
        }

        $rules = [
            "finance_option_id" => ["required", "exists:finance_options,id"],
            "year" => [
                "required",
                "string",
                "max:255",
                $uniqueYear,
            ],
        ];

        if (!empty($ignoreId)) {
            $rules["id"] = ["required", "exists:loan_terms,id"];
        }

        return $request->validate($rules, [
            "year.unique" => "This loan term already exists for the selected finance option.",
        ]);
    }
}
