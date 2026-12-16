<?php

namespace App\Services\Commercial;

use App\Models\Commercial\BusinessSubscription;
use App\Models\Commercial\SubscriptionPlan;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Vender\Entities\PackageSubscription;
use Stripe\StripeClient;
use UnexpectedValueException;

class StripeBilling
{
    public function agreementTerms(User $business): ?array
    {
        $plan = $this->selectedPlan($business);
        $price = $plan ? $this->eligiblePrice($plan) : null;
        if (!$price || !in_array((int) $plan->free_period_months, [0, 1], true)) {
            return null;
        }
        $document = (string) \Modules\Admin\Entities\Setting::where('key', 'subscription_term_condition')->value('value');
        $hasDocument = trim(html_entity_decode(strip_tags($document)), " \t\n\r\0\x0B\u{00A0}") !== '';
        return [
            'version' => 2, 'plan_id' => (int) $plan->id, 'plan_name' => $plan->name, 'price_id' => (int) $price->id,
            'amount_minor' => (int) $price->amount_minor, 'currency' => $price->currency,
            'interval' => $price->billing_interval, 'trial_months' => (int) $plan->free_period_months,
            'included_trade_units' => (int) $plan->included_trade_units,
            'terms_document_hash' => $hasDocument ? hash('sha256', $document) : null,
            'merchant_name' => config('commercial_billing.merchant_name'),
            'tax_notice' => config('commercial_billing.tax_notice'),
        ];
    }

    public function hasAcceptedTerms(User $business): bool
    {
        $terms = $this->agreementTerms($business);
        return !empty($terms['terms_document_hash']) && $this->acceptedTerms($business->id) == $terms;
    }

    private function acceptedTerms(int $businessId): ?array
    {
        $accepted = DB::table('commercial_billing_agreements')->where('business_id', $businessId)->latest('id')->value('terms');
        return $accepted === null ? null : json_decode($accepted, true);
    }

