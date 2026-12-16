<?php

namespace App\Livewire\Project\ProjectFields;

use App\Models\Project;
use App\Models\SubContractor;
use App\Models\UtilityCompany;
use App\Services\DocumentFollowUpService;
use App\Services\FinanceMilestoneService;
use App\Services\ProjectDateChangeNotifier;
use App\Services\SubContractorPayableService;
use App\Services\ZoneService;
use Illuminate\Validation\Rule;
use Livewire\Component;

class EditFields extends Component
{
    // PROJECT OBJECT
    public $project;

    public $ghost;

    public $production_requirement;

    // MAIN FIELDS
    public $projectId;

    public $departmentId;

    // FIRST DEPARTMENT
    public $utility_company;

    public $utility_bill_required;

    public $hoa;

    public $ahj;

    public $ahj_website_url;

    public $hoa_phone_number;

    // SECOND DEPARTMENT
    public $site_survey_link;

    // THIRD DEPARTMENT
    public $adders_approve_checkbox;

    public $mpu_required;

    public $meter_spot_request_date;

    public $meter_spot_request_number;

    public $meter_spot_result;

    public $production_value_achieved;

    // FORTH DEPARTMENT
    public $permitting_submittion_date;

    public $actual_permit_fee;

    public $fire_review_required;

    public $permitting_approval_date;

    public $hoa_approval_request_date;

    public $hoa_approval_date;

    // FIFTH DEPARTMENT
    public $solar_install_date;

    public $battery_install_date;

    public $monitoring_link;

    // public $actual_labor_cost;
    // public $actual_material_cost;
    public $placards_ordered;

    public $placards_note;

    public $mpu_install_date;

    // SIXTH DEPARTMENT
    public $rough_inspection_date;

    public $final_inspection_date;

    public $inspection_approval_date;

    public $fire_inspection_date;

    // SEVENTH DEPARTMENT
    public $pto_submission_date;

    public $pto_approval_date;

    // The MSA request: with both filled the project leaves the PTO
    // department's Pre-Inspection lane (Project::scopeInPreInspectionLane).
    public $msa_request_date;

    public $msa_request_number;

    // EIGHT DEPARTMENT
    public $coc_packet_mailed_out_date;

    // ACTIVATION DEPARTMENT (id 10)
    public $system_activation_date;

    public $message;

    public $messageType;

    public $utilityCompanies;

    public $contractors;

    public $sub_contractor_id;

    public $sub_contractor_user_id;

