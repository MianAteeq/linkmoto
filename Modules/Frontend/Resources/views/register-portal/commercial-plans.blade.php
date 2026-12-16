@extends('vender::layouts.master')

@section('header')
<div class="content-header bg-white plans-header">
    <div class="px-2 pt-2 pb-1">
        <h2>{{ $review ? 'Review plan change' : 'Subscription Plans' }}</h2>
        <p>{{ $review ? 'Check your plan and payment details before confirming.' : 'Choose the subscription that best fits your business.' }}</p>
        <nav aria-label="Breadcrumb">
            <ol class="breadcrumb bg-transparent p-0 pb-1">
                <li class="breadcrumb-item"><a href="{{ route('vender.commercial.billing') }}">Billing</a></li>
                <li class="breadcrumb-item"><a href="{{ route('vender.subscription.index') }}">Subscriptions</a></li>
                @if ($review)
                    <li class="breadcrumb-item"><a href="{{ route('vender.commercial.plans') }}">Change Plan</a></li>
                    <li class="breadcrumb-item active" aria-current="page">Review</li>
                @else
                    <li class="breadcrumb-item active" aria-current="page">Change Plan</li>
                @endif
            </ol>
        </nav>
    </div>
</div>
@endsection

@section('css_custom')
<style>
.content-wrapper:has(.plan-switch) { background: #f8fafc; }
.content-wrapper > .content-body:has(.plan-switch) { padding: clamp(16px, 2vw, 30px) !important; }
.plans-header { border-bottom: 1px solid #e2e8f0; }
.plans-header h2 { margin-bottom: 5px; color: #1e293b; font-size: clamp(25px, 2.5vw, 32px); font-weight: 650; letter-spacing: -.025em; }
.plans-header p, .plans-header .breadcrumb { color: #64748b; }
.plans-header .breadcrumb { font-size: 13px; }
.plans-header .breadcrumb a { color: #ff6600; }
.plan-switch { color: #1e293b; font-size: 15px; line-height: 1.5; }
.plan-switch .text-muted { color: #64748b !important; }
.plan-switch .switch-grid { display: grid; grid-template-columns: repeat(3,minmax(0,1fr)); gap: 20px; margin: 22px 0 28px; }
.plan-switch .switch-card {
    display: flex; flex-direction: column; min-width: 0; padding: 24px; border: 1px solid #e2e8f0;
    border-radius: 16px; background: #fff; box-shadow: 0 5px 16px rgba(30,41,59,.055);
    overflow-wrap: anywhere;
}
.plan-switch .switch-grid > .switch-card:hover { box-shadow: 0 8px 24px rgba(30,41,59,.09); }
.plan-switch .switch-card.current { border-color: #cbd5e1; background: #f1f5f9; }
.plan-switch .switch-card.selected { border-color: #ff6600; background: #fff7ed; }
.plan-switch .switch-card h3 { color: #1e293b; font-size: 23px; font-weight: 650; letter-spacing: -.025em; margin: 0 0 8px; }
.plan-switch .switch-price { font-size: 30px; font-weight: 700; letter-spacing: -.04em; font-variant-numeric: tabular-nums; }
.plan-switch .switch-card-price { margin: 4px 0 14px; }
.plan-switch .switch-plan-description { margin: 0 0 10px; }
.plan-switch .switch-inclusions { border-top: 1px solid #e2e8f0; padding-top: 12px; margin-top: 4px; }
.plan-switch .switch-inclusions h4 { font-size: 14px; font-weight: 650; margin: 0 0 7px; }
.plan-switch .switch-list { list-style: none; padding: 0; margin: 0 0 12px; }
.plan-switch .switch-list li { display: flex; align-items: baseline; gap: 8px; margin-bottom: 5px; }
.plan-switch .switch-list i { color: #166534; }
.plan-switch details summary { cursor: pointer; color: #ff6600; font-weight: 600; }
.plan-switch .switch-summary { display: grid; grid-template-columns: repeat(2,minmax(0,1fr)); gap: 20px; margin: 24px 0; scroll-margin-top: 90px; }
.plan-switch .switch-action { margin-top: auto; padding-top: 18px; }
.plan-switch .switch-btn { display: inline-flex; align-items: center; justify-content: center; min-height: 44px; padding: 9px 15px; border-radius: 10px; font-weight: 650; white-space: normal; }
.plan-switch .switch-btn.btn-block { display: flex; }
.plan-switch .switch-back { min-height: 38px; font-size: 14px; }
.plan-switch .switch-btn-primary { border-color: #ff6600; background: #ff6600; color: #fff; }
.plan-switch .switch-btn-primary:hover { background: #e65c00; border-color: #e65c00; color: #fff; }
.plan-switch .switch-state { display: inline-block; color: #334155; background: #e2e8f0; border-radius: 999px; padding: 4px 9px; font-size: 13px; font-weight: 650; }
.plan-switch .switch-state.selected { color: #ff6600; background: #fff7ed; }
.plan-switch .switch-order { margin: 8px 0 12px; }
.plan-switch .switch-order-row { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: baseline; gap: 4px 14px; padding: 9px 0; border-bottom: 1px solid #e2e8f0; }
.plan-switch .switch-order dt { color: #64748b; font-size: 14px; font-weight: 600; }
.plan-switch .switch-order dd { margin: 0; font-weight: 650; }
.plan-switch .switch-order .switch-price { font-size: 24px; }
.plan-switch .switch-order .switch-due { padding: 12px; border: 0; border-radius: 9px; margin: 8px 0; background: #fff7ed; }
.plan-switch .switch-saved-card { padding: 14px 16px; background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 10px; margin: 8px 0 14px; }
.plan-switch .switch-saved-card strong { font-size: 17px; }
.plan-switch .switch-saved-card p:last-child { margin-bottom: 0; }
.plan-switch :focus-visible, .plans-header a:focus-visible { outline: 2px solid #ff6600; outline-offset: 3px; }
@media(min-width: 1700px) { .plan-switch .switch-grid { grid-template-columns: repeat(4,minmax(0,1fr)); } }
@media(max-width: 1199px) { .plan-switch .switch-grid { grid-template-columns: repeat(2,minmax(0,1fr)); } }
@media(max-width: 767px) { .plan-switch .switch-grid, .plan-switch .switch-summary { grid-template-columns: minmax(0,1fr); gap: 14px; } .plan-switch .switch-card { padding: 18px; } }
</style>
@endsection

@section('content')
@php
    $money = static function ($minor) {
        $minor = (int) $minor;
        return ($minor < 0 ? '−' : '') . '£' . sprintf('%d.%02d', intdiv(abs($minor), 100), abs($minor) % 100);
    };
    $canConfirm = $quote && (!$cardLookupFailed && ($quote['adjustment_minor'] <= 0 || $card));
@endphp
<div class="plan-switch">
    <a class="btn btn-outline-secondary switch-btn switch-back" href="{{ route($review ? 'vender.commercial.plans' : 'vender.commercial.billing') }}">{{ $review ? 'Back to plans' : 'Back to Billing' }}</a>
    @if ($subscription && (int) session('plan_change_completed') === $subscription->plan_id)
        <div class="alert alert-success mt-2" role="status">
            <strong>Subscription updated successfully.</strong>
            {{ $currentPlan?->name }} · {{ $money($subscription->base_price_snapshot) }} / month ·
            Payment: {{ \Illuminate\Support\Str::headline($subscription->payment_status) }}
            @if ($subscription->current_period_end)
                · Next billing date: {{ \Illuminate\Support\Carbon::parse($subscription->current_period_end)->format('d M Y') }}
            @endif
        </div>
    @endif
    @error('plan_id')<div class="alert alert-danger mt-2" role="alert">{{ $message }}</div>@enderror
    @error('checkout')<div class="alert alert-danger mt-2" role="alert">{{ $message }}</div>@enderror
    @if (session('plan_card_saved'))
        <div class="alert alert-success mt-2" role="status">Card saved. Review and confirm your plan change when ready.</div>
    @endif
    @if (!$subscription)
        <div class="alert alert-info mt-2" role="status">Choose a commercial plan below to switch and complete your payment setup via Stripe.</div>
    @elseif (!$canChange)
        <div class="alert alert-info mt-2" role="status">A plan change is unavailable while a switch, cancellation, or billing issue is pending. Check Billing for details.</div>
    @endif
    @unless ($review)
    <div class="switch-grid">
        @foreach ($plans as $plan)
            @php
                $isCurrent = $subscription && $currentPlan && $plan->id === $currentPlan->id;
                $isSelected = $quote && (int) $quote['plan_id'] === $plan->id;
                $price = $prices[$plan->id];
                $canStartPaid = $isCurrent && $subscription->stripe_status === 'trialing' && (int) $plan->free_period_months === 0;
                $visibleProducts = $plan->products->where('active', true);
                $features = $visibleProducts->flatMap(fn ($product) => $product->features->where('active', true))->unique('id');
            @endphp
            <article class="switch-card {{ $isCurrent ? 'current' : '' }} {{ $isSelected ? 'selected' : '' }}">
                <div class="mb-1">
                    <h3>{{ $plan->name }}</h3>
                    @if ($isCurrent)<span class="switch-state">Current plan</span>@endif
                    @if ($isSelected)<span class="switch-state selected">Selected plan</span>@endif
                </div>
                @if ($plan->description)<p class="text-muted switch-plan-description">{{ $plan->description }}</p>@endif
                @if ($isCurrent || $price)
                    <p class="switch-card-price"><strong class="switch-price">{{ $money($isCurrent ? $subscription->base_price_snapshot : $price->amount_minor) }}</strong> <span class="text-muted">/ month</span></p>
                @else
                    <p class="text-muted">Price unavailable</p>
                @endif
                <p class="mb-1">Included Trade Units: <strong>{{ $isCurrent ? $subscription->included_trade_units ?? $plan->included_trade_units : $plan->included_trade_units }}</strong></p>
                <div class="switch-inclusions">
                    @if ($visibleProducts->isNotEmpty())
                        <h4>Included products</h4>
                        <ul class="switch-list">
                            @foreach ($visibleProducts as $product)<li><i class="ft-check" aria-hidden="true"></i>{{ $product->name }}</li>@endforeach
                        </ul>
                    @endif
                    @if ($features->isNotEmpty())
                        <h4>Included features</h4>
                        <ul class="switch-list">
                            @foreach ($features->take(3) as $feature)<li><i class="ft-check" aria-hidden="true"></i>{{ $feature->name }}</li>@endforeach
                        </ul>
                        @if ($features->count() > 3)
                            <details><summary>Show {{ $features->count() - 3 }} more features</summary>
                                <ul class="switch-list mt-50 mb-0">
                                    @foreach ($features->slice(3) as $feature)<li><i class="ft-check" aria-hidden="true"></i>{{ $feature->name }}</li>@endforeach
                                </ul>
                            </details>
                        @endif
                    @endif
                </div>
                <div class="switch-action">
                    @if (!$subscription && $price?->stripe_price_id)
                        <form method="POST" action="{{ route('vender.commercial.checkout') }}">
                            @csrf
                            <input type="hidden" name="plan_id" value="{{ $plan->id }}">
                            <button class="btn btn-block switch-btn switch-btn-primary" type="submit">Select plan</button>
                        </form>
                    @elseif ($canChange && $price?->stripe_price_id && (!$isCurrent || $canStartPaid))
                        <form method="POST" action="{{ route('vender.commercial.change-plan') }}">
                            @csrf
                            <input type="hidden" name="plan_id" value="{{ $plan->id }}">
                            <button class="btn btn-block switch-btn switch-btn-primary" type="submit">{{ $canStartPaid ? 'Review paid activation' : 'Select plan' }}</button>
                        </form>
                    @elseif ($isCurrent)
                        <a class="btn btn-outline-secondary btn-block switch-btn" href="{{ route('vender.commercial.billing') }}">View subscription details</a>
                    @else
                        <span class="text-muted">Unavailable to switch</span>
                    @endif
                </div>
            </article>
        @endforeach
    </div>
    @endunless

    @if ($review && $quote && $canChange)
        <div class="switch-summary" id="plan-change-summary">
            <section class="switch-card" aria-labelledby="order-title">
                <h3 id="order-title">Plan change summary</h3>
                <dl class="switch-order">
                    <div class="switch-order-row"><dt>Current plan</dt><dd>{{ $currentPlan->name }}</dd></div>
                    <div class="switch-order-row"><dt>Current monthly price</dt><dd>{{ $money($subscription->base_price_snapshot) }}</dd></div>
                    <div class="switch-order-row"><dt>Selected plan</dt><dd>{{ $quote['name'] }}</dd></div>
                    <div class="switch-order-row"><dt>New monthly price</dt><dd><strong class="switch-price">{{ $money($quote['monthly_minor']) }}</strong></dd></div>
                    @if ($quote['adjustment_minor'] < 0)
                        <div class="switch-order-row"><dt>Estimated billing credit</dt><dd>{{ $money(abs($quote['adjustment_minor'])) }}</dd></div>
                    @endif
                    <div class="switch-order-row switch-due"><dt>Estimated amount due now</dt><dd><strong>{{ $money(max(0, $quote['adjustment_minor'])) }}</strong></dd></div>
                    @unless (!empty($quote['ends_trial']))
                        @if ($quote['period_end'])
                            <div class="switch-order-row"><dt>Next billing date</dt><dd>{{ \Illuminate\Support\Carbon::createFromTimestampUTC($quote['period_end'])->format('d M Y') }}</dd></div>
                        @endif
                    @endunless
                </dl>
                @if (!empty($quote['ends_trial']))
                    <p class="text-muted mb-0">This plan has no trial. Monthly billing starts after Stripe confirms payment.</p>
                @elseif ($quote['status'] === 'trialing')
                    <p class="text-muted mb-0">The current trial end date stays the same.</p>
                @else
                    <p class="text-muted mb-0">Stripe estimates the adjustment for the rest of the current billing period.</p>
                @endif
            </section>
            <section class="switch-card" aria-labelledby="payment-title">
                <h3 id="payment-title">Payment method</h3>
                @if ($card)
                    <div class="switch-saved-card">
                        <p class="mb-50"><strong>{{ ucfirst($card['brand']) }} •••• {{ $card['last4'] }}</strong></p>
                        <p class="text-muted">Expires {{ $card['expiry'] }}</p>
                    </div>
                @elseif ($cardLookupFailed)
                    <p role="alert">We couldn’t check your card. Refresh to retry.</p>
                @elseif ($quote['adjustment_minor'] > 0)
                    <p>Add a card before confirming this plan change.</p>
                @else
                    <p>No payment is due to confirm this change.</p>
                @endif
                @if ($canEmbedCard)
                    <details id="plan-card-editor" class="mb-1" @unless ($card) open @endunless>
                        <summary>{{ $card ? 'Change payment method' : 'Add a card securely' }}</summary>
                        <form id="plan-card-form" class="mt-1" method="POST" action="{{ route('vender.commercial.plans.card') }}">
                            @csrf
                            <p class="text-muted">Stripe verifies the card and saves it as your subscription’s payment method. Saving a card does not confirm the plan change.</p>
                            <div id="plan-card-element"></div>
                            <p id="plan-card-status" class="mt-1" role="status"></p>
                            <button type="submit" class="btn switch-btn switch-btn-primary" disabled>Verify and save card</button>
                        </form>
                    </details>
                @elseif ($canManageCard && !$cardLookupFailed)
                    <form method="POST" action="{{ route('vender.commercial.portal') }}" class="mb-1">
                        @csrf
                        <input type="hidden" name="return_to" value="plans">
                        <button type="submit" class="btn btn-outline-secondary switch-btn">{{ $card ? 'Change payment method' : 'Add a card securely' }}</button>
                    </form>
                @elseif (!$card && $quote['adjustment_minor'] > 0 && !$cardLookupFailed)
                    <p class="text-muted">Contact Motonos for help adding a payment method.</p>
                @endif
                @if ($canConfirm)
                    <form method="POST" action="{{ route('vender.commercial.change-plan.confirm') }}" class="switch-action">
                        @csrf
                        <input type="hidden" name="quote" value="{{ $quote['ref'] }}">
                        <button class="btn btn-block switch-btn switch-btn-primary" type="submit">Confirm plan change</button>
                    </form>
                @endif
            </section>
        </div>
    @endif
</div>
@endsection

@section('script')
@if ($canEmbedCard)
<script src="https://js.stripe.com/v3/"></script>
<script>
(() => {
    const editor = document.getElementById('plan-card-editor');
    if (!editor) return;
    const form = document.getElementById('plan-card-form');
    const status = document.getElementById('plan-card-status');
    const button = form.querySelector('button');
    const returnUrl = {{ \Illuminate\Support\Js::from(route('vender.commercial.plans.card.return')) }};
    let stripe, elements, loading = false;
    async function mount() {
        if (!editor.open || elements || loading) return;
        loading = true;
        status.textContent = 'Loading secure card form…';
        try {
            stripe = Stripe({{ \Illuminate\Support\Js::from(config('commercial_billing.key')) }});
            const response = await fetch(form.action, {
                method: 'POST', body: new FormData(form), headers: {Accept: 'application/json'},
            });
            if (!response.ok) throw new Error('Card setup unavailable');
            const {client_secret: clientSecret} = await response.json();
            elements = stripe.elements({clientSecret});
            const card = elements.create('payment');
            card.on('ready', () => { button.disabled = false; status.textContent = ''; });
            card.on('loaderror', () => { status.textContent = 'The card form could not load. Refresh to retry.'; });
            card.mount('#plan-card-element');
        } catch {
            status.textContent = 'The card form could not load. Refresh to retry.';
        } finally {
            loading = false;
        }
    }
    editor.addEventListener('toggle', mount);
    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (!elements || button.disabled) return;
        button.disabled = true;
        status.textContent = 'Verifying card…';
        try {
            const {error, setupIntent} = await stripe.confirmSetup({
                elements, confirmParams: {return_url: returnUrl}, redirect: 'if_required',
            });
            if (setupIntent?.status === 'succeeded' && !error) {
                const destination = new URL(returnUrl);
                destination.searchParams.set('setup_intent', setupIntent.id);
                window.location.assign(destination);
                return;
            }
            status.textContent = error?.message || 'Verification did not complete. Please try again.';
        } catch {
            status.textContent = 'Verification did not complete. Please try again.';
        }
        button.disabled = false;
    });
    mount();
})();
</script>
@endif
@endsection
