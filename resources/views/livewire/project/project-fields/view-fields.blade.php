<div class="row">
    @if ($monitoringLinkSaved)
        <div class="col-12">
            <div class="alert alert-success">Monitoring Link saved.</div>
        </div>
    @endif
    @if ($departmentId == 1)
        <div class="col-sm-6 mb-3">
            <label for="utility_company" class="form-label">Utility Company</label>
            <input disabled class="form-control" type="text" value="{{ $project->utility_company }}">
        </div>
        <div class="col-sm-6 mb-3">
            <label for="utility_bill_required" class="form-label">Utility Bill Uploaded</label>
            <input disabled class="form-control" type="text" value="{{ $project->utility_bill_required }}">
        </div>
        {{-- NTP Approval Date lives in the Zones M1 tab now, not in Deal Review. --}}
        <div class="col-sm-6 ">
            <label for="hoa" class="form-label">HOA</label>
            <input disabled class="form-control" type="text" value="{{ $project->hoa }}">
        </div>
        <div class="col-sm-6 mb-3">
            <label for="ahj" class="form-label">AHJ</label>
            <input disabled class="form-control" type="text" value="{{ $project->ahj }}">
        </div>
        <div class="col-sm-6 mb-3">
            <label for="ahj_website_url" class="form-label">AHJ Website URL</label>
            <input disabled class="form-control" type="url" value="{{ $project->ahj_website_url }}">
        </div>
        @if ($project->hoa == 'yes')
            <div class="col-sm-6 mb-3" id="hoa_select">
                <label for="hoa_phone_number" class="form-label">Phone Number Field</label>
                <input disabled class="form-control" type="text" value="{{ $project->hoa_phone_number }}">
            </div>
        @endif
    @endif
    @if ($departmentId == 2)
        <div class="col-sm-6 mb-3">
            <label for="site_survey_link" class="form-label">Site Survey Link</label>
            <input disabled class="form-control" type="text" value="{{ $project->site_survey_link }}">
        </div>
    @endif
    @if ($departmentId == 3)
        <div class="col-sm-6 ">
            <label for="hoa" class="form-label">Adders Approved</label>
            <input disabled class="form-control" type="text" value="{{ $project->adders_approve_checkbox }}">
        </div>
        <div class="col-sm-6 ">
            <label for="mpu_required" class="form-label">MPU Required</label>
            <input disabled class="form-control" type="text" value="{{ $project->mpu_required }}">
        </div>
        @if ($project->mpu_required == 'yes')
            <div class="col-sm-6 mb-3 mpuselect">
                <label for="meter_spot_request_date" class="form-label">Meter Spot Request Date</label>
                <input disabled class="form-control" type="date" value="{{ $project->meter_spot_request_date }}">
            </div>
            <div class="col-sm-6 mb-3 mpuselect">
                <label for="meter_spot_request_number" class="form-label">Meter Spot Request Number</label>
                <input disabled class="form-control" type="text" value="{{ $project->meter_spot_request_number }}">
            </div>
        @endif

    @endif
    @if ($departmentId == 4)
        <div class="col-sm-6 mb-3 ">
            <label for="permitting_submittion_date" class="form-label">Permit Submission Date</label>
            <input disabled class="form-control" type="date" value="{{ $project->permitting_submittion_date }}">
        </div>
        @can('Actual Permit Fee')
            <div class="col-sm-6 mb-3 ">
                <label for="actual_permit_fee" class="form-label">Actual Permit Fee</label>
                <input disabled class="form-control" type="text" value="{{ $project->actual_permit_fee }}">
            </div>
        @endcan
        <div class="col-sm-6 mb-3 ">
            <label for="permitting_approval_date" class="form-label">Permit Approval Date</label>
            <input disabled class="form-control" type="date" value="{{ $project->permitting_approval_date }}">
        </div>
        <div class="col-sm-6 mb-3 ">
            <label for="fire_review_required" class="form-label">Fire Review Required</label>
            <input disabled class="form-control" type="text" value="{{ $project->fire_review_required === null ? '' : ($project->fire_review_required == 1 ? 'Yes' : 'No') }}">
        </div>
    @endif

    @if ($departmentId == 5)
        {{-- @can('Actual Labor Cost')
    <div class="col-sm-6 mb-3 ">
        <label for="actual_labor_cost" class="form-label">Actual Labor Cost</label>
        <input disabled class="form-control" type="text" value="{{$project->actual_labor_cost}}">
    </div>
    @endcan
    @can('Actual Material Cost')
    <div class="col-sm-6 mb-3 ">
        <label for="actual_material_cost" class="form-label">Actual Material Cost</label>
        <input disabled class="form-control" type="text" value="{{$project->actual_material_cost}}">
    </div>
    @endcan --}}
        {{-- <div class="col-sm-6 mb-3 ">
        <label for="placards_ordered" class="form-label">Placards Ordered</label>
        <input disabled class="form-control" type="text" value="{{$project->placards_ordered}}">
    </div>
    <div class="col-sm-6 mb-3 ">
        <label for="placards_ordered" class="form-label">Placards Note</label>
        <input disabled class="form-control" type="text" value="{{$project->placards_note}}">
    </div> --}}
        <div class="col-sm-6 mb-3 ">
            <label for="solar_install_date" class="form-label">Solar Install Date </label>
            <input disabled class="form-control" type="date" value="{{ $project->solar_install_date }}">
        </div>
        <div class="col-sm-6 mb-3 ">
            <label for="battery_install_date" class="form-label">Battery Install Date</label>
            <input disabled class="form-control" type="date" value="{{ $project->battery_install_date }}">
        </div>
        <input disabled type="hidden" name="projectmpu" value="{{ $project->mpu_required }}" />
        @if ($project->mpu_required == 'yes')
            <div class="col-sm-6 mb-3 ">
                <label for="mpu_install_date" class="form-label">MPU Install Date</label>
                <input disabled class="form-control" type="date" value="{{ $project->mpu_install_date }}">
            </div>
            <div class="col-sm-6 ">
                <label for="meter_spot_result" class="form-label">Meter Spot Result</label>
                <input disabled class="form-control" type="text" value="{{ $project->meter_spot_result }}">
            </div>
        @endif
        <div class="col-sm-6 mb-3">
            <label for="sub_contractor" class="form-label">Sub-Contractor</label>
            <input disabled class="form-control" type="text" value="{{ $project->customer->subContractor->name ?? 'N/A' }}">
        </div>
        <div class="col-sm-6 mb-3">
            <label for="sub_contractor_user" class="form-label">Sub-Contractor User</label>
            <input disabled class="form-control" type="text" value="{{ $project->subContractorUser->name ?? 'N/A' }}">
        </div>
        @if ($project->hoa == 'yes')
            <div class="col-sm-6 mb-3 ">
                <label for="hoa_approval_request_date" class="form-label">HOA Approval Request Date</label>
                <input disabled class="form-control" type="date" value="{{ $project->hoa_approval_request_date }}">
            </div>
            <div class="col-sm-6 mb-3 ">
                <label for="hoa_approval_date" class="form-label">HOA Approval Date</label>
                <input disabled class="form-control" type="date" value="{{ $project->hoa_approval_date }}">
            </div>
        @endif
        @if ($canEnterMonitoringLink)
            @include('livewire.project.project-fields.partials.monitoring-link-entry')
        @else
            <div class="col-sm-6 mb-3">
                <label for="monitoring_link" class="form-label">Monitoring Link</label>
                <input disabled class="form-control" type="text" value="{{ $project->monitoring_link }}">
            </div>
        @endif

    @endif
    @if ($departmentId == 6)
        <div class="col-sm-6 mb-3 ">
            <label for="rough_inspection_date" class="form-label">Rough Inspection Date</label>
            <input disabled class="form-control" type="date" value="{{ $project->rough_inspection_date }}">
        </div>
        <div class="col-sm-6 mb-3 ">
            <label for="final_inspection_date" class="form-label">Final Inspection Date</label>
            <input disabled class="form-control" type="date" value="{{ $project->final_inspection_date }}">
        </div>
        <div class="col-sm-6 mb-3 ">
            <label for="inspection_approval_date" class="form-label">Inspection Approval Date</label>
            <input disabled class="form-control" type="date" value="{{ $project->inspection_approval_date }}">
        </div>
    @endif
    @if ($departmentId == 7)
        <div class="col-sm-6 mb-3 ">
            <label for="pto_submission_date" class="form-label">PTO Submission Date</label>
            <input disabled class="form-control" type="date" value="{{ $project->pto_submission_date }}">
        </div>
        <div class="col-sm-6 mb-3 ">
            <label for="pto_approval_date" class="form-label">PTO Approval Date</label>
            <input disabled class="form-control" type="date" value="{{ $project->pto_approval_date }}">
        </div>
        <div class="col-sm-6 mb-3 ">
            <label for="msa_request_date" class="form-label">MSA Request Date</label>
            <input disabled class="form-control" type="date" value="{{ $project->msa_request_date }}">
        </div>
        <div class="col-sm-6 mb-3 ">
            <label for="msa_request_number" class="form-label">MSA Request Number</label>
            <input disabled class="form-control" type="text" value="{{ $project->msa_request_number }}">
        </div>
    @endif
    @if ($departmentId == 8)
        <div class="col-sm-6 mb-3 ">
            <label for="coc_packet_mailed_out_date" class="form-label">COC Packet</label>
            <input disabled class="form-control" type="text" value="{{ $project->coc_packet_mailed_out_date }}">
        </div>
    @endif
    {{-- Activation: the department after PTO (id 10). --}}
    @if ($departmentId == 10)
        <div class="col-sm-6 mb-3 ">
            <label for="system_activation_date" class="form-label">System Activation Date</label>
            <input disabled class="form-control" type="date" value="{{ $project->system_activation_date }}">
        </div>
        {{-- As on the edit form: only while the link is still empty. --}}
        @if ($canEnterMonitoringLink)
            @include('livewire.project.project-fields.partials.monitoring-link-entry')
        @elseif (trim((string) $project->monitoring_link) === '')
            <div class="col-sm-6 mb-3">
                <label for="monitoring_link" class="form-label">Monitoring Link</label>
                <input disabled class="form-control" type="text" value="">
            </div>
        @endif
    @endif
</div>
