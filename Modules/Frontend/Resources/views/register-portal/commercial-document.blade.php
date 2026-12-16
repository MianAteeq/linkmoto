{{--
    One credit note, debit note or refund as the business sees it (section 44). The page explains a decision that
    has already been made; it offers no way to act on it, which is what keeps the approver and the party affected
    by the adjustment separate. Amounts and dates arrive pre-formatted from CommercialBillingController.
--}}
@extends('frontend::register-portal.commercial-documents-layout', ['docTitle' => $title, 'docActive' => $kind])

@section('billing-body')
    @php
        $tone = static function (string $status): string {
            if (in_array($status, ['issued', 'approved', 'applied', 'collected', 'settled', 'succeeded', 'paid', 'processed'], true)) {
                return ' billing-pill--success';
            }
            return in_array($status, ['void', 'rejected', 'failed', 'cancelled', 'uncollectible', 'payment_failed', 'sync_failed'], true)
                ? ' billing-pill--danger' : '';
        };
    @endphp

    <section class="card mb-2">
        <div class="card-body">
            <div class="billing-actions mb-2">
                <h4 class="billing-section-title mb-0">{{ $document['number'] }}</h4>
                <span class="billing-pill{{ $tone($document['status']) }}">{{ \Illuminate\Support\Str::headline($document['status']) }}</span>
            </div>
            <dl class="billing-metrics">
                @foreach ($facts as $label => $value)
                    <div class="billing-metric"><dt>{{ $label }}</dt><dd>{{ $value }}</dd></div>
                @endforeach
            </dl>
        </div>
    </section>

    @if ($lines !== [])
        <section class="card mb-2">
            <div class="card-body">
                <h4 class="billing-section-title">What this covers</h4>
                <div class="table-responsive billing-table-scroll" role="region" aria-label="{{ $title }} lines" tabindex="0">
                    <table class="table billing-table">
                        <thead>
                            <tr>
                                <th scope="col">Item</th>
                                <th scope="col">Quantity</th>
                                <th scope="col" class="billing-currency">Before VAT</th>
                                <th scope="col" class="billing-currency">VAT</th>
                                <th scope="col" class="billing-currency">Total</th>
                                <th scope="col" class="billing-currency">VAT rate</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($lines as $line)
                                <tr>
                                    <td>{{ $line['description'] }}</td>
                                    <td>{{ $line['quantity'] }}</td>
                                    <td class="billing-currency">{{ $line['net'] }}</td>
                                    <td class="billing-currency">{{ $line['tax'] }}</td>
                                    <td class="billing-currency">{{ $line['gross'] }}</td>
                                    <td class="billing-currency">{{ $line['rate'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @if ($kind === 'credit_note')
                    <p class="text-muted mb-0">Credit note lines carry the description of the invoice line they reverse, so you can match them to the original invoice.</p>
                @endif
            </div>
        </section>
    @endif

    <section class="card mb-2">
        <div class="card-body">
            <h4 class="billing-section-title">Totals</h4>
            <dl class="billing-amounts">
                @foreach ($totals as $label => $value)
                    <div @if ($loop->last) class="billing-net" @endif><dt>{{ $label }}</dt><dd>{{ $value }}</dd></div>
                @endforeach
            </dl>
            @if ($kind === 'credit_note')
                <p class="text-muted mb-0">A credit note reduces what you owe. How it is settled appears above: either against an open invoice, as account credit, or as a refund to your payment method.</p>
            @elseif ($kind === 'debit_note')
                <p class="text-muted mb-0">A debit note adds to what you owe. It appears on a future invoice rather than being charged on its own, unless the collection method says otherwise.</p>
            @endif
        </div>
    </section>

    @if ($tax !== [])
        <section class="card mb-2">
            <div class="card-body">
                <h4 class="billing-section-title">VAT on this document</h4>
                <div class="table-responsive billing-table-scroll" role="region" aria-label="VAT breakdown" tabindex="0">
                    <table class="table billing-table">
                        <thead>
                            <tr>
                                <th scope="col">Classification</th>
                                <th scope="col" class="billing-currency">Rate</th>
                                <th scope="col" class="billing-currency">Before VAT</th>
                                <th scope="col" class="billing-currency">VAT</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($tax as $row)
                                <tr>
                                    <td>{{ $row['classification'] }}</td>
                                    <td class="billing-currency">{{ $row['rate'] }}</td>
                                    <td class="billing-currency">{{ $row['net'] }}</td>
                                    <td class="billing-currency">{{ $row['tax'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <p class="text-muted mb-0">These figures are the tax position recorded when the document was raised. A rate change since then does not alter what is shown here.</p>
            </div>
        </section>
    @endif

    @if ($explain !== [])
        <section class="card mb-2">
            <div class="card-body">
                <h4 class="billing-section-title">Why</h4>
                @foreach ($explain as $sentence)
                    <p class="billing-note {{ $loop->last ? 'mb-0' : 'mb-3' }}">{{ $sentence }}</p>
                @endforeach
            </div>
        </section>
    @endif

    <section class="card mb-0">
        <div class="card-body">
            <p class="mb-2">
                If anything above looks wrong, contact Motonos billing and quote {{ $document['number'] }}. Only Motonos
                staff can change a {{ strtolower($title) }}, and every change is recorded with the person who approved it.
            </p>
            <a class="billing-invoice-action" href="{{ $back }}">All {{ \Illuminate\Support\Str::plural($title) }}</a>
            <span class="text-muted">&middot;</span>
            <a class="billing-invoice-action" href="{{ route('vender.commercial.statement.index') }}">Account statement</a>
        </div>
    </section>
@endsection
