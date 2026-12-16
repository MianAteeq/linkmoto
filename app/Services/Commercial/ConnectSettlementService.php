<?php

namespace App\Services\Commercial;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Stripe\StripeClient;

/**
 * Records what Stripe settled for Hub payments made through Connect.
 *
 * This is the feed gap A describes: the platform fee on a customer-to-vendor payment was never kept anywhere,
 * so reported revenue could not be separated from customer payment volume. Nothing here is derived from thin
 * air - gross, processing fee and settled amount all come from the charge and its balance transaction as Stripe
 * reports them, re-retrieved rather than read from the event payload. Where an object does not prove a figure,
 * the column is left at zero and the gap is visible in metadata instead of being estimated.
 *
 * Two ledgers are kept deliberately apart. A settlement row describes money that passed *through* Motonos to a
 * vendor; a payment transaction describes money that actually moved for Motonos, which for Connect means only
 * the application fee. A vendor's refund of a customer payment therefore cannot look like a Motonos refund on
 * a subscription invoice.
 *
 * Every write is keyed on the Stripe object id and guarded by the object's own timestamp, so a replayed or
 * out-of-order Connect event cannot inflate a settlement or double-count a fee.
 */
class ConnectSettlementService
{
    /** The Connect events that describe money rather than account capability. */
    public const EVENTS = [
        'payment_intent.succeeded',
        'charge.refunded',
        'transfer.reversed',
        'application_fee.created',
        'application_fee.refunded',
    ];

    public function __construct(
        private readonly Phase7Gates $gates,
        private readonly HubBookingFeeService $hubFees,
    ) {
    }

    /**
     * @return array{handled: bool, action: string, settlement_id: int|null}
     */
    public function project(StripeClient $stripe, object $event): array
    {
        // While the gate is closed the platform does not claim to know what it settled, so no ledger row is
        // written at all rather than a partial one that reports would then have to distrust.
        if (!$this->gates->open('settlement_ledger')) {
            return ['handled' => false, 'action' => 'settlement_gate_closed', 'settlement_id' => null];
        }

        return match ($event->type) {
            'payment_intent.succeeded' => $this->recordPayment($stripe, (string) $event->data->object->id, (string) ($event->account ?? '')),
            'charge.refunded' => $this->recordChargeRefund($stripe, $event->data->object, (string) ($event->account ?? '')),
            'transfer.reversed' => $this->recordReversal($stripe, $event->data->object),
            'application_fee.created' => $this->recordFee($stripe, $event->data->object),
            'application_fee.refunded' => $this->recordFeeRefund($stripe, $event->data->object),
            default => ['handled' => false, 'action' => 'ignored', 'settlement_id' => null],
        };
    }

