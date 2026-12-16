<?php

namespace App\Http\Controllers;

use App\Models\Commercial\BusinessSubscription;
use App\Models\User;
use App\Services\Commercial\StripeBilling;
use App\Services\Commercial\ScheduledSubscriptionCollection;
use App\Services\Commercial\StripeEventProjectionService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Stripe\Exception\SignatureVerificationException;
use Stripe\Webhook;
use UnexpectedValueException;

class CommercialStripeWebhookController extends Controller
{
    /**
     * Invoice events Phase 7 projects. There is deliberately still only one webhook processor: an
     * invoice event updates the mirror, the subscription state and the Phase 7 lanes in one place, so two
     * handlers can never race each other over the same document.
     */
    private const INVOICE_EVENTS = [
        'invoice.created', 'invoice.finalized', 'invoice.paid', 'invoice.payment_failed',
        'invoice.payment_action_required', 'invoice.voided', 'invoice.marked_uncollectible',
    ];

    public function reconcileVerifiedTrial($stripe, StripeBilling $billing, BusinessSubscription $pending, string $subscriptionId): void
    {
        DB::transaction(function () use ($stripe, $billing, $pending, $subscriptionId) {
            $record = BusinessSubscription::lockForUpdate()->findOrFail($pending->id);
            if ($record->stripe_subscription_id && $record->stripe_subscription_id !== $subscriptionId) {
                throw new UnexpectedValueException('The Business trial already has a different Stripe subscription.');
            }
            $record->stripe_subscription_id = $subscriptionId;
            $this->syncSubscription($stripe, $billing, $record, $subscriptionId);
        });
    }

