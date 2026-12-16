@extends('admin::admin.finance.layout')

@section('finance_title', $title)

@section('finance_content')
@php
    /*
     * This is a working paper. It is honest about the two boxes a return needs that the ledger cannot answer: which
     * classification each charge carries is an unmade decision, and taxable value cannot be quoted because revenue
     * postings are made without a rate. Printing a derived net-of-tax column would look like evidence.
     */
    $window = $period
        ? $period['from']->toDateString() . ' to ' . $period['to']->toDateString()
        : 'every ledger entry on file';
    $csvQuery = $periodValue === '' ? [] : ['period' => $periodValue];
@endphp

@if (! $taxEnabled)
    <div class="alert alert-warning d-flex flex-wrap align-items-center justify-content-between" role="alert" style="gap: 8px;">
        <span>VAT calculation is currently disabled. Figures below reflect any existing recorded entries.</span>
        <a class="fin-btn" href="{{ route('admin.finance.settings') }}">Configure settings</a>
    </div>
@endif

<div class="fin-card">
    <div class="fin-head">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="4" y="3" width="16" height="18" rx="2"/><path d="M8 8h8M8 12h8M8 16h5"/></svg>
        Period
        <span style="margin-left: auto;" class="fin-actions">
            <a class="fin-btn" href="{{ route('admin.finance.vat-reports.csv', $csvQuery) }}">Download as CSV</a>
        </span>
    </div>
    <div class="fin-body">
        <form method="GET" action="{{ route('admin.finance.vat-reports') }}" class="fin-filter">
            <div>
                <label for="period">Accounting period</label>
                <select id="period" name="period">
                    <option value="">All recorded history</option>
                    @foreach ($periods as $option)
                        <option value="{{ $option }}" @selected($periodValue === $option)>{{ $option }}</option>
                    @endforeach
                </select>
            </div>
            <div class="fin-actions">
                <button type="submit" class="fin-btn fin-btn-solid">Show</button>
                @if ($periodValue !== '')
                    <a class="fin-btn" href="{{ route('admin.finance.vat-reports') }}">Whole history</a>
                @endif
            </div>
        </form>
        <p class="fin-note" style="margin: 0;">
            Showing <strong>{{ $periodLabel }}</strong> ({{ $window }}).
            @if ($periodValue !== '' && $period === [])
                <strong>"{{ $periodValue }}"</strong> is not a valid month (`YYYY-MM`), so all recorded history is shown.
            @endif
        </p>
    </div>
</div>

<div class="fin-stats">
    <div class="fin-stat">
        <small>VAT charged</small>
        <strong>{{ $total['charged'] }}</strong>
        <span class="fin-note">{{ number_format($total['entries']) }} entr{{ $total['entries'] === 1 ? 'y' : 'ies' }} in period</span>
    </div>
    <div class="fin-stat">
        <small>VAT reversed</small>
        <strong>{{ $total['reversed'] }}</strong>
        <span class="fin-note">Credit notes and adjustments</span>
    </div>
    <div class="fin-stat">
        <small>Net VAT (period)</small>
        <strong>{{ $total['net'] }}</strong>
        <span class="fin-note">Charged less reversed</span>
    </div>
    <div class="fin-stat">
        <small>Net VAT (all time)</small>
        <strong>{{ $allTime }}</strong>
        <span class="fin-note">Total recorded balance</span>
    </div>
</div>

<div class="fin-card">
    <div class="fin-head">
        Output VAT by rate
        <span class="fin-note" style="font-weight: 400; margin-left: auto;">{{ count($rows) }} rate position(s)</span>
    </div>
    <div class="fin-body" style="overflow-x: auto;">
        <table class="fin-table">
            <thead>
                <tr>
                    <th>Treatment</th>
                    <th>Rate</th>
                    <th class="fin-num">Charged</th>
                    <th class="fin-num">Reversed</th>
                    <th class="fin-num">Net</th>
                    <th class="fin-num">Ledger entries</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($rows as $row)
                    <tr>
                        <td>
                            <strong>{{ $row['classification'] }}</strong>
                            @if ($row['classification'] === 'unclassified')
                                <div class="fin-note">Posted without a classification, so it cannot be allocated to a
                                    box on a return.</div>
                            @endif
                        </td>
                        <td>{{ $row['rate'] }}</td>
                        <td class="fin-num fin-money">{{ $row['charged'] }}</td>
                        <td class="fin-num">{{ $row['reversed'] }}</td>
                        <td class="fin-num fin-money">{{ $row['net'] }}</td>
                        <td class="fin-num">{{ number_format($row['entries']) }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="6" class="fin-note">No VAT entries recorded for this period.</td>
                    </tr>
                @endforelse
                @if ($rows !== [])
                    <tr>
                        <th>Total</th>
                        <td>{{ count($rows) }} position(s)</td>
                        <td class="fin-num fin-money">{{ $total['charged'] }}</td>
                        <td class="fin-num">{{ $total['reversed'] }}</td>
                        <td class="fin-num fin-money">{{ $total['net'] }}</td>
                        <td class="fin-num">{{ number_format($total['entries']) }}</td>
                    </tr>
                @endif
            </tbody>
        </table>
    </div>
</div>

<div class="fin-card">
    <div class="fin-head">VAT registration summary</div>
    <div class="fin-body">
        <table class="fin-table">
            <tr>
                <th style="width: 30%;">Supplier VAT status</th>
                <td>
                    @include('admin::admin.finance.partials.state', ['state' => $registered ? 'active' : 'cancelled', 'label' => $registered ? 'Registered' : 'Not registered'])
                </td>
            </tr>
            <tr>
                <th>Supplier details</th>
                <td class="fin-note">
                    {{ $supplier['legal_name'] ?: 'No legal name recorded' }}
                    · {{ $supplier['vat_number'] ?: 'No VAT number recorded' }}
                    · {{ $supplier['currency'] }}
                </td>
            </tr>
            <tr>
                <th>Taxable value (Boxes 6 &amp; 7)</th>
                <td class="fin-note">Not available</td>
            </tr>
        </table>
    </div>
</div>

<div class="fin-card">
    <div class="fin-head">
        Tax rates
        <span class="fin-note" style="font-weight: 400; margin-left: auto;">{{ count($rates) }} rate(s)</span>
    </div>
    <div class="fin-body" style="overflow-x: auto;">
        <table class="fin-table">
            <thead>
                <tr>
                    <th>Rate</th>
                    <th>Treatment</th>
                    <th>Jurisdiction</th>
                    <th>Status</th>
                    <th>Effective</th>
                    <th class="fin-num">Lines</th>
                    <th class="fin-num">VAT</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($rates as $rate)
                    <tr>
                        <td>
                            <strong>{{ $rate['name'] }}</strong>
                            <div class="fin-note">{{ $rate['rate'] }} · {{ $rate['inclusive'] ? 'Tax inclusive' : 'Tax exclusive' }}</div>
                        </td>
                        <td>{{ $rate['classification'] }}</td>
                        <td class="fin-note">{{ $rate['jurisdiction'] }}</td>
                        <td>@include('admin::admin.finance.partials.state', ['state' => $rate['status']])</td>
                        <td class="fin-note">{{ $rate['from'] }} → {{ $rate['until'] }}</td>
                        <td class="fin-num">{{ number_format($rate['lines']) }}</td>
                        <td class="fin-num fin-money">{{ $rate['vat'] }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="7" class="fin-note">No tax rates configured yet.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
@endsection