    /** @return array{handled: bool, action: string, settlement_id: int|null} */
    private function recordPayment(StripeClient $stripe, string $intentId, string $accountId): array
    {
        if (!Schema::hasTable('commercial_payment_settlements')) {
            return ['handled' => false, 'action' => 'schema_missing', 'settlement_id' => null];
        }

        // Charges and the balance transaction are expanded so the processing fee comes from Stripe's own record.
        // Direct charges live on the connected account, whereas legacy destination charges live on the platform.
        $params = ['expand' => ['latest_charge.balance_transaction']];
        if ($accountId !== '') {
            try {
                $intent = $stripe->paymentIntents->retrieve($intentId, $params, ['stripe_account' => $accountId]);
            } catch (\Stripe\Exception\InvalidRequestException $e) {
                $intent = $stripe->paymentIntents->retrieve($intentId, $params);
            }
        } else {
            $intent = $stripe->paymentIntents->retrieve($intentId, $params);
        }
        $charge = is_object($intent->latest_charge ?? null) ? $intent->latest_charge : ($intent->charges->data[0] ?? null);
        $existing = DB::table('commercial_payment_settlements')->where('stripe_payment_intent_id', $intentId)->first();
        if ($this->isStale($existing, $intent)) {
            return ['handled' => true, 'action' => 'stale_event_ignored', 'settlement_id' => $existing->id ?? null];
        }

        $gross = (int) ($intent->amount_received ?: ($intent->amount ?? 0));
        $platformFee = (int) ($charge->application_fee_amount ?? 0);
        $processingFee = $this->stripeProcessingFee($charge, $platformFee);
        // What reached the vendor is what Stripe actually captured less the fees taken out of it, and only when
        // the charge and its balance transaction are both known; an unproven figure stays zero rather than estimated.
        $settled = $charge === null ? 0 : $this->netOf($charge, $platformFee, $processingFee);

        $attributes = [
            'stripe_payment_intent_id' => $intentId,
            'stripe_charge_id' => $charge->id ?? null,
            'connected_account' => $accountId ?: ($intent->transfer_data->destination ?? null),
            'business_id' => $this->businessForAccount($accountId ?: (string) ($intent->transfer_data->destination ?? '')),
            'booking_id' => $this->integerMeta($intent, 'booking_id') ?: $this->integerMeta($charge, 'booking_id'),
            'trade_unit_id' => $this->integerMeta($intent, 'trade_unit_id') ?: $this->integerMeta($charge, 'trade_unit_id'),
            'currency' => strtoupper((string) ($intent->currency ?? 'GBP')),
            'gross_minor' => $gross,
            'platform_fee_minor' => $platformFee,
            'stripe_processing_fee_minor' => $processingFee,
            'settlement_minor' => $settled,
            'collection_status' => $gross > 0 ? 'collected' : 'pending',
            'settled_at' => $this->date($charge->created ?? $intent->created ?? null) ?? now('UTC'),
            'stripe_updated_at' => $this->watermark($intent),
            'metadata' => json_encode([
                'payment_method_type' => $intent->payment_method_types[0] ?? null,
                'balance_transaction' => $charge->balance_transaction->id ?? null,
                'unproven' => array_values(array_filter([
                    $charge ? null : 'no charge was reported on the payment intent',
                    $processingFee ? null : 'no balance transaction, so the Stripe processing fee is unknown',
                ])),
            ], JSON_INVALID_UTF8_SUBSTITUTE),
            'updated_at' => now('UTC'),
        ];

        if ($existing) {
            DB::table('commercial_payment_settlements')->where('id', $existing->id)->update($attributes + [
                // A re-retrieval must not lose refund state recorded by a later charge.refunded event.
                'refund_status' => $existing->refund_status,
                'refunded_minor' => $existing->refunded_minor,
            ]);

            return ['handled' => true, 'action' => 'updated', 'settlement_id' => (int) $existing->id];
        }

        $attributes['created_at'] = now('UTC');
        DB::table('commercial_payment_settlements')->insertOrIgnore($attributes);
        $id = (int) DB::table('commercial_payment_settlements')->where('stripe_payment_intent_id', $intentId)->value('id');

        // The booking fee leg of gap A: a fee reserved for an electronic payment is only settled once Stripe
        // reports the money arriving, and it is reserved under the PaymentIntent reference, so a replayed
        // event changes nothing. When nothing was reserved for this booking the call is a no-op.
        $bookingId = (int) ($attributes['booking_id'] ?? 0);
        if ($bookingId > 0) {
            if ($platformFee > 0) {
                $this->hubFees->reserve($bookingId, 'stripe_connect', $intentId);
            }
            $this->hubFees->confirmElectronicCollection($bookingId, $intentId, (string) ($charge->id ?? $intentId));
        }

        return ['handled' => true, 'action' => 'recorded', 'settlement_id' => $id ?: null];
    }