    public function __invoke(Request $request, StripeBilling $billing)
    {
        $secret = (string) config('commercial_billing.webhook_secret');
        abort_unless($secret !== '', 503);
        try {
            $event = Webhook::constructEvent($request->getContent(), (string) $request->header('Stripe-Signature'), $secret);
        } catch (SignatureVerificationException | UnexpectedValueException $exception) {
            abort(400, 'Invalid Stripe webhook.');
        }
        abort_unless((bool) $event->livemode === (config('commercial_billing.mode') === 'live'), 400);
        $allowedVersions = array_values(array_unique(array_filter([
            (string) config('commercial_billing.api_version'),
            (string) config('commercial_billing.webhook_api_version', ''),
            '2022-11-15',
        ])));
        abort_unless(in_array((string) $event->api_version, $allowedVersions, true), 400, 'Unexpected Stripe webhook API version.');
        $stripe = $billing->client();
        $object = $event->data->object;

        if ($event->type === 'invoice.created' && !isset($event->account)) {
            app(ScheduledSubscriptionCollection::class)->prepare($stripe, $object);
        }

        DB::transaction(function () use ($event, $object, $stripe, $billing) {
            if (!DB::table('commercial_stripe_events')->insertOrIgnore([
                'stripe_event_id' => $event->id, 'type' => $event->type, 'processed_at' => now(),
            ])) {
                return;
            }

            // Hub booking fees reserved for this invoice are settled with it. Runs for manual
            // test invoices too (they carry no subscription), and is idempotent per fee.
            if ($event->type === 'invoice.paid') {
                app(\App\Services\Commercial\HubBookingFeeService::class)->confirmInvoiceCollected($object->id);
            }

            if (in_array($event->type, ['checkout.session.completed', 'checkout.session.expired'], true)) {
                $reference = $object->metadata->internal_checkout_reference ?? null;
                if (!$reference) {
                    return;
                }
                $record = BusinessSubscription::where('checkout_reference', $reference)->lockForUpdate()->first();
                if (!$record) {
                    return;
                }
                $session = $stripe->checkout->sessions->retrieve($object->id);
                if (($record->stripe_checkout_id && $record->stripe_checkout_id !== $session->id)
                    || $session->customer !== $record->stripe_customer_id || $session->mode !== 'subscription') {
                    throw new UnexpectedValueException('Commercial Checkout ownership mismatch.');
                }
                if ($session->status === 'expired' && $record->access_status === 'pending_activation') {
                    $record->update(['stripe_checkout_id' => $session->id, 'access_status' => 'expired']);
                } elseif ($session->status === 'complete' && $session->subscription) {
                    $record->update(['stripe_checkout_id' => $session->id, 'stripe_subscription_id' => $session->subscription]);
                    $this->syncSubscription($stripe, $billing, $record, $session->subscription);
                }
                return;
            }

            if (in_array($event->type, ['customer.subscription.created', 'customer.subscription.updated',
                'customer.subscription.deleted', 'customer.subscription.trial_will_end',
                'customer.subscription.pending_update_applied', 'customer.subscription.pending_update_expired'], true)) {
                $record = BusinessSubscription::where('stripe_subscription_id', $object->id)->lockForUpdate()->first();
                $reference = $object->metadata->internal_checkout_reference ?? null;
                if (!$record && $reference) {
                    $record = BusinessSubscription::where('checkout_reference', $reference)
                        ->where('access_status', 'pending_activation')->whereNull('checkout_expires_at')
                        ->whereNull('stripe_subscription_id')->lockForUpdate()->first();
                    if ($record) {
                        $record->stripe_subscription_id = $object->id;
                    }
                }
                if ($record) {
                    $this->syncSubscription($stripe, $billing, $record, $object->id);
                    if ($event->type === 'customer.subscription.pending_update_expired' && $record->requested_price_id
                        && $event->created >= Carbon::parse($record->plan_change_requested_at)->timestamp
                        && !$stripe->subscriptions->retrieve($object->id)->pending_update) {
                        $record->update(['requested_plan_id' => null, 'requested_price_id' => null, 'plan_change_requested_at' => null]);
                    }
                }
                return;
            }

            if (in_array($event->type, self::INVOICE_EVENTS, true)) {
                // The payload is only a pointer: amounts and status are always read back from Stripe.
                $invoice = $stripe->invoices->retrieve($object->id);
                $record = $invoice->subscription
                    ? BusinessSubscription::where('stripe_subscription_id', $invoice->subscription)->lockForUpdate()->first()
                    : null;
                if ($record) {
                    $this->syncSubscription($stripe, $billing, $record, $invoice->subscription);
                    $this->syncInvoice($record, $invoice);
                    // Once Stripe confirms payment, retire the scheduled collection so the cron never
                    // attempts a duplicate charge. Status is driven by the event, not by the pay call.
                    if ($event->type === 'invoice.paid') {
                        DB::table('commercial_scheduled_collections')->where('stripe_invoice_id', $invoice->id)
                            ->whereIn('status', ['preparing', 'scheduled', 'retrying', 'requires_action'])
                            ->update(['status' => 'paid', 'next_attempt_at' => null, 'updated_at' => now('UTC')]);
                    }
                }
                // Phase 7 lanes: sync/status projection, receipts and the notification dedupe. Reported
                // disagreements become findings; nothing here can finalize or refund a document.
                app(StripeEventProjectionService::class)->projectInvoice($invoice, $record, $event->type);

                return;
            }

            if (str_starts_with($event->type, 'credit_note.')) {
                app(StripeEventProjectionService::class)->projectCreditNote($stripe, $object);

                return;
            }

            if (str_starts_with($event->type, 'refund.')) {
                app(StripeEventProjectionService::class)->projectRefund($stripe, $object);

                return;
            }

            if ($event->type === 'charge.dispute.created') {
                app(StripeEventProjectionService::class)->projectDispute($object);

                return;
            }

            if ($event->type === 'customer.updated') {
                app(StripeEventProjectionService::class)->projectCustomerBalance($stripe, $object);
            }
        }, 3);

        return response()->json(['received' => true]);
    }

    public function reconcilePlanChange($stripe, StripeBilling $billing, int $id): void
    {
        DB::transaction(function () use ($stripe, $billing, $id) {
            $record = BusinessSubscription::lockForUpdate()->findOrFail($id);
            $this->syncSubscription($stripe, $billing, $record, $record->stripe_subscription_id);
        });
    }

