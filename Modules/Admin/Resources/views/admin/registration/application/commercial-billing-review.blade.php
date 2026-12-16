@if ($billingReview ?? null)
@php
    $cardVerified = (bool) ($user->profile->commercial_card_verified_at ?? false);
    $terms = $billingReview['terms'] ?? null;
    $subscription = $billingReview['subscription'] ?? null;
    $invoice = $billingReview['invoice'] ?? null;
    $acceptedAt = $billingReview['accepted_at'] ?? null;
    $paidAt = $invoice?->paid_at ?? null;
@endphp
<div class="card default-collapse collapse-icon accordion-icon-rotate mt-2" style="box-shadow: none;">
    <a id="headingCollapseBilling" class="card-header info" style="border: 2px solid black;border-radius: 7px !important;padding: 1.2rem 1rem;color: black !important;" data-toggle="collapse" href="#collapse_billing_review" aria-expanded="true" aria-controls="collapse_billing_review">
        <div class="card-title lead">Commercial Billing &amp; Stripe Status</div>
    </a>
    <div id="collapse_billing_review" role="tabpanel" aria-labelledby="headingCollapseBilling"
        style="border-left: 2px solid black;margin-top: -4px;border-right: 2px solid black;border-bottom: 2px solid black;border-bottom-left-radius: 6px;border-bottom-right-radius: 6px;"
        class="collapse show">
        <div class="card-content">
            <div class="card-body">
                <div class="row">
                    <div class="col-sm-5"><h6 class="mb-0">Application status</h6></div>
                    <div class="col-sm-7 text-secondary">{{ \Illuminate\Support\Str::headline($user->application_status) }}</div>
                </div>
                <hr>
                <div class="row">
                    <div class="col-sm-5"><h6 class="mb-0">Card setup</h6></div>
                    <div class="col-sm-7 text-secondary">{{ $cardVerified ? 'Verified' : 'Not verified' }}</div>
                </div>
                <hr>
                <div class="row">
                    <div class="col-sm-5"><h6 class="mb-0">Billing agreement</h6></div>
                    <div class="col-sm-7 text-secondary">{{ $acceptedAt ? \Carbon\Carbon::parse($acceptedAt)->format('d/m/Y H:i') : 'Not recorded' }}</div>
                </div>
                @if ($terms)
                    <hr>
                    <div class="row">
                        <div class="col-sm-5"><h6 class="mb-0">Accepted price</h6></div>
                        <div class="col-sm-7 text-secondary">{{ $terms['currency'] }} {{ sprintf('%d.%02d', intdiv($terms['amount_minor'], 100), $terms['amount_minor'] % 100) }} / {{ $terms['interval'] }}</div>
                    </div>
                @endif
                @if ($subscription)
                    <hr>
                    <div class="row">
                        <div class="col-sm-5"><h6 class="mb-0">Stripe subscription</h6></div>
                        <div class="col-sm-7 text-secondary">{{ $subscription->stripe_subscription_id ?? 'Pending' }}</div>
                    </div>
                    <hr>
                    <div class="row">
                        <div class="col-sm-5"><h6 class="mb-0">Subscription access</h6></div>
                        <div class="col-sm-7 text-secondary">{{ \Illuminate\Support\Str::headline($subscription->access_status) }}</div>
                    </div>
                    <hr>
                    <div class="row">
                        <div class="col-sm-5"><h6 class="mb-0">Payment status</h6></div>
                        <div class="col-sm-7 text-secondary">{{ \Illuminate\Support\Str::headline($subscription->payment_status) }}</div>
                    </div>
                    <hr>
                    <div class="row">
                        <div class="col-sm-5"><h6 class="mb-0">Latest invoice</h6></div>
                        <div class="col-sm-7 text-secondary">{{ $invoice->status ?? 'No invoice' }}</div>
                    </div>
                    <hr>
                    <div class="row">
                        <div class="col-sm-5"><h6 class="mb-0">Payment recorded</h6></div>
                        <div class="col-sm-7 text-secondary">{{ $paidAt ? \Carbon\Carbon::parse($paidAt)->format('d/m/Y H:i') : '—' }}</div>
                    </div>
                @else
                    <hr>
                    <div class="row">
                        <div class="col-sm-5"><h6 class="mb-0">Subscription access</h6></div>
                        <div class="col-sm-7 text-secondary">Not activated</div>
                    </div>
                    <hr>
                    <div class="row">
                        <div class="col-sm-5"><h6 class="mb-0">Payment status</h6></div>
                        <div class="col-sm-7 text-secondary">No payment due yet</div>
                    </div>
                @endif
            </div>
        </div>
    </div>
</div>
@endif