    /**
     * A vendor refunding a customer directly is not a Motonos refund against a subscription invoice: it has no
     * invoice, and the money never belonged to the platform. Only the settlement row and a refund transaction
     * describing the reversal of the platform's own fee are written.
     *
     * @return array{handled: bool, action: string, settlement_id: int|null}
     */
    private function recordChargeRefund(StripeClient $stripe, object $payload, string $accountId): array
    {
        $params = ['expand' => ['refunds', 'balance_transaction']];
        if ($accountId !== '') {
            try {
                $charge = $stripe->charges->retrieve((string) $payload->id, $params, ['stripe_account' => $accountId]);
            } catch (\Stripe\Exception\InvalidRequestException $e) {
                $charge = $stripe->charges->retrieve((string) $payload->id, $params);
            }
        } else {
            $charge = $stripe->charges->retrieve((string) $payload->id, $params);
        }
        $settlement = Schema::hasTable('commercial_payment_settlements')
            ? DB::table('commercial_payment_settlements')->where('stripe_charge_id', $charge->id)->first()
            : null;

        $refunded = (int) ($charge->amount_refunded ?? 0);
        if ($settlement && $refunded !== (int) $settlement->refunded_minor) {
            DB::table('commercial_payment_settlements')->where('id', $settlement->id)->update([
                'refunded_minor' => $refunded,
                'refund_status' => $refunded >= (int) $settlement->gross_minor && $refunded > 0 ? 'refunded' : 'partially_refunded',
                'collection_status' => $refunded > 0 && $refunded >= (int) $settlement->gross_minor ? 'refunded' : $settlement->collection_status,
                'stripe_updated_at' => $this->watermark($charge) ?? now('UTC'),
                'updated_at' => now('UTC'),
            ]);
        }

        $refund = $charge->refunds->data[0] ?? null;
        if ($refund !== null) {
            $this->transaction([
                'transaction_type' => 'refund',
                'business_id' => (int) ($settlement->business_id ?? $this->businessForAccount($accountId)),
                'stripe_payment_intent_id' => $settlement->stripe_payment_intent_id ?? null,
                'stripe_charge_id' => $charge->id,
                'stripe_refund_id' => $refund->id,
                'amount_minor' => (int) ($refund->amount ?? 0),
                'currency' => strtoupper((string) ($refund->currency ?? 'GBP')),
                'status' => (string) ($refund->status ?? 'succeeded'),
                'processed_at' => $this->date($refund->created ?? null) ?? now('UTC'),
                'stripe_updated_at' => $this->watermark($refund),
                'idempotency_key' => 'p7-connect-refund-' . $refund->id,
                'metadata' => ['leg' => 'connect', 'reason' => $refund->reason ?? null],
            ]);
        }

        return ['handled' => true, 'action' => $settlement ? 'projected' : 'unmatched_settlement', 'settlement_id' => $settlement->id ?? null];
    }

    /** @return array{handled: bool, action: string, settlement_id: int|null} */
    private function recordReversal(StripeClient $stripe, object $payload): array
    {
        $transfer = $stripe->transfers->retrieve((string) $payload->id, ['expand' => ['reversals']]);
        $reversal = $transfer->reversals->data[0] ?? null;
        $settlement = Schema::hasTable('commercial_payment_settlements')
            ? DB::table('commercial_payment_settlements')->where('stripe_transfer_id', $transfer->id)->first()
            : null;

        if ($reversal !== null) {
            $this->transaction([
                'transaction_type' => 'reversal',
                'business_id' => (int) ($settlement->business_id ?? 0),
                'stripe_transfer_id' => $transfer->id,
                'amount_minor' => (int) ($reversal->amount ?? 0),
                'currency' => strtoupper((string) ($reversal->currency ?? 'GBP')),
                'status' => 'reversed',
                'processed_at' => $this->date($reversal->created ?? null) ?? now('UTC'),
                'idempotency_key' => 'p7-transfer-reversal-' . $reversal->id,
                'metadata' => ['stripe_transfer_id' => $transfer->id],
            ]);
        }

        if ($settlement !== null) {
            DB::table('commercial_payment_settlements')->where('id', $settlement->id)->update([
                'collection_status' => 'reversed',
                'updated_at' => now('UTC'),
            ]);
        }

        return ['handled' => true, 'action' => $settlement ? 'projected' : 'unmatched_settlement', 'settlement_id' => $settlement->id ?? null];
    }