    private function syncSubscription($stripe, StripeBilling $billing, BusinessSubscription $record, string $id): void
    {
        $subscription = $stripe->subscriptions->retrieve($id);
        $item = $subscription->items->data[0] ?? null;
        $pendingPrice = $record->requested_price_id
            ? \App\Models\Commercial\PlanPrice::find($record->requested_price_id)
            : null;
        $pendingPlan = $pendingPrice ? \App\Models\Commercial\SubscriptionPlan::find($pendingPrice->plan_id) : null;
        if ($record->activated_at && $pendingPrice && !$subscription->pending_update
            && $pendingPlan && ($subscription->status !== 'trialing' || (int) $pendingPlan->free_period_months > 0)
            && (int) $pendingPrice->plan_id === (int) $record->requested_plan_id
            && $pendingPrice->stripe_price_id === $item?->price?->id
            && in_array($subscription->status, ['active', 'trialing'], true)) {
            $record->fill([
                'plan_id' => $pendingPrice->plan_id, 'price_id' => $pendingPrice->id,
                'stripe_price_id' => $pendingPrice->stripe_price_id,
                'base_price_snapshot' => $pendingPrice->amount_minor,
                'included_trade_units' => $pendingPlan->included_trade_units,
                'requested_plan_id' => null, 'requested_price_id' => null, 'plan_change_requested_at' => null,
            ]);
        }
        if ($subscription->customer !== $record->stripe_customer_id
            || ($subscription->metadata->internal_checkout_reference ?? null) !== $record->checkout_reference
            || (string) ($subscription->metadata->business_id ?? '') !== (string) $record->business_id
            || (!$record->activated_at && ((string) ($subscription->metadata->plan_id ?? '') !== (string) $record->plan_id
                || (string) ($subscription->metadata->pricing_record_id ?? '') !== (string) $record->price_id))
            || count($subscription->items->data) !== 1 || $item?->price?->id !== $record->stripe_price_id
            || (int) $item->quantity !== 1 || (int) $item->price->unit_amount !== (int) $record->base_price_snapshot
            || strtoupper((string) $item->price->currency) !== $record->currency) {
            throw new UnexpectedValueException('Commercial subscription does not match the approved Checkout.');
        }

        $invoice = $subscription->latest_invoice
            ? $stripe->invoices->retrieve($subscription->latest_invoice, ['expand' => ['payment_intent']])
            : null;
        if ($invoice && ($invoice->customer !== $record->stripe_customer_id || $invoice->subscription !== $id)) {
            throw new UnexpectedValueException('Commercial invoice ownership mismatch.');
        }
        if (!$record->activated_at && self::initialAccessReady((int) $record->trial_months, $subscription->status, $invoice?->status)) {
            $owner = User::findOrFail($record->business_id);
            if (!$billing->approvedOwner($owner) || $owner->stripe_id !== $record->stripe_customer_id) {
                throw new UnexpectedValueException('Business is not approved for subscription activation.');
            }
            $paymentMethod = $subscription->default_payment_method;
            if (!$paymentMethod) {
                $customer = $stripe->customers->retrieve($record->stripe_customer_id);
                $paymentMethod = $customer->invoice_settings->default_payment_method ?? null;
            }
            if (!$paymentMethod || $stripe->paymentMethods->retrieve($paymentMethod)->customer !== $record->stripe_customer_id) {
                throw new UnexpectedValueException('Checkout did not attach a Business payment method.');
            }
            if ($record->trial_months > 0) {
                if ($subscription->status !== 'trialing' || !$subscription->trial_start) {
                    throw new UnexpectedValueException('Expected a verified Stripe trial.');
                }
                $trialEnd = StripeBilling::calendarTrialEnd($subscription->trial_start, $record->trial_months);
                if ($trialEnd !== $subscription->trial_end) {
                    $subscription = $stripe->subscriptions->update($id, [
                        'trial_end' => $trialEnd, 'proration_behavior' => 'none',
                    ], ['idempotency_key' => 'motonos-calendar-trial-' . $record->checkout_reference]);
                }
            }
            $record->activated_at = $this->date($subscription->trial_start ?? $subscription->start_date);
            $record->starts_at = $record->activated_at;
            $record->access_status = 'active';
        }

        $record->stripe_status = $subscription->status;
        $record->stripe_subscription_item_id = $item->id;
        $record->trial_started_at = $this->date($subscription->trial_start ?? null);
        $record->trial_ends_at = $this->date($subscription->trial_end ?? null);
        $record->free_until = $record->trial_ends_at;
        $record->current_period_start = $this->date($subscription->current_period_start ?? null);
        $record->current_period_end = $this->date($subscription->current_period_end ?? null);
        $record->billing_anchor_at = $this->date($subscription->billing_cycle_anchor ?? null);
        $record->cancel_at_period_end = (bool) $subscription->cancel_at_period_end;
        if ($subscription->status === 'canceled' && ($subscription->cancellation_details->reason ?? null) !== 'payment_failed') {
            $record->access_status = 'cancelled';
            $record->ends_at = $this->date($subscription->ended_at ?? null) ?? now();
        }
        if ($subscription->status === 'incomplete_expired' && !$record->activated_at) {
            $record->access_status = 'expired';
        }
        $record->save();
        if ($record->wasChanged(['activated_at', 'plan_id']) && $record->activated_at) {
            app(\App\Services\Commercial\Founding50AllocationService::class)->afterVerification((int) $record->business_id);
        }

        if ($invoice) {
            $this->syncInvoice($record, $invoice);
            if (in_array($invoice->status, ['paid', 'open'], true)) {
                app(StripeEventProjectionService::class)->projectInvoice(
                    $invoice,
                    $record,
                    $invoice->status === 'paid' ? 'invoice.paid' : 'invoice.finalized'
                );
            }
            $status = $invoice->status;
            $record->update(['payment_status' => match (true) {
                $subscription->status === 'trialing' && (int) $invoice->total === 0 => 'not_due',
                $status === 'paid' => 'paid',
                $status === 'uncollectible' => 'overdue',
                $invoice->payment_intent instanceof \Stripe\PaymentIntent
                    && $invoice->payment_intent->status === 'requires_action' => 'requires_authentication',
                $status === 'open' && $invoice->attempted && (int) $invoice->amount_remaining > 0 => 'failed',
                default => 'pending',
            }]);
        }
    }

