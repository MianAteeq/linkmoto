<?php

namespace Modules\Vender\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Commercial\BusinessSubscription;
use App\Models\Commercial\SubscriptionPlan;
use App\Services\Commercial\StripeBilling;
use App\Services\Commercial\ScheduledSubscriptionCollection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class CommercialBillingController extends Controller
{
    public function redeemPromotion(Request $request, StripeBilling $billing, \App\Services\Commercial\PromotionalDiscountService $promotions)
    {
        abort_unless(config('commercial_billing.mode') === 'test', 404);
        $owner = $request->user();
        abort_unless($billing->approvedOwner($owner), 403);
        $data = $request->validate(['promo_code' => ['required', 'string', 'max:64']]);
        $promotions->redeem($owner, $data['promo_code']);

        return redirect()->route('vender.commercial.billing')
            ->with('billing_message', 'Promotion code applied to your business.');
    }

    public function createTestRenewal(Request $request, StripeBilling $billing, ScheduledSubscriptionCollection $collection)
    {
        abort_unless(ScheduledSubscriptionCollection::enabled(), 404);
        $owner = $request->user();
        abort_unless($billing->approvedOwner($owner), 403);
        $subscription = $this->subscription($owner->id);
        abort_unless($subscription?->stripe_subscription_id && $subscription->stripe_customer_id, 404);

        try {
            $result = $collection->requestTestRenewal($billing->client(), $subscription);
            if (is_array($result)) {
                return redirect()->route('vender.commercial.billing')->with('test_invoice_preview', $result);
            }
            $message = $result;
        } catch (\Stripe\Exception\ApiErrorException $exception) {
            report($exception);
            $message = 'Stripe could not start the test renewal. Check Billing history before trying again.';
        }

        return redirect()->route('vender.commercial.billing')->with('billing_message', $message);
    }

    public function saveCollectionDay(Request $request, StripeBilling $billing, ScheduledSubscriptionCollection $collection)
    {
        abort_unless(ScheduledSubscriptionCollection::enabled(), 404);
        $owner = $request->user();
        abort_unless($billing->approvedOwner($owner), 403);
        $profile = $owner->profile;
        $subscription = $this->subscription($owner->id);
        abort_unless($subscription?->stripe_subscription_id && $subscription->current_period_end && $profile, 409);

        $data = $request->validate([
            'collection_day' => ['required', 'integer', 'between:0,31'],
            'authorize_collection' => ['accepted'],
        ]);
        $collection->savePaymentDay($profile, $subscription->current_period_end, (int) $data['collection_day']);

        return redirect()->route('vender.commercial.billing')
            ->with('billing_message', 'Monthly payment day saved for future renewal invoices.');
    }

    public function show(Request $request, StripeBilling $billing)
    {
        $business = $request->user();
        abort_unless($billing->approvedOwner($business), 403);
        $subscription = $this->subscription($business->id);
        $capacity = $subscription ? app(\App\Services\Commercial\TradeUnitCapacityService::class)->summary($subscription) : null;
        $pendingInitial = !$subscription ? BusinessSubscription::where('business_id', $business->id)
            ->where('product_area', 'motonos')->whereNull('activated_at')->whereNotNull('stripe_subscription_id')
            ->latest('id')->first() : null;
        $initialInvoice = $pendingInitial ? DB::table('commercial_subscription_invoices')
            ->where('business_subscription_id', $pendingInitial->id)->latest('id')->first() : null;
        $plan = $subscription
            ? SubscriptionPlan::with('products.features')->find($subscription->plan_id)
            : $billing->selectedPlan($business);
        $price = $plan ? $billing->eligiblePrice($plan) : null;
        $discountPreview = $subscription && \Illuminate\Support\Facades\Schema::hasTable('discount_programmes')
            ? app(\App\Services\Commercial\BusinessDiscounts::class)->quote($subscription,
                (int) $subscription->base_price_snapshot, 'base_subscription', 0, \Carbon\CarbonImmutable::now('UTC'))
            : null;
        $subscriptionInterval = $subscription?->price_id
            ? \App\Models\Commercial\PlanPrice::whereKey($subscription->price_id)->value('billing_interval')
            : null;
        // Hub booking fees already earned (checked in) but not yet invoiced ride on the next
        // renewal invoice, so surface them next to the Trade Unit capacity projection.
        $pendingHubFees = $subscription && \Illuminate\Support\Facades\Schema::hasTable('hub_booking_fees')
            ? DB::table('hub_booking_fees')->where('business_id', $business->id)
                ->where('eligibility_status', 'eligible')
                ->whereIn('collection_status', ['uncollected', 'accrued'])
                ->selectRaw('COUNT(*) as fee_count, COALESCE(SUM(net_minor), 0) as net_minor')->first()
            : null;
        $scheduledCollection = ScheduledSubscriptionCollection::enabled() && $subscription?->stripe_subscription_id;
        $collectionDay = $scheduledCollection ? $business->profile?->subscription_collection_day : null;
        $paymentDayOptions = $scheduledCollection && $subscription->current_period_end
            ? ScheduledSubscriptionCollection::paymentDayOptions($subscription->current_period_end)
            : [];
        $invoices = $subscription
            ? DB::table('commercial_subscription_invoices as invoice')->where('invoice.business_subscription_id', $subscription->id)
                ->select('invoice.*')->when($scheduledCollection, fn ($query) => $query
                    ->leftJoin('commercial_scheduled_collections as collection', 'collection.stripe_invoice_id', '=', 'invoice.stripe_invoice_id')
                    ->addSelect('collection.collect_at', 'collection.status as collection_status'))
                ->latest('invoice.period_start')->paginate(15)
            : collect();

        $cardVerified = (bool) $business->profile?->commercial_card_verified_at;
        $activationReady = !$business->profile?->requested_commercial_plan_id && !$cardVerified
            && config('commercial_billing.enabled') && config('commercial_billing.webhook_secret') && $price?->stripe_price_id
            && !$subscription && !\Modules\Vender\Entities\PackageSubscription::where('vender_id', $business->id)->where('is_active', 1)->exists();
        $trialMonths = BusinessSubscription::where('business_id', $business->id)->whereNotNull('trial_started_at')->exists()
            ? 0 : ($plan?->free_period_months ?? 0);
        $alternativePlans = $subscription?->access_status === 'active' && !$subscription->cancel_at_period_end
            ? SubscriptionPlan::where('active', true)->where('public', true)
                ->when(!($subscription->stripe_status === 'trialing' && $plan && (int) $plan->free_period_months === 0),
                    fn ($query) => $query->where('id', '<>', $subscription->plan_id))
                ->orderBy('display_order')->orderBy('id')->get()
            : collect();
        $requestedChange = $subscription?->requested_price_id && $subscription->requested_plan_id
            ? SubscriptionPlan::find($subscription->requested_plan_id)
            : null;
        // Section 44: the money picture in one grid. Outstanding is summed from the open documents themselves
        // rather than from a status label, credit comes from the account-credit service, and the upcoming amount
        // is a side-effect-free preview from the same calculator that prices a real invoice. The invoice table keys
        // on the subscription, not the business, so the already-owner-scoped subscription is the filter.
        $outstanding = $subscription ? (int) DB::table('commercial_subscription_invoices')
            ->where('business_subscription_id', $subscription->id)->where('status', 'open')->sum('remaining_minor') : 0;
        $availableCredit = $subscription && Schema::hasTable('commercial_business_credits')
            ? app(\App\Services\Commercial\BusinessCreditService::class)->available($business->id) : 0;
        $estimate = $this->estimate($subscription);

        return view('frontend::register-portal.commercial-billing', compact('plan', 'price', 'subscription', 'invoices',
            'activationReady', 'trialMonths', 'cardVerified', 'alternativePlans', 'requestedChange', 'pendingInitial', 'initialInvoice',
            'capacity', 'scheduledCollection', 'collectionDay', 'paymentDayOptions', 'subscriptionInterval', 'discountPreview', 'pendingHubFees',
            'outstanding', 'availableCredit', 'estimate'));
    }

    public function plans(Request $request, StripeBilling $billing)
    {
        $review = $request->routeIs('vender.commercial.plans.review');
        $business = $request->user();
        abort_unless($billing->approvedOwner($business), 403);
        $subscription = $this->subscription($business->id);
        if (!$subscription) {
            $currentPlan = $billing->selectedPlan($business);
            $plans = SubscriptionPlan::where('public', true)->where('active', true)
                ->with(['products.features'])->orderBy('display_order')->orderBy('id')->get();
            $prices = $plans->mapWithKeys(fn ($plan) => [$plan->id => $billing->eligiblePrice($plan)]);
            $quote = null;
            $card = null;
            $cardLookupFailed = false;
            $canChange = false;
            $canManageCard = (bool) config('commercial_billing.portal_configuration');
            $canEmbedCard = false;

            return view('frontend::register-portal.commercial-plans', compact(
                'subscription', 'currentPlan', 'plans', 'prices', 'quote', 'card', 'cardLookupFailed', 'canChange', 'canManageCard', 'canEmbedCard', 'review'
            ));
        }
        $currentPlan = SubscriptionPlan::with('products.features')->findOrFail($subscription->plan_id);
        $plans = $review ? collect() : SubscriptionPlan::where(fn ($query) => $query->whereKey($currentPlan->id)
            ->orWhere(fn ($published) => $published->where('public', true)->where('active', true)))
            ->with(['products.features'])->orderBy('display_order')->orderBy('id')->get();
        $prices = $plans->mapWithKeys(fn ($plan) => [$plan->id => $billing->eligiblePrice($plan)]);
        $quote = $review ? $request->session()->get('commercial_plan_quote') : null;
        if (!$quote || (int) $quote['subscription_id'] !== $subscription->id || now()->timestamp - $quote['date'] > 600
            || $subscription->requested_price_id || (int) $quote['from_price_id'] !== (int) $subscription->price_id) {
            $quote = null;
        }
        if ($review && !$quote) {
            return redirect()->route('vender.commercial.plans')
                ->withErrors(['plan_id' => 'Select a plan to review its current price and payment details.']);
        }
        $card = null;
        $cardLookupFailed = false;
        if ($quote) {
            try {
                $stripe = $billing->client();
                $remote = $stripe->subscriptions->retrieve($subscription->stripe_subscription_id);
                abort_unless($remote->customer === $subscription->stripe_customer_id && $remote->customer === $business->stripe_id, 403);
                $card = $this->defaultCard($stripe, $remote);
            } catch (\Stripe\Exception\ApiErrorException $exception) {
                report($exception);
                $cardLookupFailed = true;
            }
        }
        $canChange = $subscription->access_status === 'active' && !$subscription->cancel_at_period_end
            && !$subscription->requested_price_id && in_array($subscription->stripe_status, ['active', 'trialing'], true);
        $canManageCard = (bool) config('commercial_billing.portal_configuration');
        $mode = config('commercial_billing.mode');
        $canEmbedCard = $quote && !$cardLookupFailed && in_array($mode, ['test', 'live'], true)
            && str_starts_with((string) config('commercial_billing.key'), 'pk_' . $mode . '_');

        return view('frontend::register-portal.commercial-plans', compact(
            'subscription', 'currentPlan', 'plans', 'prices', 'quote', 'card', 'cardLookupFailed', 'canChange', 'canManageCard', 'canEmbedCard', 'review'
        ));
    }

    public function startPlanCard(Request $request, StripeBilling $billing)
    {
        [$record, $stripe, $remote] = $this->planCardContext($request, $billing);
        $intent = $stripe->setupIntents->create([
            'customer' => $remote->customer, 'usage' => 'off_session', 'payment_method_types' => ['card'],
            'metadata' => ['motonos_plan_change_for' => (string) $record->id],
        ]);
        $request->session()->put('plan_change_setup_intent', $intent->id);
        return response()->json(['client_secret' => $intent->client_secret])->header('Cache-Control', 'no-store');
    }

    public function finishPlanCard(Request $request, StripeBilling $billing)
    {
        [$record, $stripe, $remote] = $this->planCardContext($request, $billing);
        $id = $request->query('setup_intent');
        abort_unless(is_string($id) && str_starts_with($id, 'seti_')
            && $id === $request->session()->get('plan_change_setup_intent'), 403);
        $intent = $stripe->setupIntents->retrieve($id, ['expand' => ['payment_method']]);
        $method = $intent->payment_method;
        abort_unless($intent->status === 'succeeded' && $intent->usage === 'off_session'
            && $intent->customer === $remote->customer
            && (string) ($intent->metadata->motonos_plan_change_for ?? '') === (string) $record->id
            && $method instanceof \Stripe\PaymentMethod && $method->type === 'card'
            && $method->customer === $remote->customer, 409, 'Stripe has not verified this card.');
        $stripe->subscriptions->update($remote->id, ['default_payment_method' => $method->id],
            ['idempotency_key' => 'motonos-plan-card-' . $intent->id]);
        $request->session()->forget('plan_change_setup_intent');

        return redirect()->route('vender.commercial.plans.review')->with('plan_card_saved', true);
    }

    private function planCardContext(Request $request, StripeBilling $billing): array
    {
        $quote = $request->session()->get('commercial_plan_quote');
        abort_unless($quote && now()->timestamp - $quote['date'] <= 600, 409, 'Preview the plan again before saving a card.');
        [$record, , , $stripe, $remote] = $this->planChangeContext($request, $billing, $quote['plan_id']);
        abort_unless($record->id === $quote['subscription_id'] && $record->price_id === $quote['from_price_id'], 409);
        return [$record, $stripe, $remote];
    }

    private function defaultCard($stripe, $remote): ?array
    {
        $methodId = $remote->default_payment_method;
        if (!$methodId) {
            $customer = $stripe->customers->retrieve($remote->customer);
            $methodId = $customer->invoice_settings->default_payment_method ?? null;
        }
        if (!$methodId) {
            return null;
        }
        $method = $stripe->paymentMethods->retrieve($methodId);
        if ($method->customer !== $remote->customer || $method->type !== 'card') {
            return null;
        }
        return [
            'brand' => $method->card->brand, 'last4' => $method->card->last4,
            'expiry' => sprintf('%02d/%02d', $method->card->exp_month, $method->card->exp_year % 100),
        ];
    }

    public function requestPlanChange(Request $request, StripeBilling $billing)
    {
        $data = $request->validate(['plan_id' => 'required|integer']);
        [$current, $target, $price, $stripe, $remote] = $this->planChangeContext($request, $billing, (int) $data['plan_id']);
        $date = now()->timestamp;
        $adjustment = 0;
        $endsTrial = $remote->status === 'trialing' && (int) $target->free_period_months === 0;
        if ($endsTrial) {
            $preview = $stripe->invoices->upcoming([
                'customer' => $current->stripe_customer_id,
                'subscription' => $remote->id,
                'subscription_details' => [
                    'items' => [['id' => $current->stripe_subscription_item_id, 'price' => $price->stripe_price_id]],
                    'trial_end' => 'now',
                    'proration_behavior' => 'none',
                ],
            ]);
            abort_unless($preview->currency === 'gbp' && (int) $preview->amount_due > 0, 409,
                'Stripe did not return an amount for ending the trial. Contact Motonos before proceeding.');
            $adjustment = (int) $preview->amount_due;
        } elseif ($remote->status === 'active') {
            $preview = $stripe->invoices->upcoming([
                'customer' => $current->stripe_customer_id,
                'subscription' => $remote->id,
                'subscription_items' => [['id' => $current->stripe_subscription_item_id, 'price' => $price->stripe_price_id]],
                'subscription_proration_date' => $date,
                'subscription_proration_behavior' => 'always_invoice',
            ]);
            abort_if($preview->lines->has_more, 409, 'This subscription needs a manual billing review.');
            $hasProration = false;
            foreach ($preview->lines->data as $line) {
                if ($line->proration && (int) $line->period->start === $date) {
                    $hasProration = true;
                    $adjustment += (int) $line->amount;
                    foreach ($line->tax_amounts ?? [] as $tax) {
                        if (!$tax->inclusive) {
                            $adjustment += (int) $tax->amount;
                        }
                    }
                }
            }
            abort_if(!$hasProration && (int) $price->amount_minor !== (int) $current->base_price_snapshot,
                409, 'Stripe did not return a price adjustment. Try again before confirming.');
        }

        $request->session()->put('commercial_plan_quote', [
            'ref' => (string) \Illuminate\Support\Str::uuid(), 'business_id' => $current->business_id,
            'subscription_id' => $current->id, 'from_price_id' => $current->price_id,
            'plan_id' => $target->id, 'price_id' => $price->id, 'name' => $target->name,
            'monthly_minor' => $price->amount_minor, 'adjustment_minor' => $adjustment,
            'date' => $date, 'status' => $remote->status, 'period_end' => $remote->current_period_end,
            'ends_trial' => $endsTrial,
        ]);

        return redirect()->route('vender.commercial.plans.review');
    }

    public function confirmPlanChange(Request $request, StripeBilling $billing)
    {
        $quote = $request->session()->get('commercial_plan_quote');
        abort_unless($quote && hash_equals($quote['ref'], (string) $request->input('quote'))
            && (int) $quote['business_id'] === $request->user()->id && now()->timestamp - $quote['date'] <= 600,
            409, 'This quote expired. Preview the plan change again.');
        [$current, $target, $price, $stripe, $remote] = $this->planChangeContext($request, $billing, $quote['plan_id']);
        abort_unless($current->id === $quote['subscription_id'] && $current->price_id === $quote['from_price_id']
            && $price->id === $quote['price_id'] && $remote->status === $quote['status']
            && ($remote->status === 'trialing' && (int) $target->free_period_months === 0) === ($quote['ends_trial'] ?? false)
            && $remote->current_period_end === $quote['period_end'], 409, 'Billing changed. Preview the plan change again.');
        if ($quote['adjustment_minor'] > 0 && !$this->defaultCard($stripe, $remote)) {
            return redirect()->route('vender.commercial.plans.review')
                ->withErrors(['plan_id' => 'Add a payment card before confirming this change.']);
        }

        DB::transaction(function () use ($current, $target, $price) {
            $record = BusinessSubscription::lockForUpdate()->findOrFail($current->id);
            abort_unless(!$record->requested_price_id && $record->price_id === $current->price_id
                && $record->access_status === 'active' && !$record->cancel_at_period_end, 409);
            $record->update([
                'requested_plan_id' => $target->id, 'requested_price_id' => $price->id, 'plan_change_requested_at' => now(),
            ]);
        });
        $request->session()->forget('commercial_plan_quote');

        $params = [
            'items' => [['id' => $current->stripe_subscription_item_id, 'price' => $price->stripe_price_id]],
            'proration_behavior' => $remote->status === 'trialing' ? 'none' : 'always_invoice',
        ];
        if (!empty($quote['ends_trial'])) {
            $params['trial_end'] = 'now';
            $params['payment_behavior'] = 'pending_if_incomplete';
        } elseif ($remote->status === 'active') {
            $params['payment_behavior'] = 'pending_if_incomplete';
            $params['proration_date'] = $quote['date'];
        }
        try {
            $updated = $stripe->subscriptions->update($remote->id, $params,
                ['idempotency_key' => 'motonos-plan-change-' . $quote['ref']]);
            app(\App\Http\Controllers\CommercialStripeWebhookController::class)
                ->reconcilePlanChange($stripe, $billing, $current->id);
        } catch (\Stripe\Exception\InvalidRequestException $exception) {
            report($exception);
            return redirect()->route('vender.commercial.plans')
                ->withErrors(['plan_id' => 'Stripe could not confirm this change. Contact Motonos to reconcile the pending change.']);
        }

        if ($updated->pending_update) {
            return redirect()->route('vender.commercial.billing')
                ->with('billing_message', 'Complete payment on the invoice to switch plans.');
        }
        return redirect()->route('vender.commercial.plans')->with('plan_change_completed', $target->id);
    }

    private function planChangeContext(Request $request, StripeBilling $billing, int $targetId): array
    {
        $business = $request->user();
        abort_unless($billing->approvedOwner($business), 403);
        $current = $this->subscription($business->id);
        abort_unless($current && $current->access_status === 'active' && !$current->cancel_at_period_end
            && !$current->requested_price_id && $business->stripe_id
            && $business->stripe_id === $current->stripe_customer_id && $current->stripe_subscription_item_id, 409,
            'This subscription cannot change plans right now.');
        $target = SubscriptionPlan::where('active', true)->where('public', true)->findOrFail($targetId);
        $price = $billing->eligiblePrice($target);
        abort_unless($price?->stripe_price_id, 409, 'Choose a billable plan.');
        $stripe = $billing->client();
        $remote = $stripe->subscriptions->retrieve($current->stripe_subscription_id);
        abort_unless($target->id !== $current->plan_id
            || ($remote->status === 'trialing' && (int) $target->free_period_months === 0), 409, 'Choose a different plan.');
        $item = $remote->items->data[0] ?? null;
        abort_unless($remote->customer === $current->stripe_customer_id
            && in_array($remote->status, ['active', 'trialing'], true) && !$remote->pending_update
            && !$remote->cancel_at_period_end && $remote->collection_method === 'charge_automatically'
            && count($remote->items->data) === 1 && $item?->id === $current->stripe_subscription_item_id
            && $item?->price?->id === $current->stripe_price_id && (int) $item?->quantity === 1, 409,
            'Stripe is still processing this subscription or the billing setup needs review.');
        if ($remote->status === 'active' && $remote->latest_invoice) {
            $invoice = $stripe->invoices->retrieve($remote->latest_invoice);
            abort_if($invoice->status !== 'paid', 409, 'Settle your current invoice before changing plans.');
        }
        $remotePrice = $stripe->prices->retrieve($price->stripe_price_id);
        abort_unless($remotePrice->active && $remotePrice->product === $target->stripe_product_id
            && $remotePrice->currency === 'gbp' && (int) $remotePrice->unit_amount === (int) $price->amount_minor
            && ($remotePrice->recurring->interval ?? null) === 'month' && (int) $remotePrice->recurring->interval_count === 1,
            409, 'The Stripe price differs from the approved catalog.');
        return [$current, $target, $price, $stripe, $remote];
    }

    public function checkout(Request $request, StripeBilling $billing)
    {
        $planId = $request->filled('plan_id') ? $request->integer('plan_id') : null;

        return redirect()->away($billing->checkout($request->user(), $planId));
    }

    public function portal(Request $request, StripeBilling $billing)
    {
        $business = $request->user();
        abort_unless($billing->approvedOwner($business), 403);
        $subscription = $this->subscription($business->id);
        $subscription ??= BusinessSubscription::where('business_id', $business->id)->where('product_area', 'motonos')
            ->where('access_status', 'pending_activation')->whereNotNull('stripe_subscription_id')->latest('id')->first();
        abort_unless($subscription && $business->stripe_id && $business->stripe_id === $subscription->stripe_customer_id, 404);
        $configuration = config('commercial_billing.portal_configuration');
        abort_unless($configuration, 503, 'Billing portal is not configured.');
        $stripe = $billing->client();
        $settings = $stripe->billingPortal->configurations->retrieve($configuration);
        abort_if($settings->features->subscription_cancel->enabled || $settings->features->subscription_update->enabled,
            503, 'The billing portal configuration allows unsupported subscription changes.');
        $session = $stripe->billingPortal->sessions->create([
            'customer' => $subscription->stripe_customer_id, 'configuration' => $configuration,
            'return_url' => route($request->input('return_to') === 'plans' ? 'vender.commercial.plans.review' : 'vender.commercial.billing'),
        ]);

        return redirect()->away($session->url);
    }

    public function cancel(Request $request, StripeBilling $billing)
    {
        $business = $request->user();
        abort_unless($billing->approvedOwner($business), 403);
        $subscription = $this->subscription($business->id);
        abort_unless($subscription && $subscription->stripe_subscription_id && $business->stripe_id
            && $business->stripe_id === $subscription->stripe_customer_id, 404);
        abort_if($subscription->requested_price_id, 409, 'Resolve the pending plan change before cancellation.');
        $stripe = $billing->client();
        $remote = $stripe->subscriptions->retrieve($subscription->stripe_subscription_id);
        abort_unless($remote->customer === $subscription->stripe_customer_id
            && in_array($remote->status, ['active', 'trialing'], true), 409,
            'Only active or trialing subscriptions can be scheduled for cancellation.');
        abort_if($remote->pending_update, 409, 'Resolve the pending plan change before cancellation.');
        if ($remote->status === 'trialing') {
            abort_unless($remote->trial_end > now()->timestamp && $remote->trial_end === $remote->current_period_end, 409,
                'Contact Motonos to verify the end date before cancelling.');
        }
        $updated = $stripe->subscriptions->update($remote->id, ['cancel_at_period_end' => true]);
        abort_unless($updated->cancel_at_period_end, 409, 'Stripe did not confirm the cancellation.');
        $subscription->update(['cancel_at_period_end' => true]);

        return redirect()->route('vender.commercial.billing')->with('billing_message', $remote->status === 'trialing'
            ? 'Cancellation is scheduled for the end of your trial. Your subscription will not convert to a paid plan.'
            : 'Cancellation is scheduled for the end of the current billing period.');
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * Phase 7 documents, from the business side (section 44).
     *
     * Three rules hold every route below together. The business is always the signed-in owner and never a request
     * parameter, so an id belonging to another account is a 404 rather than a page. Every amount is formatted in
     * PHP, because a customer-facing document must not acquire rounding rules in a template. And nothing here can
     * approve, issue, void or refund: a business sees the decision that was made and who made it, and asking for a
     * change means contacting Motonos - which is what keeps the approval separation real rather than decorative.
     */

    /** The statement for this business, on screen. Same service call, filters and figures as the PDF and the CSV. */
    public function statement(Request $request, StripeBilling $billing, \App\Services\Commercial\SubscriptionStatementService $statements, \App\Services\Commercial\Phase7Gates $gates)
    {
        $business = $request->user();
        abort_unless($billing->approvedOwner($business), 403);
        $filters = $this->statementFilters($request);
        // The download links repeat whatever the screen is showing, built here so the template never assembles a
        // query string of its own.
        $downloads = [];
        $query = array_filter([
            'from' => $filters['from'] ?? null,
            'to' => $filters['to'] ?? null,
            'open_items_only' => ($filters['open_items_only'] ?? false) ? '1' : null,
        ], fn ($value) => $value !== null);

        if (($blocked = $this->statementObstacle($gates)) !== '') {
            return view('frontend::register-portal.commercial-statement', compact('filters', 'blocked', 'downloads'));
        }

        try {
            $statement = $statements->data((int) $business->id, $filters);
        } catch (\Throwable $exception) {
            report($exception);

            return view('frontend::register-portal.commercial-statement', [
                'filters' => $filters, 'downloads' => [],
                'blocked' => 'Your statement could not be produced right now. Try again, and contact Motonos billing if it continues.',
            ]);
        }

        $statement['rows'] = array_map(fn (array $row): array => $row + ['href' => $this->documentHref($row)], $statement['rows']);
        $downloads = [
            'pdf' => route('vender.commercial.statement.pdf', $query),
            'csv' => route('vender.commercial.statement.csv', $query),
        ];
        $pendingCharges = $this->pendingNextCycleCharges((int) $business->id);
        // Spread rather than nested, so the screen consumes the identical variable names the printable statement
        // template does. One contract, two renderings.
        return view('frontend::register-portal.commercial-statement', $statement + compact('filters', 'downloads', 'pendingCharges') + ['blocked' => '']);
    }

    /**
     * Unbilled items (extra active trade units and uncollected Hub booking fees) shown for clarity
     * without altering the posted ledger balance.
     */
    private function pendingNextCycleCharges(int $businessId): array
    {
        $items = [];
        $subscription = BusinessSubscription::query()
            ->with('plan')
            ->where('business_id', $businessId)
            ->currentMotonosAccess()
            ->latest('id')
            ->first();

        $activeUnits = (int) \Modules\Vender\Entities\TradingUnit::query()
            ->where('vender_id', $businessId)
            ->whereIn('status', ['ACTIVE', 'Active', 'active', 'APPROVED', 'approved'])
            ->count();
        $includedUnits = (int) ($subscription?->plan?->included_trade_units ?? 1);
        $extraUnits = max(0, $activeUnits - $includedUnits);
        if ($extraUnits > 0) {
            $unitMinor = (int) ($subscription?->plan?->additional_trade_unit_minor ?? 0);
            $items[] = [
                'label' => $extraUnits . ' additional active trade ' . ($extraUnits === 1 ? 'unit' : 'units') . ' (' . $activeUnits . ' active, ' . $includedUnits . ' included)',
                'status' => 'Next monthly invoice',
                'amount_text' => $unitMinor > 0 ? ('£' . number_format(($unitMinor * $extraUnits) / 100, 2) . '/mo + VAT') : 'Included / £0.00',
            ];
        }

        if (Schema::hasTable('hub_booking_fees')) {
            $hubFees = DB::table('hub_booking_fees')
                ->where('business_id', $businessId)
                ->whereIn('collection_status', ['uncollected', 'accrued'])
                ->whereIn('eligibility_status', ['eligible', 'pending'])
                ->orderByDesc('id')
                ->get();

            foreach ($hubFees as $fee) {
                $totalMinor = (int) $fee->net_minor + (int) $fee->vat_minor;
                $items[] = [
                    'label' => 'Hub Connect booking #' . $fee->booking_id . ' fee (£' . number_format(((int) $fee->net_minor) / 100, 2) . ' + VAT)',
                    'status' => $fee->eligibility_status === 'eligible' ? 'Accrued — payable on next invoice' : 'Pending check-in (not billed until Arrived)',
                    'amount_text' => '£' . number_format($totalMinor / 100, 2),
                ];
            }
        }

        return ['items' => $items];
    }

    /**
     * Where a statement line's document lives, so a movement is never a dead end. Types with no business page
     * (account-credit grants) return an empty string rather than a link to a page that would 404.
     */
    private function documentHref(array $row): string
    {
        $id = $row['document_id'] ?? null;

        if ($id === null) {
            return '';
        }

        return match ((string) $row['document_type']) {
            'invoice' => route('vender.commercial.invoice.show', (int) $id),
            'payment' => route('vender.commercial.invoice.receipt', (int) $id),
            'refund', 'credit_note', 'debit_note' => route('vender.commercial.documents.show', ['type' => (string) $row['document_type'], 'document' => (int) $id]),
            default => '',
        };
    }

    public function statementPdf(StripeBilling $billing, \App\Services\Commercial\SubscriptionStatementService $statements, \App\Services\Commercial\Phase7Gates $gates, Request $request)
    {
        $business = $request->user();
        abort_unless($billing->approvedOwner($business), 403);
        $this->assertStatementOpen($gates);

        try {
            return $statements->pdf((int) $business->id, $this->statementFilters($request));
        } catch (\Throwable $exception) {
            report($exception);

            return back()->with('billing_message', 'Your statement could not be rendered right now. Contact Motonos billing.');
        }
    }

    public function statementCsv(StripeBilling $billing, \App\Services\Commercial\SubscriptionStatementService $statements, \App\Services\Commercial\Phase7Gates $gates, Request $request)
    {
        $business = $request->user();
        abort_unless($billing->approvedOwner($business), 403);
        $this->assertStatementOpen($gates);

        try {
            return $statements->csv((int) $business->id, $this->statementFilters($request));
        } catch (\Throwable $exception) {
            report($exception);

            return back()->with('billing_message', 'Your statement could not be exported right now. Contact Motonos billing.');
        }
    }

    /**
     * A receipt is proof of one payment row, so it is read from the payment rather than from the invoice: an invoice
     * can say "paid" for several reasons, and only the transaction says money actually moved.
     */
    public function receipt(Request $request, int $payment, StripeBilling $billing)
    {
        $business = $request->user();
        abort_unless($billing->approvedOwner($business), 403);

        $row = \App\Models\Commercial\PaymentTransaction::forBusiness((int) $business->id)->payments()
            ->whereKey($payment)->firstOrFail();
        $currency = strtoupper((string) $row->currency);
        $invoice = $row->invoice_id
            ? \App\Models\Commercial\BusinessInvoice::forBusiness((int) $business->id)->find($row->invoice_id)
            : null;

        return view('frontend::register-portal.commercial-receipt', [
            'receipt' => [
                'id' => (int) $row->id,
                'number' => $row->number ?: ($row->receipt_number ?: 'Receipt pending for payment #' . $row->id),
                'status' => (string) $row->status,
                'amount' => $this->money((int) $row->amount_minor, $currency),
                'currency' => $currency,
                'method' => $row->payment_method_type ? \Illuminate\Support\Str::headline((string) $row->payment_method_type) : 'Saved payment method',
                'processed' => $row->processed_at
                    ? \Carbon\CarbonImmutable::parse($row->processed_at)->setTimezone('Europe/London')->format('j M Y, H:i') . ' UK'
                    : 'Stripe has not confirmed the date yet',
                'recorded' => \Carbon\CarbonImmutable::parse($row->created_at)->setTimezone('Europe/London')->format('j M Y, H:i') . ' UK',
            ],
            'invoice' => $invoice === null ? null : [
                'number' => $invoice->number ?: 'Invoice ' . $invoice->id,
                'status' => (string) $invoice->status,
                'total' => $this->money((int) $invoice->total_minor, $currency),
                'paid' => $this->money((int) $invoice->paid_minor, $currency),
                'due' => $this->money((int) $invoice->remaining_minor, $currency),
                'href' => route('vender.commercial.invoice.show', $invoice->id),
            ],
            // Identity, not decoration: these are the ids a bank or Stripe support has to look up.
            'proof' => array_filter([
                'Stripe charge' => (string) $row->stripe_charge_id,
                'Payment intent' => (string) $row->stripe_payment_intent_id,
                'Receipt reference' => (string) $row->receipt_number,
            ]),
        ]);
    }

    public function creditNotes(Request $request, StripeBilling $billing)
    {
        return $this->documentList($request, $billing, 'credit_note');
    }

    public function debitNotes(Request $request, StripeBilling $billing)
    {
        return $this->documentList($request, $billing, 'debit_note');
    }

    public function refunds(Request $request, StripeBilling $billing)
    {
        return $this->documentList($request, $billing, 'refund');
    }

    /**
     * One document, addressed by type and id. An invoice is shown as the legal document itself - the same template
     * the PDF and the stored copy render, so a business can never be shown a friendlier version than the one on file.
     */
    public function document(Request $request, string $type, int $document, StripeBilling $billing, \App\Services\Commercial\InvoicePdfService $invoices)
    {
        $business = $request->user();
        abort_unless($billing->approvedOwner($business), 403);
        abort_unless(in_array($type, ['invoice', 'credit_note', 'debit_note', 'refund'], true), 404);

        if ($type === 'invoice') {
            $model = \App\Models\Commercial\BusinessInvoice::forBusiness((int) $business->id)->findOrFail($document);

            return view('vender::finance.invoice', $invoices->data($model));
        }

        return view('frontend::register-portal.commercial-document', $this->documentBundle((int) $business->id, $type, $document));
    }

    /**
     * The list rows for one document kind. Amounts arrive as strings so the template cannot introduce a second
     * rounding convention, and each row links to the document page rather than repeating its detail.
     */
    private function documentList(Request $request, StripeBilling $billing, string $kind)
    {
        $business = $request->user();
        abort_unless($billing->approvedOwner($business), 403);
        $titles = ['credit_note' => 'Credit notes', 'debit_note' => 'Debit notes', 'refund' => 'Refunds'];
        $tables = [
            'credit_note' => 'commercial_credit_notes',
            'debit_note' => 'commercial_debit_notes',
            'refund' => 'commercial_payment_transactions',
        ];
        $available = Schema::hasTable($tables[$kind]);
        // A row links to the document page instead of repeating its detail, so the list and the document can never
        // disagree about a figure. One closure covers every kind because they share a show route.
        $href = fn (int $id): string => route('vender.commercial.documents.show', ['type' => $kind, 'document' => $id]);
        $rows = [];

        if ($kind === 'credit_note' && $available) {
            $rows = \App\Models\Commercial\CreditNote::forBusiness((int) $business->id)->latest('id')->get()
                ->map(fn ($note) => [
                    'href' => $href((int) $note->id),
                    'number' => $note->number ?: 'Draft #' . $note->id,
                    'status' => (string) $note->status,
                    'amount' => $this->money((int) $note->total_minor, strtoupper((string) $note->currency)),
                    'reason' => \Illuminate\Support\Str::headline((string) $note->reason),
                    'when' => $note->issued_at
                        ? \Carbon\CarbonImmutable::parse($note->issued_at)->setTimezone('Europe/London')->toDateString()
                        : \Carbon\CarbonImmutable::parse($note->created_at)->setTimezone('Europe/London')->toDateString(),
                    'detail' => $note->settlement_method
                        ? 'Settled as ' . str_replace('_', ' ', (string) $note->settlement_method)
                        : 'Not settled yet',
                ])->all();
        } elseif ($kind === 'debit_note' && $available) {
            $rows = \App\Models\Commercial\DebitNote::forBusiness((int) $business->id)->latest('id')->get()
                ->map(fn ($note) => [
                    'href' => $href((int) $note->id),
                    'number' => $note->number ?: 'Draft #' . $note->id,
                    'status' => (string) $note->status,
                    'amount' => $this->money((int) $note->total_minor, strtoupper((string) $note->currency)),
                    'reason' => \Illuminate\Support\Str::headline((string) $note->reason),
                    'when' => $note->issued_at
                        ? \Carbon\CarbonImmutable::parse($note->issued_at)->setTimezone('Europe/London')->toDateString()
                        : \Carbon\CarbonImmutable::parse($note->created_at)->setTimezone('Europe/London')->toDateString(),
                    'detail' => str_replace('_', ' ', (string) $note->collection_method) . ' collection',
                ])->all();
        } elseif ($kind === 'refund' && $available) {
            $rows = \App\Models\Commercial\PaymentTransaction::forBusiness((int) $business->id)->refunds()->latest('id')->get()
                ->map(fn ($refund) => [
                    'href' => $href((int) $refund->id),
                    'number' => $refund->number ?: 'Draft #' . $refund->id,
                    'status' => (string) $refund->status,
                    'amount' => $this->money((int) $refund->amount_minor, strtoupper((string) $refund->currency)),
                    'reason' => $refund->credit_note_id ? 'From credit note #' . $refund->credit_note_id : 'Agreed adjustment',
                    'when' => $refund->processed_at
                        ? \Carbon\CarbonImmutable::parse($refund->processed_at)->setTimezone('Europe/London')->toDateString()
                        : \Carbon\CarbonImmutable::parse($refund->created_at)->setTimezone('Europe/London')->toDateString(),
                    'detail' => $refund->failure_reason ?: 'Returned to your original payment method',
                ])->all();
        }

        return view('frontend::register-portal.commercial-documents', [
            'kind' => $kind,
            'title' => $titles[$kind],
            'rows' => $rows,
            'available' => $available,
        ]);
    }

    /**
     * A note or refund as a page the business can read for itself: what it is, what it changed, and the arithmetic
     * that produced the figure. Every value is already a string, and the tax provenance is read from the snapshot the
     * document stored when it was created - so a rate change since then cannot rewrite history on screen.
     */
    private function documentBundle(int $businessId, string $type, int $id): array
    {
        $facts = [];
        $lines = [];
        $totals = [];
        $explain = [];
        // Set by whichever branch runs, so the footer below never reaches across branches for a variable another
        // branch would have defined.
        $number = '';
        $status = '';
        $snapshot = [];

        if ($type === 'credit_note') {
            abort_unless(Schema::hasTable('commercial_credit_notes'), 404);
            $note = \App\Models\Commercial\CreditNote::forBusiness($businessId)->findOrFail($id);
            $currency = strtoupper((string) $note->currency);
            $number = (string) ($note->number ?: 'Draft #' . $note->id);
            $status = (string) $note->status;
            $snapshot = (array) $note->tax_snapshot;
            $descriptions = Schema::hasTable('commercial_invoice_items')
                ? \App\Models\Commercial\InvoiceItem::query()
                    ->whereIn('id', $note->lines->pluck('invoice_item_id')->filter()->all())
                    ->pluck('description', 'id')->all()
                : [];

            foreach ($note->lines as $line) {
                $lines[] = [
                    'description' => (string) ($descriptions[$line->invoice_item_id] ?? 'Credited line #' . $line->invoice_item_id),
                    'quantity' => rtrim(rtrim(number_format((float) $line->quantity, 4), '0'), '.') ?: '1',
                    'net' => $this->money(-(int) $line->net_minor, $currency),
                    'tax' => $this->money(-(int) $line->tax_minor, $currency),
                    'gross' => $this->money(-(int) $line->total_minor, $currency),
                    'rate' => $this->rate((int) $line->tax_rate_bps),
                ];
            }

            $facts = [
                'Reason' => \Illuminate\Support\Str::headline((string) $note->reason),
                'Invoice credited' => $note->invoice_id ? 'Invoice #' . $note->invoice_id : 'Not linked to an invoice',
                'How it settles' => $note->settlement_method ? str_replace('_', ' ', (string) $note->settlement_method) : 'Not settled yet',
                'Issued' => $note->issued_at ? \Carbon\CarbonImmutable::parse($note->issued_at)->setTimezone('Europe/London')->format('j M Y, H:i') . ' UK' : 'Not issued yet',
                'Raised by' => $note->requested_by ? 'Motonos admin #' . $note->requested_by : 'Motonos',
                'Approved by' => $note->approved_by ? 'Motonos admin #' . $note->approved_by : 'awaiting a second approver',
            ];
            $totals = [
                'Credited before VAT' => $this->money(-(int) $note->net_minor, $currency),
                'VAT reversed' => $this->money(-(int) $note->tax_minor, $currency),
                'Total credited' => $this->money(-(int) $note->total_minor, $currency),
            ];
            $explain = $note->note ? [(string) $note->note] : [];
        } elseif ($type === 'debit_note') {
            abort_unless(Schema::hasTable('commercial_debit_notes'), 404);
            $note = \App\Models\Commercial\DebitNote::forBusiness($businessId)->findOrFail($id);
            $currency = strtoupper((string) $note->currency);
            $number = (string) ($note->number ?: 'Draft #' . $note->id);
            $status = (string) $note->status;
            $snapshot = (array) $note->tax_snapshot;

            $lines[] = [
                'description' => (string) ($note->description ?: str_replace('_', ' ', (string) $note->charge_type)),
                'quantity' => '1',
                'net' => $this->money((int) $note->net_minor, $currency),
                'tax' => $this->money((int) $note->tax_minor, $currency),
                'gross' => $this->money((int) $note->total_minor, $currency),
                'rate' => $this->rate((int) $note->tax_rate_bps),
            ];

            $facts = [
                'Reason' => \Illuminate\Support\Str::headline((string) $note->reason),
                'Charge type' => str_replace('_', ' ', (string) $note->charge_type),
                'Collected through' => str_replace('_', ' ', (string) $note->collection_method),
                'Issued' => $note->issued_at ? \Carbon\CarbonImmutable::parse($note->issued_at)->setTimezone('Europe/London')->format('j M Y, H:i') . ' UK' : 'Not issued yet',
                'Collected' => $note->collected_at ? \Carbon\CarbonImmutable::parse($note->collected_at)->setTimezone('Europe/London')->format('j M Y, H:i') . ' UK' : 'Not collected yet',
                'Tax treatment' => str_replace('_', ' ', (string) $note->tax_classification),
            ];
            $totals = [
                'Before VAT' => $this->money((int) $note->net_minor, $currency),
                'VAT' => $this->money((int) $note->tax_minor, $currency),
                'Total added' => $this->money((int) $note->total_minor, $currency),
            ];
            if (!empty($snapshot['calculation'])) {
                $explain[] = (string) $snapshot['calculation'];
            }
            if (!empty($snapshot['reason'])) {
                $explain[] = (string) $snapshot['reason'];
            }
        } else {
            abort_unless(Schema::hasTable('commercial_payment_transactions'), 404);
            $refund = \App\Models\Commercial\PaymentTransaction::forBusiness($businessId)->refunds()->findOrFail($id);
            $currency = strtoupper((string) $refund->currency);
            $number = (string) ($refund->number ?: 'Receipt pending for payment #' . $refund->id);
            $status = (string) $refund->status;

            $facts = [
                'Amount' => $this->money((int) $refund->amount_minor, $currency),
                'Back to' => $refund->payment_method_type ? \Illuminate\Support\Str::headline((string) $refund->payment_method_type) : 'your original payment method',
                'Processed' => $refund->processed_at
                    ? \Carbon\CarbonImmutable::parse($refund->processed_at)->setTimezone('Europe/London')->format('j M Y, H:i') . ' UK'
                    : 'Stripe has not confirmed it yet',
                'Raised by' => 'Motonos',
                'Approved by' => 'Motonos',
            ];
            if ($refund->credit_note_id) {
                $facts['Authorising credit note'] = 'Credit note #' . $refund->credit_note_id;
            }
            $totals = ['Returned' => $this->money((int) $refund->amount_minor, $currency)];
            $explain = $refund->failure_reason
                ? ['Stripe reported: ' . $refund->failure_reason . '. The money has not left yet.']
                : ['A refund follows the card or account that paid. Banks typically take 5-10 working days to show it.'];
        }

        return [
            'kind' => $type,
            'title' => $type === 'credit_note' ? 'Credit note' : ($type === 'debit_note' ? 'Debit note' : 'Refund'),
            'back' => route(['credit_note' => 'vender.commercial.credit-notes', 'debit_note' => 'vender.commercial.debit-notes', 'refund' => 'vender.commercial.refunds'][$type]),
            'document' => [
                'number' => $number,
                'status' => $status,
            ],
            'facts' => $facts,
            'lines' => $lines,
            'totals' => $totals,
            'explain' => $explain,
            'tax' => $this->taxRows($snapshot),
        ];
    }

    /**
     * The stored tax snapshot as display rows. Read from the snapshot the document carries, never recomputed from the
     * current rate card, which is what lets a figure be explained after the rate has moved.
     */
    private function taxRows(array $snapshot): array
    {
        $rows = [];

        foreach ((array) ($snapshot['by_classification'] ?? []) as $bucket) {
            if (! is_array($bucket)) {
                continue;
            }
            $rows[] = [
                'classification' => str_replace('_', ' ', (string) ($bucket['classification'] ?? 'outside_scope')),
                'rate' => $this->rate((int) ($bucket['rate_bps'] ?? 0)),
                'net' => $this->money((int) ($bucket['net_minor'] ?? 0), strtoupper((string) ($snapshot['currency'] ?? 'GBP'))),
                'tax' => $this->money((int) ($bucket['tax_minor'] ?? 0), strtoupper((string) ($snapshot['currency'] ?? 'GBP'))),
            ];
        }

        return $rows;
    }

    /** @return array<string, mixed> only the filters a business is allowed to set; nothing else reaches the service */
    private function statementFilters(Request $request): array
    {
        $filters = [];

        foreach (['from', 'to'] as $key) {
            $value = trim((string) $request->query($key, ''));
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
                $filters[$key] = $value;
            }
        }

        $filters['open_items_only'] = $request->query('open_items_only') === '1';

        return $filters;
    }

    private function statementObstacle(\App\Services\Commercial\Phase7Gates $gates): string
    {
        if (! Schema::hasTable('commercial_financial_ledger')) {
            return 'Statements are not available yet. Contact Motonos billing if you need one now.';
        }

        if (! $gates->open('documents')) {
            return 'Statements are not available yet. Missing approval: ' . implode(', ', $gates->outstanding('documents')) . '.';
        }

        return '';
    }

    /** A download is refused with the reason rather than rendering a page full of dashes. */
    private function assertStatementOpen(\App\Services\Commercial\Phase7Gates $gates): void
    {
        if (($obstacle = $this->statementObstacle($gates)) !== '') {
            abort(503, $obstacle);
        }
    }

    /**
     * What the next cycle is expected to cost, from `InvoiceCalculationService::calculate(..., preview: true)`. A
     * preview writes nothing - no invoice row, no hub-fee reservation, no Stripe call - which is the only reason it
     * is safe to run on a page someone loads out of curiosity.
     *
     * When the calculation cannot be made, the grid reports that instead of showing a guess: an estimate that is
     * quietly wrong is worse for a business planning cash than no estimate at all.
     */
    private function estimate(?BusinessSubscription $subscription): ?array
    {
        if ($subscription === null || $subscription->current_period_end === null) {
            return null;
        }

        try {
            $start = \Carbon\CarbonImmutable::parse((string) $subscription->current_period_end, 'UTC');
            $result = app(\App\Services\Commercial\InvoiceCalculationService::class)
                ->calculate($subscription, $start, $start->addMonthWithoutOverflow(), true);
        } catch (\Throwable $exception) {
            report($exception);

            return null;
        }

        $memo = [];
        foreach ($result->memo as $key => $value) {
            if (is_array($value)) {
                $memo[] = [
                    'label' => ucfirst(str_replace('_', ' ', (string) $key)),
                    'count' => isset($value['count']) ? (int) $value['count'] : (isset($value['quantity']) ? (int) $value['quantity'] : null),
                    'net_minor' => (int) ($value['net_minor'] ?? 0),
                ];
            }
        }

        return [
            'currency' => $result->currency,
            'period_start' => $result->periodStart->toDateString(),
            'period_end' => $result->periodEnd->toDateString(),
            'lines' => array_map(fn (array $line) => [
                'description' => (string) ($line['description'] ?? str_replace('_', ' ', (string) ($line['charge_type'] ?? 'charge'))),
                'basis' => (string) ($line['calculation'] ?? ''),
                'net_minor' => (int) ($line['net_amount'] ?? 0),
                'tax_minor' => (int) ($line['tax_amount'] ?? 0),
                'gross_minor' => (int) ($line['gross_amount'] ?? 0),
            ], $result->lines),
            'payments' => array_map(fn (array $payment) => [
                'description' => (string) ($payment['description'] ?? 'payment'),
                'amount_minor' => (int) ($payment['amount_minor'] ?? 0),
            ], $result->payments()),
            'subtotal_minor' => $result->subtotalMinor(),
            'discount_minor' => $result->discountMinor(),
            'net_minor' => $result->netMinor(),
            'tax_minor' => $result->taxMinor(),
            'total_minor' => $result->totalMinor(),
            'credit_minor' => $result->creditAppliedMinor(),
            'due_minor' => $result->amountDueMinor(),
            'zero' => $result->isZeroValue(),
            'provisional' => ! $result->isFinalizable(),
            'memo' => $memo,
        ];
    }

    /** Minor units as printed money, on the same convention the invoice PDF and the statement use. */
    private function money(int $minor, string $currency): string
    {
        $currency = strtoupper($currency) ?: 'GBP';

        return ($minor < 0 ? '-' : '') . ($currency === 'GBP' ? '£' : $currency . ' ')
            . number_format(abs($minor) / 100, 2);
    }

    /** Basis points as a rate label. Zero is spelled out, because "0%" on a VAT document reads like an error. */
    private function rate(int $bps): string
    {
        return $bps <= 0 ? 'No VAT' : rtrim(rtrim(number_format($bps / 100, 2), '0'), '.') . '%';
    }

    private function subscription(int $businessId): ?BusinessSubscription
    {
        return BusinessSubscription::where('business_id', $businessId)->where('product_area', 'motonos')
            ->whereNotNull('activated_at')->whereIn('access_status', ['active', 'trialing', 'suspended'])
            ->latest('id')->first();
    }
}
