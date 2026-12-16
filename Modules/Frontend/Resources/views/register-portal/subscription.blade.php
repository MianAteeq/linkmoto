@extends('frontend::new-layouts.master')

@section('css')
    <link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet" />
    <style>
        .select2-container {
            box-sizing: border-box;
            display: inline-block;
            margin: 0;
            position: relative;
            vertical-align: middle;
            /* Updated to 100% for mobile responsiveness */
            width: 100% !important;
        }

        .select2-container--default .select2-selection--single {
            background-color: #fff;
            border: 2px solid black;
            border-radius: 6px;
            border-color: black !important;
        }

        hr {
            margin-top: 0rem;
            margin-bottom: 0rem;
            border: 0;

        }

        /* Flexbox helper to push footer to bottom naturally */
        .flex-column-container {
            display: flex;
            flex-direction: column;
            min-height: 100%;
        }

        .select2-container {
            box-sizing: border-box;
            display: inline-block;
            margin: 0;
            position: relative;
            vertical-align: middle;
            width: 60% !important;
        }

        select {
            padding-right: 30px;
            /* space for arrow */
        }

        .custom-select {
            appearance: none;
            -webkit-appearance: none;
            -moz-appearance: none;

            padding: 8px 40px 8px 12px;

            background: url("data:image/svg+xml;utf8,<svg fill='black' height='20' viewBox='0 0 24 24' width='20' xmlns='http://www.w3.org/2000/svg'><path d='M7 10l5 5 5-5z'/></svg>") no-repeat right 12px center;

            background-size: 14px;
        }

        /* ============ Premium visual layer (structure unchanged) ============ */
        .sub-redesign {
            --ink: #0f172a;
            --muted: #64748b;
            --line: #e2e8f0;
            --line-strong: #cbd5e1;
            --surface: #f8fafc;
            --green: #111111;
            --green-deep: #000000;
            --green-tint: #f8fafc;
            --radius-lg: 16px;
            --radius-md: 12px;
            --radius-sm: 10px;
            --shadow-sm: none;
            --shadow-md: none;
            color: var(--ink);
            box-sizing: border-box;
        }
        .sub-redesign *, .sub-redesign *::before, .sub-redesign *::after { box-sizing: border-box; }

        /* CONTENTS sidebar divider (master layout, this page only) */
        .main-menu { border-right: 1.5px solid #111111; box-shadow: none !important; }

        .sub-redesign .page-head { border-bottom: 1.5px solid #111111 !important; }
        .sub-redesign .page-title {
            font-size: 20px; font-weight: 700; letter-spacing: -.015em;
            color: #111111; margin-bottom: 12px;
        }
        .sub-redesign .page-title .badge {
            border-radius: 999px; padding: .45em .95em; font-size: 12px; font-weight: 600;
        }
        .sub-redesign .page-title .badge-info { background-color: #1976d2; color: #fff; }

        .sub-redesign .side-card {
            border: 1px solid #111111; border-radius: 8px;
            background: #fff; box-shadow: var(--shadow-sm);
        }
        .sub-redesign .side-title {
            margin: 0; padding: 14px 16px; font-size: 16px; font-weight: 700;
            color: #111111; display: flex; align-items: center;
        }

        .sub-redesign .sub-form {
            border: 2px solid #111111; border-radius: 8px;
            overflow: hidden; background: #fff; box-shadow: none;
        }
        .sub-redesign .link-body { padding: 24px !important; }
        .sub-redesign .sub-form legend {
            font-size: 17px; font-weight: 700; letter-spacing: -.01em;
            color: var(--ink); margin-bottom: 4px;
        }
        .sub-redesign .sub-form fieldset > p.text-muted { font-size: 14px; color: var(--muted); margin-bottom: 18px; }

        .sub-redesign .alert {
            border: 1px solid transparent; border-radius: 8px;
            font-size: 14px; line-height: 1.55; padding: 14px 18px;
        }
        .sub-redesign .alert strong { font-weight: 700; }
        .sub-redesign .alert-info {
            background-color: #f8fafc !important; border-color: #cbd5e1 !important; color: #0f172a !important;
        }
        .sub-redesign .alert-info strong,
        .sub-redesign .alert-info a { color: #0f172a !important; }
        .sub-redesign .alert-success {
            background-color: #f8fafc !important; border-color: #111111 !important; color: #0f172a !important;
        }
        .sub-redesign .alert-success strong,
        .sub-redesign .alert-success a { color: #0f172a !important; }

        .sub-redesign .subscription-choice {
            border: 1px solid #d7dbe0; border-radius: var(--radius-md);
            padding: 18px; background: #fff;
            transition: border-color .15s ease, background-color .15s ease;
            cursor: pointer;
        }
        .sub-redesign .subscription-choice:hover { border-color: #111111; }
        .sub-redesign .subscription-choice.selected {
            border: 1.5px solid var(--green); background: var(--green-tint);
        }
        .sub-redesign .subscription-choice > label { margin-bottom: 10px; }
        .sub-redesign .subscription-choice > label strong { font-size: 16px; font-weight: 700; letter-spacing: -.01em; }
        .sub-redesign .subscription-choice input[type="radio"] {
            accent-color: var(--green); width: 18px; height: 18px; cursor: pointer; margin: 0;
        }
        .sub-redesign .subscription-choice .mb-50 { margin-bottom: 6px !important; }
        .sub-redesign .plan-desc { font-size: 13.5px; color: var(--muted); margin: 2px 0 12px; line-height: 1.55; }
        .sub-redesign .plan-price-row {
            margin-bottom: 12px !important; padding-bottom: 12px;
            border-bottom: 1px solid var(--line);
        }
        .sub-redesign .plan-price { font-size: 22px; font-weight: 800; letter-spacing: -.02em; color: var(--ink); font-variant-numeric: tabular-nums; }
        .sub-redesign .plan-price-note { font-size: 12.5px; font-weight: 500; color: var(--muted); }
        .sub-redesign .plan-row-label { display: block; font-size: 11.5px; font-weight: 700; text-transform: uppercase; letter-spacing: .04em; color: var(--muted); margin-bottom: 2px; }
        .sub-redesign .plan-discount-row { margin-top: 4px !important; }
        .sub-redesign .plan-discount-row .plan-row-label { color: var(--green-deep); }
        .sub-redesign .plan-was { font-size: 13.5px; color: var(--muted); text-decoration: line-through; margin-right: 8px; }
        .sub-redesign .plan-after { font-size: 16px; font-weight: 800; color: var(--green); letter-spacing: -.01em; font-variant-numeric: tabular-nums; }
        .sub-redesign .f50-badge {
            display: inline-block; margin-left: 6px; padding: 2px 7px; border-radius: 999px;
            background: var(--green); color: #fff; font-size: 10px; font-weight: 800;
            letter-spacing: .06em; text-transform: uppercase; vertical-align: middle; white-space: nowrap;
        }
        .sub-redesign .plan-meta { font-size: 13.5px; color: #334155; line-height: 1.5; }
        .sub-redesign .plan-meta::before {
            content: '\2713'; color: var(--green); font-weight: 700; margin-right: 8px;
        }
        .sub-redesign .plan-products { font-size: 13px; color: var(--muted); margin-top: 10px !important; line-height: 1.55; }
        .sub-redesign .plan-features summary:focus-visible,
        .sub-redesign .subscription-choice input:focus-visible,
        .sub-redesign .footers .btn:focus-visible {
            outline: 2px solid var(--green); outline-offset: 2px;
        }
        .sub-redesign .plan-features {
            margin-top: 10px; padding-top: 10px; border-top: 1px solid var(--line);
        }
        .sub-redesign .plan-features summary {
            font-size: 13.5px; font-weight: 700; color: var(--green);
            cursor: pointer; text-decoration: underline;
        }
        .sub-redesign .plan-features summary:hover { color: var(--green-deep); }
        .sub-redesign .plan-features ul { padding-left: 6px; margin: 8px 0 0; font-size: 13px; color: #334155; list-style: none; }
        .sub-redesign .plan-features li { margin-bottom: 3px; }
        .sub-redesign .plan-features li::before {
            content: '\2713'; color: var(--green); font-weight: 700; margin-right: 8px;
        }

        /* Selected-plan summary: light card, right-aligned values, tinted F50 panel, gray billing band */
        .sub-redesign .selected-plan {
            border: 1px solid #e3e7ec; border-radius: 12px; overflow: hidden;
            background: #fff; padding: 0 !important; margin-top: 18px !important;
        }
        .sub-redesign .selected-plan h5 {
            font-size: 11.5px; font-weight: 700; text-transform: uppercase;
            letter-spacing: .09em; color: var(--green);
            margin: 0; padding: 15px 20px 13px; border-bottom: 1px solid #eef1f5;
        }
        .sub-redesign #plan-selection-empty { padding: 16px 20px; font-size: 13.5px; color: var(--muted); }
        .sub-redesign .sp-rows { display: grid; gap: 0; margin-bottom: 0; }
        .sub-redesign .sp-row {
            display: grid; grid-template-columns: 1fr auto; gap: 16px; align-items: baseline;
            padding: 13px 20px; border-bottom: 1px solid #eef1f5;
        }
        .sub-redesign .sp-row:last-child { border-bottom: 0; }
        .sub-redesign .sp-row dt { font-weight: 700; color: #1f2937; font-size: 14px; margin: 0; }
        .sub-redesign .sp-row dd {
            margin: 0; font-size: 14px; color: #111111; font-weight: 700; text-align: right;
            min-width: 0; overflow-wrap: anywhere;
        }
        .sub-redesign .sp-row dd.sp-name { font-size: 15px; font-weight: 700; color: #111111; letter-spacing: -.01em; }
        .sub-redesign .sp-row dd.sp-amount {
            font-size: 16px; font-weight: 800; color: #111111; letter-spacing: -.02em;
            font-variant-numeric: tabular-nums;
        }
        .sub-redesign .sp-note { display: block; font-size: 12px; font-weight: 500; color: var(--muted); margin-top: 3px; }
        /* Founding 50 row: tinted inset panel replacing the row separators */
        .sub-redesign .sp-row-f50 {
            background: var(--green-tint); border-bottom: 0; border-radius: 10px;
            padding: 13px 16px; margin: 12px 16px;
        }
        .sub-redesign .sp-row-f50 dt { color: var(--green-deep); font-weight: 700; }
        .sub-redesign .sp-row-f50 dd {
            color: var(--green-deep); font-weight: 800; font-size: 16px;
            letter-spacing: -.01em; font-variant-numeric: tabular-nums;
        }
        .sub-redesign .sp-row-f50 .sp-note { color: var(--muted); font-weight: 600; }
        /* Billing group: full-bleed gray band closing with the product chips */
        .sub-redesign .sp-billing-group { background: #f7f8fa; border-top: 1px solid #eef1f5; padding-bottom: 16px; }
        .sub-redesign .sp-billing { border-bottom: 1px solid #eceff3; padding-top: 4px; }
        .sub-redesign .sp-billing .sp-row { padding: 12px 20px; border-bottom-color: #eceff3; }
        .sub-redesign .sp-billing .sp-row dt { font-size: 13.5px; }
        .sub-redesign .sp-billing .sp-row dd { font-size: 15px; font-weight: 800; letter-spacing: -.01em; font-variant-numeric: tabular-nums; }
        .sub-redesign .sp-billing .sp-row-muted dd { font-size: 13px; font-weight: 500; color: #475569; line-height: 1.55; max-width: 34ch; }
        .sub-redesign .sp-billing .sp-row-lead dt { color: #111111; font-weight: 700; }
        .sub-redesign .sp-billing .sp-row-lead dd strong {
            display: inline-block; font-size: 16px; font-weight: 800; color: #111111;
            letter-spacing: -.02em; font-variant-numeric: tabular-nums;
        }
        .sub-redesign .sp-billing .sp-row-lead .sp-note { font-size: 12px; line-height: 1.5; }
        .sub-redesign .sp-products {
            display: flex; flex-wrap: wrap; gap: 8px; padding: 14px 20px 0;
            font-size: 13px; color: var(--ink);
        }
        .sub-redesign .sp-chip {
            display: inline-block; background: #e8ebf0; border-radius: 999px;
            padding: 5px 12px; font-size: 12.5px; font-weight: 600; color: #334155;
        }
        @media (max-width: 575.98px) {
            .sub-redesign .sp-row { grid-template-columns: 1fr; gap: 3px; }
            .sub-redesign .sp-row dd { text-align: left; }
            .sub-redesign .sp-row-f50 { padding: 12px 14px; margin: 10px 12px; }
            .sub-redesign .sp-billing .sp-row-muted dd { max-width: none; }
        }

        .sub-redesign .footers { border-top: 1.5px solid #111111; background: #fff; padding: 16px 24px !important; }
        .sub-redesign .footers .btn {
            min-width: 150px; height: 44px; border-radius: 8px;
            font-size: 12.5px; font-weight: 700; letter-spacing: .06em;
            display: inline-flex; align-items: center; justify-content: center;
            transition: background-color .15s ease, border-color .15s ease, color .15s ease;
        }
        .sub-redesign .footers .btn-ghost,
        .sub-redesign .footers .btn-ink {
            background: #111111; color: #fff; border: 1px solid #111111; box-shadow: none;
        }
        .sub-redesign .footers .btn-ghost:hover,
        .sub-redesign .footers .btn-ink:hover {
            background: #000; border-color: #000; color: #fff;
        }
        .sub-redesign .footers .btn:disabled { opacity: .5; pointer-events: none; }
    </style>
@endsection

@section('content')
    <div class="content-body pb-1 sub-redesign">

        <div class="row page-head" style="margin-bottom: 15px;">
            <div class="col-xl-12 col-12 px-1 px-md-2">
                <h3 class="h3 page-title">
                    Business registration application @if($user['application_status'] == 'Request for Info' || $user['application_status'] == 'PENDING')
                                            <span class="badge badge-info"> Request
                                                for Info
                                            </span>
                                            @elseif ($user['application_status'] == 'DECLINE')
                                            <span class="badge badge-info" style="background-color: black!important; color: white;"> Decline
                                            </span>
                                            @else
                                             <span class="badge badge-success"> In Review
                                            </span>


                                            @endif
                </h3>
            </div>
        </div>

        <div class="px-1 px-md-1">
            <div class="row" style="margin-top: 20px;">

                <div class="col-12 col-lg-4 mb-2 mb-lg-0">
                    <div class="side-card">
                        <h4 class="h3 side-title">
                            <img src="/home.png" style="width: 22px; margin-top: -5px;"> Subscription
                        </h4>
                    </div>
                </div>

                <div class="col-12 col-lg-8 body-height">
                    <form action="{{ route('vender.profile.commercial-plan.request') }}" method="POST" id="contens"
                        class="flex-column-container h-100 sub-form">
                        @csrf
                        <div class="link-body p-2" style="flex-grow: 1;">
                            @if (session('message'))
                                <div class="alert alert-success" role="status">{{ session('message') }}</div>
                            @endif
                            @php
                                $selectedPlan = (int) old('commercial_plan_id', $user->profile->requested_commercial_plan_id);
                                $formatPrice = static function ($price) {
                                    if (!$price) return 'To be confirmed';
                                    return ($price->currency === 'GBP' ? '£' : $price->currency . ' ')
                                        . sprintf('%d.%02d', intdiv($price->amount_minor, 100), $price->amount_minor % 100)
                                        . ' / ' . $price->billing_interval;
                                };
                            @endphp
                            <fieldset>
                                <legend class="h4">Choose a subscription plan</legend>
                                <p class="text-muted">Choose a plan, then verify your card and complete the agreements before submitting for review.</p>
                                @php
                                    $founding50 = $founding50 ?? null;
                                    $founding50Date = fn ($date) => $date
                                        ? \Carbon\CarbonImmutable::parse($date, 'UTC')->setTimezone('Europe/London') : null;
                                @endphp
                                @if ($founding50)
                                    @php
                                        $founding50Policy = $founding50['policy'] ?? null;
                                        $founding50Membership = $founding50['membership'] ?? null;
                                        $founding50Rate = rtrim(rtrim(number_format((int) ($founding50Policy->rate_bps ?? 0) / 100, 2), '0'), '.') ?: '0';
                                        $founding50Seats = max(0, \App\Services\Commercial\Founding50EligibilityService::MAX_MEMBERS - (int) $founding50['programme']->original_awards);
                                        $founding50Open = $founding50['programme']->status === 'accepting' && $founding50Seats > 0
                                            && app(\App\Services\Commercial\Founding50EligibilityService::class)->stripeCanDiscount();
                                    @endphp
                                    @if ($founding50Membership && $founding50Membership->status !== 'permanently_forfeited')
                                        <div class="alert alert-success" role="status">
                                            <strong>Founding discount secured</strong>
                                            @switch($founding50Membership->status)
                                                @case('awarded_pending_post_beta')
                                                    — {{ $founding50Rate }}% off is applying automatically to your recurring
                                                    subscription charges and continues after beta.
                                                @break
                                                @case('cancellation_grace_period')
                                                    — your retention grace period runs until
                                                    {{ $founding50Date($founding50Membership->retention_expires_at)?->format('j M Y') }}. Reactivate before then to keep your {{ $founding50Rate }}% discount.
                                                @break
                                                @default
                                                    — {{ ucfirst(str_replace('_', ' ', $founding50Membership->status)) }}.
                                            @endswitch
                                        </div>
                                    @elseif ($founding50Open)
                                        <div class="alert alert-info" role="note">
                                            <strong>Founding: {{ $founding50Rate }}% off your subscription</strong>
                                            — activate a plan between
                                            {{ $founding50Date($founding50Policy->qualification_starts_at ?? null)?->format('j M Y') ?? 'now' }}
                                            and {{ $founding50Date($founding50Policy->qualification_ends_at ?? null)?->subDay()->format('j M Y') ?? 'the beta end date' }}
                                            and complete your business setup, and the discount will be applied automatically to your
                                            recurring subscription charges as soon as you qualify — during beta and after.
                                        </div>
                                    @endif
                                @endif
                                @php
                                    $formatAmount = static fn ($minor, $currency) => ($currency === 'GBP' ? '£' : $currency . ' ')
                                        . sprintf('%d.%02d', intdiv($minor, 100), $minor % 100);
                                    // Quote through the same gate the activation charge uses, so this page can only
                                    // promise a discount Motonos will really apply to the first invoice.
                                    $quoteFounding50 = static function ($plan, $price) use ($founding50, $user) {
                                        if (!$plan || !$price || !($founding50['programme'] ?? null)) {
                                            return null;
                                        }
                                        $rateBps = app(\App\Services\Commercial\Founding50EligibilityService::class)
                                            ->rateBps((int) ($user['id'] ?? 0), (int) $plan->id);
                                        if ($rateBps <= 0) {
                                            return null;
                                        }
                                        return app(\App\Services\Commercial\DiscountCalculationService::class)->calculate(
                                            (int) $price->amount_minor, 'base_subscription', 0,
                                            [['programme_id' => (int) $founding50['programme']->id, 'rate_bps' => $rateBps]]);
                                    };
                                @endphp
                                @error('commercial_plan_id')<p class="text-danger" role="alert">{{ $message }}</p>@enderror
                                <div class="row">
                                    @forelse ($commercialPlans as $plan)
                                        @php
                                            $prices = $plan->prices->where('currency', $plan->currency)->where('billing_interval', $plan->billing_interval);
                                            $betaBase = $prices->firstWhere('price_type', 'base');
                                            $base = $formatPrice($betaBase);
                                            $additional = $prices->firstWhere('price_type', 'additional_trade_unit');
                                            $features = $plan->products->flatMap(fn ($product) => $product->features)->unique('id');
                                            // Founding 50 discounts the recurring beta price shown on this page.
                                            $founding50BetaQuote = $quoteFounding50($plan, $betaBase);
                                        @endphp
                                        <div class="col-12 col-md-6 mb-1">
                                            <div class="subscription-choice h-100{{ $selectedPlan === (int) $plan->id ? ' selected' : '' }}" data-plan-id="{{ $plan->id }}">
                                                <label for="plan-{{ $plan->id }}" class="d-flex justify-content-between align-items-center">
                                                    <strong>{{ $plan->name }}</strong>
                                                    <input id="plan-{{ $plan->id }}" type="radio" name="commercial_plan_id" value="{{ $plan->id }}"
                                                        @checked($selectedPlan === (int) $plan->id) required>
                                                </label>
                                                @if ($plan->description)<p class="plan-desc">{{ $plan->description }}</p>@endif
                                                <p class="mb-50 plan-price-row"><strong class="plan-price">{{ $base }}</strong> <small class="plan-price-note">Beta price</small></p>
                                                @if ($founding50BetaQuote)
                                                    <p class="mb-50 plan-discount-row"><span class="plan-row-label">Founding <span class="f50-badge">{{ intdiv((int) $founding50BetaQuote['discount_rate_bps'], 100) }}% off</span></span>
                                                        <strong class="plan-after">{{ $formatAmount((int) $founding50BetaQuote['discounted_minor'], $betaBase->currency) }}</strong>
                                                        <small class="plan-price-note">/ {{ $betaBase->billing_interval }} during beta</small></p>
                                                @endif
                                                @if ($plan->free_period_months)
                                                    <p class="mb-50 plan-meta">{{ $plan->free_period_months }} {{ \Illuminate\Support\Str::plural('month', $plan->free_period_months) }} free for eligible new subscribers</p>
                                                @endif
                                                <p class="mb-50 plan-meta">{{ $plan->included_trade_units }} included {{ \Illuminate\Support\Str::plural('Trade Unit', $plan->included_trade_units) }}</p>
                                                @if ($additional)<p class="mb-50 plan-meta">Additional Trade Unit: {{ $formatPrice($additional) }}</p>@endif
                                                <p class="mb-50 plan-meta plan-products">{{ $plan->products->pluck('name')->join(', ') }}</p>
                                                @if ($features->isNotEmpty())
                                                    <details class="plan-features"><summary>Included features ({{ $features->count() }})</summary>
                                                        <ul class="mb-0">@foreach ($features as $feature)<li>{{ $feature->name }}</li>@endforeach</ul>
                                                    </details>
                                                @endif
                                            </div>
                                        </div>
                                    @empty
                                        <p class="col-12">No plans are currently available.</p>
                                    @endforelse
                                </div>
                            </fieldset>
                            <section class="selected-plan" aria-labelledby="selected-plan-title">
                                <h5 id="selected-plan-title">Selected plan</h5>
                                <p id="plan-selection-empty" role="status" class="mb-0">Choose a plan to see your selection.</p>
                                @foreach ($commercialPlans as $plan)
                                    @php
                                        $basePrice = $plan->prices->where('currency', $plan->currency)
                                            ->where('billing_interval', $plan->billing_interval)->firstWhere('price_type', 'base');
                                        $summaryBetaQuote = $quoteFounding50($plan, $basePrice);
                                        $summaryFirstPayment = $summaryBetaQuote
                                            ? $formatAmount((int) $summaryBetaQuote['discounted_minor'], $plan->currency)
                                            : $formatAmount((int) ($basePrice->amount_minor ?? 0), $plan->currency);
                                    @endphp
                                    <div data-plan-summary="{{ $plan->id }}" @if ($selectedPlan !== (int) $plan->id) hidden @endif>
                                        <dl class="sp-rows mb-0">
                                            <div class="sp-row"><dt>Selected plan</dt><dd class="sp-name">{{ $plan->name }}</dd></div>
                                            <div class="sp-row"><dt>Monthly price (Beta)</dt><dd class="sp-amount">{{ $formatPrice($basePrice) }}</dd></div>
                                            @if ($summaryBetaQuote)
                                                <div class="sp-row sp-row-f50"><dt>Founding monthly price <span class="f50-badge">{{ intdiv((int) $summaryBetaQuote['discount_rate_bps'], 100) }}% off</span></dt>
                                                    <dd>{{ $formatAmount((int) $summaryBetaQuote['discounted_minor'], $plan->currency) }} / {{ $basePrice->billing_interval }} <small class="sp-note">During Beta</small></dd></div>
                                            @endif
                                        </dl>
                                        <div class="sp-billing-group">
                                            <dl class="sp-rows sp-billing mb-0">
                                                <div class="sp-row"><dt>Due at card verification</dt>
                                                    <dd>{{ $plan->free_period_months ? $formatAmount(0, $plan->currency) : $summaryFirstPayment }}</dd></div>
                                                @if ($plan->free_period_months)
                                                    <div class="sp-row sp-row-muted"><dt>New subscriber offer</dt>
                                                        <dd>One calendar month free for eligible Businesses, starting at subscription activation.</dd></div>
                                                    <div class="sp-row sp-row-lead"><dt>First monthly payment</dt>
                                                        <dd><strong>{{ $summaryFirstPayment }}</strong> <small class="sp-note">due when the free trial ends, if eligible.{{ $summaryBetaQuote ? ' Founding discount already applied.' : '' }}</small></dd></div>
                                                @endif
                                            </dl>
                                            @if ($plan->products->isNotEmpty())
                                                <p class="mb-0 sp-products">@foreach ($plan->products as $product)<span class="sp-chip">{{ $product->name }}</span>@endforeach</p>
                                            @endif
                                        </div>
                                    </div>
                                @endforeach
                            </section>
                        </div>

                        <div class="footers d-flex flex-wrap justify-content-center justify-content-md-end w-100 mt-auto" style="gap: 10px; padding: 15px;">
                            <a href="{{ route('vender.profile.back', 8) }}" class="btn btn-dark round btn-min-width btn-ghost">PREVIOUS</a>
                            <button type="submit" name="is_save_later" value="1" class="btn btn-dark round btn-min-width btn-ghost" @disabled($commercialPlans->isEmpty())>SAVE AND EXIT</button>
                            <button type="submit" name="is_save_later" value="0" class="btn btn-dark round btn-min-width btn-ink" @disabled($commercialPlans->isEmpty())>NEXT</button>
                        </div>
                    </form>
                </div>

            </div>
        </div>
    </div>
@endsection

@section('js')
    <script>
        (() => {
            const choices = [...document.querySelectorAll('input[name="commercial_plan_id"]')];
            const syncSelection = () => {
                const selected = choices.find(choice => choice.checked)?.value;
                document.getElementById('plan-selection-empty').hidden = Boolean(selected);
                document.querySelectorAll('[data-plan-summary]').forEach(summary => {
                    summary.hidden = summary.dataset.planSummary !== selected;
                });
                document.querySelectorAll('[data-plan-id]').forEach(card => {
                    card.classList.toggle('selected', card.dataset.planId === selected);
                });
            };
            choices.forEach(choice => choice.addEventListener('change', syncSelection));
            syncSelection();
        })();
    </script>
@endsection
