@extends('frontend::new-layouts.master')

@section('css')
    <style>
        /* ============ Card verification premium layer (layout, flow and pricing logic unchanged) ============ */
        .cc-redesign {
            --ink: #0f172a;
            --muted: #64748b;
            --line: #e2e8f0;
            --line-strong: #cbd5e1;
            --surface: #f8fafc;
            --primary: #111111;
            --primary-deep: #000000;
            --primary-tint: #f8fafc;
            --radius-lg: 14px;
            --radius-sm: 8px;
            color: var(--ink);
            box-sizing: border-box;
        }
        .cc-redesign *, .cc-redesign *::before, .cc-redesign *::after { box-sizing: border-box; }

        .cc-redesign .cc-head { border-bottom: 1.5px solid #111111; padding-bottom: 12px; margin-bottom: 18px !important; }
        .cc-redesign .cc-head h3 { font-size: 20px; font-weight: 700; letter-spacing: -.015em; color: #111111; margin: 0; }

        .cc-redesign .cc-step-card {
            border: 1px solid #111111; border-radius: var(--radius-sm); background: #fff;
            padding: 14px 16px !important;
        }
        .cc-redesign .cc-step-card h4 { font-size: 16px; font-weight: 700; margin: 0; display: flex; align-items: center; }
        .cc-redesign .cc-step-card i { color: var(--primary); font-size: 18px; margin-right: 8px; }

        .cc-redesign .cc-form { border: 2px solid #111111; border-radius: var(--radius-lg); overflow: hidden; background: #fff; }
        .cc-redesign .cc-body { padding: 22px 24px !important; }

        /* ---- Summary header + Founding 50 pill ---- */
        .cc-redesign .cc-sum-head {
            display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 10px;
            padding-bottom: 14px; margin-bottom: 4px; border-bottom: 1px solid var(--line);
        }
        .cc-redesign .cc-sum-title {
            display: flex; align-items: center; gap: 9px; margin: 0;
            font-size: 15.5px; font-weight: 800; letter-spacing: -.01em; color: #111111;
        }
        .cc-redesign .cc-sum-title i { color: var(--primary); font-size: 17px; }
        .cc-redesign .cc-f50-pill {
            display: inline-flex; align-items: center; gap: 7px; white-space: nowrap;
            border: 1px solid #f8b58c; border-radius: 999px; background: #fff;
            padding: 6px 13px; font-size: 12px; font-weight: 800; color: var(--primary-deep);
        }
        .cc-redesign .cc-f50-pill i { font-size: 12px; }

        /* ---- Pricing summary: same rows, aligned two-column grid ---- */
        .cc-redesign .cc-summary { display: grid; gap: 0; margin: 0; }
        .cc-redesign .cc-row {
            display: grid; grid-template-columns: 220px 1fr; gap: 16px; align-items: baseline;
            padding: 10px 0; border-bottom: 1px solid var(--line);
        }
        .cc-redesign .cc-row:last-child { border-bottom: 0; }
        .cc-redesign .cc-row dt { font-size: 13.5px; font-weight: 700; color: #1f2937; }
        .cc-redesign .cc-row dd {
            margin: 0; font-size: 14px; font-weight: 600; color: var(--ink); line-height: 1.5;
            min-width: 0; overflow-wrap: anywhere;
        }
        .cc-redesign .cc-row dd.cc-plan-name { font-size: 16px; font-weight: 700; color: #111111; letter-spacing: -.01em; }
        .cc-redesign .cc-row dd.cc-amount {
            font-size: 18px; font-weight: 800; color: #111111; letter-spacing: -.02em;
            font-variant-numeric: tabular-nums;
        }
        .cc-redesign .cc-note { display: block; font-size: 12px; font-weight: 500; color: var(--muted); margin-top: 2px; }

        /* ---- Founding 50 rows: one tinted panel, beta vs post-beta by badge + tint weight ---- */
        .cc-redesign .cc-f50-block {
            background: var(--primary-tint); border: 1px solid #ffe3d1;
            border-radius: 10px; padding: 2px 14px; margin-top: 6px !important;
        }
        .cc-redesign .cc-f50-block .cc-row { border-bottom-color: #ffdfcd; }
        .cc-redesign .cc-f50-block .cc-row:last-child { border-bottom-color: #ffdfcd; }
        .cc-redesign .cc-row-f50 dt { color: #1f2937; font-weight: 700; }
        .cc-redesign .cc-row-f50 dd {
            font-size: 15px; font-weight: 800; color: var(--primary-deep); letter-spacing: -.01em;
            font-variant-numeric: tabular-nums;
        }
        .cc-redesign .cc-row-f50 .cc-note { color: #b26a45; font-weight: 600; }
        .cc-redesign .f50-badge {
            display: inline-block; margin-left: 6px; padding: 2px 7px; border-radius: 999px;
            background: var(--primary); color: #fff; font-size: 10px; font-weight: 800;
            letter-spacing: .06em; text-transform: uppercase; vertical-align: middle; white-space: nowrap;
        }
        .cc-redesign .cc-info-note {
            display: flex; align-items: flex-start; gap: 9px; margin-top: 16px !important;
            font-size: 13px; line-height: 1.6; color: #475569;
        }
        .cc-redesign .cc-info-note i { color: var(--primary); font-size: 15px; margin-top: 2px; }

        /* ---- Billing group: three icon cells, first payment leads ---- */
        .cc-redesign .cc-billing-strip {
            display: grid; grid-template-columns: repeat(3, 1fr);
            background: var(--surface); border: 1px solid var(--line); border-radius: 12px;
            margin-top: 18px !important; overflow: hidden;
        }
        .cc-redesign .cc-bill-cell {
            display: flex; align-items: flex-start; gap: 10px; padding: 15px 18px; min-width: 0;
        }
        .cc-redesign .cc-bill-cell + .cc-bill-cell { border-left: 1px solid var(--line); }
        .cc-redesign .cc-bill-icon { color: var(--primary); font-size: 16px; margin-top: 2px; flex: 0 0 auto; }
        .cc-redesign .cc-bill-label { display: block; font-size: 12px; font-weight: 700; color: var(--muted); margin-bottom: 4px; }
        .cc-redesign .cc-bill-value {
            display: block; font-size: 15px; font-weight: 800; color: #111111;
            letter-spacing: -.01em; font-variant-numeric: tabular-nums;
        }
        .cc-redesign .cc-bill-value-lead { font-size: 19px; letter-spacing: -.02em; }
        .cc-redesign .cc-bill-sub { display: block; margin-top: 3px; font-size: 11.5px; font-weight: 500; color: var(--muted); line-height: 1.5; }
        .cc-redesign .cc-meta { margin-top: 14px !important; border-top: 1px solid var(--line); }
        .cc-redesign .cc-meta .cc-row { padding: 8px 0; border-bottom: 0; }
        .cc-redesign .cc-meta .cc-row dt { font-size: 12.5px; font-weight: 600; color: var(--muted); }
        .cc-redesign .cc-meta .cc-row dd { font-size: 12.5px; font-weight: 500; color: var(--muted); line-height: 1.55; }

        /* ---- Card details section (fields still collected inside Stripe's secure element) ---- */
        .cc-redesign .cc-section-title {
            display: flex; align-items: center; gap: 9px; margin: 24px 0 14px; padding-top: 22px;
            border-top: 1px solid var(--line);
            font-size: 15.5px; font-weight: 800; letter-spacing: -.01em; color: #111111;
        }
        .cc-redesign .cc-section-title i { color: var(--primary); font-size: 16px; }
        .cc-redesign .cc-card-shell {
            border: 1.5px solid #fff; border-radius: 10px; background: #fff;
            padding: 6px 14px; min-height: 54px; transition: border-color .15s ease, box-shadow .15s ease;
        }
        .cc-redesign .cc-card-shell:hover { border-color: #000000; }
        .cc-redesign .cc-card-shell:focus-within { border-color: var(--primary); box-shadow: 0 0 0 3px rgba(242, 102, 34, .14); }
        .cc-redesign .cc-card-shell.is-invalid { border-color: #dc2626; box-shadow: none; }
        .cc-redesign .cc-status { margin: 10px 0 0; font-size: 13px; line-height: 1.55; color: var(--muted); min-height: 20px; }
        .cc-redesign .cc-status.is-error { color: #b42318; font-weight: 600; }
        .cc-redesign .cc-status.is-ok { color: var(--primary-deep); font-weight: 600; }

        /* ---- Trust + legal ---- */
        .cc-redesign .cc-legal {
            display: flex; align-items: flex-start; gap: 9px; margin-top: 12px !important;
            font-size: 12.5px; line-height: 1.65; color: var(--muted);
        }
        .cc-redesign .cc-legal i { color: var(--primary); font-size: 13px; margin-top: 4px; flex: 0 0 auto; }
        .cc-redesign .cc-trust { font-size: 12.5px; line-height: 1.65; color: var(--muted); margin: 0; }
        .cc-redesign .cc-verified {
            display: flex; align-items: center; gap: 8px; font-size: 14px; font-weight: 600;
            color: var(--primary-deep); background: var(--primary-tint); border: 1px solid #ffdfcd;
            border-radius: var(--radius-sm); padding: 12px 14px;
        }
        .cc-redesign .cc-verified i { font-size: 16px; }

        /* ---- Notices + actions ---- */
        .cc-redesign .alert { border-radius: var(--radius-sm); font-size: 13.5px; line-height: 1.55; padding: 12px 16px; }
        .cc-redesign .alert-info {
            background-color: var(--primary-tint) !important; border-color: #ffdfcd !important; color: var(--primary-deep) !important;
        }
        .cc-redesign .cc-actions { border-top: 2px solid #000; background: #fff; padding: 16px 24px !important; gap: 10px !important; }
        .cc-redesign .cc-actions .btn {
            min-width: 150px; height: 44px; border-radius: var(--radius-sm); box-shadow: none;
            font-size: 12.5px; font-weight: 700; letter-spacing: .06em;
            background: #111111; border: 1px solid #111111; color: #fff;
            display: inline-flex; align-items: center; justify-content: center;
            transition: background-color .15s ease, border-color .15s ease;
        }
        .cc-redesign .cc-actions .btn:hover, .cc-redesign .cc-actions .btn:focus { background: #000; border-color: #000; color: #fff; }
        .cc-redesign .cc-actions .btn-verify { background: var(--primary); border-color: var(--primary); color: #fff; }
        .cc-redesign .cc-actions .btn-verify:hover, .cc-redesign .cc-actions .btn-verify:focus {
            background: var(--primary-deep); border-color: var(--primary-deep); color: #fff;
        }
        .cc-redesign .cc-actions .btn:disabled { opacity: .5; pointer-events: none; }

        @media (max-width: 767.98px) {
            .cc-redesign .cc-billing-strip { grid-template-columns: 1fr; }
            .cc-redesign .cc-bill-cell + .cc-bill-cell { border-left: 0; border-top: 1px solid var(--line); }
        }
        @media (max-width: 575.98px) {
            .cc-redesign .cc-body { padding: 18px !important; }
            .cc-redesign .cc-row { grid-template-columns: 1fr; gap: 2px; }
            .cc-redesign .cc-f50-block .cc-row { padding: 9px 0; }
            .cc-redesign .cc-actions .btn { flex: 1 1 100%; }
        }
    </style>
@endsection

@section('content')
<div class="px-1 px-md-2 cc-redesign">
    <header class="row mb-2 cc-head">
        <div class="col-12">
            <h3 class="h3 text-black">Business registration application</h3>
        </div>
    </header>

    <div class="row">
        <div class="col-12 col-lg-4 mb-2">
            <div class="p-1 cc-step-card">
                <h4 class="h3 mb-0">
                    <i class="la la-credit-card" aria-hidden="true"></i> Card verification
                </h4>
            </div>
        </div>
        <div class="col-12 col-lg-8">
            <form id="commercial-card-form" method="POST" action="{{ route('vender.commercial.card.start') }}"
                class="cc-form">
                @csrf
                <div class="p-2 cc-body">
                    @if (request('cancelled'))
                        <div class="alert alert-info" role="status">Verification was closed. You can try again below.</div>
                    @endif
                    @if ($price)
                        @php
                            $monthlyAmount = sprintf('£%d.%02d', intdiv($price->amount_minor, 100), $price->amount_minor % 100);
                            // Founding 50 quotes come from the same DiscountCalculationService the invoicing path uses.
                            $f50 = $founding50 ?? null;
                            $f50Rate = $f50 ? intdiv((int) $f50['rate_bps'], 100) : 0;
                            $f50Quote = static function ($amountMinor) use ($f50, $f50Rate) {
                                if (!$f50 || !$f50['quoted'] || $f50Rate <= 0 || !$amountMinor) {
                                    return null;
                                }
                                return app(\App\Services\Commercial\DiscountCalculationService::class)->calculate(
                                    (int) $amountMinor, 'base_subscription', 0,
                                    [['programme_id' => (int) $f50['programme']->id, 'rate_bps' => $f50Rate * 100]]);
                            };
                            $f50Monthly = $f50Quote($price->amount_minor);
                            $f50Money = static fn ($minor) => sprintf('£%d.%02d', intdiv($minor, 100), $minor % 100);
                            $firstPayment = $f50Monthly ? $f50Money((int) $f50Monthly['discounted_minor']) : $monthlyAmount;
                        @endphp
                        <div class="cc-sum-head">
                            <h5 class="cc-sum-title"><i class="la la-file-text" aria-hidden="true"></i> Subscription summary</h5>
                            @if ($f50Monthly)
                                <span class="cc-f50-pill"><i class="la la-tag" aria-hidden="true"></i> Founding: {{ $f50Rate }}% off</span>
                            @endif
                        </div>
                        <dl class="cc-summary">
                            <div class="cc-row"><dt>Selected plan</dt><dd class="cc-plan-name">{{ $plan->name }}</dd></div>
                            <div class="cc-row"><dt>Monthly price (Beta)</dt><dd class="cc-amount">{{ $monthlyAmount }} / month</dd></div>
                        </dl>
                        @if ($f50Monthly)
                            <dl class="cc-summary cc-f50-block">
                                <div class="cc-row cc-row-f50"><dt>Founding monthly price <span class="f50-badge">{{ $f50Rate }}% off</span></dt>
                                    <dd>{{ $f50Money((int) $f50Monthly['discounted_minor']) }} / {{ $price->billing_interval }} <small class="cc-note">during beta</small></dd></div>
                            </dl>
                        @endif
                        @if ($f50 && $f50['quoted'] && !$f50['secured'])
                            <p class="cc-info-note mb-0"><i class="la la-info-circle" aria-hidden="true"></i> {{ $f50Rate }}% off applies automatically once your plan is active and your setup is complete — during beta and after.</p>
                        @endif
                        <div class="cc-billing-strip">
                            <div class="cc-bill-cell">
                                <i class="la la-calendar cc-bill-icon" aria-hidden="true"></i>
                                <span>
                                    <span class="cc-bill-label">Due at card verification</span>
                                    <span class="cc-bill-value">£0.00</span>
                                </span>
                            </div>
                            <div class="cc-bill-cell">
                                <i class="la la-gift cc-bill-icon" aria-hidden="true"></i>
                                <span>
                                    <span class="cc-bill-label">Free trial</span>
                                    <span class="cc-bill-value">{{ (int) $plan->free_period_months === 1 ? 'Included' : 'Not included' }}</span>
                                    @if ((int) $plan->free_period_months === 1)
                                        <span class="cc-bill-sub">One calendar month free for eligible Businesses, starting at subscription activation.</span>
                                    @endif
                                </span>
                            </div>
                            <div class="cc-bill-cell">
                                <i class="la la-money cc-bill-icon" aria-hidden="true"></i>
                                <span>
                                    <span class="cc-bill-label">First monthly payment</span>
                                    <span class="cc-bill-value cc-bill-value-lead">{{ $firstPayment }}</span>
                                    <span class="cc-bill-sub">{{ (int) $plan->free_period_months === 1 ? 'due when the free trial ends, if eligible.' : 'due when your subscription activates after approval.' }}</span>
                                </span>
                            </div>
                        </div>
                        @if (config('commercial_billing.merchant_name') || config('commercial_billing.tax_notice'))
                            <dl class="cc-summary cc-meta">
                                @if (config('commercial_billing.merchant_name'))
                                    <div class="cc-row"><dt>Billing entity</dt><dd>{{ config('commercial_billing.merchant_name') }}</dd></div>
                                @endif
                                @if (config('commercial_billing.tax_notice'))
                                    <div class="cc-row"><dt>VAT</dt><dd>{{ config('commercial_billing.tax_notice') }}</dd></div>
                                @endif
                            </dl>
                        @endif
                        @if ($profile->commercial_card_verified_at)
                            <p class="mb-0 cc-verified" role="status"><i class="la la-check-circle" aria-hidden="true"></i> Card verified. Continue to the agreements.</p>
                        @else
                            <h5 class="cc-section-title"><i class="la la-lock" aria-hidden="true"></i> Card details</h5>
                            @if ($ready)
                                <div id="commercial-card-shell" class="cc-card-shell">
                                    <div id="commercial-card-element"></div>
                                </div>
                                <p id="commercial-card-status" class="cc-status" role="status"></p>
                            @endif
                            <p class="cc-legal mb-0"><i class="la la-lock" aria-hidden="true"></i> Stripe verifies and saves your card for future payments. Your bank may ask you to confirm it.</p>
                            @if (config('commercial_billing.merchant_name'))
                                <p class="cc-legal mb-0"><i class="la la-lock" aria-hidden="true"></i> By providing your card information, you allow {{ config('commercial_billing.merchant_name') }} to charge your card for future payments in accordance with their terms.</p>
                            @endif
                            @if ($ready)
                                <p class="cc-info-note mb-0"><i class="la la-info-circle" aria-hidden="true"></i> After verification, you’ll review the agreements before submitting your application.</p>
                                <noscript><p class="cc-trust mt-2 mb-0">Enable JavaScript to verify your card.</p></noscript>
                            @endif
                            @unless ($ready)
                                <div class="alert alert-warning mt-3 mb-0" role="status">Card verification is unavailable. Please try again later or contact Motonos.</div>
                            @endunless
                        @endif
                    @else
                        <p class="mb-0">This plan is unavailable. Go back and choose a different plan.</p>
                    @endif
                </div>
                <div class="d-flex flex-wrap justify-content-end p-1 cc-actions">
                    <a href="{{ route('vender.profiles') }}" class="btn btn-dark round btn-min-width">
                        PREVIOUS</a>
                    @if ($price && ($profile->commercial_card_verified_at || $ready))
                        <button id="commercial-card-submit" class="btn btn-dark round btn-min-width btn-verify" type="submit"
                            @disabled(!$profile->commercial_card_verified_at)>
                            {{ $profile->commercial_card_verified_at ? 'CONTINUE TO AGREEMENTS' : 'VERIFY CARD' }}
                        </button>
                    @endif
                </div>
            </form>
        </div>
    </div>
</div>
@endsection

@section('js')
@if ($price && $ready && !$profile->commercial_card_verified_at)
<script src="https://js.stripe.com/v3/"></script>
<script>
(() => {
    const form = document.getElementById('commercial-card-form');
    const button = document.getElementById('commercial-card-submit');
    const status = document.getElementById('commercial-card-status');
    const shell = document.getElementById('commercial-card-shell');
    const returnUrl = {{ \Illuminate\Support\Js::from(route('vender.commercial.card.complete')) }};
    let stripe;
    let elements;

    // Presentation only: status copy and its tone.
    function setStatus(message, tone) {
        status.textContent = message;
        status.classList.toggle('is-error', tone === 'error');
        status.classList.toggle('is-ok', tone === 'ok');
    }
    
    async function loadCardForm() {
        setStatus('Loading secure card form\u2026');
        try {
            stripe = Stripe({{ \Illuminate\Support\Js::from(config('commercial_billing.key')) }});
            const response = await fetch(form.action, {
                method: 'POST',
                body: new FormData(form),
                headers: {Accept: 'application/json'},
            });
            if (!response.ok) throw new Error('Could not load the secure card form.');
            const {client_secret: clientSecret} = await response.json();
            const inputFont = getComputedStyle(document.body).fontFamily;
            // Visual theme only: Stripe keeps collecting the card data inside its own secure frames.
            elements = stripe.elements({
                clientSecret,
                appearance: {
                    variables: {
                        colorPrimary: '#111111',
                        colorDanger: '#b42318',
                        errorIconColor: '#b42318',
                        colorText: '#0f172a',
                        colorTextPlaceholder: '#94a3b8',
                        colorBackground: '#ffffff',
                        colorBorder: 'transparent',
                        borderThickness: '0px',
                        borderRadius: '8px',
                        fontFamily: inputFont,
                        fontSizeBase: '15px',
                        fontSizeSm: '12.5px',
                        fontWeightNormal: '500',
                        spacingUnit: '4px',
                    },
                },
            });
            const card = elements.create('payment', {
                styles: {
                    base: {
                        color: '#0f172a',
                        fontSize: '15px',
                        fontWeight: '500',
                        fontFamily: inputFont,
                    },
                    complete: {color: '#0f172a'},
                    invalid: {color: '#b42318', iconColor: '#b42318'},
                    '::placeholder': {color: '#94a3b8'},
                },
            });
            card.on('ready', () => {
                button.disabled = false;
                setStatus('');
            });
            card.on('change', event => {
                const message = event.error?.message || '';
                shell.classList.toggle('is-invalid', Boolean(message));
                setStatus(message, message ? 'error' : undefined);
            });
            card.on('loaderror', () => {
                setStatus('The secure card form could not load. Refresh to try again.', 'error');
            });
            card.mount('#commercial-card-element');
        } catch {
            setStatus('The secure card form could not load. Refresh to try again.', 'error');
        }
    }

    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (button.disabled || !elements) return;
        button.disabled = true;
        setStatus('Verifying your card\u2026');
        try {
            const {error, setupIntent} = await stripe.confirmSetup({
                elements,
                confirmParams: {return_url: returnUrl},
                redirect: 'if_required',
            });
            if (error) {
                setStatus(error.message || 'Card verification failed. Please try again.', 'error');
            } else if (setupIntent?.status === 'succeeded') {
                const destination = new URL(returnUrl);
                destination.searchParams.set('setup_intent', setupIntent.id);
                window.location.assign(destination);
                return;
            } else {
                setStatus('Card verification did not complete. Please try again.', 'error');
            }
        } catch {
            setStatus('Card verification could not be completed. Please try again.', 'error');
        }
        button.disabled = false;
    });
    loadCardForm();
})();
</script>
@endif
@endsection
