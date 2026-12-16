@extends('vender::layouts.master')

@section('css_custom')
<style>
    .content-wrapper:has(.motonos-billing) { background: #f8fafc; }
    .content-wrapper > .content-body:has(.motonos-billing) {
        padding: clamp(16px, 2vw, 28px) !important;
    }
    .motonos-billing, .billing-header {
        --billing-orange: #ff6600;
        --billing-hover: #e65c00;
        --billing-text: #1e293b;
        --billing-muted: #64748b;
        --billing-border: #e2e8f0;
        --billing-card: #fff;
        color: var(--billing-text);
    }
    .motonos-billing { font-size: 15px; line-height: 1.55; }
    .billing-header .billing-header-row { border-bottom: 1px solid var(--billing-border); }
    .billing-header .h3 { color: var(--billing-text); font-size: clamp(24px, 2.5vw, 32px); letter-spacing: -.025em; font-weight: 650; }
    .billing-header .breadcrumb a { color: #ff6600; }
    .motonos-billing .billing-area-label {
        border: 1px solid var(--billing-border);
        border-radius: 12px;
        background: var(--billing-card);
        box-shadow: 0 2px 8px rgba(30, 41, 59, .05);
    }
    .motonos-billing .billing-area-label { padding: 14px 16px; }
    .motonos-billing .billing-tabs { display: flex; flex-wrap: wrap; gap: 12px; margin-bottom: 18px; }
    .motonos-billing .billing-tabs a {
        flex: 1 1 160px; border: 1px solid var(--billing-border); border-radius: 8px;
        background: var(--billing-card); padding: 11px 15px; font-weight: 600;
        color: var(--billing-text); text-align: center;
    }
    .motonos-billing .billing-tabs a:hover,
    .motonos-billing .billing-tabs a[aria-current="true"] { border-color: #ff6600; color: #ff6600; background: #fff7ed; }
    .motonos-billing .billing-shell-title { font-size: 26px; letter-spacing: -.025em; font-weight: 650; margin: 0 0 16px; }
    .motonos-billing .billing-checkout { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 16px; align-items: start; }
    .motonos-billing .card {
        min-width: 0; border: 1px solid var(--billing-border); border-radius: 12px;
        box-shadow: 0 6px 18px rgba(30, 41, 59, .05);
    }
    .motonos-billing .billing-shell-body > .card { margin-bottom: 20px !important; }
    .motonos-billing .billing-shell-body > .card:last-child { margin-bottom: 0 !important; }
    .motonos-billing .card-body { padding: 24px; }
    .motonos-billing h3, .motonos-billing h4, .motonos-billing h5 { color: var(--billing-text); font-weight: 600; }
    .motonos-billing .text-muted, .motonos-billing .form-text { color: var(--billing-muted) !important; }
    .motonos-billing hr { border-color: var(--billing-border); margin: 20px 0; }
    .motonos-billing .form-control { min-height: 44px; border-color: #cbd5e1; border-radius: 8px; color: var(--billing-text); }
    .motonos-billing .form-control:focus { border-color: var(--billing-orange); outline: 2px solid var(--billing-hover); outline-offset: 2px; box-shadow: none; }
    .motonos-billing a:focus-visible, .motonos-billing button:focus-visible,
    .billing-header a:focus-visible { outline: 2px solid #ff6600; outline-offset: 3px; }
    .motonos-billing .btn {
        display: inline-flex; align-items: center; justify-content: center; min-height: 46px;
        padding: 10px 18px; border-radius: 9px; font-size: 15px; font-weight: 650; line-height: 1.4;
    }
    .motonos-billing .btn-block { display: flex; }
    .motonos-billing .btn.btn-dark { background: #000; border-color: #000; color: #fff; box-shadow: none; }
    .motonos-billing .btn.btn-dark:not(:disabled):hover,
    .motonos-billing .btn.btn-dark:not(:disabled):active { background: #262626; border-color: #262626; color: #fff; }
    .motonos-billing .btn.btn-dark:disabled { opacity: .65; }
    .motonos-billing .btn.btn-outline-secondary,
    .motonos-billing .btn.btn-outline-danger { color: #000; border-color: #000; background: #fff; }
    .motonos-billing .btn.btn-outline-secondary:hover,
    .motonos-billing .btn.btn-outline-danger:hover { color: #fff; border-color: #000; background: #000; }
    .motonos-billing .billing-amounts > div {
        display: flex; flex-wrap: wrap; justify-content: space-between; gap: 4px 16px;
        padding: 10px 0; border-bottom: 1px solid var(--billing-border);
    }
    .motonos-billing .billing-amounts dd { margin: 0; font-weight: 600; }
    .motonos-billing .billing-plan-name { font-size: 30px; letter-spacing: -.035em; margin: 0 0 10px; overflow-wrap: anywhere; }
    .motonos-billing .billing-statuses { display: flex; flex-wrap: wrap; gap: 8px; margin-bottom: 14px; }
    .motonos-billing .billing-pill {
        display: inline-flex; align-items: center; border-radius: 999px; padding: 4px 10px;
        font-size: .85rem; font-weight: 600; line-height: 1.35; background: #eff6ff; color: #1d4ed8;
    }
    .motonos-billing .billing-pill--success { background: #dcfce7; color: #166534; }
    .motonos-billing .billing-pill--danger { background: #fef2f2; color: #b91c1c; }
    .motonos-billing .billing-metrics {
        display: grid; grid-template-columns: repeat(auto-fit, minmax(min(170px, 100%), 1fr));
        gap: 16px 24px; margin: 16px 0 0; padding: 18px 0 4px; border-top: 1px solid var(--billing-border);
    }
    .motonos-billing .billing-metric { min-width: 0; margin: 0; }
    .motonos-billing .billing-metric dt, .motonos-billing .billing-preview-label {
        color: var(--billing-muted); font-size: 13px; font-weight: 600; margin-bottom: 5px;
    }
    .motonos-billing .billing-metric dd { margin: 0; font-weight: 600; }
    .motonos-billing .billing-price { display: inline-block; font-size: 24px; line-height: 1.25; letter-spacing: -.025em; font-variant-numeric: tabular-nums; }
    .motonos-billing .billing-section-title { font-size: 24px; letter-spacing: -.025em; margin: 0 0 14px; }
    .motonos-billing .billing-payment-day .billing-section-title { margin-bottom: 6px; }
    .motonos-billing .payment-day-summary { display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 8px 16px; }
    .motonos-billing .payment-day-form { max-width: 560px; display: grid; gap: 12px; }
    .motonos-billing .payment-day-form select { min-height: 44px; max-width: 320px; }
    .motonos-billing .payment-day-consent { display: flex; align-items: flex-start; gap: 8px; margin: 0; }
    .motonos-billing .payment-day-consent input { flex: 0 0 auto; margin-top: 5px; }
    .motonos-billing .payment-day-form button { justify-self: start; }
    .motonos-billing .billing-plan-settings {
        margin-top: 20px; padding: 20px; background: #fff;
        border: 1px solid #e2e8f0; border-radius: 12px;
    }
    .motonos-billing .billing-plan-settings-header {
        display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 12px;
    }
    .motonos-billing .billing-plan-settings-header h4 { font-size: 20px; margin: 0 0 4px; }
    .motonos-billing .billing-plan-settings-header p,
    .motonos-billing .billing-cancellation p { color: #64748b; font-size: 14px; margin: 0; }
    .motonos-billing .billing-change-form {
        display: grid; grid-template-columns: minmax(0, 1fr) auto; gap: 8px 12px; align-items: center;
    }
    .motonos-billing .billing-change-form label,
    .motonos-billing .billing-change-form small { grid-column: 1 / -1; margin: 0; }
    .motonos-billing .billing-change-form label { font-weight: 600; color: #1e293b; }
    .motonos-billing .billing-change-form select,
    .motonos-billing .billing-plan-settings .btn { min-height: 44px; height: 44px; border-radius: 10px; }
    .motonos-billing .billing-plan-settings .btn { padding: 8px 14px; font-size: 14px; }
    .motonos-billing .billing-cancellation {
        display: flex; justify-content: space-between; align-items: center; gap: 12px;
        margin-top: 16px; padding-top: 16px; border-top: 1px solid #e2e8f0;
    }
    .motonos-billing .billing-cancellation:first-child { margin-top: 0; padding-top: 0; border-top: 0; }
    .motonos-billing .billing-cancellation h5 { font-size: 16px; margin: 0 0 3px; }
    .motonos-billing .billing-cancellation form { flex-shrink: 0; }
    .motonos-billing .billing-preview {
        background: #f8fafc; border-left: 3px solid var(--billing-orange);
        border-radius: 10px; padding: 20px 24px; margin: 0 0 18px;
    }
    .motonos-billing .billing-preview h5 { font-size: 20px; letter-spacing: -.02em; margin-bottom: 12px; }
    .motonos-billing .billing-preview-adjustment { margin: 12px 0 16px; }
    .motonos-billing .billing-product { padding: 10px 0; border-bottom: 1px solid var(--billing-border); }
    .motonos-billing .billing-product strong { display: block; margin-bottom: 3px; }
    .motonos-billing .billing-capacity { display: inline-block; border-radius: 6px; padding: 5px 9px; background: #f1f5f9; }
    .motonos-billing .billing-table-scroll { overflow-x: auto; }
    .motonos-billing .billing-table { min-width: 500px; margin-bottom: 8px; color: var(--billing-text); }
    .motonos-billing .billing-table th { background: #f1f5f9; color: #475569; font-size: 13px; font-weight: 650; border: 0; }
    .motonos-billing .billing-table th, .motonos-billing .billing-table td { padding: 15px 14px; vertical-align: middle; border-bottom: 1px solid var(--billing-border); }
    .motonos-billing .billing-table tbody tr:hover { background: #f8fafc; }
    .motonos-billing .billing-table .billing-currency { text-align: right; white-space: nowrap; font-variant-numeric: tabular-nums; }
    .motonos-billing .billing-invoice-action { display: inline-flex; align-items: center; gap: 6px; color: #ff6600; font-weight: 600; white-space: nowrap; }
    .motonos-billing .billing-invoice-action:hover { color: #e65c00; text-decoration: underline; }
    .motonos-billing .billing-table .billing-detail { color: var(--billing-muted); font-size: 13px; }
    .motonos-billing .billing-note {
        background: #f8fafc; border-left: 3px solid var(--billing-orange); border-radius: 10px;
        padding: 16px 20px; margin: 0;
    }
    .motonos-billing .billing-amounts .billing-net { font-size: 16px; }
    .motonos-billing .billing-amounts .billing-net dd { color: #ff6600; }
    @media (max-width: 991px) { .motonos-billing .billing-checkout { grid-template-columns: minmax(0, 1fr); } }
    @media (max-width: 575px) {
        .motonos-billing .card-body, .motonos-billing .billing-preview { padding: 16px; }
        .motonos-billing .billing-tabs a { flex-basis: 100px; }
        .motonos-billing .billing-change-form { grid-template-columns: minmax(0, 1fr); }
        .motonos-billing .billing-change-form .btn { justify-self: start; }
        .motonos-billing .billing-plan-settings { padding: 16px; }
        .motonos-billing .billing-cancellation { align-items: flex-start; flex-direction: column; }
        .motonos-billing .billing-section-title { font-size: 22px; }
        .motonos-billing .billing-plan-name { font-size: 26px; }
    }
</style>
@endsection

@section('header')
<div class="content-header bg-white billing-header">
    <div class="row billing-header-row">
        <div class="col-12 bg-white headerbg" style="padding: 13px 32px 0;">
            <h3 class="h3">Billing and subscription</h3>
            <nav aria-label="Breadcrumb">
                <ol class="breadcrumb p-0 m-0 pb-2 bg-transparent">
                    <li class="breadcrumb-item"><a href="{{ route('vender.subscription.index') }}">Billing</a></li>
                    <li class="breadcrumb-item"><a href="{{ route('vender.subscription.index') }}">Subscriptions</a></li>
                    <li class="breadcrumb-item active" aria-current="page">Details</li>
                </ol>
            </nav>
        </div>
    </div>
</div>
@endsection

@section('content')
<div class="row motonos-billing">
    <div class="col-12 col-lg-3 mb-2">
        <div class="billing-area-label">
            <h4 class="h3 d-flex align-items-center mb-0" style="font-size: 17px; font-weight: 600;">
                <img src="{{ asset('wallet.png') }}" width="22" class="mr-50" alt=""> Billing
            </h4>
        </div>
    </div>
    <div class="col-12 col-lg-9">
        <nav class="billing-tabs" aria-label="Billing sections">
            <a href="{{ route('vender.subscription.index') }}" aria-current="true">Subscriptions</a>
            <a href="{{ route('vender.invoice.index') }}">Invoices</a>
            <a href="{{ route('vender.commercial.statement.index') }}">Statement</a>
            <a href="{{ route('vender.commercial.credit-notes') }}">Credit notes</a>
            <a href="{{ route('vender.commercial.debit-notes') }}">Debit notes</a>
            <a href="{{ route('vender.commercial.refunds') }}">Refunds</a>
            @if (config('commercial_connect.enabled'))
                <a href="{{ route('vender.commercial.connect.show') }}">Payment setup</a>
            @endif
        </nav>
        <div class="billing-shell">
            <h2 class="billing-shell-title">Subscription details</h2>
            <div class="billing-shell-body">
    @if (request('checkout') === 'returned')
        <div class="alert alert-info" role="status">Checkout returned. Your subscription status updates after Stripe confirmation.</div>
    @elseif (request('checkout') === 'cancelled')
        <div class="alert alert-info" role="status">Checkout was closed. You can reopen it below.</div>
    @endif
    @error('checkout')<div class="alert alert-danger" role="alert">{{ $message }}</div>@enderror
    @if (session('billing_message'))<div class="alert alert-info" role="status">{{ session('billing_message') }}</div>@endif
    @php
        $money = static function ($minor, $currency = 'GBP') {
            $minor = (int) $minor;
            return ($minor < 0 ? '-' : '') . ($currency === 'GBP' ? '£' : $currency . ' ')
                . sprintf('%d.%02d', intdiv(abs($minor), 100), abs($minor) % 100);
        };
    @endphp
    @unless ($subscription)
    <div class="billing-checkout mb-2">
        <section class="card mb-0" aria-labelledby="billing-summary-title">
            <div class="card-body">
                <h3 id="billing-summary-title">Plan summary</h3>
                <p class="mb-50"><strong>{{ $plan?->name ?? 'No plan selected' }}</strong></p>
                @if ($plan)
                    <p class="text-muted">{{ $plan->products->where('active', true)->pluck('name')->join(', ') }} · {{ $plan->included_trade_units }} included {{ \Illuminate\Support\Str::plural('Trade Unit', $plan->included_trade_units) }}</p>
                @endif
                @if ($price)
                    <dl class="billing-amounts mb-1">
                        <div><dt>Due at activation</dt><dd>{{ $money($trialMonths ? 0 : $price->amount_minor, $price->currency) }}</dd></div>
                        <div><dt>{{ $trialMonths ? 'After your free period' : 'Monthly renewal' }}</dt><dd>{{ $money($price->amount_minor, $price->currency) }} / month</dd></div>
                    </dl>
                    @if ($trialMonths)
                        <p class="mb-0">Your {{ $trialMonths }}-month free period starts when your subscription activates. Your first payment is due when it ends.</p>
                    @else
                        <p class="mb-0">Your first payment is due at activation. Your subscription then renews monthly.</p>
                    @endif
                @else
                    <p class="mb-0">Pricing is unavailable for the selected plan.</p>
                @endif
            </div>
        </section>

        <section class="card mb-0" aria-labelledby="billing-payment-title">
            <div class="card-body">
                <h3 id="billing-payment-title">Payment method</h3>
                @if ($pendingInitial)
                    <h4>Application approved · {{ $pendingInitial->payment_status === 'pending' ? 'Payment processing' : 'Payment required' }}</h4>
                    <p>Your subscription is inactive until Stripe confirms the first payment.</p>
                    @if ($pendingInitial->stripe_status === 'incomplete_expired')
                        <p class="mb-0">The first invoice expired. Contact Motonos to review your activation.</p>
                    @else
                        @if ($initialInvoice?->status === 'open' && $initialInvoice->hosted_invoice_url)
                            <a class="btn btn-dark round" href="{{ $initialInvoice->hosted_invoice_url }}" rel="noopener">
                                {{ $pendingInitial->payment_status === 'requires_authentication' ? 'Complete authentication' : 'Complete payment' }}
                            </a>
                        @endif
                        @if (config('commercial_billing.portal_configuration') && in_array($pendingInitial->payment_status, ['failed', 'overdue'], true))
                            <form method="POST" action="{{ route('vender.commercial.portal') }}" class="mt-1">
                                @csrf
                                <button class="btn btn-outline-secondary" type="submit">Update payment method</button>
                            </form>
                        @endif
                    @endif
                @elseif ($cardVerified)
                    <p><strong>Card verified</strong></p>
                    <p class="mb-0">Motonos uses your saved card to start the eligible one-month trial at approval. If your trial hasn’t appeared, contact Motonos.</p>
                @else
                <p>Enter your card on Stripe’s secure payment page. Stripe saves it for automatic monthly payments.</p>
                @if ($activationReady)
                    <form method="POST" action="{{ route('vender.commercial.checkout') }}" data-checkout-form>
                        @csrf
                        <button class="btn btn-dark round btn-block" type="submit">Continue to secure payment</button>
                    </form>
                    <small class="d-block text-muted mt-1">You’ll return to Motonos after Checkout. Activation is confirmed by Stripe.</small>
                @else
                    <div class="alert alert-warning mb-0" role="status">Card setup is currently unavailable. Contact Motonos for help activating your plan.</div>
                @endif
                @endif
            </div>
        </section>
    </div>
    @endunless

    @if ($subscription)
    <section class="card mb-2">
        <div class="card-body">
            <h3 class="billing-plan-name">{{ $plan?->name ?? 'No plan selected' }}</h3>
            @if ($subscription)
                <div class="billing-statuses">
                    <span class="billing-pill {{ in_array($subscription->access_status, ['active', 'trialing'], true) ? 'billing-pill--success' : '' }}">
                        Access: {{ \Illuminate\Support\Str::headline($subscription->access_status) }}
                    </span>
                    <span class="billing-pill {{ $subscription->payment_status === 'paid' ? 'billing-pill--success' : (in_array($subscription->payment_status, ['failed', 'overdue'], true) ? 'billing-pill--danger' : '') }}">
                        Payment: {{ \Illuminate\Support\Str::headline($subscription->payment_status) }}
                    </span>
                </div>
                @if (in_array($subscription->payment_status, ['failed', 'overdue'], true))
                    <div class="alert alert-warning">A payment is outstanding. Review your invoices or update your payment method.</div>
                @endif
                <dl class="billing-metrics">
                    <div class="billing-metric">
                        <dt>Subscription price</dt>
                        <dd><strong class="billing-price">{{ $money($subscription->base_price_snapshot, $subscription->currency) }}</strong> <span class="text-muted">/ {{ ($subscriptionInterval ?? null) === 'day' ? 'day' : 'month' }}</span></dd>
                    </div>
                    @if (($discountPreview['discount_minor'] ?? 0) > 0)
                        <div class="billing-metric">
                            <dt>Monthly price after discount</dt>
                            <dd><strong class="billing-price">{{ $money($discountPreview['discounted_minor'], $subscription->currency) }}</strong> <span class="text-muted">/ {{ ($subscriptionInterval ?? null) === 'day' ? 'day' : 'month' }} &mdash; {{ $discountPreview['discount_rate_bps'] / 100 }}% off applied</span></dd>
                        </div>
                    @endif
                    @if ($subscription->stripe_status === 'trialing' && $subscription->trial_ends_at)
                        <div class="billing-metric"><dt>Free period ends</dt><dd>{{ \Illuminate\Support\Carbon::parse($subscription->trial_ends_at, 'UTC')->utc()->format('j M Y, H:i') }} UTC</dd></div>
                    @elseif ($subscription->current_period_end)
                        <div class="billing-metric"><dt>Current billing period ends</dt><dd>{{ \Illuminate\Support\Carbon::parse($subscription->current_period_end, 'UTC')->utc()->format('j M Y, H:i') }} UTC</dd></div>
                    @endif
                </dl>
                @if ($subscription->cancel_at_period_end)
                    <p>{{ $subscription->stripe_status === 'trialing' ? 'Your subscription will end when the trial finishes and will not renew.' : 'Cancellation is scheduled for the end of the current period.' }}</p>
                @endif
                @if (config('commercial_billing.portal_configuration'))
                    <form class="mt-1" method="POST" action="{{ route('vender.commercial.portal') }}">
                        @csrf
                        <button class="btn btn-dark round" type="submit">Manage billing details</button>
                    </form>
                @endif
                @if ($requestedChange || $alternativePlans->isNotEmpty() || (in_array($subscription->stripe_status, ['active', 'trialing'], true) && !$subscription->cancel_at_period_end))
                <section class="billing-plan-settings" aria-label="Subscription plan settings">
                @if ($requestedChange || $alternativePlans->isNotEmpty())
                    <div class="billing-plan-settings-header">
                        <div>
                            <h4>Change plan</h4>
                            <p>Compare available plans and review any charges before switching.</p>
                        </div>
                        @unless ($requestedChange)
                            <a class="btn btn-dark" href="{{ route('vender.commercial.plans') }}">Change plan</a>
                        @endunless
                    </div>
                    @if ($requestedChange)
                        <p role="status" class="mt-1 mb-0">Switch to <strong>{{ $requestedChange->name }}</strong> is pending in Stripe. If payment is due, open the invoice below to complete it.</p>
                    @endif
                @endif
                @if (in_array($subscription->stripe_status, ['active', 'trialing'], true) && !$subscription->cancel_at_period_end && !$requestedChange)
                    <div class="billing-cancellation">
                        <div>
                            <h5>Cancel subscription</h5>
                            <p>{{ $subscription->stripe_status === 'trialing' ? 'Keep access until your trial ends and stop it from converting to a paid plan.' : 'Keep access until the end of your current billing period.' }}</p>
                        </div>
                        <form method="POST" action="{{ route('vender.commercial.cancel') }}"
                            onsubmit="return confirm(this.dataset.confirm)"
                            data-confirm="{{ $subscription->stripe_status === 'trialing' ? 'Cancel at the end of your trial and stop the paid renewal?' : 'Cancel at the end of the current billing period?' }}">
                            @csrf
                            <button class="btn btn-outline-danger" type="submit">{{ $subscription->stripe_status === 'trialing' ? 'Cancel trial' : 'Request cancellation' }}</button>
                        </form>
                    </div>
                @endif
                </section>
                @endif
            @endif
        </div>
    </section>
    @endif
    @if ($subscription)
        {{--
            Section 44: one grid that answers "what do I owe, and what comes next". Outstanding is summed from the
            open documents, credit comes from the account-credit balance, and the next amount is a preview from the
            same calculator that prices a real invoice - so it is an estimate, and is labelled as one.
        --}}
        <section class="card mb-2" aria-labelledby="billing-money-title">
            <div class="card-body">
                <h4 class="billing-section-title" id="billing-money-title">What you owe and what is next</h4>
                <dl class="billing-metrics">
                    <div class="billing-metric">
                        <dt>Total outstanding</dt>
                        <dd><strong class="billing-price">{{ $money($outstanding, $subscription->currency) }}</strong></dd>
                    </div>
                    <div class="billing-metric">
                        <dt>Account credit available</dt>
                        <dd>{{ $money($availableCredit, $subscription->currency) }}</dd>
                    </div>
                    @if ($subscription->current_period_end)
                        <div class="billing-metric">
                            <dt>Next billing date</dt>
                            <dd>{{ \Carbon\CarbonImmutable::parse($subscription->current_period_end, 'UTC')->setTimezone('Europe/London')->format('j M Y') }}</dd>
                        </div>
                    @endif
                    <div class="billing-metric">
                        <dt>{{ $estimate ? 'Estimated next invoice' : 'Next invoice estimate' }}</dt>
                        <dd>{{ $estimate ? $money($estimate['due_minor'], $estimate['currency']) : 'Not available' }}</dd>
                    </div>
                    @if (($pendingHubFees->fee_count ?? 0) > 0)
                        <div class="billing-metric">
                            <dt>Hub booking fees waiting</dt>
                            <dd>{{ $money($pendingHubFees->net_minor, $subscription->currency) }} <span class="text-muted">({{ $pendingHubFees->fee_count }} {{ \Illuminate\Support\Str::plural('booking', $pendingHubFees->fee_count) }})</span></dd>
                        </div>
                    @endif
                    <div class="billing-metric">
                        <dt>Active Trade Units</dt>
                        <dd>{{ $capacity['active'] ?? 'Not available' }}</dd>
                    </div>
                    <div class="billing-metric">
                        <dt>Included in plan</dt>
                        <dd>{{ $capacity['included'] ?? 'Not available' }}</dd>
                    </div>
                </dl>
                @if ($estimate)
                    @if ($estimate['provisional'])
                        <p class="billing-note mt-2 mb-2">
                        This estimate is not final: some charges cannot be priced yet, so the invoice you receive may
                        differ. It is shown so you can plan, not so you can reconcile against it.
                        </p>
                    @else
                        <p class="text-muted mt-2 mb-2">Based on today&rsquo;s plan, Trade Units and pending charges. Nothing here has been invoiced or charged.</p>
                    @endif
                    @if ($estimate['lines'] !== [])
                        @if ($estimate['memo'] !== [])
                            <p class="mb-2">
                                @foreach ($estimate['memo'] as $item)
                                    <span class="billing-capacity">{{ $item['label'] }}{{ ($item['count'] ?? null) !== null ? ' × ' . $item['count'] : '' }}</span>
                                @endforeach
                            </p>
                        @endif
                        <div class="table-responsive billing-table-scroll" role="region" aria-label="Estimated next invoice lines" tabindex="0">
                            <table class="table billing-table">
                                <thead>
                                    <tr>
                                        <th scope="col">Charge</th>
                                        <th scope="col" class="billing-currency">Before VAT</th>
                                        <th scope="col" class="billing-currency">VAT</th>
                                        <th scope="col" class="billing-currency">Total</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($estimate['lines'] as $line)
                                        <tr>
                                            <td>
                                                <div>{{ $line['description'] }}</div>
                                                @if ($line['basis'] !== '')<div class="billing-detail">{{ $line['basis'] }}</div>@endif
                                            </td>
                                            <td class="billing-currency">{{ $money($line['net_minor'], $estimate['currency']) }}</td>
                                            <td class="billing-currency">{{ $money($line['tax_minor'], $estimate['currency']) }}</td>
                                            <td class="billing-currency">{{ $money($line['gross_minor'], $estimate['currency']) }}</td>
                                        </tr>
                                    @endforeach
                                    @foreach ($estimate['payments'] as $payment)
                                        <tr>
                                            <td>
                                                <div>{{ $payment['description'] }}</div>
                                                <div class="billing-detail">Applied against the invoice</div>
                                            </td>
                                            <td class="billing-currency" colspan="3">{{ $money(-$payment['amount_minor'], $estimate['currency']) }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                    <dl class="billing-amounts">
                        <div><dt>Before discount</dt><dd>{{ $money($estimate['subtotal_minor'], $estimate['currency']) }}</dd></div>
                        @if ($estimate['discount_minor'] > 0)
                            <div><dt>Discount</dt><dd>{{ $money(-$estimate['discount_minor'], $estimate['currency']) }}</dd></div>
                        @endif
                        @if ($estimate['credit_minor'] > 0)
                            <div><dt>Account credit applied</dt><dd>{{ $money(-$estimate['credit_minor'], $estimate['currency']) }}</dd></div>
                        @endif
                        <div><dt>VAT</dt><dd>{{ $money($estimate['tax_minor'], $estimate['currency']) }}</dd></div>
                        <div class="billing-net"><dt>Expected amount due</dt><dd>{{ $money($estimate['due_minor'], $estimate['currency']) }}</dd></div>
                    </dl>
                @else
                    <p class="billing-note mt-2 mb-0">We cannot estimate your next invoice yet. Your billing history below still shows every invoice raised so far.</p>
                @endif
                <p class="mb-0 mt-2">
                    <a class="billing-invoice-action mr-50" href="{{ route('vender.commercial.statement.index') }}">Full statement</a>
                    <a class="billing-invoice-action mr-50" href="{{ route('vender.commercial.credit-notes') }}">Credit notes</a>
                    <a class="billing-invoice-action mr-50" href="{{ route('vender.commercial.debit-notes') }}">Debit notes</a>
                    <a class="billing-invoice-action" href="{{ route('vender.commercial.refunds') }}">Refunds</a>
                </p>
            </div>
        </section>
    @endif
    @if ($plan)
        <section class="card mb-2">
            <div class="card-body">
                <h4 class="billing-section-title">Included products and features</h4>
                @foreach ($plan->products->where('active', true) as $product)
                    <p class="billing-product mb-0"><strong>{{ $product->name }}</strong> <span class="text-muted">{{ $product->features->where('active', true)->pluck('name')->join(', ') }}</span></p>
                @endforeach
                <p class="billing-capacity mt-1 mb-0">Included Trade Units: <strong>{{ $subscription?->included_trade_units ?? $plan->included_trade_units }}</strong></p>
            </div>
        </section>
    @endif
    @if ($capacity)
        <section class="card mb-2" aria-labelledby="trade-unit-capacity-title">
            <div class="card-body">
                <h4 class="billing-section-title" id="trade-unit-capacity-title">Trade Unit capacity</h4>
                <dl class="billing-metrics">
                    <div class="billing-metric"><dt>Active Trade Units</dt><dd>{{ $capacity['active'] }}</dd></div>
                    <div class="billing-metric"><dt>Inactive Trade Units</dt><dd>{{ $capacity['inactive'] }}</dd></div>
                    <div class="billing-metric"><dt>Included in plan</dt><dd>{{ $capacity['included'] }}</dd></div>
                    <div class="billing-metric"><dt>Peak billed capacity</dt><dd>{{ $capacity['peak'] ?? 'Not reconciled' }}</dd></div>
                    <div class="billing-metric"><dt>Reusable capacity</dt><dd>{{ $capacity['available'] ?? 'Not reconciled' }}</dd></div>
                    <div class="billing-metric"><dt>Additional unit per month</dt><dd>{{ $capacity['unit_price_minor'] === null ? 'Unconfigured' : $money($capacity['unit_price_minor'], $subscription->currency) }}</dd></div>
                    <div class="billing-metric"><dt>Projected next monthly amount</dt><dd>{{ $capacity['projected_renewal_minor'] === null ? 'Not available' : $money($capacity['projected_renewal_minor'], $subscription->currency) }}</dd></div>
                    @if (($pendingHubFees->fee_count ?? 0) > 0)
                        <div class="billing-metric"><dt>Hub booking fees to invoice</dt><dd>{{ $money($pendingHubFees->net_minor, $subscription->currency) }} <span class="text-muted">({{ $pendingHubFees->fee_count }} {{ \Illuminate\Support\Str::plural('booking', $pendingHubFees->fee_count) }}, added to the next invoice)</span></dd></div>
                    @endif
                </dl>
                @if ($capacity['peak'] !== null)
                    <label for="capacity-used" class="mt-1">Active Trade Units against billed capacity</label>
                    <progress id="capacity-used" class="w-100" value="{{ min($capacity['active'], $capacity['peak']) }}" max="{{ max(1, $capacity['peak']) }}"></progress>
                @endif
                <p class="text-muted mt-1 mb-0">The projection is based on today’s active units. Check Billing history for invoiced amounts.</p>
            </div>
        </section>
    @endif
    @if ($scheduledCollection ?? false)
        @php($monthlyDayLabel = fn ($day) => \Illuminate\Support\Carbon::create(2026, 1, $day)->format('jS') . ' of every month')
        <section class="card billing-payment-day" aria-labelledby="monthly-payment-day-title">
            <div class="card-body">
                <div class="payment-day-summary">
                    <h4 class="billing-section-title" id="monthly-payment-day-title">Payment date</h4>
                    @if ($collectionDay !== null)<span class="billing-pill billing-pill--success">Saved</span>@endif
                </div>
                @if ($subscription->current_period_start)
                    <p class="mb-1 text-muted">
                        Current billing date: <strong>{{ \Carbon\CarbonImmutable::parse($subscription->current_period_start, 'UTC')->setTimezone('Europe/London')->format('j M Y') }}</strong>
                    </p>
                @endif
                @if ($paymentDayOptions)
                    <p class="mb-1 text-muted">Next invoice date: <strong>{{ reset($paymentDayOptions) }}</strong></p>
                @endif
                <p class="mb-1 text-muted">Your billing date stays the same. This setting only controls when we charge your saved card.</p>
                @if ($collectionDay !== null)
                    <p class="mb-1"><strong>{{ (int) $collectionDay === 0 ? 'On my billing date' : $monthlyDayLabel($collectionDay) }}</strong></p>
                    <p class="mb-0 text-muted">Contact Motonos admin to change your payment date.</p>
                @elseif ($paymentDayOptions)
                    <p id="payment-day-window">Choose a recurring date within 10 calendar days of your invoice date, including the day it’s issued. Contact Motonos admin to make changes after saving.</p>
                    <form class="payment-day-form" method="POST" action="{{ route('vender.commercial.billing.collection-day') }}">
                        @csrf
                        <div>
                            <label for="collection_day">Preferred card charge date</label>
                            <select class="form-control" id="collection_day" name="collection_day" aria-describedby="payment-day-window" required>
                                <option value="">Select a date</option>
                                <option value="0" @selected((string) old('collection_day', '') === '0')>On my billing date</option>
                                @foreach (array_keys($paymentDayOptions) as $day)
                                    <option value="{{ $day }}" @selected((int) old('collection_day') === $day)>{{ $monthlyDayLabel($day) }}</option>
                                @endforeach
                            </select>
                            @error('collection_day')<p class="text-danger mb-0">{{ $message }}</p>@enderror
                        </div>
                        <label class="payment-day-consent">
                            <input type="checkbox" name="authorize_collection" value="1" required>
                            <span>I authorize Motonos to charge my saved billing card for future renewal invoices on this schedule.</span>
                        </label>
                        @error('authorize_collection')<p class="text-danger mb-0">{{ $message }}</p>@enderror
                        <button type="submit" class="btn btn-primary">Save payment date</button>
                    </form>
                @else
                    <p class="mb-0 text-muted">Your payment window will be available once Stripe confirms your next billing date.</p>
                @endif
            </div>
        </section>
    @endif
    @if ($subscription)
        <section class="card">
            <div class="card-body">
                <div class="payment-day-summary">
                    <h4 class="billing-section-title">Billing history</h4>
                    @if ($scheduledCollection ?? false)
                        <form method="POST" action="{{ route('vender.commercial.billing.test-renewal') }}" class="mb-1">
                            @csrf
                            <button type="submit" class="btn btn-outline-primary" aria-describedby="test-renewal-help">Create upcoming invoice</button>
                        </form>
                    @endif
                </div>
                @if ($scheduledCollection ?? false)
                    <p id="test-renewal-help" class="text-muted">Test mode only. Generates a renewal for a Stripe test-clock subscription, or previews the next invoice for other subscriptions.</p>
                    @if ($preview = session('test_invoice_preview'))
                        <aside class="alert alert-info" aria-label="Upcoming invoice preview">
                            <h5>Upcoming invoice preview</h5>
                            <div>Billing interval: {{ $preview['billing_interval'] === 'day' ? 'Daily' : 'Monthly' }}</div>
                            <div>Expected invoice date: {{ $preview['issue_date'] }}</div>
                            <div>Scheduled payment: {{ $preview['collection_date'] ? $preview['collection_date'] . ' UK time' : 'Payment date not scheduled' }}</div>
                            @if (($preview['additional_trade_units'] ?? 0) > 0)
                                <div>Plan: {{ $money($preview['base_amount_minor'], $preview['currency']) }}</div>
                                <div>Additional Trade Units ({{ $preview['additional_trade_units'] }} &times; {{ $money($preview['trade_unit_price_minor'], $preview['currency']) }}): {{ $money($preview['trade_units_minor'], $preview['currency']) }}</div>
                            @endif
                            <div>Invoice total: {{ $money($preview['total_minor'], $preview['currency']) }}</div>
                            <div>Expected amount due: {{ $money($preview['amount_due_minor'], $preview['currency']) }}</div>
                            <div>No invoice or charge was created.</div>
                        </aside>
                    @endif
                @endif
                <div class="table-responsive billing-table-scroll" role="region" aria-label="Billing history invoices" tabindex="0">
                    <table class="table billing-table">
                        <thead><tr><th scope="col">Invoice</th><th scope="col">Status</th><th scope="col" class="billing-currency">Total</th><th scope="col" class="billing-currency">Outstanding</th><th scope="col">Actions</th></tr></thead>
                        <tbody>
                            @forelse ($invoices as $invoice)
                                <tr>
                                    <td>{{ $invoice->number ?: 'Pending number' }}</td>
                                    <td>
                                        <span class="billing-pill {{ $invoice->status === 'paid' ? 'billing-pill--success' : '' }}">{{ \Illuminate\Support\Str::headline($invoice->status) }}</span>
                                        @if ($invoice->status === 'open' && ($invoice->collection_status ?? null) === 'scheduled')
                                            <div>Automatic payment on {{ \Carbon\CarbonImmutable::parse($invoice->collect_at, 'UTC')->setTimezone('Europe/London')->format('j M Y') }}</div>
                                        @elseif ($invoice->status === 'open' && ($invoice->collection_status ?? null) === 'retrying')
                                            <div>Payment retry scheduled</div>
                                        @elseif ($invoice->status === 'open' && ($invoice->collection_status ?? null) === 'requires_action')
                                            <div>Action required: please confirm payment</div>
                                        @elseif ($invoice->status === 'open' && ($invoice->collection_status ?? null) === 'failed')
                                            <div>Payment failed &mdash; update your card to continue</div>
                                        @elseif ($invoice->status === 'open' && ($invoice->collection_status ?? null) === 'review')
                                            <div>Payment needs attention</div>
                                        @elseif ($invoice->status === 'open' && ($invoice->collection_status ?? null) === 'awaiting_date')
                                            <div>Awaiting payment date</div>
                                        @endif
                                    </td>
                                    <td class="billing-currency">{{ $money($invoice->total_minor, $invoice->currency) }}</td>
                                    <td class="billing-currency">{{ $money($invoice->remaining_minor, $invoice->currency) }}</td>
                                    <td>
                                        <a class="billing-invoice-action mr-50" href="{{ route('vender.commercial.invoice.show', $invoice->id) }}">View invoice</a>
                                        @if ($invoice->invoice_pdf)<a class="billing-invoice-action mr-50" href="{{ route('vender.commercial.invoice.pdf', $invoice->id) }}"><i class="ft-download" aria-hidden="true"></i> Download PDF</a>@endif
                                        @if ($invoice->remaining_minor > 0 && $invoice->status === 'open' && $invoice->hosted_invoice_url)
                                            <a class="billing-invoice-action" href="{{ $invoice->hosted_invoice_url }}" rel="noopener">Pay invoice</a>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="5">No invoices yet.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                {{ $invoices->links() }}
            </div>
        </section>
    @endif
            </div>
        </div>
    </div>
</div>
@endsection

@section('script')
<script>
    const checkoutForm = document.querySelector('[data-checkout-form]');
    if (checkoutForm) {
        const button = checkoutForm.querySelector('button');
        checkoutForm.addEventListener('submit', event => {
            if (button.disabled) {
                event.preventDefault();
                return;
            }
            button.disabled = true;
            button.textContent = 'Opening Stripe…';
        });
        window.addEventListener('pageshow', () => {
            button.disabled = false;
            button.textContent = 'Continue to secure payment';
        });
    }
</script>
@endsection
