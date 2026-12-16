<?php

namespace App\Services\Commercial;

use App\Models\Commercial\BusinessSubscription;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Modules\Vender\Entities\VendorProfile;
use stdClass;
use Stripe\Exception\CardException;
use Stripe\Invoice;
use Stripe\StripeClient;
use UnexpectedValueException;

class ScheduledSubscriptionCollection
{
    private const MAX_DELAY_DAYS = 9;
    public const PAY_ON_BILLING_DATE = 0;

    public function __construct(private TradeUnitCapacityService $capacity, private HubBookingFeeService $hubFees)
    {
    }

    public static function enabled(): bool
    {
        return config('commercial_billing.scheduled_collection') && config('commercial_billing.mode') === 'test';
    }

    public static function recurringCollectionTime(CarbonImmutable $issuedAt, int $day): CarbonImmutable
    {
        $issuedAt = $issuedAt->setTimezone('Europe/London');
        $month = $issuedAt->startOfMonth();
        $date = $month->day(min($day, $month->daysInMonth))->setTime(9, 0);
        if ($date->isSameDay($issuedAt)) {
            return ($date->isBefore($issuedAt) ? $issuedAt : $date)->utc();
        }
        if ($date->isBefore($issuedAt)) {
            $month = $month->addMonth();
            $date = $month->day(min($day, $month->daysInMonth))->setTime(9, 0);
        }

        return $date->utc();
    }

    public static function paymentDayOptions(string $billingDateUtc): array
    {
        $billingDate = CarbonImmutable::parse($billingDateUtc, 'UTC')->setTimezone('Europe/London');
        $options = [];
        for ($offset = 0; $offset <= self::MAX_DELAY_DAYS; $offset++) {
            $date = $billingDate->addDays($offset);
            $options[$date->day] = $date->format('j M Y');
        }

        return $options;
    }

