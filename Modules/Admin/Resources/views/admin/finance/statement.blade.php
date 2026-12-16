@extends('admin::admin.finance.layout')

@section('finance_title', $title)

@section('finance_content')
@php
    /*
     * The on-screen statement, the PDF and the CSV are all produced from one call to SubscriptionStatementService,
     * and every amount on this page is a *_text value the service rendered. The raw minor-unit keys exist in the
     * rows for the export and are deliberately not printed here.
     */
    $can = fn (string $name) => auth()->user() && auth()->user()->can($name);
    $query = array_filter([
        'from' => (string) ($filters['from'] ?? ''),
        'to' => (string) ($filters['to'] ?? ''),
        'currency' => (string) ($filters['currency'] ?? ''),
        'open_items_only' => empty($filters['open_items_only']) ? '' : '1',
    ], fn ($value) => $value !== '');
    $args = ['business' => $business] + $query;
@endphp

<div class="fin-card">
    <div class="fin-head">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 3h13a3 3 0 0 1 3 3v15H7a3 3 0 0 1-3-3z"/><path d="M4 18h16"/><path d="M9 7h7"/></svg>
        Statement {{ $statement['reference'] }}
        <span style="margin-left: auto;" class="fin-actions">
            @if ($statement['balanced'])
                <span class="fin-pill fin-pill-green">balances tie</span>
            @else
                <span class="fin-pill fin-pill-red">balances do not tie</span>
            @endif
            <a class="fin-btn" href="{{ route('admin.finance.statements.pdf', $args) }}">PDF</a>
            <a class="fin-btn" href="{{ route('admin.finance.statements.csv', $args) }}">CSV</a>
        </span>
    </div>
    <div class="fin-body">
        <div class="row">
            <div class="col-md-6">
                <table class="fin-table">
                    <tr><th style="width: 40%;">Issued by</th><td>{{ $statement['supplier']['legal_name'] ?: '—' }}</td></tr>
                    <tr><th>Customer</th><td>{{ $statement['customer']['name'] ?: ('Business #' . $statement['business_id']) }}</td></tr>
                    <tr><th>Email</th><td>{{ $statement['customer']['email'] ?: '—' }}</td></tr>
                    <tr><th>Period</th><td>{{ $statement['from'] ?: 'beginning' }} to {{ $statement['to'] ?: 'today' }}</td></tr>
                    <tr><th>Currency</th><td>{{ $statement['currency'] }}</td></tr>
                    <tr><th>Generated</th><td>{{ \Carbon\CarbonImmutable::parse($statement['generated_at'])->setTimezone('Europe/London')->format('j M Y H:i') }} UK</td></tr>
                </table>
            </div>
            <div class="col-md-6">
                <table class="fin-table">
                    <thead>
                        <tr>
                            <th>Balance</th>
                            <th class="fin-num">Owed</th>
                            <th class="fin-num">Account credit</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr>
                            <th>Opening</th>
                            <td class="fin-num">{{ $statement['opening_text']['owed'] }}</td>
                            <td class="fin-num">{{ $statement['opening_text']['credit'] }}</td>
                        </tr>
                        <tr>
                            <th>Closing</th>
                            <td class="fin-num fin-money">{{ $statement['closing_text']['owed'] }}</td>
                            <td class="fin-num fin-money">{{ $statement['closing_text']['credit'] }}</td>
                        </tr>
                        <tr>
                            <th>Ledger says</th>
                            <td class="fin-num">{{ $statement['ledger_check_text']['owed'] }}</td>
                            <td class="fin-num">{{ $statement['ledger_check_text']['credit'] }}</td>
                        </tr>
                    </tbody>
                </table>
                <p class="fin-note" style="margin: 8px 0 0;">
                    "Ledger says" is summed straight from the postings to the end of the period rather than walked
                    through the rows above. It must equal the closing balance; if it does not, the statement says so
                    instead of choosing the friendlier figure.
                </p>
            </div>
        </div>

        <div class="fin-stats" style="grid-template-columns: repeat(4, 1fr); margin-top: 12px;">
            <div class="fin-stat"><small>Charged</small><strong>{{ $statement['totals_text']['charged'] }}</strong></div>
            <div class="fin-stat"><small>Settled</small><strong>{{ $statement['totals_text']['settled'] }}</strong></div>
            <div class="fin-stat"><small>Credit granted</small><strong>{{ $statement['totals_text']['granted'] }}</strong></div>
            <div class="fin-stat"><small>Credit spent</small><strong>{{ $statement['totals_text']['spent'] }}</strong></div>
        </div>

        @if (!$statement['balanced'])
            <div class="alert alert-danger" role="alert">
                Opening balance plus the movements shown does not reach the closing balance. Treat this statement as
                unissued and raise a reconciliation finding; the difference is a defect, not a rounding matter.
            </div>
        @endif

        @if (($statement['totals']['foreign'] ?? 0) > 0)
            <div class="alert alert-warning" role="alert">
                {{ $statement['totals']['foreign'] }} movement(s) were in a different currency and are excluded from
                these totals. Multi-currency statements are an open decision, so nothing is converted to make the
                columns look complete.
            </div>
        @endif

        @if ($statement['folded']['groups'] > 0)
            <p class="fin-note">
                {{ $statement['folded']['groups'] }} fully settled document(s) were folded out of this view.
                Clear the "fold settled items" filter to see them.
            </p>
        @endif
    </div>
</div>

<div class="fin-card">
    <div class="fin-head">Movements</div>
    <div class="fin-body" style="overflow-x: auto;">
        <table class="fin-table">
            <thead>
                <tr>
                    <th>Date</th>
                    <th>Document</th>
                    <th>Description</th>
                    <th>Lane</th>
                    <th>Account</th>
                    <th class="fin-num">Charge</th>
                    <th class="fin-num">Payment</th>
                    <th class="fin-num">Credit</th>
                    <th class="fin-num">Balance owed</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($statement['rows'] as $row)
                    <tr>
                        <td>{{ $row['date'] }}</td>
                        <td>
                            @if ($row['invoice_id'] && $can('Commercial Invoices'))
                                <a href="{{ route('admin.finance.invoices.show', $row['invoice_id']) }}">{{ $row['reference'] ?: ('#' . $row['invoice_id']) }}</a>
                            @else
                                {{ $row['reference'] !== '' ? $row['reference'] : '—' }}
                            @endif
                            <div class="fin-note">{{ str_replace('_', ' ', $row['document_type']) }}</div>
                        </td>
                        <td>{{ $row['description'] }}</td>
                        <td class="fin-note">{{ $row['lane'] === 'owed' ? 'Receivable' : 'Credit' }}</td>
                        <td class="fin-note">{{ str_replace('_', ' ', $row['account']) }}</td>
                        <td class="fin-num">{{ $row['charge_text'] }}</td>
                        <td class="fin-num">{{ $row['payment_text'] !== '' ? $row['payment_text'] . ' ↓' : '' }}</td>
                        <td class="fin-num">{{ $row['credit_text'] }}</td>
                        <td class="fin-num fin-money">{{ $row['balance_text'] }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="9" class="fin-note">
                            No movement in this window. An empty statement is a valid statement: it proves nothing
                            changed rather than proving nothing is owed.
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
        <p class="fin-note" style="margin: 10px 0 0;">
            Running balance is carried forward from the postings, so it is the ledger's own arithmetic shown in order
            rather than a status label interpreted as a number.
        </p>
    </div>
</div>
@endsection
