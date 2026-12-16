@extends('admin::admin.finance.layout')

@section('finance_title', $title)

@section('finance_content')
@php
    /*
     * One table for both lanes on purpose: a payment is evidence that money arrived, and a refund is a claim that
     * money goes back. They are listed together because chasing a dispute means reading them side by side, but no
     * "net" column is offered - adding the two directions hides which way each one went.
     *
     * The status list is the union of the two lifecycles. A payment carries what the rail reported; a refund carries
     * the approval lifecycle until it is issued, then the rail's answer.
     */
    $statuses = ['draft', 'pending', 'approved', 'processing', 'requires_action', 'succeeded', 'failed', 'cancelled', 'rejected', 'reversed'];
    $pager = $transactions ?? null;
    $can = fn (string $name) => auth()->user() && auth()->user()->can($name);
    $activeFilters = array_filter($filters, fn ($v) => $v !== '');
@endphp

<div class="fin-actions" style="margin-bottom: 12px;">
    <a class="fin-btn {{ $filters['type'] === '' ? 'fin-btn-solid' : '' }}"
       href="{{ route('admin.finance.payments.index', array_diff_key($activeFilters, ['type' => true])) }}">All types</a>
    @foreach ($transactionTypes as $txnType)
        <a class="fin-btn {{ $filters['type'] === $txnType ? 'fin-btn-solid' : '' }}"
           href="{{ route('admin.finance.payments.index', array_merge($activeFilters, ['type' => $txnType])) }}">{{ ucfirst(str_replace('_', ' ', $txnType)) }}</a>
    @endforeach
</div>

<div class="fin-card">
    <div class="fin-head">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="M20 20l-3.5-3.5"/></svg>
        Filters
    </div>
    <div class="fin-body">
        <form method="GET" action="{{ route('admin.finance.payments.index') }}" class="fin-filter">
            <div>
                <label for="q">Number or Stripe reference</label>
                <input type="text" id="q" name="q" value="{{ $filters['q'] }}" placeholder="pi_1Nabcdef">
            </div>
            <div>
                <label for="type">Transaction type</label>
                <select id="type" name="type">
                    <option value="">All types</option>
                    @foreach ($transactionTypes as $txnType)
                        <option value="{{ $txnType }}" @selected($filters['type'] === $txnType)>{{ str_replace('_', ' ', $txnType) }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="status">Status</label>
                <select id="status" name="status">
                    <option value="">Any</option>
                    @foreach ($statuses as $status)
                        <option value="{{ $status }}" @selected($filters['status'] === $status)>{{ str_replace('_', ' ', $status) }}</option>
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
                <label for="from">Processed from</label>
                <input type="date" id="from" name="from" value="{{ $filters['from'] }}">
            </div>
            <div>
                <label for="to">Processed to</label>
                <input type="date" id="to" name="to" value="{{ $filters['to'] }}">
            </div>
            <div class="fin-actions">
                <button type="submit" class="fin-btn fin-btn-solid">Apply</button>
                <a class="fin-btn" href="{{ route('admin.finance.payments.index') }}">Clear</a>
            </div>
        </form>
    </div>
</div>

<div class="fin-card">
    <div class="fin-head">
        Transactions
        <span class="fin-note" style="font-weight: 400; margin-left: auto;">{{ number_format($total) }} matching record(s)</span>
        <a class="fin-btn" href="{{ route('admin.finance.payments.export', $activeFilters) }}">Export CSV</a>
    </div>
    <div class="fin-body" style="overflow-x: auto;">
        @if ($pager === null)
            <p class="fin-note">
                The payment transaction table does not exist yet, so nothing can be listed. Run the Phase 7
                migrations before using this page; no amount is shown as zero when there is simply nothing to read.
            </p>
        @else
            <table class="fin-table">
                <thead>
                    <tr>
                        <th>Reference</th>
                        <th>Type</th>
                        <th>Status</th>
                        <th>Business</th>
                        <th>Invoice</th>
                        <th class="fin-num">Amount</th>
                        <th>Processed</th>
                        <th>Stripe</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($rows as $row)
                        <tr>
                            <td><a href="{{ route('admin.finance.payments.show', $row['id']) }}">{{ $row['number'] }}</a></td>
                            <td>@include('admin::admin.finance.partials.state', ['state' => $row['transaction_type']])</td>
                            <td>
                                @include('admin::admin.finance.partials.state', ['state' => $row['status']])
                                @if ($row['failure'] !== '')
                                    <div class="fin-note">{{ $row['failure'] }}</div>
                                @endif
                            </td>
                            <td>{{ $row['business'] }}</td>
                            <td class="fin-note">
                                @if (!empty($row['invoice_id']) && $can('Commercial Invoices'))
                                    <a href="{{ route('admin.finance.invoices.show', $row['invoice_id']) }}">{{ $row['invoice'] }}</a>
                                @else
                                    {{ $row['invoice'] }}
                                @endif
                            </td>
                            <td class="fin-num fin-money">{{ $row['amount'] }}</td>
                            <td class="fin-note">{{ $row['processed'] }}</td>
                            <td class="fin-note" style="font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: 12px;">{{ $row['reference'] }}</td>
                            <td><a class="fin-btn" href="{{ route('admin.finance.payments.show', $row['id']) }}">Open</a></td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="9" class="fin-note">
                                No transaction matches these filters. A row only exists once Stripe has reported a
                                payment, so an invoice that has not been paid has no transaction yet.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
            @include('admin::admin.finance.partials.pager', ['pager' => $pager, 'label' => 'transactions'])
        @endif
    </div>
</div>
@endsection