    public function savePaymentDay(VendorProfile $profile, string $billingDateUtc, int $day): void
    {
        if ($day !== self::PAY_ON_BILLING_DATE && !array_key_exists($day, self::paymentDayOptions($billingDateUtc))) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'collection_day' => 'Choose a payment day within the next invoice’s payment window.',
            ]);
        }
        $updated = VendorProfile::whereKey($profile->id)
            ->whereNull('subscription_collection_consent_at')->whereNull('subscription_collection_day')
            ->update([
                'subscription_collection_day' => $day,
                'subscription_collection_consent_at' => now('UTC'),
            ]);
        abort_unless($updated, 409, 'Contact Motonos admin to change your monthly payment day.');
    }

    public function requestTestRenewal(StripeClient $stripe, BusinessSubscription $subscription): string|array
    {
        abort_unless(self::enabled(), 404);
        $remote = $stripe->subscriptions->retrieve($subscription->stripe_subscription_id);
        abort_unless(!$remote->livemode && $remote->customer === $subscription->stripe_customer_id
            && (string) ($remote->metadata->business_id ?? '') === (string) $subscription->business_id
            && ($remote->metadata->internal_checkout_reference ?? null) === $subscription->checkout_reference, 403);

        if (!in_array($remote->status, ['active', 'trialing'], true) || $remote->cancel_at_period_end) {
            return 'This test subscription is not scheduled to renew.';
        }
        if (!$remote->test_clock) {
            // No test clock: create a real Stripe test invoice that is due today so the collection
            // scheduler can charge the saved card immediately (for testing the auto-charge flow).
            $result = $this->createTestInvoiceDueToday($stripe, $subscription);
            if (isset($result['error'])) {
                return $result['error'];
            }

            return sprintf(
                'Test invoice %s for %s %.2f created and due today. It will be charged from the saved card when the collection scheduler runs (php artisan commercial:collect-scheduled-invoices).',
                $result['number'] ?? $result['invoice_id'],
                $result['currency'],
                $result['total_minor'] / 100
            );
        }

        $clock = $stripe->testHelpers->testClocks->retrieve($remote->test_clock);
        abort_if($clock->livemode, 403);
        if ($clock->status === 'advancing') {
            return 'Stripe is preparing the test renewal. Refresh Billing history in a moment.';
        }
        if ($clock->status !== 'ready' || $remote->current_period_end <= $clock->frozen_time) {
            return 'The Stripe test clock is not ready to advance.';
        }

        if ($remote->latest_invoice) {
            $invoice = $stripe->invoices->retrieve($remote->latest_invoice);
            abort_unless(!$invoice->livemode && $invoice->subscription === $remote->id
                && $invoice->customer === $remote->customer, 403);
            if (in_array($invoice->status, ['draft', 'open'], true)) {
                return 'A test invoice is already in progress. Check Billing history before creating another.';
            }
        }

        $charge = $this->capacity->renewalCharge($subscription, CarbonImmutable::createFromTimestampUTC($remote->current_period_end));
        if ($charge['additional_trade_units'] && $charge['trade_unit_price_minor'] === null) {
            return 'Set an additional Trade Unit price for this plan’s billing interval before creating a test renewal.';
        }

        $stripe->testHelpers->testClocks->advance($clock->id, ['frozen_time' => $remote->current_period_end],
            ['idempotency_key' => 'motonos-test-renewal-' . $remote->id . '-' . $remote->current_period_end]);

        return 'Stripe is preparing the test renewal. Refresh Billing history in a moment.';
    }

    public function createTestInvoiceDueToday(StripeClient $stripe, BusinessSubscription $subscription): array
    {
        abort_unless(self::enabled(), 404);
        abort_unless($subscription->stripe_customer_id, 404);
        $baseMinor = (int) $subscription->base_price_snapshot;
        if ($baseMinor <= 0) {
            return ['error' => 'This subscription has no base amount to invoice.'];
        }

        $issuedAt = CarbonImmutable::now('UTC');
        $charge = $this->capacity->renewalCharge($subscription, $issuedAt);
        if ($charge['additional_trade_units'] && $charge['trade_unit_price_minor'] === null) {
            return ['error' => 'Set an additional Trade Unit price for this plan before creating a test invoice.'];
        }

        $key = 'motonos-test-invoice-' . $subscription->id . '-' . $issuedAt->timestamp;

        // Draft invoice held (auto_advance=false) so nothing charges at creation, flagged as a test
        // invoice so process()/verifyInvoice() will accept it despite a non-cycle billing_reason.
        $invoicePayload = [
            'customer' => $subscription->stripe_customer_id,
            'currency' => 'gbp',
            'auto_advance' => false,
            'metadata' => ['motonos_test_invoice' => $key, 'business_id' => (string) $subscription->business_id],
        ];
        if ($stripeTaxRateId = app(StripeBilling::class)->resolveStripeTaxRateId($stripe, 'base_subscription')) {
            $invoicePayload['default_tax_rates'] = [$stripeTaxRateId];
        }
        $invoice = $stripe->invoices->create($invoicePayload, ['idempotency_key' => $key . '-create']);

        $stripe->invoiceItems->create([
            'customer' => $subscription->stripe_customer_id,
            'invoice' => $invoice->id,
            'currency' => 'gbp',
            'unit_amount' => $baseMinor,
            'quantity' => 1,
            'description' => 'Motonos subscription (test invoice due today)',
        ], ['idempotency_key' => $key . '-base']);

        if ($charge['additional_trade_units'] > 0) {
            $this->attachTradeUnitCharge($stripe, $invoice, (object) $charge);
        }

        // Hub booking fees checked in since the current period started ride on this invoice too.
        $this->attachHubBookingFees($stripe, $invoice, (int) $subscription->business_id,
            CarbonImmutable::parse($subscription->current_period_start ?? $issuedAt->subMonth(), 'UTC'),
            $issuedAt->addSecond());

        $invoice = $stripe->invoices->finalizeInvoice($invoice->id, ['auto_advance' => false],
            ['idempotency_key' => $key . '-finalize']);
        $this->hubFees->confirmInvoiceFinalized($invoice->id);

        // Schedule it due today so collectDue() charges the saved card on the next scheduler run.
        $this->schedules()->insertOrIgnore([
            'business_subscription_id' => $subscription->id,
            'stripe_invoice_id' => $invoice->id,
            'collect_at' => $issuedAt,
            'due_date' => $issuedAt,
            'authorized_by' => $subscription->business_id,
            'consented_at' => $issuedAt,
            'status' => 'scheduled',
            'created_at' => $issuedAt,
            'updated_at' => $issuedAt,
        ] + $charge);

        $this->syncTestInvoice($subscription, $invoice);

        return [
            'invoice_id' => $invoice->id,
            'number' => $invoice->number,
            'total_minor' => (int) $invoice->total,
            'currency' => strtoupper($invoice->currency),
            'status' => $invoice->status,
            'additional_trade_units' => $charge['additional_trade_units'],
        ];
    }

    private function syncTestInvoice(BusinessSubscription $subscription, Invoice $invoice): void
    {
        $date = fn ($timestamp) => $timestamp ? CarbonImmutable::createFromTimestampUTC($timestamp) : null;
        DB::table('commercial_subscription_invoices')->upsert([[
            'stripe_invoice_id' => $invoice->id, 'business_subscription_id' => $subscription->id,
            'number' => $invoice->number, 'currency' => strtoupper($invoice->currency),
            'subtotal_minor' => $invoice->subtotal, 'tax_minor' => $invoice->tax ?? 0,
            'total_minor' => $invoice->total, 'paid_minor' => $invoice->amount_paid,
            'remaining_minor' => $invoice->amount_remaining, 'status' => $invoice->status,
            'period_start' => $date($invoice->period_start), 'period_end' => $date($invoice->period_end),
            'due_date' => $date($invoice->due_date ?? null),
            'paid_at' => $date($invoice->status_transitions->paid_at ?? null),
            'invoice_pdf' => $invoice->invoice_pdf, 'hosted_invoice_url' => $invoice->hosted_invoice_url,
            'created_at' => now(), 'updated_at' => now(),
        ]], ['stripe_invoice_id'], [
            'number', 'currency', 'subtotal_minor', 'tax_minor', 'total_minor', 'paid_minor', 'remaining_minor',
            'status', 'period_start', 'period_end', 'due_date', 'paid_at', 'invoice_pdf', 'hosted_invoice_url', 'updated_at',
        ]);
    }

    public function prepare(StripeClient $stripe, Invoice $eventInvoice): void
    {
        if (!self::enabled() || $eventInvoice->billing_reason !== 'subscription_cycle' || !$eventInvoice->subscription) {
            return;
        }

        $subscription = BusinessSubscription::where('stripe_subscription_id', $eventInvoice->subscription)
            ->whereNotNull('activated_at')->first();
        if (!$subscription) {
            return;
        }

        $schedule = $this->schedules()->where('stripe_invoice_id', $eventInvoice->id)->first();

        $invoice = $stripe->invoices->retrieve($eventInvoice->id);
        $this->verifyInvoice($subscription, $invoice, $eventInvoice->id);

        // Phase 7 guard: a cycle that bills nothing never enters the collection schedule. There is no money to
        // collect, so a scheduled row would only produce a pointless zero-amount charge attempt and, if that
        // attempt failed, an overdue state and retry ladder for money nobody owes. The held draft is finalized
        // with auto_advance off instead, so Stripe settles it without ever raising a PaymentIntent.
        if (!$schedule && $invoice->status === 'draft' && $this->cycleBillsNothing($subscription, $invoice)) {
            $stripe->invoices->finalizeInvoice($invoice->id, ['auto_advance' => false],
                ['idempotency_key' => 'motonos-zero-cycle-' . $invoice->id]);
            return;
        }

        if (!$schedule) {
            if ($invoice->status !== 'draft' || $invoice->collection_method !== 'charge_automatically') {
                throw new UnexpectedValueException('Stripe renewal invoice could not be intercepted before collection.');
            }

            $preference = VendorProfile::where('vender_id', $subscription->business_id)->first();
            $consentedAt = $preference?->subscription_collection_consent_at;
            $issuedAt = CarbonImmutable::createFromTimestampUTC($invoice->created);
            $hasDefault = $consentedAt && CarbonImmutable::parse($consentedAt, 'UTC')->lessThanOrEqualTo($issuedAt);
            // Custom future due date: the vendor's chosen payment day if consented, otherwise the
            // configured default window. The invoice is NOT charged at creation; collectDue() charges
            // the saved default payment method once this due date arrives.
            $dueDate = $this->preferredCollectionTime($preference, $issuedAt) ?? self::defaultDueDate($issuedAt);

            $this->schedules()->insertOrIgnore([
                'business_subscription_id' => $subscription->id,
                'stripe_invoice_id' => $invoice->id,
                'collect_at' => $dueDate,
                'due_date' => $dueDate,
                'authorized_by' => $hasDefault ? $subscription->business_id : null,
                'consented_at' => $hasDefault ? $consentedAt : null,
                'status' => 'preparing',
                'created_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ] + $this->capacity->renewalCharge($subscription, $issuedAt));
            $schedule = $this->schedules()->where('stripe_invoice_id', $invoice->id)->first();
            if (!$schedule) {
                throw new UnexpectedValueException('Could not record the scheduled collection.');
            }
        }
        if ($schedule->status !== 'preparing') {
            return;
        }

        $this->finalizeForCollection($stripe, $invoice, $schedule);
    }

    /**
     * True only when the draft is zero and nothing else is owed for the period. A zero subscription line on its
     * own is not enough: additional Trade Units and accrued hub fees are attached later, in
     * finalizeForCollection(), and skipping the schedule before they are accounted for would silently drop them.
     */
    private function cycleBillsNothing(BusinessSubscription $subscription, Invoice $invoice): bool
    {
        if ((int) $invoice->total !== 0) {
            return false;
        }

        $issuedAt = CarbonImmutable::createFromTimestampUTC($invoice->created ?? now()->timestamp);
        if ((int) ($this->capacity->renewalCharge($subscription, $issuedAt)['additional_trade_units'] ?? 0) > 0) {
            return false;
        }

        return $this->hubFees->pendingInvoiceFees(
            (int) $subscription->business_id,
            CarbonImmutable::createFromTimestampUTC($invoice->period_start ?? $issuedAt->timestamp, 'UTC'),
            CarbonImmutable::createFromTimestampUTC($invoice->period_end ?? $issuedAt->timestamp, 'UTC'),
        )['count'] === 0;
    }

    private function preferredCollectionTime(?VendorProfile $profile, CarbonImmutable $issuedAt): ?CarbonImmutable
    {
        $savedDay = $profile?->subscription_collection_day;
        $consentedAt = $profile?->subscription_collection_consent_at;
        if ($savedDay === null || !$consentedAt
            || CarbonImmutable::parse($consentedAt, 'UTC')->isAfter($issuedAt)) {
            return null;
        }

        $day = (int) $savedDay;
        if ($day === self::PAY_ON_BILLING_DATE) {
            return self::recurringCollectionTime($issuedAt, $issuedAt->setTimezone('Europe/London')->day);
        }
        if ($day < 1 || $day > 31) {
            return null;
        }

        $date = self::recurringCollectionTime($issuedAt, $day);
        $windowEnd = $issuedAt->setTimezone('Europe/London')->addDays(self::MAX_DELAY_DAYS)->endOfDay();

        return $date->isAfter($windowEnd) ? null : $date;
    }

    public static function defaultDueDate(CarbonImmutable $issuedAt): CarbonImmutable
    {
        $days = (int) config('commercial_billing.collection_days_until_due', 7);

        // 0 (or negative) means the invoice is due immediately on issue, so the
        // collection scheduler picks it up on the next tick and charges the saved card now.
        return $days > 0 ? $issuedAt->addDays($days) : $issuedAt;
    }

    public static function nextAttemptAt(int $completedAttempts, ?CarbonImmutable $from = null): ?CarbonImmutable
    {
        $hours = config('commercial_billing.collection_retry_hours', [24, 48]);
        $index = $completedAttempts - 1;
        if ($index < 0 || $index >= count($hours)) {
            return null;
        }

        return ($from ?? CarbonImmutable::now('UTC'))->addHours((int) $hours[$index]);
    }

    private function finalizeForCollection(StripeClient $stripe, Invoice $invoice, stdClass $schedule): void
    {
        if ($invoice->status === 'draft') {
            // Hold the draft so Stripe does not auto-charge, attach the additional service charge,
            // then finalize WITHOUT auto-advance. Collection is deferred to the due date and driven
            // by collectDue(), which explicitly charges the saved default payment method.
            $stripe->invoices->update($invoice->id, ['auto_advance' => false],
                ['idempotency_key' => 'motonos-hold-' . $invoice->id]);
            if ($schedule->additional_trade_units > 0 && $schedule->trade_unit_price_minor === null) {
                $this->schedules()->where('id', $schedule->id)->where('status', 'preparing')
                    ->update(['status' => 'pricing_required', 'updated_at' => now('UTC')]);
                return;
            }
            if ($schedule->additional_trade_units > 0 && $schedule->trade_unit_price_minor > 0) {
                $this->attachTradeUnitCharge($stripe, $invoice, $schedule);
            }
            $subscription = BusinessSubscription::findOrFail($schedule->business_subscription_id);
            // Hub booking fees accrued during the closing billing period are invoiced with the
            // renewal, alongside the subscription and any additional Trade Units.
            $this->attachHubBookingFees($stripe, $invoice, (int) $subscription->business_id,
                CarbonImmutable::createFromTimestampUTC($invoice->period_start),
                CarbonImmutable::createFromTimestampUTC($invoice->period_end));
            if (config('commercial_billing.test_invoice_discounts')) {
                app(StripeRenewalDiscounts::class)->apply($stripe, $invoice, $subscription);
            }
            $invoice = $stripe->invoices->finalizeInvoice($invoice->id, ['auto_advance' => false],
                ['idempotency_key' => 'motonos-finalize-' . $invoice->id]);
            $this->hubFees->confirmInvoiceFinalized($invoice->id);
        }

        $status = match (true) {
            $invoice->status === 'paid' => 'paid',
            $invoice->status === 'open' => 'scheduled',
            default => 'review',
        };
        $this->schedules()->where('id', $schedule->id)->where('status', 'preparing')
            ->update(['status' => $status, 'updated_at' => now('UTC')]);
    }

    private function attachTradeUnitCharge(StripeClient $stripe, Invoice $invoice, stdClass $schedule): void
    {
        $reference = 'motonos-renewal-units-' . $invoice->id;
        foreach ($stripe->invoices->allLines($invoice->id, ['limit' => 100])->autoPagingIterator() as $line) {
            if (($line->metadata->motonos_renewal_charge ?? null) === $reference) {
                return;
            }
        }

        $stripe->invoiceItems->create([
            'customer' => $invoice->customer,
            'invoice' => $invoice->id,
            'currency' => $invoice->currency,
            'unit_amount' => (int) $schedule->trade_unit_price_minor,
            'quantity' => (int) $schedule->additional_trade_units,
            'description' => 'Additional Trade Units',
            'metadata' => ['motonos_renewal_charge' => $reference],
        ], ['idempotency_key' => $reference]);
    }

    private function attachHubBookingFees(StripeClient $stripe, Invoice $invoice, int $businessId, CarbonImmutable $periodStart, CarbonImmutable $periodEnd): void
    {
        $reference = 'motonos-renewal-hub-' . $invoice->id;
        foreach ($this->hubFees->prepareForInvoice($businessId, $periodStart, $periodEnd, $invoice->id) as $fee) {
            // Net amount only: Stripe applies invoice tax to this line exactly as it does to the
            // subscription and Trade Unit lines. Per-booking idempotency keys make retries safe.
            $stripe->invoiceItems->create([
                'customer' => $invoice->customer,
                'invoice' => $invoice->id,
                'currency' => $invoice->currency,
                'unit_amount' => (int) $fee->net_minor,
                'quantity' => 1,
                'description' => 'Hub booking fee (booking #' . $fee->booking_id . ')',
                'metadata' => [
                    'motonos_renewal_charge' => $reference,
                    'motonos_hub_booking_id' => (string) $fee->booking_id,
                ],
            ], ['idempotency_key' => $reference . '-' . $fee->booking_id]);
        }
    }

    public function collectDue(StripeClient $stripe): void
    {
        $now = now('UTC');
        $this->schedules()->where(fn ($pending) => $pending->where('status', 'preparing')
            ->orWhere(fn ($due) => $due->whereIn('status', ['scheduled', 'retrying'])
                ->where('due_date', '<=', $now)
                ->where(fn ($window) => $window->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', $now))))
            ->chunkById(100, function ($schedules) use ($stripe) {
                foreach ($schedules as $schedule) {
                    try {
                        $this->process($stripe, $schedule);
                    } catch (\Throwable $exception) {
                        report($exception);
                    }
                }
            });
    }

    private function process(StripeClient $stripe, stdClass $schedule): void
    {
        $subscription = BusinessSubscription::findOrFail($schedule->business_subscription_id);
        $invoice = $stripe->invoices->retrieve($schedule->stripe_invoice_id);
        $this->verifyInvoice($subscription, $invoice, $schedule->stripe_invoice_id);
        if ($schedule->status === 'preparing') {
            $this->finalizeForCollection($stripe, $invoice, $schedule);
            return;
        }

        // Nothing to do once the invoice is settled or no longer collectible.
        if ($invoice->status === 'paid') {
            $this->schedules()->where('id', $schedule->id)
                ->update(['status' => 'paid', 'next_attempt_at' => null, 'updated_at' => now('UTC')]);
            $this->hubFees->confirmInvoiceCollected($invoice->id);
            return;
        }
        if (in_array($invoice->status, ['void', 'uncollectible'], true)) {
            $this->schedules()->where('id', $schedule->id)
                ->update(['status' => 'voided', 'next_attempt_at' => null, 'updated_at' => now('UTC')]);
            return;
        }
        if ($invoice->status !== 'open') {
            return;
        }

        // Respect the custom due date and any retry backoff window before attempting payment.
        $now = CarbonImmutable::now('UTC');
        $dueDate = $schedule->due_date ? CarbonImmutable::parse($schedule->due_date, 'UTC') : null;
        if (($dueDate && $now->lt($dueDate))
            || ($schedule->next_attempt_at && $now->lt(CarbonImmutable::parse($schedule->next_attempt_at, 'UTC')))) {
            return;
        }

        $max = max(1, (int) config('commercial_billing.collection_max_attempts', 3));
        $attempt = (int) $schedule->payment_attempts + 1;

        // Claim the attempt atomically (optimistic lock on the prior attempt count) so two scheduler
        // runs can never charge the same invoice twice. The per-attempt idempotency key is a second
        // line of defence against a duplicate charge if this process is ever retried.
        $claimed = $this->schedules()->where('id', $schedule->id)
            ->whereIn('status', ['scheduled', 'retrying'])
            ->where('payment_attempts', $schedule->payment_attempts)
            ->update([
                'payment_attempts' => $attempt,
                'first_attempt_at' => $schedule->first_attempt_at ?: $now,
                'last_attempt_at' => $now,
                'updated_at' => $now,
            ]);
        if (!$claimed) {
            return;
        }

        try {
            $paid = $stripe->invoices->pay($invoice->id, ['off_session' => true],
                ['idempotency_key' => 'motonos-scheduled-pay-' . $invoice->id . '-' . $attempt]);
        } catch (CardException $exception) {
            $body = $exception->getJsonBody()['error'] ?? [];
            $this->handleFailedAttempt($schedule, $attempt, $max,
                (string) ($body['decline_code'] ?? $exception->getMessage()));
            return;
        } catch (\Stripe\Exception\ApiErrorException $exception) {
            // Transient API/network error: back off and retry, but do not surface a customer failure
            // until the attempt budget is exhausted.
            $this->handleFailedAttempt($schedule, $attempt, $max, 'transient_error', notify: $attempt >= $max);
            return;
        }

        if ($paid->status === 'paid') {
            $this->schedules()->where('id', $schedule->id)->update([
                'status' => 'paid', 'failure_reason' => null, 'next_attempt_at' => null, 'updated_at' => now('UTC'),
            ]);
            $this->hubFees->confirmInvoiceCollected($invoice->id);
            return;
        }

        // Payment initiated but not settled: distinguish customer authentication (needs a link, do
        // not auto-retry) from a soft failure (retry with backoff). Never mark paid on initiation.
        $latest = $stripe->invoices->retrieve($invoice->id, ['expand' => ['payment_intent']]);
        if (($latest->payment_intent?->status ?? null) === 'requires_action') {
            $this->schedules()->where('id', $schedule->id)->update([
                'status' => 'requires_action', 'failure_reason' => 'requires_authentication',
                'next_attempt_at' => null, 'updated_at' => now('UTC'),
            ]);
            $this->notifyPaymentFailed($schedule, final: false, authentication: true);
            return;
        }
        $this->handleFailedAttempt($schedule, $attempt, $max, 'payment_incomplete');
    }

    private function handleFailedAttempt(stdClass $schedule, int $attempt, int $max, string $reason, bool $notify = true): void
    {
        if ($attempt >= $max) {
            $this->schedules()->where('id', $schedule->id)->update([
                'status' => 'failed', 'failure_reason' => mb_substr($reason, 0, 190),
                'next_attempt_at' => null, 'updated_at' => now('UTC'),
            ]);
            if ($notify) {
                $this->notifyPaymentFailed($schedule, final: true);
            }
            return;
        }
        $this->schedules()->where('id', $schedule->id)->update([
            'status' => 'retrying', 'failure_reason' => mb_substr($reason, 0, 190),
            'next_attempt_at' => self::nextAttemptAt($attempt), 'updated_at' => now('UTC'),
        ]);
    }

    private function notifyPaymentFailed(stdClass $schedule, bool $final, bool $authentication = false): void
    {
        try {
            $subscription = BusinessSubscription::find($schedule->business_subscription_id);
            $user = $subscription ? \App\Models\User::find($subscription->business_id) : null;
            if (!$user) {
                return;
            }
            $invoice = DB::table('commercial_subscription_invoices')
                ->where('stripe_invoice_id', $schedule->stripe_invoice_id)->first();
            $user->notify(new \App\Notifications\RenewalPaymentFailed([
                'number' => $invoice->number ?? $schedule->stripe_invoice_id,
                'amount' => $invoice ? number_format(((int) $invoice->total_minor / 100), 2) . ' ' . $invoice->currency : '',
                'due_date' => $schedule->due_date
                    ? CarbonImmutable::parse($schedule->due_date, 'UTC')->setTimezone('Europe/London')->format('j M Y') : null,
                'url' => $invoice ? route('vender.commercial.invoice.show', $invoice->id) : null,
                'final' => $final,
                'authentication' => $authentication,
            ]));
        } catch (\Throwable $exception) {
            // A notification failure must never block or roll back collection processing.
            report($exception);
        }
    }

    private function verifyInvoice(BusinessSubscription $subscription, Invoice $invoice, string $invoiceId): void
    {
        // Test-mode manual invoices (created via the billing button) carry no subscription and a
        // non-cycle billing_reason, so they are matched only on the explicit test flag + customer.
        $isTestInvoice = self::enabled() && !$invoice->livemode
            && (string) ($invoice->metadata->motonos_test_invoice ?? '') !== ''
            && $invoice->customer === $subscription->stripe_customer_id;
        if ($isTestInvoice) {
            return;
        }
        if ($invoice->id !== $invoiceId || $invoice->customer !== $subscription->stripe_customer_id
            || $invoice->subscription !== $subscription->stripe_subscription_id
            || $invoice->billing_reason !== 'subscription_cycle' || $invoice->livemode) {
            throw new UnexpectedValueException('Scheduled commercial invoice ownership mismatch.');
        }
    }

    private function schedules(): \Illuminate\Database\Query\Builder
    {
        return DB::table('commercial_scheduled_collections');
    }
}
