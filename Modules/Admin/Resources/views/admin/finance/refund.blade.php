@extends('admin::admin.finance.layout')

@section('finance_title', $title)

@section('finance_content')
@php
    /*
     * A refund is a payment row of type "refund", so this page reads the rail's identity fields as carefully as its
     * amounts: the row is only evidence of money leaving if a Stripe object id backs it. "Still refundable" comes
     * from the service's own ceiling, which is the number the issue step will refuse to exceed.
     */
    $can = fn (string $name) => auth()->user() && auth()->user()->can($name);
    $refs = [
        'Stripe refund' => $refund->stripe_refund_id,
        'Source charge' => $refund->stripe_charge_id,
        'Payment intent' => $refund->stripe_payment_intent_id,
        'Transfer' => $refund->stripe_transfer_id,
    ];
@endphp

<div class="fin-card">
    <div class="fin-head">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3.5 12a8.5 8.5 0 1 0 2.8-6.3"/><path d="M3 4.5V9h4.5"/></svg>
        {{ $refund->number ?: 'Draft refund #' . $refund->id }}
        <span style="margin-left: auto;" class="fin-actions">
            @include('admin::admin.finance.partials.state', ['state' => (string) $refund->status])
        </span>
    </div>
    <div class="fin-body">
        <div class="fin-stats" style="grid-template-columns: repeat(4, 1fr);">
            <div class="fin-stat">
                <small>To be returned</small>
                <strong>{{ $amount }}</strong>
                <span class="fin-note">Stored in {{ $currency }}</span>
            </div>
            <div class="fin-stat">
                <small>Still refundable</small>
                <strong>{{ $remaining }}</strong>
                <span class="fin-note">Left on the payment after this request</span>
            </div>
            <div class="fin-stat">
                <small>Processed</small>
                <strong style="font-size: 15px;">{{ $refund->processed_at ? \Carbon\CarbonImmutable::parse($refund->processed_at)->setTimezone('Europe/London')->format('j M Y H:i') : 'not yet' }}</strong>
                <span class="fin-note">Only set once the rail answers</span>
            </div>
            <div class="fin-stat">
                <small>Authorising note</small>
                <strong style="font-size: 15px;">{{ $note['number'] ?? 'none' }}</strong>
                <span class="fin-note">{{ $note ? 'settles as ' . str_replace('_', ' ', $note['settlement']) : 'raised directly against a payment' }}</span>
            </div>
        </div>

        @if ($refund->failure_reason)
            <div class="alert alert-danger" role="alert">
                The rail reported: {{ $refund->failure_reason }} — the money has not left. The row stays retryable so
                the attempt is visible rather than rewritten.
            </div>
        @endif

        <table class="fin-table">
            <tr>
                <th style="width: 26%;">Business</th>
                <td>{{ $business_name }} <span class="fin-note">(Business #{{ (int) $refund->business_id }})</span></td>
            </tr>
            <tr>
                <th>Invoice</th>
                <td>
                    @if ($invoice)
                        @if ($can('Commercial Invoices'))
                            <a href="{{ route('admin.finance.invoices.show', $invoice['id']) }}">{{ $invoice['number'] }}</a>
                        @else
                            {{ $invoice['number'] }}
                        @endif
                        — issued at {{ $invoice['total'] }}, collected {{ $invoice['paid'] }}, outstanding {{ $invoice['remaining'] }}
                    @else
                        <span class="fin-note">No invoice is linked</span>
                    @endif
                </td>
            </tr>
            <tr>
                <th>Drawn from payment</th>
                <td>
                    @if ($source)
                        @if ($can('Payments'))
                            <a href="{{ route('admin.finance.payments.show', $source['id']) }}">{{ $source['number'] }}</a>
                        @else
                            {{ $source['number'] }}
                        @endif
                        — {{ $source['amount'] }}, {{ str_replace('_', ' ', $source['status']) }}, paid {{ $source['processed'] }}
                    @else
                        <span class="fin-note">
                            The source payment is not recorded on this row. Refunds raised from a credit note carry it
                            in metadata, and the service still enforces the ceiling against the payment it found.
                        </span>
                    @endif
                </td>
            </tr>
            <tr>
                <th>Authorising credit note</th>
                <td>
                    @if ($note)
                        @if ($can('Credit Notes'))
                            <a href="{{ route('admin.finance.credit-notes.show', $note['id']) }}">{{ $note['number'] }}</a>
                        @else
                            {{ $note['number'] }}
                        @endif
                        — {{ $note['total'] }}, @include('admin::admin.finance.partials.state', ['state' => $note['status']])
                    @else
                        <span class="fin-note">No credit note authorised this refund</span>
                    @endif
                </td>
            </tr>
            @foreach ($refs as $label => $value)
                @if ($value)
                    <tr><th>{{ $label }}</th><td class="fin-note">{{ $value }}</td></tr>
                @endif
            @endforeach
            <tr><th>Idempotency key</th><td class="fin-note">{{ $refund->idempotency_key ?: '—' }}</td></tr>
            <tr><th>Raised</th><td class="fin-note">{{ \Carbon\CarbonImmutable::parse($refund->created_at)->setTimezone('Europe/London')->format('j M Y H:i') }}</td></tr>
        </table>

        @include('admin::admin.finance.partials.lifecycle', ['actions' => $actions])

        @if ($refund->status === 'draft')
            <p class="fin-note" style="margin: 10px 0 0;">
                This is an intention. Nothing has been asked of the rail and no ledger entry exists until somebody with
                the approval permission signs it off and it is issued.
            </p>
        @endif
    </div>
</div>

@include('admin::admin.finance.partials.trail', ['trail' => $trail])

@if ($metadata !== [])
    <div class="fin-card">
        <div class="fin-head">What the record carries</div>
        <div class="fin-body">
            <table class="fin-table">
                @foreach ($metadata as $key => $value)
                    @continue($key === 'adjustment')
                    <tr>
                        <th style="width: 34%;">{{ str_replace('_', ' ', (string) $key) }}</th>
                        <td class="fin-note">{{ is_scalar($value) || $value === null ? (string) (is_bool($value) ? ($value ? 'yes' : 'no') : $value) : json_encode($value) }}</td>
                    </tr>
                @endforeach
            </table>
            <p class="fin-note" style="margin: 8px 0 0;">
                The lifecycle trail is held on the same row and shown above; it is appended to, never rewritten, so a
                correction appears as a further entry rather than as an edited history.
            </p>
        </div>
    </div>
@endif
@endsection
