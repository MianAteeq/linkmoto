@extends('admin::admin.finance.layout')

@section('finance_title', $title)

@section('finance_content')
@php
    $activeFilters = array_filter($filters, fn ($v) => $v !== '');
    $collectionStatuses = ['collected', 'uncollected', 'waived', 'invoiced'];
    $collectionMethods = ['stripe_connect', 'invoice', 'manual'];
    $cards = [
        [
            'label' => 'Hub fees collected',
            'value' => $summary['collected_total'],
            'note' => $summary['collected_count'] . ' booking(s) · Net ' . $summary['collected_net'] . ' + VAT ' . $summary['collected_vat'],
        ],
        [
            'label' => 'Uncollected eligible fees',
            'value' => $summary['uncollected_total'],
            'note' => $summary['uncollected_count'] . ' eligible booking(s) pending collection',
        ],
        [
            'label' => 'Connect gross volume',
            'value' => $summary['connect_gross'],
            'note' => $summary['connect_count'] . ' settled customer payment(s)',
        ],
        [
            'label' => 'Motonos Connect fees',
            'value' => $summary['connect_motonos_fee'],
            'note' => 'Stripe fee: ' . $summary['connect_stripe_fee'] . ' · Vendor net: ' . $summary['connect_vendor_net'],
        ],
    ];
@endphp

<div class="fin-stats">
    @foreach ($cards as $card)
        <div class="fin-stat">
            <small>{{ $card['label'] }}</small>
            <strong>{{ $card['value'] }}</strong>
            <span class="fin-note">{{ $card['note'] }}</span>
        </div>
    @endforeach
</div>

<div class="fin-actions" style="margin-bottom: 12px;">
    <a class="fin-btn {{ $filters['collection_status'] === '' ? 'fin-btn-solid' : '' }}"
       href="{{ route('admin.finance.hub-fees.index', array_diff_key($activeFilters, ['collection_status' => true])) }}">All statuses</a>
    @foreach ($collectionStatuses as $status)
        <a class="fin-btn {{ $filters['collection_status'] === $status ? 'fin-btn-solid' : '' }}"
           href="{{ route('admin.finance.hub-fees.index', array_merge($activeFilters, ['collection_status' => $status])) }}">{{ ucfirst($status) }}</a>
    @endforeach
</div>

