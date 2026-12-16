@extends('admin::admin.finance.layout')

@section('finance_title', $title)

@section('finance_content')
@php
    /*
     * Money is printed only from the values the controller formatted (`$amount`, `$fee`, `$refundable`); the raw
     * minor-unit columns on the model are never read here. Dates are the one thing presented as-is, so they are
     * shown in UK time because that is the timezone the billing calendar and the VAT period both use.
     */
    $dt = fn ($value) => $value ? \Carbon\CarbonImmutable::parse($value)->setTimezone('Europe/London')->format('j M Y H:i') : '—';
    $can = fn (string $name) => auth()->user() && auth()->user()->can($name);
    $refs = [
        'Payment intent' => $payment->stripe_payment_intent_id,
        'Charge' => $payment->stripe_charge_id,
        'Refund' => $payment->stripe_refund_id,
        'Transfer' => $payment->stripe_transfer_id,
        'Application fee' => $payment->stripe_application_fee_id,
    ];
@endphp

<div class="fin-card">
    <div class="fin-head">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="2" y="5" width="20" height="14" rx="2"/><path d="M2 10h20"/></svg>
        {{ $payment->number ?: 'Transaction #' . $payment->id }}
        <span style="margin-left: auto;" class="fin-actions">
            @include('admin::admin.finance.partials.state', ['state' => (string) $payment->transaction_type])
            @include('admin::admin.finance.partials.state', ['state' => (string) $payment->status])
            <a class="fin-btn" href="{{ route('admin.finance.payments.index') }}">Back to payments</a>
        </span>
    </div>
    <div class="fin-body">
        <div class="fin-stats">
            <div class="fin-stat">
                <small>Amount</small>
                <strong>{{ $amount }}</strong>
                <span class="fin-note">Stored in {{ $payment->currency }}</span>
            </div>
            <div class="fin-stat">
                <small>Platform fee</small>
                <strong>{{ $fee ?? 'not recorded' }}</strong>
                <span class="fin-note">Only exists once the settlement ledger is fed</span>
            </div>
            <div class="fin-stat">
                <small>Still refundable</small>
                <strong>{{ $refundable }}</strong>
                <span class="fin-note">Ceiling enforced by the refund service</span>
            </div>
            <div class="fin-stat">
                <small>Processed</small>
                <strong style="font-size: 15px;">{{ $dt($payment->processed_at) }}</strong>
                <span class="fin-note">Last Stripe update {{ $dt($payment->stripe_updated_at) }}</span>
            </div>
        </div>

        @if ($payment->failure_reason)
            <div class="alert alert-danger" role="alert">
                The rail reported: {{ $payment->failure_reason }}
            </div>
        @endif

        <table class="fin-table">
            <thead>
                <tr>
                    <th>Fact</th>
                    <th>Value</th>
                </tr>
            </thead>
            <tbody>
                <tr>
                    <th>Business</th>
                    <td>
                        @if (!empty($businessName))
                            {{ $businessName }} <span class="fin-note">(#{{ (int) $payment->business_id }})</span>
                        @else
                            #{{ (int) $payment->business_id }}
                        @endif
                    </td>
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
                            — total {{ $invoice['total'] }}, collected {{ $invoice['paid'] }}, outstanding {{ $invoice['remaining'] }}
                        @else
                            <span class="fin-note">Not tied to an invoice</span>
                        @endif
                    </td>
                </tr>
                @if ($payment->credit_note_id)
                    <tr>
                        <th>Authorising credit note</th>
                        <td>
                            @if ($can('Credit Notes'))
                                <a href="{{ route('admin.finance.credit-notes.show', (int) $payment->credit_note_id) }}">Credit note #{{ (int) $payment->credit_note_id }}</a>
                            @else
                                Credit note #{{ (int) $payment->credit_note_id }}
                            @endif
                        </td>
                    </tr>
                @endif
                <tr><th>Payment method</th><td>{{ $payment->payment_method_type ?: '—' }}</td></tr>
                <tr><th>Receipt number</th><td>{{ $payment->receipt_number ?: 'no receipt issued' }}</td></tr>
                <tr>
                    <th>Receipt document</th>
                    <td>{{ $payment->document_path ? 'filed locally' : 'not filed' }}</td>
                </tr>
                <tr><th>Idempotency key</th><td class="fin-note">{{ $payment->idempotency_key ?: '—' }}</td></tr>
                <tr><th>Recorded</th><td>{{ $dt($payment->created_at) }}</td></tr>
                @foreach ($refs as $label => $value)
                    @if ($value)
                        <tr><th>{{ $label }}</th><td class="fin-note">{{ $value }}</td></tr>
                    @endif
                @endforeach
            </tbody>
        </table>
    </div>
</div>

<div class="fin-card">
    <div class="fin-head">Ledger movements this transaction caused</div>
    <div class="fin-body" style="overflow-x: auto;">
        <table class="fin-table">
            <thead>
                <tr>
                    <th>Account</th>
                    <th class="fin-num">Signed amount</th>
                    <th>Entry group</th>
                    <th>Description</th>
                    <th>Posted</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($ledger as $entry)
                    <tr>
                        <td><strong>{{ str_replace('_', ' ', $entry['account']) }}</strong></td>
                        <td class="fin-num fin-money">{{ $entry['signed'] }}</td>
                        <td class="fin-note">{{ $entry['group'] }}</td>
                        <td>{{ $entry['description'] }}</td>
                        <td class="fin-note">{{ $entry['posted'] }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="5" class="fin-note">
                            Nothing posted against this transaction. Payments mirrored from Stripe before the ledger
                            existed look like this; a payment recorded after the ledger gate opened should not.
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>

@if ($history !== [])
    <div class="fin-card">
        <div class="fin-head">What the record carries</div>
        <div class="fin-body">
            <table class="fin-table">
                @foreach ($history as $key => $value)
                    <tr>
                        <th style="width: 34%;">{{ str_replace('_', ' ', (string) $key) }}</th>
                        <td class="fin-note">{{ is_scalar($value) || $value === null ? (string) (is_bool($value) ? ($value ? 'yes' : 'no') : $value) : json_encode($value) }}</td>
                    </tr>
                @endforeach
            </table>
            <p class="fin-note" style="margin: 8px 0 0;">
                Metadata is written by the services and is append-only in effect: correcting a mistake adds a new
                entry rather than rewriting this one.
            </p>
        </div>
    </div>
@endif
@endsection
