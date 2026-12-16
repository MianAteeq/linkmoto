@extends('frontend::new-layouts.master')

@section('css')
    <style>
        hr {
            margin-top: 0rem;
            margin-bottom: 0rem;
            border: 0;
            border-top: 2px solid rgba(0, 0, 0, 0.1);
        }

        a {
            color: black !important;
        }

        .custom-control-label::before {
            width: 1.5rem;
            height: 1.5rem;
            border: 2px solid black;
            margin-left: 1px;
        }

        .custom-control-label {
            position: relative;
            margin-bottom: 0;
            vertical-align: top;
            padding-left: 8px;
            padding-top: 3px;
        }

        .custom-control-input:checked~.custom-control-label::before {
            color: #fff;
            border-color: #f47c42;
            background-color: #f26723;
        }

        .custom-control-label::after {
            width: 1.5rem;
            height: 1.5rem;
            /* background: #f26723; */
        }

        /* Flexbox helper to push footer to bottom naturally */
        .flex-column-container {
            display: flex;
            flex-direction: column;
            min-height: 100%;
        }
        .subscription-agreement .agreement-summary { margin-bottom: 15px; }
        .subscription-agreement .agreement-summary h4 { font-size: 15px; font-weight: 600; margin: 0 0 5px; }
        .subscription-agreement .agreement-f50 {
            display: inline-block; margin-left: 6px; padding: 2px 7px; border-radius: 999px;
            background: #f26622; color: #fff; font-size: 10px; font-weight: 800;
            letter-spacing: .06em; text-transform: uppercase; vertical-align: middle; white-space: nowrap;
        }
        .subscription-agreement .agreement-list { font-size: 12.5px; color: #64748b; margin-bottom: 5px !important; }
        .subscription-agreement .agreement-document {
            height: 300px; overflow-y: auto; padding: 20px;
            border: 3px solid #e0e0e0; margin-bottom: 10px; overflow-wrap: anywhere;
        }
        .subscription-agreement .agreement-empty { color: #475569; margin: 0 0 12px; }
        .subscription-agreement :focus-visible { outline: 2px solid #c2410c; outline-offset: 3px; }
        .subscription-agreement .custom-control-input:focus-visible + label::before { outline: 2px solid #c2410c; outline-offset: 3px; }
    </style>
@endsection

@section('content')
    <div class="content-body pb-1">

        <div class="row" style="border-bottom: 3px solid #949494; margin-bottom: 15px;">
            <div class="col-xl-12 col-12 px-1 px-md-2">
                <h3 class="h3" style="font-weight: 800; font-size: 18px; color: black; margin-bottom: 14px;">
                    Business registration application @if($user['application_status'] == 'Request for Info' || $user['application_status'] == 'PENDING')
                                            <span class="badge badge-info" style="padding: 0.5em 0.6em;font-size: 13px;"> Request
                                                for Info
                                            </span>
                                            @elseif ($user['application_status'] == 'DECLINE')
                                            <span class="badge badge-info" style="padding: 0.5em 0.6em;font-size: 13px;background-color: black!important; color: white;"> Decline
                                            </span>
                                            @else
                                             <span class="badge badge-success" style="padding: 0.5em 0.6em;font-size: 13px;"> In Review
                                            </span>


                                            @endif
                </h3>
            </div>
        </div>

        <div class="px-1 px-md-1">
            <div class="row" style="margin-top: 20px;">

                <div class="col-12 col-lg-4 mb-2 mb-lg-0">
                    <div style="border-radius: 7px; border: 2px solid black;">
                        <h4 class="h3" style="padding: 10px; font-weight: 600; font-size: 17px; margin-bottom: 0;">
                            <img src="/home.png" style="width: 22px; margin-top: -5px;"> Agreements – Subscription T&Cs
                        </h4>
                        <p style="padding-left: 10px; padding-right: 10px; padding-bottom: 10px;">
                            The Subscription Terms & Conditions confirms that participation in the beta is free
                            and that any future subscription will be optional and subject to full Subscription Terms &
                            Conditions.
                        </p>
                    </div>
                </div>

                <div class="col-12 col-lg-8 body-height">
                    <form action="{{ route('vender.profile.terms', ['requestType' => 'sub_term']) }}" method="POST"
                        id="contens" class="flex-column-container h-100 subscription-agreement"
                        style="border: 2px solid black; border-radius: 8px; overflow: hidden;">
                        @csrf
                        <input type="hidden" id="is_save_later" name="is_save_later" value="0">
                        @php
                            $termsHtml = $setting['subscription_term_condition'] ?? '';
                            $hasTerms = trim(html_entity_decode(strip_tags($termsHtml)), " \t\n\r\0\x0B\u{00A0}") !== '';
                            $missingCommercialTerms = !empty($user->profile?->requested_commercial_plan_id)
                                && empty($billingTerms['terms_document_hash']);
                        @endphp
                        <div class="link-body" style="padding: 10px; flex-grow: 1;">
                        @if ($billingTerms ?? null)
                            @php
                                $formatMinor = static fn ($minor) => sprintf('£%d.%02d', intdiv($minor, 100), $minor % 100);
                                $amount = $formatMinor((int) $billingTerms['amount_minor']);
                                // Quote the Founding 50 rate exactly as the plan and card screens do. The accepted
                                // terms record and its hash keep the undiscounted list price.
                                $f50Bps = (($founding50 ?? null) && !empty($founding50['quoted'])) ? (int) $founding50['rate_bps'] : 0;
                                $f50Quote = $f50Bps > 0
                                    ? app(\App\Services\Commercial\DiscountCalculationService::class)->calculate(
                                        (int) $billingTerms['amount_minor'], 'base_subscription', 0,
                                        [['programme_id' => (int) ($founding50['programme']->id ?? 0), 'rate_bps' => $f50Bps]])
                                    : null;
                                $payable = $f50Quote ? $formatMinor((int) $f50Quote['discounted_minor']) : $amount;
                            @endphp
                            <input type="hidden" name="billing_terms_hash" value="{{ hash('sha256', json_encode($billingTerms)) }}">
                            <section class="agreement-summary" aria-labelledby="agreement-billing-title">
                                <h4 id="agreement-billing-title">{{ $billingTerms['plan_name'] }} · {{ $payable }} / month @if ($f50Quote)<span class="agreement-f50">{{ intdiv($f50Bps, 100) }}% off</span>@endif</h4>
                                @if ($f50Quote)<p class="agreement-list mb-0">List price {{ $amount }} / month — the Founding discount is applied automatically.</p>@endif
                                <p class="mb-0">
                                    @if ($billingTerms['trial_months'])
                                        Your one-calendar-month trial starts after approval. By accepting, you authorize Motonos to charge the saved card {{ $payable }} when the trial ends and monthly thereafter.
                                    @else
                                        No free trial. By accepting, you authorize Motonos to charge the saved card {{ $payable }} when your application is approved and monthly thereafter.
                                    @endif
                                </p>
                                @if ($billingTerms['merchant_name'] ?? null)
                                    <p class="mb-0">Billing entity: {{ $billingTerms['merchant_name'] }}</p>
                                @endif
                                @if ($billingTerms['tax_notice'] ?? null)
                                    <p class="mb-0">{{ $billingTerms['tax_notice'] }}</p>
                                @endif
                            </section>
                        @endif

                            <div class="form-group">
                                @if ($hasTerms)
                                    <p id="agreement-document-title" style="font-size: 15px; font-weight: 500;">Please review the Subscription Terms &amp; Conditions before confirming.</p>
                                    <div class="agreement-document" tabindex="0" role="region" aria-labelledby="agreement-document-title">
                                        {!! $termsHtml !!}
                                    </div>
                                @else
                                    <p class="agreement-empty">The full Subscription Terms &amp; Conditions are not currently available. Contact Motonos before continuing.</p>
                                @endif

                                <div class="form-group row {{ $hasTerms ? 'mt-3' : 'mt-1' }}">
                                    <div class="col-md-12">
                                        <div class="custom-control custom-checkbox">
                                            <input type="checkbox" class="custom-control-input" id="is_sub"
                                                {{ $user['profile']['is_sub'] == 1 ? 'checked' : '' }} name="is_sub"
                                                value="1" required @disabled($missingCommercialTerms)>
                                            <label class="custom-control-label" for="is_sub">
                                                @if ($hasTerms)
                                                    I have read and agree to the Subscription Terms &amp; Conditions.
                                                @elseif ($billingTerms ?? null)
                                                    I agree to the subscription billing terms shown above.
                                                @else
                                                    I agree to the subscription terms.
                                                @endif
                                                <span style="color:red">*</span>
                                            </label>
                                        </div>
                                        <p class="text-danger confirm_authorised"
                                            style="display:none; padding-left: 10px; margin-top: 5px;">
                                            You must agree this before proceeding.
                                        </p>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="footers d-flex flex-wrap justify-content-center justify-content-md-end w-100 mt-auto"
                            style="gap: 10px; padding: 15px; ">
                            <a href="{{ route('vender.profile.back', $user['profile']['step']) }}"
                                class="btn btn-dark round btn-min-width" style="color: white !important;">
                                PREVIOUS
                            </a>
                            <button onclick="saveforlater()" type="button" class="btn btn-dark round btn-min-width" @disabled($missingCommercialTerms)>
                                SAVE AND EXIT
                            </button>
                            <button type="button" onclick="submitDetailsForm()" class="btn btn-dark round btn-min-width" @disabled($missingCommercialTerms)>
                                NEXT
                            </button>
                        </div>

                    </form>
                </div>
            </div>
        </div>
    </div>
@endsection

@section('js')
    <script>
        // JS fixed height calculation removed to allow responsive scaling.

        function submitDetailsForm() {
            var checked = $('input[name=is_sub]').is(":checked");

            if (checked === true) {
                $("form").submit();
            } else {
                $('.confirm_authorised').show();
            }
        }

        $('input[type=checkbox]').change(function() {
            var checked = $('input[name=is_sub]').is(":checked");
            console.log(checked)

            if (checked === true) {
                $('.agree').hide();
                $('.confirm_authorised').hide(); // Also hide the validation message when they check it
            } else {
                $('.agree').show();
            }
        });
    </script>

    <script>
        function saveforlater() {
            $('#is_save_later').val(1);
            $("form").submit();
        }
    </script>
@endsection
