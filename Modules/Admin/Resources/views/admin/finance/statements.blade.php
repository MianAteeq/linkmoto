@extends('admin::admin.finance.layout')

@section('finance_title', $title)

@section('finance_content')
@php
    /*
     * A statement is a view of the ledger, so the list of who can have one is the list of businesses with ledger
     * history - not the list of businesses with an invoice. Ordered by who owes the most, which is the order a
     * finance desk works in.
     */
    // Every link carries the same window the form holds, so the number on screen, in the PDF and in the CSV is one
    // document rather than three that happen to look alike.
    $stmtQuery = array_filter([
        'from' => (string) ($filters['from'] ?? ''),
        'to' => (string) ($filters['to'] ?? ''),
        'currency' => (string) ($filters['currency'] ?? ''),
        'open_items_only' => empty($filters['open_items_only']) ? '' : '1',
    ], fn ($value) => $value !== '');
@endphp

@if ($blocked !== '')
    <div class="alert alert-warning" role="alert">
        {{ $blocked }}
        @if ($missing !== [])
            Missing approval: {{ implode(', ', $missing) }}.
        @endif
    </div>
@endif

<div class="fin-card">
    <div class="fin-head">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="M20 20l-3.5-3.5"/></svg>
        Period
    </div>
    <div class="fin-body">
        <form method="GET" action="{{ route('admin.finance.statements.index') }}" class="fin-filter">
            <div>
                <label for="from">From</label>
                <input type="date" id="from" name="from" value="{{ $filters['from'] ?? '' }}">
            </div>
            <div>
                <label for="to">To</label>
                <input type="date" id="to" name="to" value="{{ $filters['to'] ?? '' }}">
            </div>
            <div>
                <label for="currency">Currency</label>
                <input type="text" id="currency" name="currency" maxlength="3" value="{{ $filters['currency'] ?? '' }}" placeholder="{{ $currency }}">
            </div>
            <div>
                <label for="open_items_only">Settled items</label>
                <select id="open_items_only" name="open_items_only">
                    <option value="">Show everything</option>
                    <option value="1" @selected(!empty($filters['open_items_only']))>Fold fully settled documents</option>
                </select>
            </div>
            <div class="fin-actions">
                <button type="submit" class="fin-btn fin-btn-solid">Apply</button>
                <a class="fin-btn" href="{{ route('admin.finance.statements.index') }}">Clear</a>
            </div>
        </form>
        <p class="fin-note" style="margin: 0;">
            These settings carry into whichever statement you open, and into its PDF and CSV, so what is on screen is
            what gets filed.
        </p>
    </div>
</div>

<div class="fin-card">
    <div class="fin-head">
        Balances by business
        <span class="fin-note" style="font-weight: 400; margin-left: auto;">{{ count($rows) }} business(es) with ledger history</span>
    </div>
    <div class="fin-body" style="overflow-x: auto;">
        <table class="fin-table">
            <thead>
                <tr>
                    <th>Business</th>
                    <th class="fin-num">Owed</th>
                    <th class="fin-num">Account credit</th>
                    <th class="fin-num">Ledger entries</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($rows as $row)
                    <tr>
                        <td>
                            <strong>{{ $row['business'] }}</strong>
                            <div class="fin-note">Business #{{ $row['business_id'] }}</div>
                        </td>
                        <td class="fin-num fin-money">{{ $row['owed'] }}</td>
                        <td class="fin-num">{{ $row['credit'] }}</td>
                        <td class="fin-num">{{ number_format($row['entries']) }}</td>
                        <td>
                            <span class="fin-actions">
                                <a class="fin-btn" href="{{ route('admin.finance.statements.show', ['business' => $row['business_id']] + $stmtQuery) }}">Open</a>
                                @if ($documents)
                                    <a class="fin-btn" href="{{ route('admin.finance.statements.pdf', ['business' => $row['business_id']] + $stmtQuery) }}">PDF</a>
                                    <a class="fin-btn" href="{{ route('admin.finance.statements.csv', ['business' => $row['business_id']] + $stmtQuery) }}">CSV</a>
                                @endif
                            </span>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="5" class="fin-note">
                            No business has ledger history yet, so there is nothing to state. A statement is derived
                            from postings and is never written by hand.
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
@endsection
