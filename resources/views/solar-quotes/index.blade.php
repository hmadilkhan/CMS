@extends('layouts.master')
@section('title', 'Solar Quotes')
@section('content')
{{-- Quotes from the public Solar Quote tool - docs/solar-quote.md. --}}
@include('solar-quotes._styles')
<div class="w-100">
    <div class="operation-page-header">
        <div>
            <h1 class="operation-page-title">Solar Quotes</h1>
            <p class="operation-page-subtitle">Homeowners who sized a system on the public quote tool. "Started" ones gave their details but did not submit - worth a call too.</p>
        </div>
        <div class="operation-summary">
            <span>Submitted</span>
            <strong>{{ $counts['submitted'] ?? 0 }}</strong>
        </div>
    </div>

    <div class="card operation-card">
        <div class="card-body">
            <div class="sqq-filters">
                <a href="{{ route('solar-quotes.index', array_filter(['search' => $search])) }}" class="btn btn-sm {{ $status ? 'btn-outline-secondary' : 'btn-dark' }}">All ({{ $counts->sum() }})</a>
                @foreach (\App\Models\SolarQuote::STATUSES as $key => $label)
                <a href="{{ route('solar-quotes.index', array_filter(['status' => $key, 'search' => $search])) }}" class="btn btn-sm {{ $status === $key ? 'btn-dark' : 'btn-outline-secondary' }}">{{ $label }} ({{ $counts[$key] ?? 0 }})</a>
                @endforeach
                <form method="GET" action="{{ route('solar-quotes.index') }}" class="ms-auto d-flex gap-2">
                    @if ($status)
                    <input type="hidden" name="status" value="{{ $status }}">
                    @endif
                    <input type="search" name="search" value="{{ $search }}" class="form-control form-control-sm" placeholder="Name, email, phone, address, SQ-…" style="min-width: 260px">
                    <button class="btn btn-sm btn-primary" type="submit">Search</button>
                </form>
            </div>

            @if ($quotes->isEmpty())
            <div class="empty-state">No quotes yet.</div>
            @else
            <div class="table-responsive">
                <table class="table table-hover operation-table">
                    <thead>
                        <tr>
                            <th>Quote</th>
                            <th>Homeowner</th>
                            <th>Address</th>
                            <th>Bill</th>
                            <th>System</th>
                            <th>Estimate</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($quotes as $quote)
                        <tr style="cursor:pointer" onclick="window.location='{{ route('solar-quotes.show', $quote) }}'">
                            <td>
                                <a href="{{ route('solar-quotes.show', $quote) }}"><strong>{{ $quote->reference }}</strong></a>
                                <div class="sqq-sub">{{ $quote->created_at->format('M j, Y g:i A') }}</div>
                            </td>
                            <td>
                                <strong>{{ $quote->full_name }}</strong>
                                <div class="sqq-sub">{{ $quote->email }}</div>
                                <div class="sqq-sub">{{ $quote->phone }}</div>
                            </td>
                            <td>{{ $quote->address }}</td>
                            <td class="cost-value">${{ number_format((float) $quote->monthly_bill) }}/mo</td>
                            <td>
                                @if ($quote->panels)
                                {{ $quote->panels }} panels · {{ rtrim(rtrim(number_format((float) $quote->system_kw, 2), '0'), '.') }} kW
                                @if ((float) $quote->battery_kwh > 0)
                                <div class="sqq-sub">{{ rtrim(rtrim(number_format((float) $quote->battery_kwh, 1), '0'), '.') }} kWh battery</div>
                                @endif
                                @else
                                <span class="sqq-sub">-</span>
                                @endif
                            </td>
                            <td class="cost-value">
                                @if ($quote->estimate_total)
                                ${{ number_format((float) $quote->estimate_low) }} - ${{ number_format((float) $quote->estimate_high) }}
                                @else
                                -
                                @endif
                            </td>
                            <td><span class="sqq-badge {{ $quote->status }}">{{ $quote->status_label }}</span></td>
                        </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            {{ $quotes->links() }}
            @endif
        </div>
    </div>
</div>
@endsection
