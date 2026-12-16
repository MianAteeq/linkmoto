@extends('admin::admin.finance.layout')

@section('finance_title', $title)

@section('finance_content')
@php
    /*
     * Refunds are payment rows whose type is "refund", which is worth stating on the page: the same table holds the
     * money that came in, so a refund list is a filtered view of the transactions register rather than its own
     * document store. That is also why a refund carries a Stripe refund id and can fail with the rail's own words.
     */
    $pager = $refunds ?? null;
@endphp

<div class="fin-card">
    <div class="fin-head">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="M20 20l-3.5-3.5"/></svg>
        Find
    </div>
    <div class="fin-body">
        <form method="GET" action="{{ route('admin.finance.refunds.index') }}" class="fin-filter">
            <div>
                <label for="q">Number or Stripe id</label>
                <input type="text" id="q" name="q" maxlength="80" value="{{ $filters['q'] }}">
            </div>
            <div>
                <label for="status">Stage</label>
                <select id="status" name="status">
                    <option value="">Any stage</option>
                    @foreach ($statuses as $stage)
                        <option value="{{ $stage }}" @selected($filters['status'] === $stage)>{{ str_replace('_', ' ', $stage) }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="business_id">Business id</label>
                <input type="number" id="business_id" name="business_id" min="1" value="{{ $filters['business_id'] }}">
            </div>
            <div>
                <label for="invoice_id">Invoice id</label>
                <input type="number" id="invoice_id" name="invoice_id" min="1" value="{{ $filters['invoice_id'] }}">
            </div>
            <div class="fin-actions">
                <button type="submit" class="fin-btn fin-btn-solid">Apply</button>
                <a class="fin-btn" href="{{ route('admin.finance.refunds.index') }}">Clear</a>
            </div>
        </form>
    </div>
</div>

<div class="fin-card">
    <div class="fin-head">
        Money going back out
        @if ($pager)
            <span class="fin-note" style="font-weight: 400; margin-left: auto;">{{ number_format($pager->total()) }} refunds on file</span>
        @endif
    </div>
    <div class="fin-body" style="overflow-x: auto;">
        @if ($pager === null)
            <p class="fin-note" style="margin: 0;">
                The payment transaction table has not been created on this installation yet, so no refund can be
                listed. Nothing is inferred about money that may have been returned before the table existed.
            </p>
        @else
            <table class="fin-table">
                <thead>
                    <tr>
                        <th>Number</th>
                        <th>Business</th>
                        <th>Against invoice</th>
                        <th>Stage</th>
                        <th class="fin-num">Amount</th>
                        <th>Reason</th>
                        <th>Processed</th>
                        <th>Stripe refund</th>
                        <th>Rail's answer</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($rows as $row)
                        <tr>
                            <td><a href="{{ route('admin.finance.refunds.show', $row['id']) }}"><strong>{{ $row['number'] }}</strong></a></td>
                            <td>
                                {{ $row['business'] }}
                                <div class="fin-note">Business #{{ $row['business_id'] }}</div>
                            </td>
                            <td class="fin-note">{{ $row['invoice'] }}</td>
                            <td>@include('admin::admin.finance.partials.state', ['state' => $row['status']])</td>
                            <td class="fin-num fin-money">{{ $row['amount'] }}</td>
                            <td>{{ str_replace('_', ' ', $row['reason']) ?: '—' }}</td>
                            <td class="fin-note">{{ $row['processed'] }}</td>
                            <td class="fin-note">{{ $row['stripe_refund_id'] }}</td>
                            <td>
                                @if ($row['failure'] !== '')
                                    <span class="fin-pill fin-pill-red">{{ $row['failure'] }}</span>
                                @else
                                    <span class="fin-note">—</span>
                                @endif
                            </td>
                            <td>
                                <a class="fin-btn" href="{{ route('admin.finance.refunds.show', $row['id']) }}">Open</a>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="10" class="fin-note">
                                No refunds match this filter. A refund only exists because a credit note authorised
                                it or a person drafted one against a payment that succeeded.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
            @include('admin::admin.finance.partials.pager', ['pager' => $pager, 'label' => 'refunds'])
        @endif
    </div>
</div>

<p class="fin-note">
    A refund that shows "draft" has moved no money: it is an intention on file. Only the issue step calls the rail,
    and it is refused while the Phase 7 documents approval is closed
    @if (! $documents && $missing !== []) (currently missing: {{ implode(', ', $missing) }}) @endif.
</p>
@endsection
