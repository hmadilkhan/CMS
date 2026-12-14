@extends('layouts.master')
@section('title', 'Edit Intake Form')
@section('content')
    <style>
        .premium-gradient {
            background: linear-gradient(135deg, #2d3748 0%, #1a202c 100%);
        }

        .premium-card {
            border-radius: 20px;
            box-shadow: 0 15px 50px rgba(0, 0, 0, 0.1);
            border: none;
            overflow: hidden;
        }

        .premium-header {
            background: linear-gradient(135deg, #2d3748 0%, #1a202c 100%);
            color: white;
            padding: 25px;
            border-radius: 20px 20px 0 0;
        }

        .premium-input {
            border: 2px solid #e2e8f0;
            border-radius: 10px;
            padding: 12px 15px;
            transition: all 0.3s ease;
        }

        .premium-input:focus {
            border-color: #4a5568;
            box-shadow: 0 0 0 0.2rem rgba(45, 55, 72, 0.25);
        }

        .premium-label {
            font-weight: 600;
            color: #2d3748;
            margin-bottom: 8px;
        }

        .premium-section {
            background: linear-gradient(135deg, #f7fafc 0%, #edf2f7 100%);
            padding: 20px;
            border-radius: 15px;
            margin: 20px 0;
            border-left: 5px solid #2d3748;
        }

        .premium-btn {
            background: linear-gradient(135deg, #2d3748 0%, #1a202c 100%);
            border: none;
            color: white;
            border-radius: 10px;
            padding: 12px 30px;
            font-weight: 600;
            transition: all 0.3s ease;
            box-shadow: 0 5px 15px rgba(45, 55, 72, 0.4);
        }

        .premium-btn:hover {
            transform: translateY(-2px);
            box-shadow: 0 8px 25px rgba(45, 55, 72, 0.6);
        }

        .premium-table {
            border-radius: 10px;
            overflow: hidden;
            box-shadow: 0 5px 20px #0000001a;
        }

        .premium-table thead tr th {
            background: linear-gradient(135deg, #2d3748 0%, #1a202c 100%);
            color: white;
        }

        .premium-table tbody tr:hover {
            background-color: #f7fafc;
            transform: scale(1.01);
            transition: all 0.3s ease;
        }

        .select2-container--default .select2-selection--single {
            border: 2px solid #e2e8f0;
            border-radius: 10px;
            height: 45px;
            padding: 5px;
        }
    </style>

    <div class="premium-card">
        <div class="premium-header">
            <div class="d-sm-flex align-items-center justify-content-between">
                <h3 class="fw-bold mb-0">
                    <i class="icofont-ui-note me-2"></i>Edit Intake Form
                </h3>
                <a href="{{ route('intake-form.index') }}" class="btn btn-light mt-2 mt-sm-0">
                    <i class="icofont-arrow-left me-2"></i>Back to List
                </a>
            </div>
        </div>

        <div class="card-body p-4">
            <form id="form" method="post" action="{{ route('intake-form.update', $customer->id) }}"
                enctype="multipart/form-data">
                @method('PUT')
                @csrf
                <input type="hidden" id="overwrite_base_price" name="overwrite_base_price"
                    value="{{ $customer->project->overwrite_base_price }}" />
                <input type="hidden" id="overwrite_panel_price" name="overwrite_panel_price"
                    value="{{ $customer->project->overwrite_panel_price }}" />

                <div class="premium-section">
                    <h5 class="fw-bold mb-4" style="color: #2d3748;">
                        <i class="icofont-user me-2"></i>Customer Information
                    </h5>
                    <div class="row g-3">
                        <div class="col-sm-6">
                            <label class="form-label premium-label">First Name</label>
                            <input type="text" class="form-control premium-input" id="first_name" name="first_name"
                                placeholder="Enter first name" value="{{ $customer->first_name }}">
                            @error('first_name')
                                <div class="text-danger mt-2">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="col-sm-6">
                            <label class="form-label premium-label">Last Name</label>
                            <input type="text" class="form-control premium-input" id="last_name" name="last_name"
                                placeholder="Enter last name" value="{{ $customer->last_name }}">
                            @error('last_name')
                                <div class="text-danger mt-2">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="col-sm-4">
                            <label class="form-label premium-label">Street</label>
                            <input type="text" class="form-control premium-input" id="street" name="street"
                                placeholder="Enter street" value="{{ $customer->street }}">
                            @error('street')
                                <div class="text-danger mt-2">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="col-sm-4">
                            <label class="form-label premium-label">City</label>
                            <input type="text" class="form-control premium-input" id="city" name="city"
                                placeholder="Enter city" value="{{ $customer->city }}">
                            @error('city')
                                <div class="text-danger mt-2">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="col-sm-4">
                            <label class="form-label premium-label">State</label>
                            <input type="text" class="form-control premium-input" id="state" name="state"
                                placeholder="Enter state" value="{{ $customer->state }}">
                            @error('state')
                                <div class="text-danger mt-2">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="col-sm-4">
                            <label class="form-label premium-label">Zip Code</label>
                            <input type="text" class="form-control premium-input" id="zipcode" name="zipcode"
                                placeholder="Enter zip code" value="{{ $customer->zipcode }}">
                            @error('zipcode')
                                <div class="text-danger mt-2">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="col-sm-4">
                            <label class="form-label premium-label">Phone</label>
                            <input type="text" class="form-control premium-input" id="phone" name="phone"
                                data-phone-mask value="{{ old('phone', $customer->phone) }}">
                            @error('phone')
                                <div class="text-danger mt-2">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="col-sm-4">
                            <label class="form-label premium-label">Email</label>
                            <input type="text" class="form-control premium-input" id="email" name="email"
                                placeholder="Enter email" value="{{ $customer->email }}">
                            @error('email')
                                <div class="text-danger mt-2">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="col-sm-4">
                            <label class="form-label premium-label">Preferred Language</label>
                            <select class="form-select premium-input" id="preferred_language" name="preferred_language">
                                <option value="">Select Language</option>
                                <option value="English"
                                    {{ $customer->preferred_language == 'English' ? 'selected' : '' }}>English</option>
                                <option value="Spanish"
                                    {{ $customer->preferred_language == 'Spanish' ? 'selected' : '' }}>Spanish</option>
                                <option value="Chinese"
                                    {{ $customer->preferred_language == 'Chinese' ? 'selected' : '' }}>Chinese</option>
                            </select>
                            @error('preferred_language')
                                <div class="text-danger mt-2">{{ $message }}</div>
                            @enderror
                        </div>
                        @include('customer.partials.site-label', ['value' => old('site_label', $customer->project?->site_label), 'customerId' => $customer->id, 'colClass' => 'col-sm-4', 'labelClass' => 'premium-label', 'inputClass' => 'form-control premium-input'])
                    </div>
                </div>

                <div class="premium-section">
                    <h5 class="fw-bold mb-4" style="color: #2d3748;">
                        <i class="icofont-briefcase me-2"></i>Sales & Partnership Details
                    </h5>
                    <div class="row g-3">
                        <div class="col-sm-4">
                            <label class="form-label premium-label">Sold Date</label>
                            <input type="date" class="form-control premium-input" id="sold_date" name="sold_date"
                                value="{{ $customer->sold_date }}">
                            @error('sold_date')
                                <div class="text-danger mt-2">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="col-sm-4">
                            <label class="form-label premium-label">Sales Partner</label>
                            <select class="form-select select2 premium-input" id="sales_partner_id"
                                name="sales_partner_id">
                                <option value="">Select Sales Partner</option>
                                @foreach ($partners as $partner)
                                    <option {{ $customer->sales_partner_id == $partner->id ? 'selected' : '' }}
                                        value="{{ $partner->id }}">{{ $partner->name }}</option>
                                @endforeach
                            </select>
                            @error('sales_partner_id')
                                <div class="text-danger mt-2">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="col-sm-4">
                            <label class="form-label premium-label">Sales Partner User</label>
                            <select class="form-select select2 premium-input" id="sales_partner_user_id"
                                name="sales_partner_user_id">
                                <option value="">Select Sales Partner User</option>
                                @foreach ($users as $user)
                                    <option {{ $customer->project->sales_partner_user_id == $user->id ? 'selected' : '' }}
                                        value="{{ $user->id }}">{{ $user->name }}</option>
                                @endforeach
                            </select>
                            @error('sales_partner_user_id')
                                <div class="text-danger mt-2">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="col-sm-6">
                            <label class="form-label premium-label">Sub-Contractors</label>
                            <select class="form-select select2 premium-input" id="sub_contractor_id"
                                name="sub_contractor_id">
                                <option value="">Select Sub-Contractors</option>
                                @foreach ($contractors as $contractor)
                                    <option @selected($customer->sub_contractor_id == $contractor->id) value="{{ $contractor->id }}">
                                        {{ $contractor->name }}</option>
                                @endforeach
                            </select>
                            @error('sub_contractor_id')
                                <div class="text-danger mt-2">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="col-sm-6">
                            <label class="form-label premium-label">Sub-Contractor User</label>
                            <select class="form-select select2 premium-input" id="sub_contractor_user_id"
                                name="sub_contractor_user_id">
                                <option value="">Select Sub-Contractor User</option>
                            </select>
                            @error('sub_contractor_user_id')
                                <div class="text-danger mt-2">{{ $message }}</div>
                            @enderror
                        </div>
                    </div>
                </div>

                <div class="premium-section">
                    <h5 class="fw-bold mb-4" style="color: #2d3748;">
                        <i class="icofont-solar-panel me-2"></i>System Configuration
                    </h5>
                    <div class="row g-3">
                        <div class="col-sm-4">
                            <label class="form-label premium-label">Inverter Type</label>
                            <select class="form-select select2 premium-input" id="inverter_type_id"
                                name="inverter_type_id" onchange="getRedlineCost()">
                                <option value="">Select Inverter Type</option>
                                @foreach ($inverter_types as $inverter)
                                    <option {{ $customer->inverter_type_id == $inverter->id ? 'selected' : '' }}
                                        value="{{ $inverter->id }}">{{ $inverter->name }}</option>
                                @endforeach
                            </select>
                            @error('inverter_type_id')
                                <div class="text-danger mt-2">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="col-sm-4">
                            <label class="form-label premium-label">Module Type</label>
                            <select class="form-select select2 premium-input" id="module_type_id" name="module_type_id"
                                onchange="calculateSystemSize()">
                                <option value="">Select Module Type</option>
                                @foreach ($modules as $module)
                                    <option {{ $customer->module_type_id == $module->id ? 'selected' : '' }}
                                        value="{{ $module->id }}">{{ $module->name }}</option>
                                @endforeach
                            </select>
                            @error('module_type_id')
                                <div class="text-danger mt-2">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="col-sm-4">
                            <label class="form-label premium-label">Panel Qty</label>
                            <input type="text" class="form-control premium-input" id="panel_qty" name="panel_qty"
                                placeholder="Enter panel quantity" onblur="calculateSystemSizeAmount()"
                                value="{{ $customer->panel_qty }}">
                            @error('panel_qty')
                                <div class="text-danger mt-2">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="col-sm-4">
                            <label class="form-label premium-label">System Size</label>
                            <input type="text" class="form-control premium-input" id="module_qty" name="module_qty"
                                placeholder="System size" value="{{ $customer->module_value }}">
                            @error('module_qty')
                                <div class="text-danger mt-2">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="col-sm-4">
                            <label class="form-label premium-label">Inverter Qty</label>
                            <input type="text" class="form-control premium-input" id="inverter_qty"
                                name="inverter_qty" placeholder="Inverter quantity"
                                value="{{ $customer->inverter_qty }}">
                            @error('inverter_qty')
                                <div class="text-danger mt-2">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="col-sm-4">
                            <label class="form-label premium-label">New Construction?</label>
                            <select class="form-select select2 premium-input" id="adu" name="adu">
                                <option value="">Select</option>
                                <option @selected(($customer->project?->is_adu ?? $customer->is_adu) == 1) value="1">Yes</option>
                                <option @selected(($customer->project?->is_adu ?? $customer->is_adu) == 0) value="0">No</option>
                            </select>
                            @error('adu')
                                <div class="text-danger mt-2">{{ $message }}</div>
                            @enderror
                        </div>
                        <div id="loadIdDiv" class="col-sm-6">
                            <label class="form-label premium-label">Loan Id</label>
                            <input type="text" class="form-control premium-input" id="loanId" name="loanId"
                                placeholder="Enter loan ID" value="{{ $customer->loan_id }}">
                            @error('loanId')
                                <div class="text-danger mt-2">{{ $message }}</div>
                            @enderror
                        </div>
                        <div id="soldProductionValueDiv" class="col-sm-6">
                            <label class="form-label premium-label">Sold Production Value</label>
                            <input type="text" class="form-control premium-input" id="sold_production_value"
                                name="sold_production_value" placeholder="Enter sold production value"
                                value="{{ $customer->sold_production_value }}">
                            @error('sold_production_value')
                                <div class="text-danger mt-2">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="col-sm-12">
                            <label class="form-label premium-label">Notes</label>
                            <textarea class="form-control premium-input" id="notes" name="notes" rows="3"
                                placeholder="Enter notes">{{ $customer->notes }}</textarea>
                            @error('notes')
                                <div class="text-danger mt-2">{{ $message }}</div>
                            @enderror
                        </div>
                    </div>
                </div>

                <div class="premium-section">
                    <h5 class="fw-bold mb-4" style="color: #2d3748;">
                        <i class="icofont-plus-square me-2"></i>Adders
                    </h5>
                    <div class="row g-3 mb-3">
                        <div class="col-sm-3">
                            <label class="form-label premium-label">Adders</label>
                            <select class="form-select select2 premium-input" id="adders" name="adders">
                                <option value="">Select Adders</option>
                                @foreach ($adders as $adder)
                                    <option value="{{ $adder->id }}">{{ $adder->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-sm-3">
                            <label class="form-label premium-label">UOM</label>
                            <select class="form-select select2 premium-input" id="uom">
                                <option value="">Select UOM</option>
                                @foreach ($uoms as $uom)
                                    <option value="{{ $uom->id }}">{{ $uom->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-sm-3">
                            <label class="form-label premium-label">Amount</label>
                            <input type="text" class="form-control premium-input" id="amount" name="amount"
                                placeholder="Enter amount">
                        </div>
                        <div class="col-sm-3 d-flex align-items-end">
                            <button type="button" id="btnAdder" class="btn premium-btn w-100">
                                <i class="icofont-plus me-2"></i>Add
                            </button>
                        </div>
                    </div>
                    <table id="adderTable" class="table premium-table">
                        <thead>
                            <tr>
                                <th>No.</th>
                                <th>Adder</th>
                                <th>Unit</th>
                                <th>Amount</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($customer->adders as $key => $adder)
                                @php $index = ++$key; @endphp
                                <tr id="row{{ $key }}">
                                    <input type="hidden" value="{{ $adder->adder_type_id }}" name="adders[]" />
                                    <input type="hidden" value="{{ $adder->adder_unit_id }}" name="uom[]" />
                                    <input type="hidden" value="{{ $adder->amount }}" name="amount[]" />
                                    <td>{{ $index }}</td>
                                    <td>{{ $adder->type->name }}</td>
                                    <td>{{ $adder->unit->name }}</td>
                                    <td>{{ $adder->amount }}</td>
                                    <td>
                                        <i style='cursor: pointer;' class='icofont-trash text-danger'
                                            onClick="deleteItem('{{ $index }}')"> Delete</i>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                <div class="premium-section">
                    <h5 class="fw-bold mb-4" style="color: #2d3748;">
                        <i class="icofont-dollar me-2"></i>Customer Financing
                    </h5>
                    <div class="row g-3">
                        <div class="col-sm-3">
                            <label class="form-label premium-label">Finance Option</label>
                            <select class="form-select select2 premium-input" id="finance_option_id"
                                name="finance_option_id">
                                <option value="">Select Finance Option</option>
                                @foreach ($financeoptions as $financeOption)
                                    <option
                                        {{ $customer->finances->finance_option_id == $financeOption->id ? 'selected' : '' }}
                                        value="{{ $financeOption->id }}"
                                        data-dealer-fee-base="{{ $financeOption->chargesDealerFeeOnCustomerPortion() ? 'customer_portion' : 'contract_amount' }}">{{ $financeOption->name }}{{ $financeOption->trashed() ? ' (deleted)' : '' }}</option>
                                @endforeach
                            </select>
                            @error('finance_option_id')
                                <div class="text-danger mt-2">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="col-sm-3 loandiv">
                            <label class="form-label premium-label">Loan Term</label>
                            <select class="form-select select2 premium-input" id="loan_term_id" name="loan_term_id">
                                <option value="">Select Loan Term</option>
                            </select>
                            @error('loan_term_id')
                                <div class="text-danger mt-2">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="col-sm-3 loandiv">
                            <label class="form-label premium-label">Loan Apr</label>
                            <select class="form-select select2 premium-input" id="loan_apr_id" name="loan_apr_id">
                                <option value="">Select Loan Apr</option>
                            </select>
                            @error('loan_apr_id')
                                <div class="text-danger mt-2">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="col-sm-3">
                            <label class="form-label premium-label">Contract Amount</label>
                            <input type="text" class="form-control premium-input" id="contract_amount"
                                name="contract_amount" placeholder="0" onblur="dealerFee()"
                                data-tpo-credit="{{ $customer->finances->third_party_credit }}"
                                value="{{ $customer->finances->contract_amount }}">
                            @error('contract_amount')
                                <div class="text-danger mt-2">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="col-sm-3">
                            <label class="form-label premium-label">Redline Costs</label>
                            <input type="text" class="form-control premium-input" id="redline_costs"
                                name="redline_costs" placeholder="0" value="{{ $customer->finances->redline_costs }}">
                            @error('redline_costs')
                                <div class="text-danger mt-2">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="col-sm-3">
                            <label class="form-label premium-label">Adders</label>
                            <input type="text" class="form-control premium-input" id="adders_amount"
                                name="adders_amount" placeholder="0" value="{{ $customer->finances->adders }}">
                            @error('adders')
                                <div class="text-danger mt-2">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="col-sm-3">
                            <label class="form-label premium-label">Commission</label>
                            <input type="text" class="form-control premium-input" id="commission" name="commission"
                                placeholder="0" value="{{ $customer->finances->commission }}">
                            @error('commission')
                                <div class="text-danger mt-2">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="col-sm-3">
                            <label class="form-label premium-label">Dealer Fee</label>
                            <input readonly type="text" class="form-control premium-input" id="dealer_fee"
                                name="dealer_fee" placeholder="0" value="{{ $customer->finances->dealer_fee }}">
                            @error('dealer_fee')
                                <div class="text-danger mt-2">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="col-sm-3">
                            <label class="form-label premium-label">Dealer Fee Amount</label>
                            <input type="text" class="form-control premium-input" id="dealer_fee_amount"
                                name="dealer_fee_amount" placeholder="0"
                                value="{{ $customer->finances->dealer_fee_amount }}">
                            @error('dealer_fee_amount')
                                <div class="text-danger mt-2">{{ $message }}</div>
                            @enderror
                        </div>
                    </div>
                </div>

                <div class="premium-section">
                    <h5 class="fw-bold mb-4" style="color: #2d3748;">
                        <i class="icofont-calendar me-2"></i>Site Survey Scheduling
                    </h5>
                    <p class="text-muted">After updating the intake form, you can schedule a site survey for this project.
                    </p>
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" id="schedule_survey" name="schedule_survey"
                            value="1">
                        <label class="form-check-label" for="schedule_survey">
                            Schedule Site Survey after submission
                        </label>
                    </div>
                </div>

                <div class="premium-section" id="departmentReviewSection" style="display: none;">
                    <h5 class="fw-bold mb-4" style="color: #2d3748;">
                        <i class="icofont-building me-2"></i>Department Review Fields
                    </h5>
                    <div class="row g-3 mb-4">
                        <div class="col-sm-3">
                            <label for="utility_company" class="form-label premium-label">Utility Company</label>
                            <select class="form-select" aria-label="Default select HOA" wire:model.live="utility_company"
                                id="utility_company" name="utility_company">
                                <option value="">Select Utility Company</option>
                                @foreach ($utilityCompanies as $utility)
                                    <option value="{{ $utility->name }}">{{ $utility->name }}</option>
                                @endforeach
                            </select>

                            <div id="utility_company_message" class="text-danger message mt-2"></div>
                        </div>

                        <div class="col-sm-3">
                            <label for="ntp_approval_date" class="form-label premium-label">NTP Approval Date</label>
                            <input class="form-control premium-input" type="date" id="ntp_approval_date"
                                name="ntp_approval_date">
                            <div id="ntp_approval_date_message" class="text-danger message mt-2"></div>
                        </div>
                        <div class="col-sm-3">
                            <label for="hoa" class="form-label premium-label">HOA</label>
                            <select class="form-select premium-input" id="hoa" name="hoa">
                                <option value="">Select HOA</option>
                                <option value="yes">Yes</option>
                                <option value="no">No</option>
                            </select>
                        </div>
                        <div class="col-sm-3" id="hoa_select" style="display:none;">
                            <label for="hoa_phone_number" class="form-label premium-label">HOA Phone Number</label>
                            <input class="form-control premium-input" type="text" id="hoa_phone_number"
                                name="hoa_phone_number">
                            <div id="hoa_phone_number_message" class="text-danger message mt-2"></div>
                        </div>
                    </div>

                    <h6 class="fw-bold mb-3" style="color: #2d3748;">
                        <i class="icofont-file-pdf me-2"></i>Required Documents
                    </h6>
                    <div class="row g-3">
                        <div class="col-sm-6">
                            <label for="contract_pdf" class="form-label premium-label">Contract.pdf</label>
                            <input class="form-control premium-input" type="file" id="contract_pdf"
                                name="contract_pdf" accept=".pdf">
                            <div id="contract_pdf_message" class="text-danger message mt-2"></div>
                        </div>
                        <div class="col-sm-6">
                            <label for="cpuc_pdf" class="form-label premium-label">CPUC.pdf</label>
                            <input class="form-control premium-input" type="file" id="cpuc_pdf" name="cpuc_pdf"
                                accept=".pdf">
                            <div id="cpuc_pdf_message" class="text-danger message mt-2"></div>
                        </div>
                        <div class="col-sm-6">
                            <label for="disclosure_document" class="form-label premium-label">Disclosure Document</label>
                            <input class="form-control premium-input" type="file" id="disclosure_document"
                                name="disclosure_document" accept=".pdf">
                            <div id="disclosure_document_message" class="text-danger message mt-2"></div>
                        </div>
                        <div class="col-sm-6">
                            <label for="electronic_signature" class="form-label premium-label">Electronic Signature
                                Certificate</label>
                            <input class="form-control premium-input" type="file" id="electronic_signature"
                                name="electronic_signature" accept=".pdf">
                            <div id="electronic_signature_message" class="text-danger message mt-2"></div>
                        </div>
                        <div class="col-sm-6">
                            <label for="utility_bill" class="form-label premium-label">Utility Bill</label>
                            <input class="form-control premium-input" type="file" id="utility_bill"
                                name="utility_bill" accept=".pdf">
                            <div id="utility_bill_message" class="text-danger message mt-2"></div>
                        </div>
                    </div>
                </div>

                <div class="text-center mt-4">
                    <button type="submit" class="btn premium-btn btn-lg px-5">
                        <i class="icofont-save me-2"></i>Update Intake Form
                    </button>
                </div>
            </form>
        </div>
    </div>
@endsection

@section('scripts')
    @include('partials.phone-mask')
    @include('customer.partials.site-label-script')
    <script>
        var moduleCost = 0;
        var systemSize = 0;
        var baseCost = 0;
        $(document).ready(function() {
            $(".loandiv").css("display", "none");
            $("#soldProductionValueDiv").css("display", "none");
            $("#loadIdDiv").css("display", "none");
            getFinanceOptionById({{ $customer->finances->finance_option_id }});
        });
    </script>
    <script src="{{ asset('customer/create.js') }}?v={{ filemtime(public_path('customer/create.js')) }}"></script>
@endsection
