@extends('layouts.master')
@section('title', 'Create Customer')
@section('content')
    @include('operations.partials.index-styles')
    <style>
        .customer-section-card .card-title {
            align-items: center;
            display: flex;
            gap: 8px;
        }

        .customer-section-card .section-icon {
            align-items: center;
            background: rgba(255, 193, 143, 0.13);
            border: 1px solid rgba(238, 143, 69, 0.28);
            border-radius: 999px;
            color: #9a3412;
            display: inline-flex;
            height: 30px;
            justify-content: center;
            width: 30px;
        }
    </style>
    <div class="w-100">
        <div class="operation-page-header">
            <div>
                <h1 class="operation-page-title">Customer</h1>
                <p class="operation-page-subtitle">Create a customer with system configuration, adders, and financing in one
                    form.</p>
            </div>
            <a href="{{ route('customers.index') }}" class="btn btn-outline-secondary" id="openemployee">
                <i class="icofont-arrow-left me-2"></i>Back to List
            </a>
        </div>

        <form class="operation-form" id="form" method="post" action="{{ route('customers.store') }}"
            enctype="multipart/form-data">
            @csrf
            <input type="hidden" id="overwrite_base_price" name="overwrite_base_price"
                value="{{ old('overwrite_base_price', 0) }}" />
            <input type="hidden" id="overwrite_panel_price" name="overwrite_panel_price"
                value="{{ old('overwrite_panel_price', 0) }}" />
            <div class="card operation-card customer-section-card mb-3">
                <div class="card-header">
                    <h4 class="card-title"><span class="section-icon"><i class="icofont-user"></i></span>Customer
                        Information</h4>
                </div>
                <div class="card-body">
                    <div class="row g-3 mb-3">
                        <div class="col-sm-4 mb-3">
                            <label for="exampleFormControlInput877" class="form-label">First Name</label>
                            <input type="text" class="form-control" id="first_name" name="first_name"
                                placeholder="First Name" value="{{ old('first_name') }}">
                            @error('first_name')
                                <div class="text-danger message mt-2">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="col-sm-4 mb-3">
                            <label for="exampleFormControlInput877" class="form-label">Last Name</label>
                            <input type="text" class="form-control" id="last_name" name="last_name"
                                placeholder="Last Name" value="{{ old('last_name') }}">
                            @error('last_name')
                                <div class="text-danger message mt-2">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="col-sm-4 mb-3">
                            <label for="exampleFormControlInput877" class="form-label">Street</label>
                            <input type="text" class="form-control" id="street" name="street" placeholder="Street"
                                value="{{ old('street') }}">
                            @error('street')
                                <div class="text-danger message mt-2">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="col-sm-4 mb-3">
                            <label for="exampleFormControlInput877" class="form-label">City</label>
                            <input type="text" class="form-control" id="city" name="city" placeholder="City"
                                value="{{ old('city') }}">
                            @error('city')
                                <div class="text-danger message mt-2">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="col-sm-4 mb-3">
                            <label for="exampleFormControlInput877" class="form-label">State</label>
                            <input type="text" class="form-control" id="state" name="state" placeholder="State"
                                value="{{ old('state') }}">
                            @error('state')
                                <div class="text-danger message mt-2">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="col-sm-4 mb-3">
                            <label for="exampleFormControlInput877" class="form-label">Zip Code</label>
                            <input type="text" class="form-control" id="zipcode" name="zipcode" placeholder="Zip Code"
                                value="{{ old('zipcode') }}">
                            @error('zipcode')
                                <div class="text-danger message mt-2">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="col-sm-4 mb-3">
                            <label for="exampleFormControlInput877" class="form-label">Phone</label>
                            <input type="text" class="form-control" id="phone" name="phone" data-phone-mask
                                value="{{ old('phone') }}">
                            @error('phone')
                                <div class="text-danger message mt-2">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="col-sm-4 mb-3">
                            <label for="exampleFormControlInput877" class="form-label">Email</label>
                            <input type="text" class="form-control" id="email" name="email"
                                placeholder="Email" value="{{ old('email') }}">
                            @error('email')
                                <div class="text-danger message mt-2">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="col-sm-4 mb-3">
                            <label for="exampleFormControlInput877" class="form-label">Preferred Language</label>
                            <input type="text" class="form-control" id="preferred_language" name="preferred_language"
                                placeholder="Preferred Language" value="{{ old('preferred_language') }}">
                            @error('preferred_language')
                                <div class="text-danger message mt-2">{{ $message }}</div>
                            @enderror
                        </div>
                        @include('customer.partials.site-label', ['value' => old('site_label')])
                    </div>
                </div>

                <div class="card operation-card customer-section-card ">
                    <div class="card-header">
                        <h4 class="card-title"><span class="section-icon"><i class="icofont-briefcase"></i></span>Sales &
                            Partner Information</h4>
                    </div>
                    <div class="card-body">
                        <div class="row g-3 mb-3">
                            <div class="col-sm-4">
                                <label for="sold_date" class="form-label">Sold Date</label>
                                <input type="date" class="form-control" id="sold_date" name="sold_date"
                                    placeholder="Sold Date" value="{{ old('sold_date') }}">
                                @error('sold_date')
                                    <div class="text-danger message mt-2">{{ $message }}</div>
                                @enderror
                            </div>
                            <div class="col-sm-4">
                                <label class="form-label">Sales Partner</label>
                                <select class="form-select select2" aria-label="Default select Sales Partner"
                                    id="sales_partner_id" name="sales_partner_id">
                                    <option value="">Select Sales Partner</option>
                                    @foreach ($partners as $partner)
                                        <option value="{{ $partner->id }}"
                                            {{ old('sales_partner_id') == $partner->id ? 'selected' : '' }}>
                                            {{ $partner->name }}
                                        </option>
                                    @endforeach
                                </select>
                                @error('sales_partner_id')
                                    <div class="text-danger message mt-2">{{ $message }}</div>
                                @enderror
                            </div>
                            <div class="col-sm-4">
                                <label class="form-label">Sales Partner User</label>
                                <select class="form-select select2" aria-label="Default select Sales Partner"
                                    id="sales_partner_user_id" name="sales_partner_user_id">
                                    <option value="">Select Sales Partner User</option>
                                </select>
                                @error('sales_partner_user_id')
                                    <div class="text-danger message mt-2">{{ $message }}</div>
                                @enderror
                            </div>
                        </div>
                    </div>
                </div>

                <div class="card operation-card customer-section-card mb-3">
                    <div class="card-header">
                        <h4 class="card-title"><span class="section-icon"><i
                                    class="icofont-solar-panel"></i></span>System Configuration</h4>
                    </div>
                    <div class="card-body">
                        <div class="row g-3 mb-3">
                            <div class="col-sm-4">
                                <label class="form-label">Inverter Type</label>
                                <select class="form-select select2" aria-label="Default select Inverter Type"
                                    id="inverter_type_id" name="inverter_type_id" onchange="getRedlineCost()">
                                    <option value="">Select Inverter Type</option>
                                    @foreach ($inverter_types as $inverter)
                                        <option value="{{ $inverter->id }}"
                                            {{ old('inverter_type_id') == $inverter->id ? 'selected' : '' }}>
                                            {{ $inverter->name }}
                                        </option>
                                    @endforeach
                                </select>
                                @error('inverter_type_id')
                                    <div class="text-danger message mt-2">{{ $message }}</div>
                                @enderror
                            </div>

                            <div class="col-sm-4">
                                <label class="form-label">Module Type</label>
                                <select class="form-select select2" aria-label="Default select Module Type"
                                    id="module_type_id" name="module_type_id" onchange="calculateSystemSize()">
                                    <option value="">Select Module Type</option>
                                    @foreach ($modules as $module)
                                        <option value="{{ $module->id }}"
                                            {{ old('module_type_id') == $module->id ? 'selected' : '' }}>
                                            {{ $module->inverter->name . ' ' . $module->name }}
                                        </option>
                                    @endforeach
                                </select>
                                @error('module_type_id')
                                    <div class="text-danger message mt-2">{{ $message }}</div>
                                @enderror
                            </div>


                            <div class="col-sm-4">
                                <label for="code" class="form-label">Panel Qty</label>
                                <input type="text" class="form-control" id="panel_qty" name="panel_qty"
                                    placeholder="Panel Qty" onblur="calculateSystemSizeAmount()"
                                    value="{{ old('panel_qty') }}">
                                @error('panel_qty')
                                    <div class="text-danger message mt-2">{{ $message }}</div>
                                @enderror
                            </div>
                           
                            <div class="col-sm-4 mb-3">
                                <label for="exampleFormControlInput877" class="form-label">System Size</label>
                                <input type="text" class="form-control" id="module_qty" name="module_qty"
                                    placeholder="System Size" value="{{ old('module_qty') }}">
                                @error('module_qty')
                                    <div class="text-danger message mt-2">{{ $message }}</div>
                                @enderror
                            </div>
                            <div class="col-sm-4 mb-3">
                                <label for="exampleFormControlInput877" class="form-label">Inverter Qty</label>
                                <input type="text" class="form-control" id="inverter_qty" name="inverter_qty"
                                    placeholder="Inverter Qty" value="{{ old('inverter_qty') }}">
                                @error('inverter_qty')
                                    <div class="text-danger message mt-2">{{ $message }}</div>
                                @enderror
                            </div>

                            <div class="col-sm-4 mt-4">
                                <label for="adu" class="form-label">New Construction?</label></br>
                                <select class="form-select select2" aria-label="New Construction" id="adu"
                                    name="adu">
                                    <option value="">Select</option>
                                    <option value="1" {{ old('adu') === '1' ? 'selected' : '' }}>Yes</option>
                                    <option value="0" {{ old('adu', '0') === '0' ? 'selected' : '' }}>No</option>
                                </select>
                                @error('adu')
                                    <div class="text-danger message mt-2">{{ $message }}</div>
                                @enderror
                            </div>

                            <div id="loadIdDiv" class="col-sm-4 ">
                                <label for="exampleFormControlInput877" class="form-label">Loan Id</label>
                                <input type="text" class="form-control" id="loanId" name="loanId"
                                    placeholder="loan Id" value="{{ old('loanId') }}">
                                @error('loanId')
                                    <div class="text-danger message mt-2">{{ $message }}</div>
                                @enderror
                            </div>

                            <div id="soldProductionValueDiv" class="col-sm-4 ">
                                <label for="exampleFormControlInput877" class="form-label">Sold Production Value</label>
                                <input type="text" class="form-control" id="sold_production_value"
                                    name="sold_production_value" placeholder="Sold Production Value"
                                    value="{{ old('sold_production_value') }}">
                                @error('sold_production_value')
                                    <div class="text-danger message mt-2">{{ $message }}</div>
                                @enderror
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="card operation-card customer-section-card mb-3">
                <div class="card-header">
                    <h4 class="card-title"><span class="section-icon"><i class="icofont-plus-square"></i></span>Adders
                    </h4>
                </div>
                <div class="card-body">
                    <div class="row g-3 mb-3">
                        <div class="col-sm-3 mb-3">
                            <label for="adders" class="form-label">Adders</label>
                            <select class="form-select select2" aria-label="Default select Adders" id="adders"
                                name="adders">
                                <option value="">Select Adders</option>
                                @foreach ($adders as $adder)
                                    <option value="{{ $adder->id }}">
                                        {{ $adder->name }}
                                    </option>
                                @endforeach
                            </select>
                        </div>
                        <!-- <div class="col-sm-3 mb-3">
                                                                <label for="sub_type" class="form-label">Sub Type</label>
                                                                <select class="form-select select2" aria-label="Default select Sub Type" id="sub_type" name="sub_type">
                                                                    <option value="">Select Sub Type</option>
                                                                </select>
                                                            </div> -->
                        <div class="col-sm-3 mb-3">
                            <label for="uom" class="form-label">UOM</label>
                            <select class="form-select select2" aria-label="Default select UOM" id="uom">
                                <option value="">Select UOM</option>
                                @foreach ($uoms as $uom)
                                    <option value="{{ $uom->id }}">
                                        {{ $uom->name }}
                                    </option>
                                @endforeach
                            </select>
                            @error('uom')
                                <div class="text-danger message mt-2">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="col-sm-3 mb-3">
                            <label for="amount" class="form-label">Amount</label>
                            <input type="text" class="form-control" id="amount" name="amount"
                                placeholder="Adders Amount">
                            @error('amount')
                                <div class="text-danger message mt-2">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="col-sm-3 mt-5">
                            <button type="button" id="btnAdder" class="btn btn-primary"><i
                                    class="icofont-save me-2 fs-6"></i>Add</button>
                        </div>
                    </div>
                    </hr>
                    <div class="table-responsive">
                        <table id="adderTable" class="table table-hover operation-table">
                            <thead>
                                <tr>
                                    <th>No.</th>
                                    <th>Adder</th>
                                    <!-- <th>Sub Adders</th> -->
                                    <th>Unit</th>
                                    <th>Amount</th>
                                    <th>Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach (old('uom', []) as $key => $oldUomId)
                                    @php
                                        $oldAdderId = old("adders.$key");
                                        $oldAmount = old("amount.$key");
                                        $oldAdder = $adders->firstWhere('id', $oldAdderId);
                                        $oldUom = $uoms->firstWhere('id', $oldUomId);
                                        $index = $key + 1;
                                    @endphp
                                    @if ($oldAdder && $oldUom)
                                        <tr id="row{{ $index }}">
                                            <input type="hidden" value="{{ $oldAdderId }}" name="adders[]" />
                                            <input type="hidden" value="{{ $oldUomId }}" name="uom[]" />
                                            <input type="hidden" value="{{ $oldAmount }}" name="amount[]" />
                                            <td>{{ $index }}</td>
                                            <td>{{ $oldAdder->name }}</td>
                                            <td>{{ $oldUom->name }}</td>
                                            <td>{{ $oldAmount }}</td>
                                            <td>
                                                <i style='cursor: pointer;' class='icofont-trash text-danger'
                                                    onClick="deleteItem('{{ $index }}')"> Delete</i>
                                            </td>
                                        </tr>
                                    @endif
                                @endforeach
                            </tbody>
                        </table>
                    </div> <!-- Adders Area End -->
                </div>
            </div>

            <div class="card operation-card customer-section-card mb-3">
                <div class="card-header">
                    <h4 class="card-title"><span class="section-icon"><i class="icofont-dollar"></i></span>Customer
                        Financing</h4>
                </div>
                <div class="card-body">
                    <div class="row g-3 mb-3">
                        <div class="col-sm-3 mb-3">
                            <label for="finance_option_id" class="form-label">Finance Option</label>
                            <select class="form-select select2" aria-label="Default select Finance Option"
                                id="finance_option_id" name="finance_option_id">
                                <option value="">Select Finance Option</option>
                                @foreach ($financeoptions as $financeOption)
                                    <option value="{{ $financeOption->id }}"
                                        data-tpo-split="{{ $financeOption->usesCustomerPortion() ? 1 : 0 }}"
                                        data-dealer-fee-base="{{ $financeOption->chargesDealerFeeOnCustomerPortion() ? 'customer_portion' : 'contract_amount' }}"
                                        {{ old('finance_option_id') == $financeOption->id ? 'selected' : '' }}>
                                        {{ $financeOption->name }}
                                    </option>
                                @endforeach
                            </select>
                            @error('finance_option_id')
                                <div class="text-danger message mt-2">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="col-sm-3 mb-3 loandiv">
                            <label for="loan_term_id" class="form-label">Loan Term</label>
                            <select class="form-select select2" aria-label="Default select Loan Term" id="loan_term_id"
                                name="loan_term_id">
                                <option value="">Select Loan Term</option>
                            </select>
                            @error('loan_term_id')
                                <div class="text-danger message mt-2">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="col-sm-3 mb-3 loandiv">
                            <label for="loan_apr_id" class="form-label">Loan Apr</label>
                            <select class="form-select select2" aria-label="Default select Loan Apr" id="loan_apr_id"
                                name="loan_apr_id">
                                <option value="">Select Loan Apr</option>
                            </select>
                            @error('loan_apr_id')
                                <div class="text-danger message mt-2">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="col-sm-3 mb-3">
                            <label for="contract_amount" class="form-label">Contract Amount</label>
                            <input type="text" class="form-control" id="contract_amount" name="contract_amount"
                                placeholder="Contract Amount" onblur="dealerFee()"
                                value="{{ old('contract_amount', 0) }}">
                            @error('contract_amount')
                                <div class="text-danger message mt-2">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="col-sm-3 mb-3 prepaidPPADiv" style="display: none;">
                            <label for="solar_tpo_credit" class="form-label">Solar TPO Credit</label>
                            <input type="text" class="form-control" id="solar_tpo_credit" name="solar_tpo_credit"
                                placeholder="Solar TPO Credit" value="{{ old('solar_tpo_credit', 0) }}">
                            @error('solar_tpo_credit')
                                <div class="text-danger message mt-2">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="col-sm-3 mb-3 prepaidPPADiv" style="display: none;">
                            <label for="battery_tpo_credit" class="form-label">Battery TPO Credit</label>
                            <input type="text" class="form-control" id="battery_tpo_credit" name="battery_tpo_credit"
                                placeholder="Battery TPO Credit" value="{{ old('battery_tpo_credit', 0) }}">
                            @error('battery_tpo_credit')
                                <div class="text-danger message mt-2">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="col-sm-3 mb-3 prepaidPPADiv" style="display: none;">
                            <label for="customer_portion" class="form-label">Customer Portion</label>
                            <input readonly type="text" class="form-control" id="customer_portion"
                                name="customer_portion" placeholder="Customer Portion"
                                value="{{ old('customer_portion', 0) }}">
                            @error('customer_portion')
                                <div class="text-danger message mt-2">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="col-sm-3 mb-3">
                            <label for="redline_costs" class="form-label">Redline Costs</label>
                            <input type="text" class="form-control" id="redline_costs" name="redline_costs"
                                placeholder="Redline Costs" value="{{ old('redline_costs', 0) }}">
                            @error('redline_costs')
                                <div class="text-danger message mt-2">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="col-sm-3 mb-3">
                            <label for="adders" class="form-label">Adders</label>
                            <input type="text" class="form-control" id="adders_amount" name="adders_amount"
                                placeholder="Adders" value="{{ old('adders_amount', 0) }}">
                            @error('adders')
                                <div class="text-danger message mt-2">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="col-sm-3 mb-3">
                            <label for="commission" class="form-label">Commission</label>
                            <input type="text" class="form-control" id="commission" name="commission"
                                placeholder="Commission" value="{{ old('commission', 0) }}">
                            @error('commission')
                                <div class="text-danger message mt-2">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="col-sm-3 mb-3">
                            <label for="dealer_fee" class="form-label">Dealer Fee</label>
                            <input readonly type="text" class="form-control" id="dealer_fee" name="dealer_fee"
                                placeholder="Dealer Fee" value="{{ old('dealer_fee', 0) }}">
                            @error('dealer_fee')
                                <div class="text-danger message mt-2">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="col-sm-3 mb-3">
                            <label for="dealer_fee_amount" class="form-label">Dealer Fee Amount</label>
                            <input type="text" class="form-control" id="dealer_fee_amount" name="dealer_fee_amount"
                                placeholder="Dealer Fee Amount" value="{{ old('dealer_fee_amount', 0) }}">
                            @error('dealer_fee_amount')
                                <div class="text-danger message mt-2">{{ $message }}</div>
                            @enderror
                        </div>
                    </div>
                </div>
            </div>

            <div class="operation-actions">
                <button type="submit" class="btn btn-primary"><i class="icofont-save me-2 fs-6"></i>Create</button>
            </div>
        </form>
    </div>
