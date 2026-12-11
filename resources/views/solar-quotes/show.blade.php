@extends('layouts.master')
@section('title', 'Solar Quote '.$quote->reference)
@section('content')
{{-- One quote from the public Solar Quote tool - docs/solar-quote.md.
     The figures are the snapshot the homeowner saw when they saved it. --}}
@include('solar-quotes._styles')
<div class="w-100">
    @if (session('success'))
    <div class="alert alert-primary" role="alert">{{ session('success') }}</div>
    @endif

    <div class="operation-page-header">
        <div>
            <a href="{{ route('solar-quotes.index') }}" class="sqq-sub"><i class="icofont-arrow-left"></i> All quotes</a>
            <h1 class="operation-page-title">{{ $quote->reference }} · {{ $quote->full_name }}</h1>
            <p class="operation-page-subtitle">
                <span class="sqq-badge {{ $quote->status }}">{{ $quote->status_label }}</span>
                Started {{ $quote->created_at->format('M j, Y g:i A') }}
                @if ($quote->submitted_at)
                · submitted {{ $quote->submitted_at->format('M j, Y g:i A') }}
                @endif
            </p>
        </div>
        @if ($quote->estimate_total)
        <div class="operation-summary">
            <span>Estimate</span>
            <strong>${{ number_format((float) $quote->estimate_low) }} - ${{ number_format((float) $quote->estimate_high) }}</strong>
        </div>
        @endif
    </div>

    <div class="row g-3">
        <div class="col-xl-7">
            <div class="card operation-card">
                <div class="card-header"><h4 class="card-title">Homeowner</h4></div>
                <div class="card-body">
                    <dl class="sqq-dl">
                        <dt>Name</dt><dd>{{ $quote->full_name }}</dd>
                        <dt>Email</dt><dd><a href="mailto:{{ $quote->email }}">{{ $quote->email }}</a></dd>
                        <dt>Phone</dt><dd><a href="tel:{{ preg_replace('/\D/', '', (string) $quote->phone) }}">{{ $quote->phone }}</a></dd>
                        <dt>Address</dt><dd>{{ $quote->address }}
                            @if ($quote->lat)
                            · <a href="https://www.google.com/maps/search/?api=1&query={{ $quote->lat }},{{ $quote->lng }}" target="_blank" rel="noopener">Open map</a>
                            @endif
                        </dd>
                        <dt>Utility</dt><dd>{{ $quote->utilityCompany->name ?? 'Not specified' }}</dd>
                        <dt>Monthly bill</dt><dd>${{ number_format((float) $quote->monthly_bill) }}@if (data_get($quote->estimate, 'usage.source') === 'bill') <span class="sqq-sub">(from their uploaded bill)</span>@endif</dd>
                        <dt>Daytime use</dt><dd>{{ $quote->day_share !== null ? $quote->day_share.'%' : '-' }}</dd>
                        @if ($quote->message)
                        <dt>Message</dt><dd style="white-space: pre-line">{{ $quote->message }}</dd>
                        @endif
                    </dl>
                </div>
            </div>

            @if ($quote->bills->isNotEmpty())
            @php $bill = $quote->bills->first(); $summary = $bill->summary ?? []; $read = $bill->data ?? []; @endphp
            <div class="card operation-card mt-3">
                <div class="card-header"><h4 class="card-title">Uploaded electric bill</h4></div>
                <div class="card-body">
                    <dl class="sqq-dl mb-3">
                        <dt>File</dt><dd><a href="{{ route('solar-quotes.bill', [$quote, $bill]) }}" target="_blank" rel="noopener">{{ $bill->original_name ?: 'bill.pdf' }}</a> · {{ number_format($bill->size / 1024) }} KB</dd>
                        @if ($bill->status === \App\Models\SolarQuoteBill::STATUS_READ)
                        <dt>Utility</dt><dd>{{ $read['utility'] ?? '-' }}@if (! empty($read['cca_name'])) · {{ $read['cca_name'] }}@endif · {{ $read['rate_plan'] ?? '-' }}</dd>
                        <dt>Billing period</dt><dd>{{ $read['billing_start'] ?? '?' }} to {{ $read['billing_end'] ?? '?' }} · {{ isset($read['total_kwh']) ? number_format((float) $read['total_kwh']).' kWh' : '-' }} · {{ isset($read['current_charges']) ? '$'.number_format((float) $read['current_charges'], 2) : '-' }}</dd>
                        @if ($summary['usable'] ?? false)
                        <dt>Yearly use</dt><dd>{{ number_format((int) $summary['annual_kwh']) }} kWh ({{ ['history_12' => '12 months of history', 'history_partial' => count($summary['months'] ?? []).' months of history, averaged', 'one_period' => 'one billing period only'][$summary['basis']] ?? $summary['basis'] }}) · ${{ $summary['rate'] }}/kWh {{ ($summary['rate_source'] ?? '') === 'bill' ? 'from the bill' : 'assumed for the utility' }}</dd>
                        @else
                        <dt>Not used</dt><dd>{{ $summary['message'] ?? 'The bill could not be used to size the system.' }}</dd>
                        @endif
                        @if (! empty($read['has_solar_nem']))
                        <dt>Solar</dt><dd>Already net metered{{ isset($read['imported_kwh']) ? ' · '.number_format((float) $read['imported_kwh']).' kWh from the grid' : '' }}{{ isset($read['exported_kwh']) ? ' · '.number_format((float) $read['exported_kwh']).' kWh exported' : '' }}</dd>
                        @endif
                        @if (! empty($read['notes']))
                        <dt>Reader notes</dt><dd>{{ $read['notes'] }}</dd>
                        @endif
                        @else
                        <dt>Status</dt><dd>Could not be read</dd>
                        @endif
                    </dl>
                    @if (! empty($summary['months']))
                    <table class="table operation-table sqq-lines mb-0">
                        <thead><tr><th>Month</th><th>kWh</th></tr></thead>
                        <tbody>
                            @foreach ($summary['months'] as $month)
                            <tr><td>{{ \Carbon\Carbon::createFromFormat('!Y-m', $month['month'])->format('M Y') }}</td><td>{{ number_format((int) $month['kwh']) }}</td></tr>
                            @endforeach
                        </tbody>
                    </table>
                    @endif
                    <p class="sqq-sub mt-2 mb-0">Read by AI from the PDF - check the file before relying on a figure.</p>
                </div>
            </div>
            @endif

            @if ($quote->estimate)
            <div class="card operation-card mt-3">
                <div class="card-header"><h4 class="card-title">System &amp; price they saw</h4></div>
                <div class="card-body">
                    <dl class="sqq-dl mb-3">
                        <dt>System</dt><dd>{{ $quote->panels }} x {{ data_get($quote->estimate, 'equipment.module.name') }} · {{ $quote->system_kw }} kW · {{ data_get($quote->estimate, 'equipment.inverter.name') }}</dd>
                        <dt>Yearly production</dt><dd>{{ number_format((int) $quote->production_kwh) }} kWh ({{ data_get($quote->estimate, 'system.covers_percent') }}% of their use)</dd>
                        <dt>Coverage chosen</dt><dd>{{ collect(data_get($quote->estimate, 'coverage', []))->firstWhere('key', $quote->coverage)['label'] ?? $quote->coverage }}</dd>
                        <dt>Battery</dt><dd>{{ collect(data_get($quote->estimate, 'battery_tiers', []))->firstWhere('key', $quote->battery_tier)['label'] ?? $quote->battery_tier }} · {{ $quote->battery_kwh }} kWh</dd>
                        <dt>Roof</dt><dd>{{ $quote->roof_source === 'solar_api' ? 'Measured from imagery' : 'Outlined by the homeowner' }} · up to {{ data_get($quote->estimate, 'roof.max_panels') }} panels · {{ number_format((float) data_get($quote->estimate, 'roof.roof_area_sqft')) }} ft²</dd>
                        <dt>Savings shown</dt><dd>${{ number_format((float) data_get($quote->estimate, 'savings.year1')) }} in year one · bill ${{ number_format((float) $quote->monthly_bill) }} → ${{ number_format((float) data_get($quote->estimate, 'savings.new_monthly_bill')) }}/mo</dd>
                    </dl>
                    <table class="table operation-table sqq-lines">
                        <thead><tr><th>Line</th><th>Detail</th><th>Amount</th></tr></thead>
                        <tbody>
                            @foreach (data_get($quote->estimate, 'price.lines', []) as $line)
                            <tr><td>{{ $line['label'] }}</td><td class="sqq-sub">{{ $line['detail'] }}</td><td class="cost-value">${{ number_format((float) $line['amount']) }}</td></tr>
                            @endforeach
                            <tr><th colspan="2">Total</th><th class="cost-value">${{ number_format((float) $quote->estimate_total) }}</th></tr>
                        </tbody>
                    </table>
                </div>
            </div>
            @endif
        </div>

        <div class="col-xl-5">
            <div class="card operation-card">
                <div class="card-header"><h4 class="card-title">Follow-up</h4></div>
                <div class="card-body">
                    <form method="POST" action="{{ route('solar-quotes.update', $quote) }}" class="operation-form">
                        @csrf
                        @method('PUT')
                        <label for="status">Status</label>
                        <select name="status" id="status" class="form-select mb-3">
                            @foreach (\App\Models\SolarQuote::STATUSES as $key => $label)
                            <option value="{{ $key }}" @selected($quote->status === $key)>{{ $label }}</option>
                            @endforeach
                        </select>
                        <label for="staff_notes">Notes</label>
                        <textarea name="staff_notes" id="staff_notes" rows="4" class="form-control mb-3">{{ old('staff_notes', $quote->staff_notes) }}</textarea>
                        <button class="btn btn-primary" type="submit"><i class="icofont-save"></i> Save</button>
                    </form>
                </div>
            </div>

            @if ($quote->lat && $mapsKey)
            <div class="card operation-card mt-3">
                <div class="card-header"><h4 class="card-title">Roof</h4></div>
                <div class="card-body">
                    <div id="sqq-map" class="sqq-map"></div>
                </div>
            </div>
            <script>
                window.sqqInitMap = function () {
                    var center = { lat: {{ (float) $quote->lat }}, lng: {{ (float) $quote->lng }} };
                    var map = new google.maps.Map(document.getElementById('sqq-map'), { center: center, zoom: 20, mapTypeId: 'satellite', tilt: 0, streetViewControl: false, mapTypeControl: false });
                    new google.maps.Marker({ map: map, position: center });
                    var polygons = {!! json_encode($quote->roof_polygons ?? [], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!};
                    polygons.forEach(function (path) {
                        new google.maps.Polygon({ map: map, paths: path, strokeColor: '#f5a524', strokeWeight: 2, fillColor: '#f5a524', fillOpacity: 0.25 });
                    });
                };
            </script>
            <script async src="https://maps.googleapis.com/maps/api/js?key={{ urlencode($mapsKey) }}&callback=sqqInitMap"></script>
            @endif
        </div>
    </div>
</div>
@endsection
