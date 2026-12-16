<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Motonos invoice {{ $number }}</title>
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
        .stamp .status { display: inline-block; border: 1pt solid #0b0b0c; padding: 3pt 7pt; font-size: 8.5pt; text-transform: uppercase; letter-spacing: 0.6pt; }
        .stamp .number { font-size: 11pt; font-weight: bold; margin-bottom: 4pt; }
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
        table.items { width: 100%; border-collapse: collapse; margin-top: 16pt; }
        table.items th { text-align: left; font-size: 7.5pt; text-transform: uppercase; letter-spacing: 0.6pt; color: #5b5b60; border-bottom: 1pt solid #0b0b0c; padding: 5pt 4pt; }
        table.items td { padding: 6pt 4pt; border-bottom: 0.6pt solid #e3e3e6; vertical-align: top; }
        table.items .num { text-align: right; white-space: nowrap; }
        table.items .basis { font-size: 7.5pt; color: #5b5b60; }
        .settlement { margin-top: 14pt; page-break-inside: avoid; }
        .settlement table { width: 100%; border-collapse: collapse; }
        .settlement th, .settlement td { padding: 4pt 6pt; }
        .settlement .lead { width: 60%; }
        .settlement tr.rule td { border-top: 1pt solid #0b0b0c; font-weight: bold; }
        .settlement tr.net td { border-top: 1.6pt solid #f26622; font-size: 12pt; font-weight: bold; }
        .vat { margin-top: 16pt; page-break-inside: avoid; border: 0.8pt solid #d5d5d8; padding: 8pt 10pt; }
        .vat table { width: 100%; border-collapse: collapse; font-size: 8.5pt; }
        .vat th { text-align: left; color: #5b5b60; font-size: 7.5pt; text-transform: uppercase; letter-spacing: 0.6pt; }
        .vat th, .vat td { padding: 3pt 4pt; }
        .vat .num { text-align: right; }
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
            <div class="title">{{ $kind }}</div>
            <div class="muted">Numbered by {{ $numbered_by }}</div>
        </div>
        <div class="stamp">
            <div class="number">{{ $number }}</div>
            <div class="status">{{ $status }}</div>
        </div>
    </div>

    <div class="parties">
        <section class="to">
            <h3>Billed to</h3>
            <div class="name">{{ $customer['name'] ?? '-' }}</div>
            @if(!empty($customer['business_id']))
                <div class="muted">Business #{{ $customer['business_id'] }}</div>
            @endif
            @if(!empty($customer['email']))
                <div class="muted">{{ $customer['email'] }}</div>
            @endif
            @if(!empty($customer['vat_number']))
                <div class="muted">VAT {{ $customer['vat_number'] }}</div>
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
            @if($tax['registered'])
                <div class="muted">VAT {{ $tax['number'] ?: 'registered' }}</div>
            @else
                <div class="muted">Not VAT registered</div>
            @endif
        </section>
    </div>

    <dl class="facts">
        <div>
            <dt>Issued</dt>
            <dd>{{ $issued ?: '-' }}</dd>
            @if($finalized && $finalized !== $issued)
                <dt>Finalized</dt>
                <dd>{{ $finalized }}</dd>
            @endif
        </div>
        <div>
            <dt>Service period</dt>
            <dd>{{ $period ?: '-' }}</dd>
        </div>
        <div>
            <dt>Due</dt>
            <dd>{{ $due ?: 'On receipt' }}</dd>
        </div>
        <div>
            <dt>Currency</dt>
            <dd>{{ $currency }}</dd>
        </div>
    </dl>

    <table class="items">
        <thead>
        <tr>
            <th>Description</th>
            <th class="num">Qty</th>
            <th class="num">Unit</th>
            <th class="num">List</th>
            <th class="num">Discount</th>
            <th class="num">Net</th>
            <th class="num">VAT</th>
            <th class="num">Gross</th>
        </tr>
        </thead>
        <tbody>
        @forelse($lines as $line)
            <tr>
                <td>
                    <div>{{ $line['description'] }}</div>
                    @if($line['period'])
                        <div class="basis">{{ $line['period'] }} · {{ $line['classification'] }} @if($line['rate'] !== 'No VAT')· {{ $line['rate'] }}@endif</div>
                    @endif
                    @if($line['basis'])
                        <div class="basis">{{ $line['basis'] }}</div>
                    @endif
                </td>
                <td class="num">{{ $line['quantity'] }}</td>
                <td class="num">{{ $line['unit'] }}</td>
                <td class="num">{{ $line['original'] }}</td>
                <td class="num">{{ $line['discount'] }}</td>
                <td class="num">{{ $line['net'] }}</td>
                <td class="num">{{ $line['tax'] }}</td>
                <td class="num">{{ $line['gross'] }}</td>
            </tr>
        @empty
            <tr>
                <td colspan="8">No charge lines. The amounts below are the ones that were agreed for this period.</td>
            </tr>
        @endforelse
        </tbody>
    </table>

    <div class="settlement">
        <table>
            <tr>
                <th class="lead"></th>
                <td class="num"></td>
            </tr>
            <tr>
                <td class="lead">List price</td>
                <td class="num">{{ $totals['subtotal'] }}</td>
            </tr>
            <tr>
                <td class="lead">Discount</td>
                <td class="num">{{ $totals['discount'] }}</td>
            </tr>
            <tr>
                <td class="lead">Net taxable</td>
                <td class="num">{{ $totals['net'] }}</td>
            </tr>
            <tr>
                <td class="lead">VAT ({{ $tax['mode'] === 'tax_inclusive' ? 'inside the prices above' : 'added to the prices above' }})</td>
                <td class="num">{{ $totals['tax'] }}</td>
            </tr>
            <tr class="rule">
                <td class="lead">Invoice total</td>
                <td class="num">{{ $totals['total'] }}</td>
            </tr>
            @foreach($payments as $payment)
                <tr>
                    <td class="lead">{{ $payment['label'] }}</td>
                    <td class="num">{{ $payment['amount'] }}</td>
                </tr>
            @endforeach
            @if($status !== 'draft')
                <tr class="net">
                    <td class="lead">Balance due</td>
                    <td class="num">{{ end($payments)['amount'] }}</td>
                </tr>
            @endif
        </table>
    </div>

    @if($tax['summary'])
        <div class="vat">
            <h3>VAT analysis</h3>
            <table>
                <tr>
                    <th>Classification</th>
                    <th>Rate</th>
                    <th>Lines</th>
                    <th class="num">Net</th>
                    <th class="num">VAT</th>
                    <th class="num">Gross</th>
                </tr>
                @foreach($tax['summary'] as $row)
                    <tr>
                        <td>{{ $row['classification'] }}</td>
                        <td>{{ $row['rate'] }}</td>
                        <td>{{ $row['lines'] }}</td>
                        <td class="num">{{ $row['net'] }}</td>
                        <td class="num">{{ $row['tax'] }}</td>
                        <td class="num">{{ $row['gross'] }}</td>
                    </tr>
                @endforeach
            </table>
        </div>
    @endif

    @if($tax['needs_approval'])
        <div class="note">
            One or more charges on this document are shown without VAT because their tax treatment has not been
            approved yet. The amounts marked as due do not include VAT for those charges.
        </div>
    @endif

    <div class="foot">
        @if($document->calculation_reference)
            Calculation reference {{ $document->calculation_reference }}.
        @endif
        @if($document->number_source === 'stripe' && $document->stripe_invoice_id)
            Stripe invoice {{ $document->stripe_invoice_id }}.
        @endif
        Prices and VAT rates are those in force on the first day of the service period and cannot be changed
        afterwards. Payments are collected by Stripe.
    </div>
</div>
</body>
</html>
