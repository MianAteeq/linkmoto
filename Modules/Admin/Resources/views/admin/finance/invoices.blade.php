@extends('admin::admin.finance.layout')

@section('finance_title', $title)

@section('finance_content')
@php
    /*
     * The register is driven by FinanceInvoiceController::COLUMNS rather than by a hand-written row, so the fifteen
     * figures on screen, the fifteen headings and the fifteen CSV fields cannot fall out of step with each other.
     * Only three columns are treated specially: the number is the link, and the three state words are pills.
     */
    $pillKeys = ['status', 'payment_state', 'sync'];
    $moneyKeys = ['net', 'discount', 'vat', 'total', 'collected', 'outstanding'];
    $can = fn (string $name) => auth()->user() && auth()->user()->can($name);
@endphp

<div class="fin-card">
    <div class="fin-head">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="M20 20l-3.5-3.5"/></svg>
        Filters
    </div>
    <div class="fin-body">
        <form method="GET" action="{{ route('admin.finance.invoices.index') }}" class="fin-filter">
            <div>
                <label for="q">Number, id or Stripe reference</label>
                <input type="text" id="q" name="q" value="{{ $filters['q'] }}" placeholder="INV-2026-000042">
            </div>
            <div>
                <label for="business_id">Business</label>
                <select id="business_id" name="business_id">
                    <option value="">All businesses</option>
                    @foreach ($options['businesses'] as $business)
                        <option value="{{ $business['id'] }}" @selected($filters['business_id'] === (string) $business['id'])>{{ $business['name'] }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="plan_id">Plan</label>
                <select id="plan_id" name="plan_id">
                    <option value="">All plans</option>
                    @foreach ($options['plans'] as $plan)
                        <option value="{{ $plan['id'] }}" @selected($filters['plan_id'] === (string) $plan['id'])>{{ $plan['name'] }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="status">Document status</label>
                <select id="status" name="status">
                    <option value="">Any</option>
                    @foreach ($options['statuses'] as $status)
                        <option value="{{ $status }}" @selected($filters['status'] === $status)>{{ str_replace('_', ' ', $status) }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="payment_state">Payment lane</label>
                <select id="payment_state" name="payment_state">
                    <option value="">Any</option>
                    @foreach ($options['payment_states'] as $state)
                        <option value="{{ $state }}" @selected($filters['payment_state'] === $state)>{{ str_replace('_', ' ', $state) }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="sync_status">Stripe sync</label>
                <select id="sync_status" name="sync_status">
                    <option value="">Any</option>
                    @foreach ($options['sync_states'] as $state)
                        <option value="{{ $state }}" @selected($filters['sync_status'] === $state)>{{ str_replace('_', ' ', $state) }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="issued_from">Issued from</label>
                <input type="date" id="issued_from" name="issued_from" value="{{ $filters['issued_from'] }}">
            </div>
            <div>
                <label for="issued_to">Issued to</label>
                <input type="date" id="issued_to" name="issued_to" value="{{ $filters['issued_to'] }}">
            </div>
            <div>
                <label for="overdue">Overdue only</label>
                <select id="overdue" name="overdue">
                    <option value="">No</option>
                    <option value="1" @selected($filters['overdue'] === '1')>Yes</option>
                </select>
            </div>
            <div>
                <label for="needs_review">Needs review</label>
                <select id="needs_review" name="needs_review">
                    <option value="">Any</option>
                    <option value="1" @selected($filters['needs_review'] === '1')>Flagged only</option>
                </select>
            </div>
            <div class="fin-actions">
                <button type="submit" class="fin-btn fin-btn-solid">Apply</button>
                <a class="fin-btn" href="{{ route('admin.finance.invoices.index') }}">Clear</a>
                <a class="fin-btn" href="{{ route('admin.finance.invoices.export', array_filter($filters)) }}">Export CSV</a>
            </div>
        </form>
        <p class="fin-note" style="margin: 0;">
            A date range keeps drafts: a document with no issued date is dated by the day its row was created, so
            filtering by month never hides the invoices that still need finalizing.
        </p>
    </div>
</div>

@if (!$ledger)
    <div class="alert alert-warning" role="status">
        The invoice ledger gate is closed, so these documents carry no ledger postings. They may be reviewed but not
        finalized. Missing approval: {{ $ledgerMissing === [] ? 'see Billing and tax settings' : implode(', ', $ledgerMissing) }}.
    </div>
@endif

<div class="fin-card">
    <div class="fin-head">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6"/><path d="M8 13h8M8 17h5"/></svg>
        Invoice register
    </div>
    <div class="fin-body" style="overflow-x: auto;">
        <table class="fin-table">
            <thead>
                <tr>
                    @foreach ($columns as $heading)
                        <th>{{ $heading }}</th>
                    @endforeach
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($rows as $row)
                    <tr>
                        @foreach ($columns as $key => $heading)
                            <td class="{{ in_array($key, $moneyKeys, true) ? 'fin-num' : '' }}{{ $key === 'total' ? ' fin-money' : '' }}">
                                @if ($key === 'number')
                                    <a href="{{ route('admin.finance.invoices.show', $row['id']) }}">{{ $row['number'] }}</a>
                                    @if ($row['number_source'] === 'stripe')
                                        <span class="fin-note" title="Numbered by Stripe, not by Motonos">(stripe)</span>
                                    @endif
                                    @if ($row['needs_review'])
                                        <span class="fin-pill fin-pill-red" title="Marked for review by a sync or webhook">review</span>
                                    @endif
                                @elseif (in_array($key, $pillKeys, true))
                                    @include('admin::admin.finance.partials.state', ['state' => $row[$key]])
                                @else
                                    {{ $row[$key] !== '' ? $row[$key] : '—' }}
                                @endif
                            </td>
                        @endforeach
                        <td>
                            <span class="fin-actions">
                                <a class="fin-btn" href="{{ route('admin.finance.invoices.show', $row['id']) }}">Open</a>
                                @if ($row['finalized'] || $row['number'] !== 'DRAFT-' . $row['id'])
                                    <a class="fin-btn" href="{{ route('admin.finance.invoices.pdf', $row['id']) }}">PDF</a>
                                @endif
                            </span>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="{{ count($columns) + 1 }}" class="fin-note">
                            No invoice matches these filters. The register is empty on a fresh installation until a
                            collection cycle or a scheduled run generates one.
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
        @include('admin::admin.finance.partials.pager', ['pager' => $invoices, 'label' => 'invoices'])
    </div>
</div>
@endsection