    public function mount()
    {
        $this->projectId = $this->project->id;
        // The form is the department the project is in - except the PTO tab of
        // a project on the Pre-Inspection lane, which is PTO's own form wherever
        // the project is: that is where the MSA request is filed, usually while
        // the project is still in Installation. Decided by the project, not by
        // how the page was opened: the same project is also a card in its own
        // lane, and every other link to it (search, dashboard, emails) has no
        // "/ghost", so the MSA could not be filed from those (2026-12-16).
        $this->departmentId = (int) $this->departmentId === 7
            && Project::opensPtoFormFor($this->project, $this->ghost)
            ? 7
            : $this->project->department_id;
        $this->project = Project::with('customer', 'customer.finances', 'customer.finances.finance', 'customer.finances.term', 'customer.finances.apr')->findOrFail($this->projectId);
        $this->production_requirement = $this->project->customer->finances->finance->production_requirements;

        // FIRST DEPARTMENT
        $this->utility_company = $this->project->utility_company;
        $this->utility_bill_required = $this->project->utility_bill_required;
        $this->hoa = $this->project->hoa;
        $this->ahj = $this->project->ahj;
        $this->ahj_website_url = $this->project->ahj_website_url;
        $this->hoa_phone_number = $this->project->hoa_phone_number;

        // SECOND DEPARTMENT
        $this->site_survey_link = $this->project->site_survey_link;

        // THIRD DEPARTMENT
        $this->adders_approve_checkbox = $this->project->adders_approve_checkbox;
        $this->mpu_required = $this->project->mpu_required;
        $this->meter_spot_request_date = $this->project->meter_spot_request_date;
        $this->meter_spot_request_number = $this->project->meter_spot_request_number;
        $this->meter_spot_result = $this->project->meter_spot_result;
        $this->production_value_achieved = $this->project->production_value_achieved;

        // FORTH DEPARTMENT
        $this->permitting_submittion_date = $this->project->permitting_submittion_date;
        $this->actual_permit_fee = $this->project->actual_permit_fee;
        $this->permitting_approval_date = $this->project->permitting_approval_date;
        $this->fire_review_required = $this->project->fire_review_required;
        $this->hoa_approval_request_date = $this->project->hoa_approval_request_date;
        $this->hoa_approval_date = $this->project->hoa_approval_date;

        // FIFTH DEPARTMENT
        $this->solar_install_date = $this->project->solar_install_date;
        $this->battery_install_date = $this->project->battery_install_date;
        $this->monitoring_link = $this->project->monitoring_link;
        // $this->actual_labor_cost = $this->project->actual_labor_cost;
        // $this->actual_material_cost = $this->project->actual_material_cost;
        $this->placards_ordered = $this->project->placards_ordered;
        $this->placards_note = $this->project->placards_note;
        $this->mpu_install_date = $this->project->mpu_install_date;

        // SIXTH DEPARTMENT
        $this->rough_inspection_date = $this->project->rough_inspection_date;
        $this->final_inspection_date = $this->project->final_inspection_date;
        $this->inspection_approval_date = $this->project->inspection_approval_date;
        $this->fire_inspection_date = $this->project->fire_inspection_date;

        // SEVENTH DEPARTMENT
        $this->pto_submission_date = $this->project->pto_submission_date;
        $this->pto_approval_date = $this->project->pto_approval_date;
        $this->msa_request_date = $this->project->msa_request_date;
        $this->msa_request_number = $this->project->msa_request_number;

        // EIGHT DEPARTMENT
        $this->coc_packet_mailed_out_date = $this->project->coc_packet_mailed_out_date;
        $this->system_activation_date = $this->project->system_activation_date;

        $this->utilityCompanies = UtilityCompany::all();
        $this->contractors = SubContractor::all();
        $this->sub_contractor_id = $this->project->customer->sub_contractor_id;
        $this->sub_contractor_user_id = $this->project->sub_contractor_user_id;
    }