<div class="fin-card">
    <div class="fin-head">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="M20 20l-3.5-3.5"/></svg>
        Filters
    </div>
    <div class="fin-body">
        <form method="GET" action="{{ route('admin.finance.hub-fees.index') }}" class="fin-filter">
            <div>
                <label for="q">Booking ID or Stripe reference</label>
                <input type="text" id="q" name="q" value="{{ $filters['q'] }}" placeholder="8, ch_3..., pi_3...">
            </div>
            <div>
                <label for="collection_status">Collection status</label>
                <select id="collection_status" name="collection_status">
                    <option value="">Any</option>
                    @foreach ($collectionStatuses as $status)
                        <option value="{{ $status }}" @selected($filters['collection_status'] === $status)>{{ $status }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="collection_method">Collection method</label>
                <select id="collection_method" name="collection_method">
                    <option value="">Any</option>
                    @foreach ($collectionMethods as $method)
                        <option value="{{ $method }}" @selected($filters['collection_method'] === $method)>{{ str_replace('_', ' ', $method) }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="business_id">Business</label>
                <select id="business_id" name="business_id">
                    <option value="">All businesses</option>
                    @foreach ($businesses as $business)
                        <option value="{{ $business['id'] }}" @selected($filters['business_id'] === (string) $business['id'])>{{ $business['name'] }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="from">From</label>
                <input type="date" id="from" name="from" value="{{ $filters['from'] }}">
            </div>
            <div>
                <label for="to">To</label>
                <input type="date" id="to" name="to" value="{{ $filters['to'] }}">
            </div>
            <div class="fin-actions">
                <button type="submit" class="fin-btn fin-btn-solid">Apply</button>
                <a class="fin-btn" href="{{ route('admin.finance.hub-fees.index') }}">Clear</a>
            </div>
        </form>
    </div>
</div>

<div class="fin-card">
    <div class="fin-head">
        Hub Booking Fees
        <span class="fin-note" style="font-weight: 400; margin-left: auto;">
            {{ $fees !== null ? number_format($fees->total()) . ' matching record(s)' : 'Unavailable' }}
        </span>
        <a class="fin-btn" href="{{ route('admin.finance.hub-fees.export', $activeFilters) }}">Export CSV</a>
    </div>
    <div class="fin-body" style="overflow-x: auto;">
        @if (! $hasFees)
            <p class="fin-note">The <code>hub_booking_fees</code> table does not exist yet.</p>
        @else
            <table class="fin-table">
                <thead>
                    <tr>
                        <th>Fee #</th>
                        <th>Booking</th>
                        <th>Business</th>
                        <th>Plan</th>
                        <th>Eligibility</th>
                        <th>Collection</th>
                        <th>Method</th>
                        <th class="fin-num">Net</th>
                        <th class="fin-num">VAT</th>
                        <th class="fin-num">Total</th>
                        <th>Reference</th>
                        <th>Updated</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($feeRows as $row)
                        <tr>
                            <td>#{{ $row['id'] }}</td>
                            <td>#{{ $row['booking_id'] }}</td>
                            <td>{{ $row['business'] }}</td>
                            <td>{{ $row['plan_code'] }}</td>
                            <td>@include('admin::admin.finance.partials.state', ['state' => $row['eligibility_status']])</td>
                            <td>@include('admin::admin.finance.partials.state', ['state' => $row['collection_status']])</td>
                            <td>{{ str_replace('_', ' ', $row['collection_method']) }}</td>
                            <td class="fin-num">{{ $row['net'] }}</td>
                            <td class="fin-num">{{ $row['vat'] }}</td>
                            <td class="fin-num"><strong>{{ $row['total'] }}</strong></td>
                            <td><code>{{ $row['reference'] }}</code></td>
                            <td>{{ $row['updated_at'] }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="12" class="fin-note">No Hub booking fees match these filters.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>

            @if ($fees->hasPages())
                <div style="margin-top: 12px;">{{ $fees->links() }}</div>
            @endif
        @endif
    </div>
</div>

<div class="fin-card">
    <div class="fin-head">
        Stripe Connect Settlements
        <span class="fin-note" style="font-weight: 400; margin-left: auto;">
            {{ $settlements !== null ? number_format($settlements->total()) . ' matching record(s)' : 'Unavailable' }}
        </span>
    </div>
    <div class="fin-body" style="overflow-x: auto;">
        @if (! $hasSettlements)
            <p class="fin-note">The <code>commercial_payment_settlements</code> table does not exist yet.</p>
        @else
            <table class="fin-table">
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Booking</th>
                        <th>Business</th>
                        <th>Payment Intent</th>
                        <th class="fin-num">Gross</th>
                        <th class="fin-num">Motonos Fee</th>
                        <th class="fin-num">Stripe Fee</th>
                        <th class="fin-num">Vendor Net</th>
                        <th>Status</th>
                        <th>Settled</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($settlementRows as $row)
                        <tr>
                            <td>#{{ $row['id'] }}</td>
                            <td>{{ $row['booking_id'] ? '#' . $row['booking_id'] : '—' }}</td>
                            <td>{{ $row['business'] }}</td>
                            <td>
                                <code>{{ $row['payment_intent'] }}</code>
                                @if ($row['charge_id'] !== '—')
                                    <div class="fin-note"><code>{{ $row['charge_id'] }}</code></div>
                                @endif
                            </td>
                            <td class="fin-num">{{ $row['gross'] }}</td>
                            <td class="fin-num"><strong>{{ $row['motonos_fee'] }}</strong></td>
                            <td class="fin-num">{{ $row['stripe_fee'] }}</td>
                            <td class="fin-num">{{ $row['vendor_net'] }}</td>
                            <td>@include('admin::admin.finance.partials.state', ['state' => $row['collection_status']])</td>
                            <td>{{ $row['settled_at'] }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="10" class="fin-note">No Stripe Connect settlements match these filters.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>

            @if ($settlements->hasPages())
                <div style="margin-top: 12px;">{{ $settlements->links() }}</div>
            @endif
        @endif
    </div>
</div>
@endsection