    public static function initialAccessReady(int $trialMonths, string $stripeStatus, ?string $invoiceStatus): bool
    {
        return $trialMonths > 0
            ? $stripeStatus === 'trialing'
            : $stripeStatus === 'active' && $invoiceStatus === 'paid';
    }

    private function syncInvoice(BusinessSubscription $record, $invoice): void
    {
        if ($invoice->customer !== $record->stripe_customer_id || $invoice->subscription !== $record->stripe_subscription_id) {
            throw new UnexpectedValueException('Commercial invoice ownership mismatch.');
        }

        $existing = DB::table('commercial_subscription_invoices')->where('stripe_invoice_id', $invoice->id)->first();
        // A document Motonos computed carries frozen issued amounts, printed lines and ledger entries. Stripe may
        // only update the settlement facts on it; a money disagreement is reported by StripeEventProjectionService
        // instead of overwriting the figures the customer was invoiced for.
        $computed = $existing !== null && $existing->calculation_reference !== null;

        $linePeriod = $invoice->lines->data[0]->period ?? null;
        $periodStart = ($invoice->period_start && $invoice->period_end && $invoice->period_start === $invoice->period_end && !empty($linePeriod?->start) && !empty($linePeriod?->end) && $linePeriod->start < $linePeriod->end)
            ? $this->date($linePeriod->start)
            : ($this->date($invoice->period_start) ?? $record->current_period_start);
        $periodEnd = ($invoice->period_start && $invoice->period_end && $invoice->period_start === $invoice->period_end && !empty($linePeriod?->start) && !empty($linePeriod?->end) && $linePeriod->start < $linePeriod->end)
            ? $this->date($linePeriod->end)
            : ($this->date($invoice->period_end) ?? $record->current_period_end);

        DB::table('commercial_subscription_invoices')->upsert([[
            'stripe_invoice_id' => $invoice->id, 'business_subscription_id' => $record->id,
            'business_id' => $record->business_id,
            'number' => $invoice->number, 'currency' => strtoupper($invoice->currency),
            'subtotal_minor' => $invoice->subtotal, 'tax_minor' => $invoice->tax ?? 0,
            'total_minor' => $invoice->total, 'paid_minor' => $invoice->amount_paid,
            'remaining_minor' => $invoice->amount_remaining, 'status' => $invoice->status,
            'period_start' => $periodStart, 'period_end' => $periodEnd,
            'due_date' => $this->date($invoice->due_date ?? null),
            'paid_at' => $this->date($invoice->status_transitions->paid_at ?? null),
            'invoice_pdf' => $invoice->invoice_pdf, 'hosted_invoice_url' => $invoice->hosted_invoice_url,
            'created_at' => now(), 'updated_at' => now(),
        ]], ['stripe_invoice_id'], $computed
            ? ['status', 'paid_minor', 'remaining_minor', 'due_date', 'paid_at', 'invoice_pdf',
                'hosted_invoice_url', 'updated_at']
            : ['number', 'currency', 'subtotal_minor', 'tax_minor', 'total_minor', 'paid_minor', 'remaining_minor',
                'status', 'period_start', 'period_end', 'due_date', 'paid_at', 'invoice_pdf', 'hosted_invoice_url', 'updated_at']);
    }

    private function date(?int $timestamp): ?Carbon
    {
        return $timestamp ? Carbon::createFromTimestampUTC($timestamp) : null;
    }
}
