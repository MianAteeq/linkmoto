@extends('vender::layouts.master')

@section('header')
<div class="content-header bg-white">
    <div class="row" style="border-bottom: 3px solid #949494;">
        <div class="col-12 bg-white headerbg" style="padding-left: 32px; padding-top: 13px;">
            <h3 class="h3">Payment setup</h3>
            <div class="breadcrumb-wrapper">
                <ol class="breadcrumb p-0 m-0 pb-2 bg-transparent">
                    <li class="breadcrumb-item"><a href="{{ route('vender.subscription.index') }}">Billing</a></li>
                    <li class="breadcrumb-item active" aria-current="page">Payment setup</li>
                </ol>
            </div>
        </div>
    </div>
</div>
@endsection

@section('content')
<style>
    .connect-setup { padding-bottom: 32px; color: #172438; }
    .connect-billing-label, .connect-tabs a { border: 2px solid #000; border-radius: 8px; background: #fff; color: #000; }
    .connect-billing-label { display: flex; align-items: center; gap: 8px; padding: 10px; margin: 0; font-size: 17px; font-weight: 600; }
    .connect-billing-label img { width: 22px; }
    .connect-tabs { display: flex; flex-wrap: wrap; gap: 12px; margin-bottom: 20px; }
    .connect-tabs a { flex: 1 1 115px; padding: 12px 8px; text-align: center; font-weight: 600; }
    .connect-tabs a:hover, .connect-tabs a[aria-current="page"] { color: #a43e00; border-color: #ff6900; }
    .connect-setup .connect-notice { padding: 12px 16px; margin-bottom: 20px; border-radius: 10px; background: #fff4e8; color: #78350f; }
    .connect-setup .connect-grid { display: grid; grid-template-columns: minmax(0, 2fr) minmax(0, 1fr); gap: 20px; align-items: start; }
    .connect-setup .connect-panel { background: #fff; border: 1px solid #e2e8f0; border-radius: 12px; padding: clamp(18px, 3vw, 28px); box-shadow: 0 6px 24px rgba(15, 23, 42, .05); }
    .connect-setup .connect-header { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 10px; margin-bottom: 20px; }
    .connect-setup h4 { margin: 0; font-size: 23px; font-weight: 600; color: inherit; }
    .connect-setup dl { margin: 0; }
    .connect-setup .connect-row { display: flex; justify-content: space-between; flex-wrap: wrap; gap: 4px 16px; padding: 12px 0; border-top: 1px solid #e9eef4; }
    .connect-setup dt { font-weight: 600; }
    .connect-setup dd { margin: 0; color: #475569; overflow-wrap: anywhere; min-width: 0; }
    .connect-setup .connect-status { padding: 4px 10px; border-radius: 20px; background: #eef2f6; color: #334155; font-size: 13px; font-weight: 600; }
    .connect-setup .connect-positive { color: #166534; }
    .connect-setup .connect-status.connect-positive { background-color: #eaf7ed; }
    .connect-setup .connect-note { margin: 16px 0 0; color: #475569; }
    .connect-setup .connect-actions { display: flex; flex-wrap: wrap; gap: 10px; border-top: 1px solid #e9eef4; margin-top: 12px; padding-top: 18px; }
    .connect-setup .connect-action { border: 1px solid #cbd5e1; border-radius: 9px; padding: 8px 16px; min-height: 44px; background: #fff; color: #172438; font: inherit; font-weight: 600; }
    .connect-setup .connect-action:hover { background: #f1f5f9; }
    .connect-setup .connect-primary { background: #111827; color: #fff; border-color: #111827; }
    .connect-setup .connect-primary:hover { background: #334155; }
    .connect-setup .connect-action:focus-visible { outline: 2px solid #9a3412; outline-offset: 3px; }
    .connect-setup .connect-fee { padding-top: 16px; margin-top: 16px; border-top: 1px solid #e9eef4; }
    .connect-setup .connect-fee dd { margin-top: 4px; }
    @media (max-width: 1050px) {
        .connect-setup .connect-grid { grid-template-columns: minmax(0, 1fr); }
    }
    @media (max-width: 480px) {
        .connect-setup .connect-actions form, .connect-setup .connect-action { width: 100%; }
    }
</style>

<div class="row">
    <aside class="col-lg-3 col-12 mb-2 align-self-start">
        <h4 class="connect-billing-label"><img src="{{ asset('wallet.png') }}" alt=""> Billing</h4>
    </aside>
    <div class="col-lg-9 col-12 connect-setup">
        <nav class="connect-tabs" aria-label="Billing">
            <a href="{{ route('vender.subscription.index') }}">Subscriptions</a>
            <a href="{{ route('vender.invoice.index') }}">Invoices</a>
            <a href="{{ route('vender.commercial.connect.show') }}" aria-current="page">Payment setup</a>
        </nav>
    @if (session('connect_error'))
        <p class="connect-notice" role="alert">{{ session('connect_error') }}</p>
    @endif
    @if (request()->boolean('resume'))
        <p class="connect-notice">Start a new link to continue your verification.</p>
    @endif
    <p class="connect-notice"><strong>Test mode.</strong> Customer checkout is unavailable through this page.</p>

    <div class="connect-grid">
        <section class="connect-panel" aria-labelledby="connect-status-heading">
            <div class="connect-header">
                <h4 id="connect-status-heading">Electronic payments add-on</h4>
                <span class="connect-status {{ $account?->onboarding_status === 'enabled' ? 'connect-positive' : '' }}">
                    {{ \Illuminate\Support\Str::headline($account?->onboarding_status ?? 'not_connected') }}
                </span>
            </div>
            <p class="connect-note">Electronic payments are optional. Eligible businesses can choose to set up this add-on with Stripe.</p>
            <dl>
                <div class="connect-row">
                    <dt>Card payments</dt>
                    <dd class="{{ $account?->charges_enabled ? 'connect-positive' : '' }}">{{ $account?->charges_enabled ? 'Enabled by Stripe' : 'Not enabled' }}</dd>
                </div>
                <div class="connect-row">
                    <dt>Bank payouts</dt>
                    <dd class="{{ $account?->payouts_enabled ? 'connect-positive' : '' }}">{{ $account?->payouts_enabled ? 'Enabled by Stripe' : 'Not enabled' }}</dd>
                </div>
                @if ($account?->stripe_account_id)
                    <div class="connect-row">
                        <dt>Connected account</dt>
                        <dd>{{ $account->stripe_account_id }}</dd>
                    </div>
                    <div class="connect-row">
                        <dt>Last checked</dt>
                        <dd>{{ $account->last_synced_at ?? 'Not checked yet' }}</dd>
                    </div>
                @endif
            </dl>

            @if ($account?->requirements_due)
                <p class="connect-note">Stripe needs additional information. Use Continue verification to review the outstanding requirements.</p>
            @endif
            @if ($eligibilityIssue)
                <p class="connect-note">{{ $eligibilityIssue }}</p>
            @elseif (!$enabled)
                <p class="connect-note">Stripe Connect setup is unavailable in this environment.</p>
            @endif
            @if ($enabled && (!$eligibilityIssue || $account?->stripe_account_id))
                <div class="connect-actions">
                    @unless ($eligibilityIssue)
                        <form method="POST" action="{{ route('vender.commercial.connect.onboard') }}">
                            @csrf
                            <button type="submit" class="connect-action {{ $account?->onboarding_status === 'enabled' ? '' : 'connect-primary' }}">{{ $account?->stripe_account_id ? 'Continue verification' : 'Set up electronic payments' }}</button>
                        </form>
                    @endunless
                    @if ($account?->stripe_account_id)
                        <form method="POST" action="{{ route('vender.commercial.connect.refresh') }}">
                            @csrf
                            <button type="submit" class="connect-action {{ $account->onboarding_status === 'enabled' || $eligibilityIssue ? 'connect-primary' : '' }}">Refresh status</button>
                        </form>
                    @endif
                </div>
            @endif
        </section>

        <section class="connect-panel" aria-labelledby="connect-fees-heading">
            <h4 id="connect-fees-heading">Payment fees</h4>
            <dl>
                <div class="connect-fee">
                    <dt>0.25% plus applicable VAT</dt>
                    <dd>Motonos platform fee on electronic payments.</dd>
                </div>
                <div class="connect-fee">
                    <dt>&pound;1 plus applicable VAT</dt>
                    <dd>Motonos booking fee on eligible Hub Connect bookings.</dd>
                </div>
            </dl>
            <p class="connect-note">Stripe charges your business separate processing fees.</p>
        </section>
    </div>
    </div>
</div>
@endsection