    public function activateVerifiedSubscription(User $business): void
    {
        $this->requireCheckout(str_starts_with((string) config('commercial_billing.webhook_secret'), 'whsec_'),
            'Stripe webhook confirmation is not configured.');
        $stripe = $this->client();
        $pending = DB::transaction(function () use ($business, $stripe) {
            $owner = User::lockForUpdate()->findOrFail($business->id);
            $profile = $owner->profile;
            $this->requireCheckout($this->approvedOwner($owner) && $profile?->commercial_card_verified_at
                && $profile->commercial_setup_intent_id && $owner->stripe_id,
                'An approved Business with a verified card is required.');
            $records = BusinessSubscription::where('business_id', $owner->id)->where('product_area', 'motonos');
            if ((clone $records)->whereIn('access_status', ['active', 'trialing', 'suspended'])->exists()) {
                return null;
            }
            $this->requireCheckout(!PackageSubscription::where('vender_id', $owner->id)->where('is_active', 1)->exists(),
                'Review the existing legacy subscription before activation.');

            $existing = (clone $records)->where('access_status', 'pending_activation')->latest('id')->first();
            if ($existing) {
                $this->requireCheckout(!$existing->stripe_checkout_id && !$existing->checkout_expires_at,
                    'Resolve the previous Checkout session first.');
                $this->requireCheckout($existing->stripe_subscription_id || Carbon::parse($existing->created_at)->gt(now()->subHours(23)),
                    'Reconcile this older activation in Stripe before retrying.');
                return $existing;
            }

            $this->requireCheckout(!(clone $records)->whereNotNull('stripe_subscription_id')->exists(),
                'Resolve the existing Stripe subscription or invoice before starting another.');
            $this->requireCheckout($this->hasAcceptedTerms($owner), 'The Business must accept the current billing terms.');
            $plan = $planId !== null
                ? SubscriptionPlan::where('active', true)->where('public', true)->with(['products.features', 'prices'])->find($planId)
                : $this->selectedPlan($owner);
            $trialMonths = (int) $plan->free_period_months;
            $this->requireCheckout(!$trialMonths || !(clone $records)->whereNotNull('trial_started_at')->exists(),
                'This Business has already used its free trial.');
            $price = $this->eligiblePrice($plan);
            $this->requireCheckout($price && $price->stripe_price_id, 'The selected plan has no synchronized beta price.');
            $accepted = $this->acceptedTerms($owner->id);
            $this->requireCheckout($accepted && (int) $accepted['plan_id'] === (int) $plan->id
                && (int) $accepted['price_id'] === (int) $price->id && (int) $accepted['amount_minor'] === (int) $price->amount_minor
                && (int) $accepted['trial_months'] === $trialMonths && (int) $accepted['included_trade_units'] === (int) $plan->included_trade_units,
                'The selected price or billing terms changed.');
            $remotePrice = $stripe->prices->retrieve($price->stripe_price_id);
            $this->requireCheckout($remotePrice->active && $remotePrice->product === $plan->stripe_product_id
                && (int) $remotePrice->unit_amount === (int) $price->amount_minor && $remotePrice->currency === 'gbp'
                && ($remotePrice->recurring->interval ?? null) === 'month' && (int) $remotePrice->recurring->interval_count === 1,
                'The Stripe price differs from the approved catalog.');

            return BusinessSubscription::create([
                'business_id' => $owner->id, 'plan_id' => $plan->id, 'price_id' => $price->id,
                'access_status' => 'pending_activation', 'starts_at' => now(),
                'checkout_reference' => (string) Str::uuid(),
                'stripe_customer_id' => $owner->stripe_id, 'stripe_price_id' => $price->stripe_price_id,
                'currency' => $price->currency, 'base_price_snapshot' => $price->amount_minor,
                'included_trade_units' => $plan->included_trade_units, 'trial_months' => $trialMonths,
                'payment_status' => $trialMonths ? 'not_due' : 'pending',
                'free_until' => $trialMonths ? Carbon::createFromTimestampUTC(self::calendarTrialEnd(now()->timestamp, $trialMonths)) : null,
            ]);
        });
        if (!$pending) {
            return;
        }

        $profile = $business->fresh()->profile;
        $intent = $stripe->setupIntents->retrieve($profile->commercial_setup_intent_id, ['expand' => ['payment_method']]);
        $method = $intent->payment_method;
        $this->requireCheckout($intent->status === 'succeeded' && $intent->usage === 'off_session'
            && $intent->customer === $pending->stripe_customer_id && $method instanceof \Stripe\PaymentMethod
            && $method->customer === $pending->stripe_customer_id && $method->type === 'card'
            && (string) ($intent->metadata->business_id ?? '') === (string) $pending->business_id
            && (string) ($intent->metadata->plan_id ?? '') === (string) $pending->plan_id,
            'The saved card does not match this Business and plan.');

        $this->requireCheckout(!$profile->commercial_payment_method_id || $profile->commercial_payment_method_id === $method->id,
            'The Stripe payment method differs from the verified card.');
        if ($pending->stripe_subscription_id) {
            app(\App\Http\Controllers\CommercialStripeWebhookController::class)->reconcileVerifiedTrial($stripe, $this, $pending, $pending->stripe_subscription_id);
            return;
        }
        // A Founding 50 membership is normally awarded by the scheduled queue after activation, which
        // is too late to affect the first charge. Award it now so the amount quoted on the checkout
        // screens is the amount actually collected.
        $firstChargeQuote = $this->founding50FirstChargeQuote($pending);
        $discountMinor = (int) ($firstChargeQuote['discount_minor'] ?? 0);
        $accepted = $this->acceptedTerms($pending->business_id);
        $this->requireCheckout($accepted && (int) $accepted['plan_id'] === (int) $pending->plan_id
            && (int) $accepted['price_id'] === (int) $pending->price_id
            && (int) $accepted['amount_minor'] === (int) $pending->base_price_snapshot
            && (int) $accepted['trial_months'] === (int) $pending->trial_months,
            'The pending activation does not match the accepted billing terms.');
        $stripe->customers->update($pending->stripe_customer_id, [
            'invoice_settings' => ['default_payment_method' => $method->id],
        ], ['idempotency_key' => 'motonos-approved-card-' . $pending->checkout_reference]);
        $params = [
            'customer' => $pending->stripe_customer_id,
            'items' => [['price' => $pending->stripe_price_id, 'quantity' => 1]],
            'default_payment_method' => $method->id, 'collection_method' => 'charge_automatically',
            'proration_behavior' => 'none',
            // default_incomplete stops Stripe collecting the creation invoice itself so the charge
            // stays under our verification. Stripe finalizes that invoice to open (never draft), so
            // the Founding 50 reduction rides on a subscription-level once coupon applied at
            // finalization; renewal invoices use the per-line coupon path instead.
            'payment_behavior' => $discountMinor > 0 ? 'default_incomplete' : 'allow_incomplete',
            'metadata' => [
                'business_id' => (string) $pending->business_id, 'plan_id' => (string) $pending->plan_id,
                'pricing_record_id' => (string) $pending->price_id, 'internal_checkout_reference' => $pending->checkout_reference,
            ],
        ];
        if ($discountMinor > 0) {
            $params['discounts'] = [['coupon' => app(StripeRenewalDiscounts::class)
                ->coupon($stripe, (int) $firstChargeQuote['discount_rate_bps'])]];
        }
        if ($stripeTaxRateId = $this->resolveStripeTaxRateId($stripe, 'base_subscription')) {
            $params['default_tax_rates'] = [$stripeTaxRateId];
        }
        if ($pending->trial_months) {
            $trialEnd = Carbon::parse($pending->free_until, config('app.timezone'))->timestamp;
            $this->requireCheckout($trialEnd > now()->addDays(2)->timestamp, 'The pending trial needs manual review.');
            $params['trial_end'] = $trialEnd;
        }
        $remote = $stripe->subscriptions->create($params, ['idempotency_key' => 'motonos-approved-trial-' . $pending->checkout_reference]);
        if ($discountMinor > 0) {
            $this->discountCreationInvoice($stripe, $pending, $remote, $discountMinor);
            $remote = $stripe->subscriptions->retrieve($remote->id);
        }
        app(\App\Http\Controllers\CommercialStripeWebhookController::class)->reconcileVerifiedTrial($stripe, $this, $pending, $remote->id);
    }

