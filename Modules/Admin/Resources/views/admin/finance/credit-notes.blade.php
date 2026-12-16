@extends('admin::admin.finance.layout')

@section('finance_title', $title)

@section('finance_content')
@php
    /*
     * The credit note register. A credit note is the only way to take money back off an invoice that has already
     * been presented, so this list is read as an audit trail: who signed what, when it was issued, and whether the
     * mirror to Stripe kept up. Numbers come from the controller already formatted; the table only orders them.
     */
    $pager = $notes ?? null;
@endphp

<div class="fin-card">
    <div class="fin-head">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="M20 20l-3.5-3.5"/></svg>
        Find
    </div>
    <div class="fin-body">
        <form method="GET" action="{{ route('admin.finance.credit-notes.index') }}" class="fin-filter">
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
                <label for="reason">Reason</label>
                <select id="reason" name="reason">
                    <option value="">Any reason</option>
                    @foreach ($reasons as $reason)
                        <option value="{{ $reason }}" @selected($filters['reason'] === $reason)>{{ str_replace('_', ' ', $reason) }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="settlement">Settled as</label>
                <select id="settlement" name="settlement">
                    <option value="">Any method</option>
                    @foreach ($settlements as $settlement)
                        <option value="{{ $settlement }}" @selected($filters['settlement'] === $settlement)>{{ str_replace('_', ' ', $settlement) }}</option>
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
                <a class="fin-btn" href="{{ route('admin.finance.credit-notes.index') }}">Clear</a>
            </div>
        </form>
        <p class="fin-note" style="margin: 0;">
            Filtering by invoice id is how you see the whole correction history of one document, including the notes
            that were rejected on their way to being issued.
        </p>
    </div>
</div>

<div class="fin-card">
    <div class="fin-head">
        Credit notes
        @if ($pager)
            <span class="fin-note" style="font-weight: 400; margin-left: auto;">{{ number_format($pager->total()) }} on file</span>
        @endif
    </div>
    <div class="fin-body" style="overflow-x: auto;">
        @if ($pager === null)
            <p class="fin-note" style="margin: 0;">
                The credit note table has not been created on this installation yet, so there is no register to read.
                Nothing has been assumed about the credits that might one day appear here.
            </p>
        @else
            <table class="fin-table">
                <thead>
                    <tr>
                        <th>Number</th>
                        <th>Business</th>
                        <th>Against invoice</th>
                        <th>Reason</th>
                        <th>Settled as</th>
                        <th>Stage</th>
                        <th>Stripe mirror</th>
                        <th class="fin-num">Total credited</th>
                        <th>Issued</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($rows as $row)
                        <tr>
                            <td>
                                <a href="{{ route('admin.finance.credit-notes.show', $row['id']) }}"><strong>{{ $row['number'] }}</strong></a>
                                @if ($row['needs_review'])
                                    <div><span class="fin-pill fin-pill-red">needs review</span></div>
                                @endif
                            </td>
                            <td>
                                {{ $row['business'] }}
                                <div class="fin-note">Business #{{ $row['business_id'] }}</div>
                            </td>
                            <td class="fin-note">{{ $row['invoice'] }}</td>
                            <td>{{ str_replace('_', ' ', $row['reason']) ?: '—' }}</td>
                            <td>{{ str_replace('_', ' ', $row['settlement']) }}</td>
                            <td>@include('admin::admin.finance.partials.state', ['state' => $row['status']])</td>
                            <td>@include('admin::admin.finance.partials.state', ['state' => $row['sync_status']])</td>
                            <td class="fin-num fin-money">{{ $row['total'] }}</td>
                            <td class="fin-note">{{ $row['issued'] }}</td>
                            <td>
                                <a class="fin-btn" href="{{ route('admin.finance.credit-notes.show', $row['id']) }}">Open</a>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="10" class="fin-note">
                                No credit notes match this filter. A credit note is only created by a person raising
                                one against an invoice, so an empty register is normal on a fresh installation.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
            @include('admin::admin.finance.partials.pager', ['pager' => $pager, 'label' => 'credit notes'])
        @endif
    </div>
</div>

@if (! $documents)
    <p class="fin-note">
        Drafting is available, but no note can be issued while the Phase 7 documents approval is closed
        @if ($missing !== []) (missing: {{ implode(', ', $missing) }}) @endif. A note that cannot be issued credits
        nothing, so the issue button stays unavailable on every page until that approval is recorded.
    </p>
@endif
@endsection