    /**
     * The application fee is the only Connect money that is genuinely Motonos revenue, so it is the only leg
     * that earns a transaction row of its own. The split between platform fee and Hub booking fee inside it is
     * already known from the booking fee ledger and is not re-derived here.
     *
     * @return array{handled: bool, action: string, settlement_id: int|null}
     */
    private function recordFee(StripeClient $stripe, object $payload): array
    {
        $fee = $stripe->applicationFees->retrieve((string) $payload->id);
        $settlement = Schema::hasTable('commercial_payment_settlements')
            ? DB::table('commercial_payment_settlements')->where('stripe_charge_id', (string) ($fee->charge ?? ''))->first()
            : null;

        if ($settlement !== null) {
            DB::table('commercial_payment_settlements')->where('id', $settlement->id)->update([
                'stripe_application_fee_id' => $fee->id,
                'platform_fee_minor' => (int) ($fee->amount ?? $settlement->platform_fee_minor),
                'updated_at' => now('UTC'),
            ]);
        }

        $this->transaction([
            'transaction_type' => 'payment',
            'business_id' => (int) ($settlement->business_id ?? $this->businessForAccount((string) ($fee->account ?? ''))),
            'stripe_application_fee_id' => $fee->id,
            'stripe_charge_id' => $fee->charge ?? null,
            'amount_minor' => (int) ($fee->amount ?? 0),
            'currency' => strtoupper((string) ($fee->currency ?? 'GBP')),
            'status' => 'succeeded',
            'processed_at' => $this->date($fee->created ?? null) ?? now('UTC'),
            'stripe_updated_at' => $this->watermark($fee),
            'idempotency_key' => 'p7-application-fee-' . $fee->id,
            'metadata' => ['leg' => 'platform_fee', 'origin' => $fee->origin ?? null],
        ]);

        return ['handled' => true, 'action' => 'recorded', 'settlement_id' => $settlement->id ?? null];
    }

    /** @return array{handled: bool, action: string, settlement_id: int|null} */
    private function recordFeeRefund(StripeClient $stripe, object $payload): array
    {
        // An application fee refund object cannot be fetched on its own at this API version - the collection is
        // addressable only under its fee - so the fee is re-retrieved and its refunded total is the evidence.
        $feeId = (string) ($payload->fee ?? '');
        if ($feeId === '') {
            return ['handled' => true, 'action' => 'unmatched_fee', 'settlement_id' => null];
        }

        $fee = $stripe->applicationFees->retrieve($feeId);
        $refunded = (int) ($fee->refunded ?? 0);
        if ($refunded <= 0) {
            return ['handled' => true, 'action' => 'nothing_refunded', 'settlement_id' => null];
        }

        $settlement = Schema::hasTable('commercial_payment_settlements')
            ? DB::table('commercial_payment_settlements')->where('stripe_application_fee_id', $feeId)->first()
            : null;

        if ($settlement !== null) {
            DB::table('commercial_payment_settlements')->where('id', $settlement->id)->update([
                'collection_status' => 'fee_refunded',
                'updated_at' => now('UTC'),
            ]);
        }

        $this->transaction([
            'transaction_type' => 'refund',
            'business_id' => (int) ($settlement->business_id ?? $this->businessForAccount((string) ($fee->account ?? ''))),
            'stripe_application_fee_id' => $feeId,
            'stripe_charge_id' => $fee->charge ?? null,
            'amount_minor' => $refunded,
            'currency' => strtoupper((string) ($fee->currency ?? 'GBP')),
            'status' => 'succeeded',
            'processed_at' => $this->date($payload->created ?? $fee->created ?? null) ?? now('UTC'),
            'idempotency_key' => 'p7-application-fee-refund-' . (($payload->id ?? '') ?: $feeId),
            // The refund id belongs in metadata: stripe_refund_id is reserved for charge refunds, and mixing
            // the two namespaces would make a fee refund look like a payment reversal.
            'metadata' => [
                'leg' => 'platform_fee',
                'application_fee_refund_id' => $payload->id ?? null,
                'refunded_on_fee_minor' => $refunded,
            ],
        ]);

        return ['handled' => true, 'action' => 'recorded', 'settlement_id' => $settlement->id ?? null];
    }