    /**
     * The discount entitled for the first billing period, or an empty quote when no Founding 50
     * membership can be awarded. Quoting from the entitlement row (not the checkout guess) keeps the
     * charge and the renewal invoices on one source of truth.
     */
    private function founding50FirstChargeQuote(BusinessSubscription $pending): array
    {
        if (!app(Founding50EligibilityService::class)->stripeCanDiscount()) {
            return [];
        }
        try {
            app(Founding50AllocationService::class)->qualifyForActivation($pending);

            return app(BusinessDiscounts::class)->quote($pending, (int) $pending->base_price_snapshot,
                'base_subscription', 0, CarbonImmutable::now('UTC'));
        } catch (\Throwable $exception) {
            // Never block a legitimate activation over the discount; the undiscounted price is applied.
            report($exception);

            return [];
        }
    }

    /**
     * Verify and collect the subscription's first invoice. The creation invoice arrives finalized
     * (open) carrying the subscription-level once coupon, so the discounted total is verified against
     * the entitlement quote before paying; a draft invoice (trial-less legacy behaviour) still uses
     * the verified line-coupon path shared with renewals. The list price stays untouched on the Stripe
     * price and in the accepted terms, preserving the authorization ceiling the Business agreed to.
     */
    private function discountCreationInvoice($stripe, BusinessSubscription $pending, $remote, int $discountMinor): void
    {
        $invoice = $remote->latest_invoice ? $stripe->invoices->retrieve($remote->latest_invoice) : null;
        if (!$invoice || $invoice->paid || (int) $invoice->amount_due <= 0) {
            return;
        }
        $pending->forceFill([
            'stripe_subscription_id' => $remote->id,
            'stripe_subscription_item_id' => $remote->items->data[0]->id ?? null,
        ])->save();
        if ($invoice->status === 'draft') {
            app(StripeRenewalDiscounts::class)->apply($stripe, $invoice, $pending);
        } elseif ($invoice->status === 'open') {
            $applied = (int) collect($invoice->total_discount_amounts ?? [])->sum('amount');
            $expectedDue = (int) $pending->base_price_snapshot - $discountMinor + (int) ($invoice->tax ?? 0);
            if ($applied !== $discountMinor || (int) $invoice->amount_due !== $expectedDue) {
                throw new UnexpectedValueException('The first invoice does not carry the approved Founding 50 discount.');
            }
        } else {
            throw new UnexpectedValueException('The first invoice is not in a collectable state.');
        }
        $stripe->invoices->pay($invoice->id, ['off_session' => true],
            ['idempotency_key' => 'motonos-activation-charge-' . $pending->checkout_reference]);
    }

    public static function calendarTrialEnd(int $startedAt, int $months): int
    {
        return Carbon::createFromTimestampUTC($startedAt)->setTimezone('Europe/London')
            ->addMonthsNoOverflow($months)->timestamp;
    }

