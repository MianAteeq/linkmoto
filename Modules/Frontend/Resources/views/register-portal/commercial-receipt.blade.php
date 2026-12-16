{{--
    Proof of one payment (section 44). It is built from the payment transaction row rather than from the invoice,
    because only the transaction says money moved. The Stripe identifiers are printed on purpose: they are what a
    bank or Stripe support needs to trace the payment, and this page is the one a business keeps.
--}}
@extends('frontend::register-portal.commercial-documents-layout', ['docTitle' => 'Payment receipt', 'docActive' => 'billing'])

@section('billing-body')
    @php
        $paid = in_array($receipt['status'], ['succeeded', 'paid', 'completed'], true);
    @endphp

    <section class="card mb-2">
        <div class="card-body">
            <div class="billing-actions mb-3">
                <div>
                    <h4 class="billing-section-title mb-0">{{ $receipt['number'] }}</h4>
                    <span class="text-muted">Payment #{{ $receipt['id'] ?? '' }}</span>
                </div>
                <span class="billing-pill {{ $paid ? 'billing-pill--success' : (in_array($receipt['status'], ['failed', 'cancelled', 'requires_action'], true) ? 'billing-pill--danger' : '') }}">
                    {{ \Illuminate\Support\Str::headline($receipt['status']) }}
                </span>
            </div>
            <p class="mb-1 text-muted">Amount paid</p>
            <p class="billing-price mb-3"><strong>{{ $receipt['amount'] }}</strong></p>
            <dl class="billing-metrics">
                <div class="billing-metric"><dt>Method</dt><dd>{{ $receipt['method'] }}</dd></div>
                <div class="billing-metric"><dt>Currency</dt><dd>{{ $receipt['currency'] }}</dd></div>
                <div class="billing-metric"><dt>Payment date</dt><dd>{{ $receipt['processed'] }}</dd></div>
                <div class="billing-metric"><dt>Recorded</dt><dd>{{ $receipt['recorded'] }}</dd></div>
            </dl>
        </div>
    </section>

    @if ($invoice)
        <section class="card mb-2">
            <div class="card-body">
                <h4 class="billing-section-title">Invoice this payment settles</h4>
                <dl class="billing-amounts">
                    <div><dt>Invoice</dt><dd><a class="billing-invoice-action" href="{{ $invoice['href'] }}">{{ $invoice['number'] }}</a></dd></div>
                    <div><dt>Invoice status</dt><dd>{{ \Illuminate\Support\Str::headline($invoice['status']) }}</dd></div>
                    <div><dt>Invoice total</dt><dd>{{ $invoice['total'] }}</dd></div>
                    <div><dt>Paid to date</dt><dd>{{ $invoice['paid'] }}</dd></div>
                    <div class="billing-net"><dt>Still outstanding</dt><dd>{{ $invoice['due'] }}</dd></div>
                </dl>
            </div>
        </section>
    @else
        <section class="card mb-2">
            <div class="card-body">
                <h4 class="billing-section-title">Related invoice</h4>
                <p class="billing-note mb-0">This payment is not linked to an invoice on your Motonos account &mdash; it may belong to a plan change or a charge recorded before invoicing was enabled. Contact Motonos billing if you need it matched.</p>
            </div>
        </section>
    @endif

    @if ($proof !== [])
        <section class="card mb-2">
            <div class="card-body">
                <h4 class="billing-section-title">Payment references</h4>
                <dl class="billing-proof">
                    @foreach ($proof as $label => $value)
                        <div><dt>{{ $label }}</dt><dd>{{ $value }}</dd></div>
                    @endforeach
                </dl>
                <p class="text-muted mt-2 mb-0">Quote these to your bank or to Stripe support when tracing a payment.</p>
            </div>
        </section>
    @endif

    <section class="card mb-0">
        <div class="card-body">
            <p class="mb-2">This receipt confirms a payment against your Motonos subscription. Keep it for your records.</p>
            <a class="billing-invoice-action" href="{{ route('vender.commercial.statement.index') }}">See all payments on your statement</a>
        </div>
    </section>
@endsection