    public function updateProjectFields()
    {
        // The page never mounts this form for a Funding-Manager-only user; refuse a save anyway.
        abort_if(auth()->user()?->isZoneOnlyUser(), 403);

        $customMessages = [];
        $project = $this->project; // Project::with('customer','customer.finances','customer.finances.finance','customer.finances.term','customer.finances.apr')->findOrFail($this->projectId);
        $this->production_requirement = $project->customer->finances->finance->production_requirements;

        // if ($this->departmentId == 1) {
        //     $data = [
        //         'utility_company' => 'required_if:departmentId,1|string',
        //         'hoa' => 'required_if:departmentId,1|string',
        //         'hoa_phone_number' =>  Rule::requiredIf(function () {
        //             return  $this->hoa == "yes";
        //         }),
        //     ];

        //     $customMessages = [
        //         'utility_company.required_if' => 'The utility company field is required for this department.',
        //         'hoa.required_if' => 'The HOA field is required for this department.',
        //         'hoa_phone_number.required_if' => 'The HOA phone number is required when HOA is marked as "yes".',
        //     ];
        // }
        // if ($this->departmentId == 2) {
        //     $data = [
        //         'site_survey_link' => 'required_if:departmentId,2|url',
        //     ];

        //     $customMessages = [
        //         'site_survey_link.required_if' => 'The site survey link is required for this department.',
        //     ];
        // }
        // if ($this->departmentId == 3) {
        //     $data = [
        //         'adders_approve_checkbox' => 'required_if:departmentId,3',
        //         'mpu_required' => 'required_if:departmentId,3|in:yes,no',
        //         'meter_spot_request_date' =>  Rule::requiredIf(function () {
        //             return  $this->mpu_required == "yes";
        //         }),
        //         'meter_spot_request_number' =>  Rule::requiredIf(function () {
        //             return  $this->mpu_required == "yes";
        //         }),
        //         'meter_spot_result' => 'required_if:departmentId,3|string',
        //         'production_value_achieved' =>  Rule::requiredIf(function () {
        //             return  $this->production_requirement == 1;
        //         }),
        //     ];

        //     $customMessages = [
        //         'adders_approve_checkbox.required_if' => 'The adders approve checkbox is required for this department.',
        //         'mpu_required.required_if' => 'Please specify if MPU is required.',
        //         'meter_spot_request_date.required_if' => 'The meter spot request date is required if MPU is required.',
        //         'meter_spot_request_number.required_if' => 'The meter spot request number is required if MPU is required.',
        //         'meter_spot_result.required_if' => 'The meter spot result is required for this department.',
        //         'production_value_achieved.required_if' => 'The production value achieved is required for this department.',
        //     ];
        // }
        // if ($this->departmentId == 4) {
        //     $data = [
        //         'permitting_submittion_date' => 'required_if:departmentId,4|date',
        //         'permitting_approval_date' => 'required_if:departmentId,4|date',
        //         'fire_review_required' => 'required',
        //         'hoa_approval_request_date' =>  Rule::requiredIf(function () {
        //             return  $this->hoa == "yes";
        //         }),
        //         'hoa_approval_date' =>  Rule::requiredIf(function () {
        //             return  $this->hoa == "yes";
        //         }),
        //     ];

        //     $customMessages = [
        //         'permitting_submittion_date.required_if' => 'The permitting submission date is required for this department.',
        //         'permitting_approval_date.required_if' => 'The permitting approval date is required for this department.',
        //         'fire_review_required.required_if' => 'The fire review field is required for this department.',
        //         'hoa_approval_request_date.required_if' => 'The HOA approval request date is required when HOA is "yes".',
        //         'hoa_approval_date.required_if' => 'The HOA approval date is required when HOA is "yes".',
        //     ];
        // }
        // if ($this->departmentId == 5) {
        //     $data = [
        //         'solar_install_date' => 'required_if:departmentId,5|date',
        //         'battery_install_date' => 'required_if:departmentId,5|date',
        //         'placards_ordered' => 'required_if:departmentId,5',
        //         'placards_note' => 'required_if:departmentId,5',
        //         'mpu_install_date' => Rule::requiredIf(function () use ($project) {
        //             return $this->departmentId == 5 && $project->mpu_required == "yes";
        //         }),
        //     ];

        //     $customMessages = [
        //         'solar_install_date.required_if' => 'The solar install date is required for this department.',
        //         'battery_install_date.required_if' => 'The battery install date is required for this department.',
        //         'mpu_install_date.required_if' => 'The MPU install date is required if MPU is marked as required for this project.',
        //         'placards_ordered.required_if' => 'The Placard Ordered field is required.',
        //         'placards_note.required_if' => 'The Placard Note field is required.',
        //     ];
        // }
        // if ($this->departmentId == 6) {
        //     $data = [
        //         'rough_inspection_date' => 'required_if:departmentId,6|date',
        //         'final_inspection_date' => 'required_if:departmentId,6|date',
        //         'fire_inspection_date' => 'required_if:departmentId,6|date',
        //     ];

        //     $customMessages = [
        //         'rough_inspection_date.required_if' => 'The rough inspection date is required for this department.',
        //         'final_inspection_date.required_if' => 'The final inspection date is required for this department.',
        //         'fire_inspection_date.required_if'  => 'The fire inspection date is required for this department.',
        //     ];
        // }
        // if ($this->departmentId == 7) {
        //     $data = [
        //         'pto_submission_date' => 'required_if:departmentId,7|date',
        //         'pto_approval_date' => 'required_if:departmentId,7|date',
        //     ];

        //     $customMessages = [
        //         'pto_submission_date.required_if' => 'The PTO submission date is required for this department.',
        //         'pto_approval_date.required_if' => 'The PTO approval date is required for this department.',
        //     ];
        // }
        // if ($this->departmentId == 8) {
        //     $data = [
        //         'coc_packet_mailed_out_date' => 'required_if:departmentId,8|date',
        //     ];

        //     $customMessages = [
        //         'coc_packet_mailed_out_date.required_if' => 'The COC packet mailed out date is required for this department.',
        //     ];
        // }
        // $this->validate($data, $customMessages);

        $updateItems = [];
        $customerUpdateItems = [];
        if ($this->departmentId == 1) {
            // AHJ / AHJ website URL are auto-fetched and not user-editable.
            $updateItems = array_merge($updateItems, [
                'utility_company' => $this->utility_company,
                'utility_bill_required' => $this->utility_bill_required,
                'hoa' => $this->hoa,
                'hoa_phone_number' => $this->hoa_phone_number,
            ]);
        }
        if ($this->departmentId == 2) {
            $updateItems = array_merge($updateItems, [
                'site_survey_link' => $this->site_survey_link,
                // "hoa" => $this->hoa,
                // "hoa_phone_number" => $this->hoa_phone_number,
            ]);
        }

        if ($this->departmentId == 3) {

            if ($this->production_requirement == 1) {
                $positive = $project->customer->finances->finance->positive_variance;
                $negative = $project->customer->finances->finance->negative_variance * -1; // Make negative
                $sold_production_value = $project->customer->sold_production_value;

                if ($this->production_value_achieved !== null && $this->production_value_achieved !== '' && ! is_numeric($this->production_value_achieved)) {
                    $this->addError('production_value_achieved', 'Production Value Achieved must be a number.');

                    return;
                }

                // Only two real numbers can be compared: a blank achieved value
                // has nothing to check yet, and a sold value of 0 (or blank) has
                // no percentage to measure against - dividing by it used to be a
                // fatal error, which is what the 500 was.
                if (is_numeric($this->production_value_achieved) && is_numeric($sold_production_value) && (float) $sold_production_value != 0.0) {
                    $calculatePercentage = ((((float) $this->production_value_achieved / (float) $sold_production_value) - 1) * 100);

                    // bccomp only accepts plain decimal strings, so never hand it
                    // a float that stringifies in scientific notation.
                    $percentage = number_format($calculatePercentage, 6, '.', '');
                    $negative = number_format((float) $negative, 6, '.', '');
                    $positive = number_format((float) $positive, 6, '.', '');

                    if (bccomp($percentage, $negative, 2) <= 0 || bccomp($percentage, $positive, 2) >= 0) {
                        $this->addError('production_value_achieved', 'Calculated Percentage ('.number_format($calculatePercentage, 2).'%) is exceeding the allowed variance range.');

                        return;
                    }
                }
            }

            $updateItems = array_merge($updateItems, [
                'adders_approve_checkbox' => $this->adders_approve_checkbox,
                'mpu_required' => $this->mpu_required,
                'meter_spot_request_date' => $this->meter_spot_request_date,
                'meter_spot_request_number' => $this->meter_spot_request_number,
            ], $this->production_requirement == 1 ? [
                'production_value_achieved' => $this->production_value_achieved === '' ? null : $this->production_value_achieved,
            ] : []);
        }

        if ($this->departmentId == 4) {
            $updateItems = array_merge($updateItems, [
                'permitting_submittion_date' => $this->permitting_submittion_date,
                'actual_permit_fee' => $this->actual_permit_fee,
                'permitting_approval_date' => $this->permitting_approval_date,
                // Blank means the question has not been answered yet, which is
                // NULL - not 0, which is the real answer "no fire review".
                'fire_review_required' => $this->fire_review_required === '' || $this->fire_review_required === null
                    ? null
                    : (int) $this->fire_review_required,
            ]);

        }

        if ($this->departmentId == 5) {
            $updateItems = array_merge($updateItems, [
                'solar_install_date' => $this->solar_install_date,
                // "actual_labor_cost" => $this->actual_labor_cost,
                // "actual_material_cost" => $this->actual_material_cost,
                // "placards_ordered" => $this->placards_ordered,
                // "placards_note" => $this->placards_note,
                'battery_install_date' => $this->battery_install_date,
                'monitoring_link' => $this->monitoring_link,
                'hoa_approval_request_date' => $this->hoa_approval_request_date,
                'hoa_approval_date' => $this->hoa_approval_date,
                'mpu_install_date' => $this->mpu_install_date,
                'meter_spot_result' => $this->meter_spot_result,
                'sub_contractor_user_id' => $this->sub_contractor_user_id,
            ]);

            $customerUpdateItems = array_merge($customerUpdateItems, [
                'sub_contractor_id' => $this->sub_contractor_id,
            ]);
        }

        if ($this->departmentId == 6) {
            $updateItems = array_merge($updateItems, [
                'rough_inspection_date' => $this->rough_inspection_date,
                'final_inspection_date' => $this->final_inspection_date,
                'inspection_approval_date' => $this->inspection_approval_date,
                'fire_inspection_date' => $this->fire_inspection_date,
            ]);
        }

        if ($this->departmentId == 7) {
            $this->validate([
                'msa_request_date' => 'nullable|date',
                'msa_request_number' => 'nullable|string|max:255',
            ]);

            // A project not in PTO yet (opened from the Pre-Inspection lane)
            // files its MSA request only; the PTO dates wait for PTO itself.
            if ($this->ptoDatesEditable()) {
                $updateItems = array_merge($updateItems, [
                    'pto_submission_date' => $this->pto_submission_date,
                    'pto_approval_date' => $this->pto_approval_date,
                ]);
            }

            $updateItems = array_merge($updateItems, [
                // An emptied date input posts "", which a DATE column refuses.
                'msa_request_date' => $this->msa_request_date ?: null,
                'msa_request_number' => trim((string) $this->msa_request_number) === '' ? null : trim((string) $this->msa_request_number),
            ]);
        }

        if ($this->departmentId == 8) {
            $updateItems = array_merge($updateItems, [
                'coc_packet_mailed_out_date' => $this->coc_packet_mailed_out_date,
            ]);
        }

        // Activation, the department after PTO (id 10).
        if ($this->departmentId == 10) {
            $updateItems = array_merge($updateItems, [
                // An emptied date input posts "", which a DATE column refuses.
                'system_activation_date' => $this->system_activation_date ?: null,
            ]);

            // Activation shows the Monitoring Link box only while the saved link
            // is empty (it is needed to move Activation -> Archived), so only
            // then is it written from here. A link already on file is changed
            // from Installation's form, never overwritten by this one.
            if (trim((string) $project->monitoring_link) === '') {
                $updateItems['monitoring_link'] = $this->monitoring_link;
            }
        }

        // Read before the write: the update below is a query-builder mass
        // update, so the model never sees the previous values.
        $previousDates = $project->only(ProjectDateChangeNotifier::watchedFields());
        $previousInstallDate = $project->solar_install_date;

        try {
            Project::where('id', $this->projectId)->update($updateItems);
            if ($this->departmentId == 5) {
                $this->project->customer()->update($customerUpdateItems);
            }
            $this->project->refresh();
            // First Solar Install Date: the project joins the PTO department's
            // Pre-Inspection lane until its MSA request is filed.
            if (array_key_exists('solar_install_date', $updateItems)) {
                $this->project->enterPreInspectionLaneOnInstall($previousInstallDate);
            }
            app(FinanceMilestoneService::class)->triggerDateMilestones($this->project, array_keys($updateItems));
            // The sub-contractor's Labor Payable is raised the first time the
            // Inspection Approval Date is entered - not on every later save of
            // this form, which sends the date again.
            if (empty($previousDates['inspection_approval_date']) && ! empty($updateItems['inspection_approval_date'] ?? null)) {
                app(SubContractorPayableService::class)->createForInspectionApproval($this->project);
            }
            app(ProjectDateChangeNotifier::class)->notify($this->project, $previousDates, $updateItems);
            // The permit is approved: a Pre NTP project moves to NTP and lands
            // on the funding board. First entry only - the form re-sends the
            // date on every save, and a re-entered date must not move it again.
            if (empty($previousDates['permitting_approval_date']) && ! empty($updateItems['permitting_approval_date'] ?? null)) {
                app(ZoneService::class)->handlePermitApproval($this->project);
            }
            // MPU Required (Engineering) / meter spot result (Installation) both
            // live on this form, so keep the Document Follow Up in step.
            app(DocumentFollowUpService::class)->sync($this->project, auth()->user());
            $this->project->refresh();
            $username = auth()->user()->name;
            // Get the changed field names
            $changedFields = collect($updateItems)->keys()->implode(', ');
            activity('project')
                ->performedOn($project)
                ->causedBy(auth()->user()) // Log who did the action
                ->withProperties($updateItems)
                ->setEvent('updated')
                ->log("{$username} updated the project fields: {$changedFields}.");

            $this->message = 'Data updated successfully!';
            $this->messageType = 'success';

            // The header's "Monitoring Site" button follows the saved link.
            $this->dispatch('monitoring-link-updated', url: $this->project->monitoring_url);
        } catch (\Exception $e) {
            report($e);
            $this->message = 'Failed to update data!';
            $this->messageType = 'error';
            // dd($e->getMessage());
        }
    }

    /**
     * The PTO Submission / Approval Dates are filled while the project is in
     * PTO. From the Pre-Inspection lane (project still in an earlier
     * department, or past PTO) the PTO tab is open for the MSA request only.
     */
    public function ptoDatesEditable(): bool
    {
        return (int) $this->project->department_id === 7;
    }

    public function render()
    {
        return view('livewire.project.project-fields.edit-fields');
    }
}