    /**
     * Resolve (or lazily create in Stripe) the active TaxRate ID for a subscription charge type
     * when the Phase 7 tax gate is open and an approved rate is effective.
     */
    public function resolveStripeTaxRateId(StripeClient $stripe, string $chargeType = 'base_subscription'): ?string
    {
        $decision = app(TaxCalculationService::class)->classify($chargeType);
        if (!empty($decision['needs_approval']) || (int) ($decision['rate_bps'] ?? 0) <= 0 || empty($decision['rate_id'])) {
            return null;
        }

        $taxRate = \App\Models\Commercial\TaxRate::query()->find($decision['rate_id']);
        if (!$taxRate) {
            return null;
        }
        if (!empty($taxRate->stripe_tax_rate_id)) {
            return (string) $taxRate->stripe_tax_rate_id;
        }

        $remote = $stripe->taxRates->create([
            'display_name' => $taxRate->name,
            'description' => $taxRate->note ?: $taxRate->name,
            'jurisdiction' => $taxRate->jurisdiction,
            'percentage' => round(((int) $taxRate->rate_bps) / 100, 4),
            'inclusive' => (bool) $taxRate->inclusive,
            'metadata' => [
                'commercial_tax_rate_id' => (string) $taxRate->id,
                'classification' => (string) $taxRate->classification,
            ],
        ], ['idempotency_key' => 'motonos-tax-rate-' . $taxRate->id . '-' . $taxRate->rate_bps]);

        $taxRate->forceFill(['stripe_tax_rate_id' => $remote->id])->save();

        return (string) $remote->id;
    }

    public function client(): StripeClient
    {
        $mode = config('commercial_billing.mode');
        $secret = (string) config('commercial_billing.secret');
        abort_unless(config('commercial_billing.enabled') && in_array($mode, ['test', 'live'], true)
            && preg_match('/^(sk|rk)_' . $mode . '_/', $secret), 503, 'Subscription billing is unavailable.');
        return new StripeClient(['api_key' => $secret, 'stripe_version' => config('commercial_billing.api_version')]);
    }

    public function approvedOwner(User $business): bool
    {
        return (int) $business->vender_id === 0 && $business->application_status === 'ACCEPTED';
    }

    public function selectedPlan(User $business): ?SubscriptionPlan
    {
        return SubscriptionPlan::where('active', true)->where('public', true)
            ->with(['products.features', 'prices'])->find($business->profile?->requested_commercial_plan_id);
    }

    public function eligiblePrice(SubscriptionPlan $plan)
    {
        if ($plan->billing_interval === 'day') {
            return null;
        }
        $now = now();
        return $plan->prices()->where('phase', 'beta')->where('price_type', 'base')
            ->where('currency', 'GBP')->where('billing_interval', 'month')->where('status', 'active')
            ->where('effective_from', '<=', $now)
            ->where(fn ($query) => $query->whereNull('effective_until')->orWhere('effective_until', '>', $now))
            ->latest('effective_from')->first();
    }

