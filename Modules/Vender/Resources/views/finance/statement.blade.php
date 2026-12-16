<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Motonos statement {{ $reference }}</title>
    <style>
        @page { margin: 24pt 27pt 40pt; }
        * { box-sizing: border-box; }
        body { margin: 0; background: #fff; color: #0b0b0c; font: 10pt/1.35 'DejaVu Sans', Arial, sans-serif; }
        .doc { max-width: 100%; }
        .masthead { display: table; width: 100%; table-layout: fixed; border-bottom: 2pt solid #0b0b0c; padding-bottom: 10pt; }
        .masthead > * { display: table-cell; vertical-align: top; }
        .brand { font-size: 20pt; font-weight: bold; letter-spacing: -0.5pt; }
        .brand span { color: #f26622; }
        .title { font-size: 13pt; font-weight: bold; text-transform: uppercase; letter-spacing: 1pt; }
        .stamp { text-align: right; }
        .stamp .number { font-size: 11pt; font-weight: bold; margin-bottom: 4pt; }
        .stamp .status { display: inline-block; border: 1pt solid #0b0b0c; padding: 3pt 7pt; font-size: 8.5pt; text-transform: uppercase; letter-spacing: 0.6pt; }
        .parties { display: table; width: 100%; table-layout: fixed; margin-top: 14pt; }
        .parties > * { display: table-cell; vertical-align: top; }
        .parties .to { width: 55%; }
        h3 { font-size: 8pt; text-transform: uppercase; letter-spacing: 0.8pt; margin: 0 0 4pt; color: #5b5b60; }
        .name { font-weight: bold; }
        .muted { color: #5b5b60; font-size: 8.5pt; }
        .facts { display: table; width: 100%; table-layout: fixed; margin-top: 14pt; border-top: 0.6pt solid #d5d5d8; padding-top: 8pt; }
        .facts > div { display: table-cell; width: 25%; }
        .facts dt { font-size: 7.5pt; text-transform: uppercase; letter-spacing: 0.6pt; color: #5b5b60; }
        .facts dd { margin: 0 0 5pt; font-weight: bold; }
        table.lines { width: 100%; border-collapse: collapse; margin-top: 16pt; }
        table.lines th { text-align: left; font-size: 7.5pt; text-transform: uppercase; letter-spacing: 0.6pt; color: #5b5b60; border-bottom: 1pt solid #0b0b0c; padding: 5pt 4pt; }
        table.lines td { padding: 5pt 4pt; border-bottom: 0.6pt solid #e3e3e6; vertical-align: top; }
        table.lines .num { text-align: right; white-space: nowrap; }
        table.lines .carry td { background: #f7f7f8; font-weight: bold; }
        table.lines .detail { font-size: 7.5pt; color: #5b5b60; }
        .summary { margin-top: 14pt; page-break-inside: avoid; }
        .summary table { width: 55%; margin-left: 45%; border-collapse: collapse; }
        .summary th, .summary td { padding: 4pt 6pt; }
        .summary .lead { width: 65%; }
        .summary .num { text-align: right; white-space: nowrap; }
        .summary tr.rule td { border-top: 1pt solid #0b0b0c; font-weight: bold; }
        .summary tr.net td { border-top: 1.6pt solid #f26622; font-size: 12pt; font-weight: bold; }
        .note { margin-top: 14pt; font-size: 8pt; color: #5b5b60; border-left: 2pt solid #f26622; padding-left: 8pt; }
        .foot { margin-top: 18pt; font-size: 7.5pt; color: #5b5b60; border-top: 0.6pt solid #d5d5d8; padding-top: 8pt; }
    </style>
</head>
<body>
<div class="doc">
    <div class="masthead">
        <div>
            <div class="brand">Motonos<span>.</span></div>
            <div class="muted">{{ $supplier['trading_name'] ?? 'Motonos' }}</div>
        </div>
        <div>
            <div class="title">Statement of account</div>
            <div class="muted">Balances taken from the financial ledger</div>
        </div>
        <div class="stamp">
            <div class="number">{{ $reference }}</div>
            <div class="status">{{ $closing['owed'] > 0 ? 'Amount outstanding' : 'Account settled' }}</div>
        </div>
    </div>

    <div class="parties">
        <section class="to">
            <h3>Account holder</h3>
            <div class="name">{{ $customer['name'] ?: '-' }}</div>
            <div class="muted">Business #{{ $customer['id'] }}</div>
            @if(!empty($customer['email']))
                <div class="muted">{{ $customer['email'] }}</div>
            @endif
        </section>
        <section>
            <h3>Issued by</h3>
            <div class="name">{{ $supplier['legal_name'] ?? '-' }}</div>
            @if(!empty($supplier['registered_address']))
                <div class="muted">{!! nl2br(e($supplier['registered_address'])) !!}</div>
            @endif
            @if(!empty($supplier['company_number']))
                <div class="muted">Company {{ $supplier['company_number'] }}</div>
            @endif
            @if($supplier['vat_registered'] ?? false)
                <div class="muted">VAT {{ $supplier['vat_number'] ?: 'registered' }}</div>
            @endif
        </section>
    </div>

    <dl class="facts">
        <div>
            <dt>Period</dt>
            <dd>{{ ($from ?: 'Beginning') . ' - ' . ($to ?: 'Today') }}</dd>
        </div>
        <div>
            <dt>Prepared</dt>
            <dd>{{ \Illuminate\Support\Carbon::parse($generated_at)->toDateString() }}</dd>
        </div>
        <div>
            <dt>Currency</dt>
            <dd>{{ $currency }}</dd>
        </div>
        <div>
            <dt>Lines</dt>
            <dd>{{ count($rows) }}</dd>
        </div>
    </dl>

    <table class="lines">
        <thead>
        <tr>
            <th>Date</th>
            <th>Reference</th>
            <th>Details</th>
            <th class="num">Charge</th>
            <th class="num">Payment</th>
            <th class="num">Credit</th>
            <th class="num">Balance</th>
        </tr>
        </thead>
        <tbody>
        <tr class="carry">
            <td>{{ $from ?: '-' }}</td>
            <td></td>
            <td>Opening balance</td>
            <td class="num"></td>
            <td class="num"></td>
            <td class="num">{{ $opening_text['credit'] }}</td>
            <td class="num">{{ $opening_text['owed'] }}</td>
        </tr>
        @forelse($rows as $row)
            <tr>
                <td>{{ $row['date'] }}</td>
                <td>{{ $row['reference'] ?: '-' }}</td>
                <td>
                    <div>{{ $row['description'] }}</div>
                    <div class="detail">{{ ucfirst(str_replace('_', ' ', $row['document_type'])) }}{{ $row['lane'] === 'credit' ? ' · account credit' : '' }}</div>
                </td>
                <td class="num">{{ $row['charge_text'] }}</td>
                <td class="num">{{ $row['payment_text'] }}</td>
                <td class="num">{{ $row['credit_text'] }}</td>
                <td class="num">{{ $row['lane'] === 'owed' ? $row['balance_text'] : '' }}</td>
            </tr>
        @empty
            <tr>
                <td colspan="7">No charges, payments or credit movements fall inside this period.</td>
            </tr>
        @endforelse
        </tbody>
    </table>

    <div class="summary">
        <table>
            <tr>
                <th class="lead"></th>
                <td class="num"></td>
            </tr>
            <tr>
                <td class="lead">Charged in the period</td>
                <td class="num">{{ $totals_text['charged'] }}</td>
            </tr>
            <tr>
                <td class="lead">Settled in the period</td>
                <td class="num">{{ $totals_text['settled'] }}</td>
            </tr>
            <tr>
                <td class="lead">Credit granted in the period</td>
                <td class="num">{{ $totals_text['granted'] }}</td>
            </tr>
            <tr>
                <td class="lead">Credit spent in the period</td>
                <td class="num">{{ $totals_text['spent'] }}</td>
            </tr>
            <tr class="rule">
                <td class="lead">Credit balance held</td>
                <td class="num">{{ $closing_text['credit'] }}</td>
            </tr>
            <tr class="net">
                <td class="lead">Balance owed</td>
                <td class="num">{{ $closing_text['owed'] }}</td>
            </tr>
        </table>
    </div>

    @if($folded['groups'] > 0)
        <div class="note">
            {{ $folded['groups'] }} fully settled {{ $folded['groups'] === 1 ? 'document is' : 'documents are' }}
            not listed. Each one contributes a charge and matching settlement, so leaving them out does not
            change the balance shown above.
        </div>
    @endif

    @if(!$balanced || $ledger_check['owed'] !== $closing['owed'] || $ledger_check['credit'] !== $closing['credit'])
        <div class="note">
            This statement does not agree with the ledger
            (closing {{ $closing_text['owed'] }} against ledger {{ $ledger_check_text['owed'] }}).
            Please contact Motonos before relying on the balance above.
        </div>
    @endif

    @if($totals['foreign'] > 0)
        <div class="note">
            {{ $totals['foreign'] }} {{ $totals['foreign'] === 1 ? 'entry is' : 'entries are' }} held in another currency and
            are excluded, because amounts of different currencies cannot be added together.
        </div>
    @endif

    <div class="foot">
        Every figure above is read from Motonos' append-only financial ledger, so a line can be traced to the
        document that created it. Balances are not copied from document statuses: an invoice is settled when the
        ledger says it is. Statement reference {{ $reference }}.
    </div>
</div>
</body>
</html>