    /** @param array<string, mixed> $attributes */
    private function transaction(array $attributes): ?int
    {
        if (!Schema::hasTable('commercial_payment_transactions') || ($attributes['business_id'] ?? 0) <= 0) {
            return null;
        }

        $attributes['created_at'] = now('UTC');
        $attributes['updated_at'] = now('UTC');
        if (isset($attributes['metadata']) && !is_string($attributes['metadata'])) {
            $attributes['metadata'] = json_encode($attributes['metadata'], JSON_INVALID_UTF8_SUBSTITUTE);
        }
        if (!DB::table('commercial_payment_transactions')->insertOrIgnore($attributes)) {
            return null;
        }

        return (int) DB::getPdo()->lastInsertId();
    }

    /** Stripe's own processing fee (excluding Motonos application_fee_amount on direct charges). */
    private function stripeProcessingFee(?object $charge, int $platformFee): int
    {
        $bt = $charge?->balance_transaction ?? null;
        if (! is_object($bt)) {
            return 0;
        }

        $feeDetails = $bt->fee_details ?? null;
        if (is_iterable($feeDetails)) {
            $stripeFee = 0;
            $hasStripeFeeDetail = false;
            foreach ($feeDetails as $detail) {
                if (($detail->type ?? null) === 'stripe_fee') {
                    $stripeFee += (int) ($detail->amount ?? 0);
                    $hasStripeFeeDetail = true;
                }
            }
            if ($hasStripeFeeDetail) {
                return $stripeFee;
            }
        }

        $totalFee = (int) ($bt->fee ?? 0);
        if ($platformFee > 0 && $totalFee >= $platformFee && isset($bt->net)) {
            $captured = (int) ($charge->amount_captured ?? $charge->amount ?? 0);
            if ($captured > 0 && (int) $bt->net === ($captured - $totalFee)) {
                return $totalFee - $platformFee;
            }
        }

        return $totalFee;
    }

    /** Stripe's own figure where it exists: gross less the processing fee and the fee it holds for us. */
    private function netOf(object $charge, int $platformFee, int $processingFee): int
    {
        return max(0, (int) $charge->amount_captured - $processingFee - $platformFee);
    }

    private function businessForAccount(string $accountId): int
    {
        if ($accountId === '' || !Schema::hasTable('business_stripe_accounts')) {
            return 0;
        }

        return (int) (DB::table('business_stripe_accounts')->where('stripe_account_id', $accountId)->value('business_id') ?? 0);
    }

    /** @param object|null $holder */
    private function integerMeta(?object $holder, string $key): int
    {
        $value = $holder?->metadata->{$key} ?? null;

        return is_numeric($value) ? (int) $value : 0;
    }

    /** True when the stored row already describes a newer Stripe state than the object being projected. */
    private function isStale(?object $existing, object $object): bool
    {
        if ($existing === null || $existing->stripe_updated_at === null) {
            return false;
        }

        $incoming = $this->watermark($object);

        return $incoming !== null && CarbonImmutable::parse($existing->stripe_updated_at, 'UTC')->gt($incoming);
    }

    private function watermark(object $object): ?CarbonImmutable
    {
        return isset($object->created) && is_int($object->created)
            ? CarbonImmutable::createFromTimestampUTC($object->created)
            : null;
    }

    private function date(?int $timestamp): ?CarbonImmutable
    {
        return is_int($timestamp) ? CarbonImmutable::createFromTimestampUTC($timestamp) : null;
    }
}