    public function checkout(User $business, ?int $planId = null): string
    {
        abort_unless(str_starts_with((string) config('commercial_billing.webhook_secret'), 'whsec_'),
            503, 'Subscription confirmation is not configured.');
        $stripe = $this->client();
        $pending = DB::transaction(function () use ($business, $stripe, $planId) {
            $owner = User::query()->lockForUpdate()->findOrFail($business->id);
            abort_unless($this->approvedOwner($owner), 403);
            if ($planId === null) {
                $this->requireCheckout(!$owner->profile?->requested_commercial_plan_id,
                    'Motonos activates commercial applications after approval. Check your billing status.');
            }
            $subscriptions = BusinessSubscription::where('business_id', $owner->id)->where('product_area', 'motonos');
            $this->requireCheckout(!(clone $subscriptions)->whereIn('access_status', ['active', 'trialing', 'suspended'])->exists(),
                'This Business already has a subscription.');
            if ($planId === null) {
                $this->requireCheckout(!PackageSubscription::where('vender_id', $owner->id)->where('is_active', 1)->exists(),
                    'Contact Motonos to review your existing subscription before activating a new one.');
            }
            $previous = (clone $subscriptions)->where('access_status', 'pending_activation')->latest('id')->first();
            if ($previous) {
                $samePlan = $planId === null || (int) $previous->plan_id === $planId;
                if ($samePlan && $previous->stripe_checkout_id) {
                    try {
                        $session = $stripe->checkout->sessions->retrieve($previous->stripe_checkout_id);
                        if ($session->status !== 'expired') {
                            return $previous;
                        }
                    } catch (\Stripe\Exception\InvalidRequestException $e) {
                        if ($e->getStripeCode() !== 'resource_missing') {
                            throw $e;
                        }
                    }
                } elseif ($samePlan && now()->lt(Carbon::parse($previous->checkout_expires_at)->subMinutes(30))) {
                    return $previous;
                }
                $previous->update(['access_status' => 'expired']);
            }
            $plan = $planId !== null
                ? SubscriptionPlan::where('active', true)->where('public', true)->with(['products.features', 'prices'])->find($planId)
                : $this->selectedPlan($owner);
            $this->requireCheckout((bool) $plan, 'Select an available subscription plan first.');
            $price = $this->eligiblePrice($plan);
            $this->requireCheckout($price && $price->stripe_price_id, 'The selected plan is not ready for Stripe Checkout.');
            $remotePrice = $stripe->prices->retrieve($price->stripe_price_id);
            $this->requireCheckout($remotePrice->active && $remotePrice->product === $plan->stripe_product_id
                && (int) $remotePrice->unit_amount === (int) $price->amount_minor && $remotePrice->currency === 'gbp'
                && ($remotePrice->recurring->interval ?? null) === 'month' && (int) $remotePrice->recurring->interval_count === 1,
                'The Stripe price differs from the approved catalog.');
            $this->requireCheckout($plan->free_period_months <= 1, 'Only the approved one-calendar-month free period is supported.');
            if ($owner->stripe_id) {
                try {
                    $stripe->customers->retrieve($owner->stripe_id);
                } catch (\Stripe\Exception\InvalidRequestException $e) {
                    if ($e->getStripeCode() === 'resource_missing') {
                        $owner->stripe_id = null;
                    } else {
                        throw $e;
                    }
                }
            }
            if (!$owner->stripe_id) {
                $customer = $stripe->customers->create([
                    'name' => $owner->profile?->company_name ?: $owner->name,
                    'email' => $owner->email,
                    'metadata' => ['business_id' => (string) $owner->id],
                ], ['idempotency_key' => 'motonos-business-customer-' . $owner->id . '-' . substr(md5($stripe->getApiKey()), 0, 8)]);
                $owner->stripe_id = $customer->id;
                $owner->save();
            }
            return BusinessSubscription::create([
                'business_id' => $owner->id, 'plan_id' => $plan->id, 'price_id' => $price->id,
                'access_status' => 'pending_activation', 'starts_at' => now(),
                'checkout_reference' => (string) Str::uuid(), 'checkout_expires_at' => now()->addHours(2),
                'stripe_customer_id' => $owner->stripe_id, 'stripe_price_id' => $price->stripe_price_id,
                'currency' => $price->currency, 'base_price_snapshot' => $price->amount_minor,
                'included_trade_units' => $plan->included_trade_units,
                'trial_months' => (clone $subscriptions)->whereNotNull('trial_started_at')->exists() ? 0 : $plan->free_period_months,
            ]);
        });

        if ($pending->stripe_checkout_id) {
            $session = $stripe->checkout->sessions->retrieve($pending->stripe_checkout_id);
            $this->requireCheckout($session->status === 'open' && $session->url, 'Checkout is already completed or expired. Return to billing to check its status.');
            return $session->url;
        }

        $metadata = [
            'business_id' => (string) $pending->business_id, 'plan_id' => (string) $pending->plan_id,
            'pricing_record_id' => (string) $pending->price_id, 'internal_checkout_reference' => $pending->checkout_reference,
        ];
        $subscriptionData = ['metadata' => $metadata];
        if ($pending->trial_months > 0) {
            // Reconcile to calendar months from Stripe's actual trial start before granting access.
            $subscriptionData['trial_period_days'] = 31 * $pending->trial_months;
        }
        $session = $stripe->checkout->sessions->create([
            'mode' => 'subscription', 'customer' => $pending->stripe_customer_id,
            'line_items' => [['price' => $pending->stripe_price_id, 'quantity' => 1]],
            'payment_method_collection' => 'always', 'payment_method_types' => ['card'],
            'expires_at' => Carbon::parse($pending->checkout_expires_at)->timestamp,
            'success_url' => route('vender.commercial.billing', ['checkout' => 'returned']),
            'cancel_url' => route('vender.commercial.billing', ['checkout' => 'cancelled']),
            'metadata' => $metadata, 'subscription_data' => $subscriptionData,
        ], ['idempotency_key' => 'motonos-checkout-' . $pending->checkout_reference]);
        $pending->update(['stripe_checkout_id' => $session->id]);

        return $session->url;
    }

    private function requireCheckout(bool $condition, string $message): void
    {
        if (!$condition) {
            throw ValidationException::withMessages(['checkout' => $message]);
        }
    }
}