@endsection
@section('scripts')
    @include('partials.phone-mask')
    @include('customer.partials.site-label-script')
    <script>
        var moduleCost = 0;
        var systemSize = 0;
        var baseCost = 0;
        var oldSalesPartnerUserId = @json(old('sales_partner_user_id'));
        var oldFinanceOptionId = @json(old('finance_option_id'));
        var oldLoanTermId = @json(old('loan_term_id'));
        var oldLoanAprId = @json(old('loan_apr_id'));
        var oldModuleTypeId = @json(old('module_type_id'));
        $(document).ready(function() {
            $(".loandiv").css("display", "none");
            $("#soldProductionValueDiv").css("display", "none");
            $("#loadIdDiv").css("display", "none");
            togglePrepaidPPAFields($("#finance_option_id").val());

            if ($("#sales_partner_id").val() != "") {
                loadSalesPartnerUsers($("#sales_partner_id").val(), oldSalesPartnerUserId);
            }

            if (oldFinanceOptionId) {
                getFinanceOptionById(oldFinanceOptionId, oldLoanTermId, oldLoanAprId);
            }

            if ($("#inverter_type_id").val() != "") {
                getRedlineCost(oldModuleTypeId, false);
            }

            if (oldModuleTypeId) {
                modulesType(oldModuleTypeId, true);
            }
        });

        function getFinanceOptionById(id, selectedLoanTermId = null, selectedLoanAprId = null) {
            if (!id) {
                return;
            }

            $.ajax({
                method: "POST",
                url: "{{ route('get.finance.option.by.id') }}",
                data: {
                    _token: "{{ csrf_token() }}",
                    id: id,
                },
                dataType: 'json',
                success: function(response) {
                    if (response.status == 200) {
                        let finance = response.finance_options;
                        if (finance.loan_id == 1) {
                            $("#loadIdDiv").css("display", "block");
                        } else {
                            $("#loadIdDiv").css("display", "none");
                        }
                        if (finance.production_requirements == 1) {
                            $("#soldProductionValueDiv").css("display", "block");
                        } else {
                            $("#soldProductionValueDiv").css("display", "none");
                        }
                        if (finance.dealer_fee == 1) {
                            $(".loandiv").css("display", "block");
                            getLoanTerms(id, selectedLoanTermId, selectedLoanAprId);
                        } else {
                            $(".loandiv").css("display", "none");
                            $("#dealer_fee").val(0);
                            $("#dealer_fee_amount").val(0);
                            calculateCommission()
                        }

                        togglePrepaidPPAFields(id);

                    } else {
                        console.log(response.message);
                    }
                },
                error: function(error) {
                    console.log(error.responseJSON.message);
                }
            })
        }
        $("#finance_option_id").change(function() {
            getFinanceOptionById($(this).val());
        });

        function getLoanTerms(id, selectedLoanTermId = null, selectedLoanAprId = null) {
            $.ajax({
                method: "POST",
                url: "{{ route('get.loan.terms') }}",
                data: {
                    _token: "{{ csrf_token() }}",
                    id: id,
                },
                dataType: 'json',
                success: function(response) {
                    $('#loan_term_id').empty();
                    $('#loan_term_id').append($('<option value="">Select Loan Term</soption>'));
                    $.each(response.terms, function(i, term) {
                        $('#loan_term_id').append($('<option ' + (selectedLoanTermId == term.id ?
                                'selected' : '') + ' value="' + term.id + '">' +
                            term.year + '</option>'));
                    });
                    if (selectedLoanTermId) {
                        getLoanAprs(selectedLoanTermId, selectedLoanAprId);
                    }
                },
                error: function(error) {
                    console.log(error.responseJSON.message);
                }
            })
        }
        $("#loan_term_id").change(function() {
            if ($(this).val() != "") {
                getLoanAprs($(this).val());
            }
        });

        function getLoanAprs(loanTermId, selectedLoanAprId = null) {
            $.ajax({
                method: "POST",
                url: "{{ route('get.loan.aprs') }}",
                data: {
                    _token: "{{ csrf_token() }}",
                    id: loanTermId,
                    finance_option_id: $("#finance_option_id").val(),
                },
                dataType: 'json',
                success: function(response) {
                    $('#loan_apr_id').empty();
                    $('#loan_apr_id').append($('<option value="">Select Loan Apr</soption>'));
                    $.each(response.aprs, function(i, apr) {
                        $('#loan_apr_id').append($('<option ' + (selectedLoanAprId == apr.id ?
                            'selected' : '') + ' value="' + apr.id + '">' + (apr
                            .apr * 100).toFixed(2) + '%</option>'));
                    });
                },
                error: function(error) {
                    console.log(error.responseJSON.message);
                }
            })
        }
        $("#loan_apr_id").change(function() {
            if ($(this).val() != "") {
                getDealerFee($(this).val())
            }
        });

        function getDealerFee(value) {
            $.ajax({
                method: "POST",
                url: "{{ route('get.dealer.fee') }}",
                data: {
                    _token: "{{ csrf_token() }}",
                    id: value,
                },
                dataType: 'json',
                success: function(response) {
                    dealerFee(response.dealerfee);
                    calculateCommission()

                },
                error: function(error) {
                    console.log(error.responseJSON.message);
                }
            })
        }

        function getRedlineCost(selectedModuleId = null, recalculate = true) {
            let panelQty = $("#panel_qty").val();
            let inverterType = $("#inverter_type_id").val();
            let overwriteBaseCost = $("#overwrite_base_price").val();
            overwriteBaseCost = parseFloat(overwriteBaseCost) || 0;
            let overwritePanelCost = $("#overwrite_panel_price").val();
            overwritePanelCost = parseFloat(overwritePanelCost) || 0;


            $.ajax({
                method: "POST",
                url: "{{ route('get.redline.cost') }}",
                data: {
                    _token: "{{ csrf_token() }}",
                    qty: panelQty,
                    inverterType: inverterType,
                },
                dataType: 'json',
                success: function(response) {
                    if (recalculate) {
                        $('#redline_costs').val('');
                    }
                    if (response.modules.length > 0) {
                        $("#module_type_id").empty();
                        $('#module_type_id').append($('<option  value="">Select Module Type</option>'));
                        $.each(response.modules, function(i, user) {
                            $('#module_type_id').append($('<option ' + (selectedModuleId == user.id ?
                                    'selected' : '') + ' value="' + user.id + '">' + user
                                .name + '</option>'));
                        });
                    }
                    baseCost = response.redlinecost;
                    if (recalculate) {
                        let redlinecost = response.redlinecost + overwriteBaseCost;
                        $('#redline_costs').val(redlinecost);
                    }

                },
                error: function(error) {
                    console.log(error.responseJSON.message);
                }
            })
            if (!recalculate) {
                return;
            }
            setTimeout(() => {
                if (panelQty != "" && inverterType != "") {
                    let moduleQty = $("#module_qty").val();
                    $("#module_qty").val(panelQty * moduleQty);
                    let totalOverwritePanelCost = overwritePanelCost * panelQty;
                    let redlinecost = baseCost + (panelQty * moduleCost) + overwriteBaseCost +
                        totalOverwritePanelCost;
                    $("#redline_costs").val(redlinecost);
                }
            }, 2000);
            // }
            calculateCommission()
        }

        function modulesType(id, preserveSystemSize = false, callback = null) {
            if (id != "") {
                $("#inverter_type_id").prop("disabled", false)
                $.ajax({
                    method: "POST",
                    url: "{{ route('get.module.types') }}",
                    data: {
                        _token: "{{ csrf_token() }}",
                        id: id,
                        inverterTypeId: $("#inverter_type_id").val()
                    },
                    dataType: 'json',
                    success: function(response) {
                        moduleCost = response.types.amount;
                        systemSize = response.types.value;
                        if (!preserveSystemSize) {
                            $("#module_qty").val(systemSize);
                        }
                        if (typeof callback === 'function') {
                            callback();
                        }
                    },
                    error: function(error) {
                        console.log(error.responseJSON.message);
                    }
                })
            } else {
                // $("#inverter_type_id").prop("disabled", true)
            }
        }


        function calculateSystemSize() {
            modulesType($("#module_type_id").val(), true, function() {
                applySystemSizeCalculation();
            });
        }

        function applySystemSizeCalculation() {
            let panelQtyValue = $("#panel_qty").val();
            let panelQty = parseFloat(panelQtyValue) || 0;
            let overwritePanelCost = parseFloat($("#overwrite_panel_price").val()) || 0;
            let overwriteBaseCost = parseFloat($("#overwrite_base_price").val()) || 0;
            let totalOverwritePanelCost = overwritePanelCost * panelQty;

            $("#module_qty").val(panelQtyValue !== "" ? panelQty * systemSize : systemSize);
            let redlinecost = baseCost + (panelQty * moduleCost) + totalOverwritePanelCost + overwriteBaseCost;
            $("#redline_costs").val(redlinecost);
            calculateCommission();
        }

        function calculateSystemSizeAmount() {
            applySystemSizeCalculation();
        }


        // Is this option's dealer fee charged on the Customer Portion rather than
        // the Contract Amount? "Dealer Fee Base" in Operations -> Finance Options,
        // carried on the option's data-dealer-fee-base.
        function dealerFeeOnCustomerPortion(financeOptionId) {
            if (!financeOptionId) {
                return false;
            }
            return $('#finance_option_id option[value="' + parseInt(financeOptionId) + '"]').data('dealer-fee-base') === 'customer_portion';
        }

        function dealerFee(value) {
            let dealerFee = (value != undefined ? value : parseFloat($("#dealer_fee").val()));
            let dealerPercentage = (dealerFee * 100).toFixed(2);
            let contractAmount = parseFloat($('#contract_amount').val());
            // Options set to "Dealer Fee Base = Customer Portion" (Wheelhouse) charge it on the portion.
            let dealerFeeBase = dealerFeeOnCustomerPortion($('#finance_option_id').val())
                ? (parseFloat($('#customer_portion').val()) || 0)
                : contractAmount;
            if (value != undefined) {
                $('#dealer_fee').val('');
                $('#dealer_fee').val(dealerPercentage);
            }
            if (dealerFeeBase != "" && value != undefined) {
                $('#dealer_fee_amount').val(value * dealerFeeBase);
            } else {
                $('#dealer_fee_amount').val((dealerFee / 100) * dealerFeeBase);
            }
            calculateCommission()
        }

        // Does this finance option split the contract into Solar + Battery TPO
        // Credit and a Customer Portion? Set per option by "TPO Credit Split" in
        // Operations -> Finance Options, carried on the option's data-tpo-split.
        function usesTpoSplit(financeOptionId) {
            if (!financeOptionId) {
                return false;
            }
            return String($('#finance_option_id option[value="' + parseInt(financeOptionId) + '"]').data('tpo-split')) === '1';
        }

        function togglePrepaidPPAFields(financeOptionId) {
            if (usesTpoSplit(financeOptionId)) {
                $(".prepaidPPADiv").show();
                calculateCustomerPortion();
            } else {
                $(".prepaidPPADiv").hide();
                $("#solar_tpo_credit, #battery_tpo_credit").val(0);
                $("#customer_portion").val(0);
            }
        }

        function calculateCustomerPortion() {
            let contractAmount = parseFloat($("#contract_amount").val()) || 0;
            let solarCredit = parseFloat($("#solar_tpo_credit").val()) || 0;
            let batteryCredit = parseFloat($("#battery_tpo_credit").val()) || 0;
            let customerPortion = contractAmount - solarCredit - batteryCredit;
            $("#customer_portion").val(customerPortion.toFixed(2));
        }

        $("#contract_amount, #solar_tpo_credit, #battery_tpo_credit").on('input blur', function() {
            let id = parseInt($("#finance_option_id").val());
            if (usesTpoSplit(id)) {
                calculateCustomerPortion();
                // Fee charged on the Customer Portion: recompute it on the new portion.
                if (dealerFeeOnCustomerPortion(id)) {
                    dealerFee();
                }
            }
        });

        function calculateCommission() {
            let contractAmount = parseFloat($("#contract_amount").val()) || 0;
            let dealerFeeAmount = parseFloat($("#dealer_fee_amount").val()) || 0;
            let redlineFee = parseFloat($("#redline_costs").val()) || 0;
            let adders = parseFloat($("#adders_amount").val()) || 0;
            let commission = contractAmount - dealerFeeAmount - redlineFee - adders;
            $("#commission").val(commission.toFixed(2));
        }

        $("#adders").change(function() {
            if ($(this).val() != "") {
                $.ajax({
                    method: "POST",
                    url: "{{ route('get.adders') }}",
                    data: {
                        _token: "{{ csrf_token() }}",
                        // subadder: $(this).val(),
                        adder: $(this).val(),
                    },
                    dataType: 'json',
                    success: function(response) {
                        let unitId = response.adders.adder_unit_id;
                        let price = parseFloat(response.adders.price) || 0;
                        let amount = price;
                        if (unitId == 3) {
                            let moduleQty = parseFloat($('#module_qty').val()) || 0;
                            amount = price * moduleQty;
                        } else if (unitId == 5) {
                            let panelQty = parseFloat($('#panel_qty').val()) || 0;
                            amount = price * panelQty;
                        }
                        $("#uom").val(unitId).change();
                        $("#amount").val(amount);
                    },
                    error: function(error) {
                        console.log(error.responseJSON.message);
                    }
                })
            }
        })

        $("#btnAdder").click(function() {


            let rowLength = $('#adderTable tbody').find('tr').length;
            let adders_id = $("#adders").val();
            // let subadder_id = $("#sub_type").val();
            let unit_id = $("#uom").val();
            let adders_name = $.trim($("#adders option:selected").text());
            // let subadder_name = $.trim($("#sub_type option:selected").text());
            let unit_name = $.trim($("#uom option:selected").text());
            // #amount already holds the final value (multiplied by qty on adder select), so no re-multiply here.
            let amount = $("#amount").val();
            let result = checkExistence(adders_id, unit_id);
            if (result == false) {
                let newRow = "<tr id='row" + (rowLength + 1) + "'>" +
                    '<input type="hidden" value="' + adders_id + '" name="adders[]" />' +
                    '<input type="hidden" value="' + unit_id + '" name="uom[]" />' +
                    '<input type="hidden" value="' + amount + '" name="amount[]" />' +


                    "<td>" + (rowLength + 1) + "</td>" +
                    "<td>" + adders_name + "</td>" +
                    "<td>" + unit_name + "</td>" +
                    "<td>" + amount + "</td>" +

                    "<td colspan='4'>&nbsp;&nbsp;<i style='cursor: pointer;' class='icofont-trash text-danger' onClick=deleteItem(" +
                    (rowLength + 1) + ")>Delete</i></td>" +
                    "</tr>";

                $("#adderTable > tbody").append(newRow);
                calculateAddersAmount();
                emptyControls();
            } else {
                alert("already added")
            }
        });

        function deleteItem(id) {
            $("#row" + id).remove();
            calculateAddersAmount();
            calculateCommission();
        }

        function editItem(id, addersId, uomId, amount) { //subAdderId
            $("#adders").val(addersId).change();
            $("#uom").val(uomId).change();
            $("#amount").val(amount).change();

        }
        //secondval
        function checkExistence(firstval, thirdval) {
            let result = false;
            $("#adderTable tbody tr").each(function(index) {
                let first = $(this).children().eq(0).val();
                let third = $(this).children().eq(2).val();
                if (firstval == first && thirdval == third) { //&& secondval == second
                    result = true;
                } else {
                    result = false;
                }
            });
            return result;
        }

        function calculateAddersAmount() {
            let adders_amount = 0;
            $("#adderTable tbody tr").each(function(index) {
                adders_amount += $(this).children().eq(6).text() * 1;
            });
            $("#adders_amount").val(adders_amount);
            calculateCommission();
        }

        function emptyControls() {
            $("#adders").val('').change();
            $("#uom").val('').change();
            $("#amount").val('');
        }

        // $("#sub_contractor_id").change(function() {
        //     $('#sub_contractor_user_id').empty();
        //     $.ajax({
        //         method: "POST",
        //         url: "{{ route('get.subcontractors.users') }}",
        //         data: {
        //             _token: "{{ csrf_token() }}",
        //             id: $(this).val(),
        //         },
        //         dataType: 'json',
        //         success: function(response) {
        //             $('#sub_contractor_user_id').append(
        //                 "<option value=''>Select Sub Contractor User</option> ");
        //             $.each(response.users, function(i, user) {
        //                 $('#sub_contractor_user_id').append($('<option  value="' + user.id +
        //                     '">' + user.name + '</option>'));
        //             });
        //         },
        //         error: function(error) {
        //             console.log(error.responseJSON.message);
        //         }
        //     })
        // })
        function loadSalesPartnerUsers(salesPartnerId, selectedUserId = null) {
            $('#sales_partner_user_id').empty();
            $.ajax({
                method: "POST",
                url: "{{ route('get.salespartnets.users') }}",
                data: {
                    _token: "{{ csrf_token() }}",
                    id: salesPartnerId,
                },
                dataType: 'json',
                success: function(response) {
                    $('#sales_partner_user_id').append(
                        "<option value=''>Select Sales Person User</option> ");
                    $.each(response.users, function(i, user) {
                        $('#sales_partner_user_id').append($('<option ' + (selectedUserId == user.id ?
                                'selected' : '') + ' value="' + user.id +
                            '">' + user.name + '</option>'));
                    });
                },
                error: function(error) {
                    console.log(error.responseJSON.message);
                }
            })
        }

        $("#sales_partner_id").change(function() {
            loadSalesPartnerUsers($(this).val());
        })

        $("#sales_partner_user_id").change(function() {
            $.ajax({
                method: "POST",
                url: "{{ route('sales.partner.overwrite.prices') }}",
                data: {
                    _token: "{{ csrf_token() }}",
                    id: $(this).val(),
                },
                dataType: 'json',
                success: function(response) {
                    $("#overwrite_base_price").val(response.overwrites.overwrite_base_price)
                    $("#overwrite_panel_price").val(response.overwrites.overwrite_panel_price)
                    getRedlineCost();
                    calculateSystemSize();
                    calculateSystemSizeAmount();

                },
                error: function(error) {
                    console.log(error.responseJSON.message);
                }
            })
        });
    </script>
@endsection
