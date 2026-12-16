<?php

namespace App\Services\Commercial;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Vender\Entities\Booking;
use stdClass;

class HubBookingFeeService
{
    public function __construct(
        private EntitlementService $entitlements,
        private CustomerPaymentFeeCalculator $calculator,
    ) {
    }

    /**
     * Call only from a server-verified Hub Connect booking creation transaction.
     */
    public function registerHubBooking(Booking $booking, int $vatRateBps): void
    {
        DB::transaction(function () use ($booking, $vatRateBps) {
            $booking = Booking::query()->lockForUpdate()->findOrFail($booking->id);
            if ($this->fees()->where('booking_id', $booking->id)->exists()) {
                return;
            }

            $subscription = $this->entitlements->currentSubscription((int) $booking->vender_id);
            abort_unless($subscription?->plan?->code === 'connected'
                && $this->entitlements->hasProduct((int) $booking->vender_id, 'hub_connect'), 403);

            $amounts = $this->calculator->bookingFee($vatRateBps);
            $feeId = $this->fees()->insertGetId([
                'booking_id' => $booking->id,
                'business_id' => $booking->vender_id,
                'trade_unit_id' => $booking->trading_id,
                'origin_subscription_id' => $subscription->id,
                'origin_plan_code' => $subscription->plan->code,
                'eligibility_status' => 'pending',
                'collection_status' => 'uncollected',
                'net_minor' => $amounts['net_minor'],
                'vat_minor' => $amounts['vat_minor'],
                'vat_rate_bps' => $vatRateBps,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->event($feeId, 'origin_recorded', 'booking-origin:' . $booking->id, []);
        }, 3);
    }

    /**
     * The caller must authorize and commit the ARRIVED transition in the same transaction.
     */
    public function recordCheckIn(int $bookingId, string $operation): bool
    {
        return $this->change($bookingId, $operation, 'checked_in', function (stdClass $fee) {
            if (!in_array($fee->eligibility_status, ['pending', 'voided'], true)) {
                return null;
            }

            return ['eligibility_status' => 'eligible', 'checked_in_at' => now('UTC')];
        });
    }

    public function accrueOffline(
        int $bookingId,
        CarbonImmutable $periodStart,
        CarbonImmutable $periodEnd,
        string $operation,
    ): bool {
        return $this->change($bookingId, $operation, 'offline_accrued', function (stdClass $fee) use ($periodStart, $periodEnd) {
            if ($fee->eligibility_status !== 'eligible' || $fee->collection_status !== 'uncollected') {
                return null;
            }

            $checkIn = CarbonImmutable::parse($fee->checked_in_at, 'UTC');
            abort_unless($periodStart <= $checkIn && $checkIn < $periodEnd, 409, 'The billing period must contain the check-in.');

            return [
                'collection_status' => 'accrued',
                'collection_method' => 'subscription_invoice',
                'accrued_at' => now('UTC'),
                'period_start' => $periodStart->utc(),
                'period_end' => $periodEnd->utc(),
            ];
        });
    }

    public function reserve(int $bookingId, string $method, string $reference): bool
    {
        abort_unless(in_array($method, ['stripe_connect', 'subscription_invoice'], true), 422);

        // The operation is scoped per booking: one monthly invoice reference reserves many fees.
        return $this->change($bookingId, 'reservation:' . $reference . ':' . $bookingId, 'collection_reserved', function (stdClass $fee) use ($method, $reference) {
            $available = match ($method) {
                'stripe_connect' => in_array($fee->eligibility_status, ['pending', 'eligible'], true)
                    && in_array($fee->collection_status, ['uncollected', 'accrued'], true),
                'subscription_invoice' => $fee->eligibility_status === 'eligible'
                    && $fee->collection_status === 'accrued',
            };
            if (!$available) {
                return null;
            }

            return [
                'collection_status' => $method === 'stripe_connect'
                    ? 'reserved_for_electronic_payment' : 'reserved_for_monthly_invoice',
                'collection_method' => $method,
                'reservation_reference' => $reference,
            ];
        });
    }

    /** Call only when the verified electronic attempt can no longer settle. */
    public function releaseElectronic(int $bookingId, string $reference): bool
    {
        return $this->change($bookingId, 'release:' . $reference, 'electronic_released', function (stdClass $fee) use ($reference) {
            if ($fee->collection_status !== 'reserved_for_electronic_payment' || $fee->reservation_reference !== $reference) {
                return null;
            }

            return [
                'collection_status' => $fee->accrued_at ? 'accrued' : 'uncollected',
                'collection_method' => $fee->accrued_at ? 'subscription_invoice' : null,
                'reservation_reference' => null,
            ];
        });
    }

    /** Call from settlement processing after verifying the Stripe account, payment and fee amount. */
    public function confirmElectronicCollection(int $bookingId, string $reference, string $paymentReference): bool
    {
        return $this->change($bookingId, 'electronic-collected:' . $reference, 'electronic_collected',
            function (stdClass $fee) use ($reference, $paymentReference) {
                if ($fee->collection_status !== 'reserved_for_electronic_payment' || $fee->reservation_reference !== $reference) {
                    return null;
                }

                return $this->collected($paymentReference);
            });
    }

    /** Call after verifying the allocated invoice has finalized with the expected item. */
    public function confirmMonthlyInvoice(int $bookingId, string $reference, string $invoiceReference): bool
    {
        return $this->change($bookingId, 'invoice-finalized:' . $reference . ':' . $bookingId, 'invoice_finalized',
            function (stdClass $fee) use ($reference, $invoiceReference) {
                if ($fee->collection_status !== 'reserved_for_monthly_invoice' || $fee->reservation_reference !== $reference) {
                    return null;
                }

                return ['collection_status' => 'invoiced', 'collection_reference' => $invoiceReference];
            });
    }

    public function confirmMonthlyCollection(int $bookingId, string $invoiceReference): bool
    {
        return $this->change($bookingId, 'invoice-paid:' . $invoiceReference . ':' . $bookingId, 'invoice_paid',
            function (stdClass $fee) use ($invoiceReference) {
                if ($fee->collection_status !== 'invoiced' || $fee->collection_reference !== $invoiceReference) {
                    return null;
                }

                return $this->collected($invoiceReference);
            });
    }

    /**
     * Accrue every eligible fee checked in during the invoice period and reserve it for the
     * monthly subscription invoice. Safe to re-run: transitions are idempotent per operation,
     * and fees already reserved for this invoice are returned again so a retried finalize can
     * re-attach the Stripe lines with their original idempotency keys.
     *
     * @return stdClass[] fee rows reserved for $invoiceReference
     */
    public function prepareForInvoice(int $businessId, CarbonImmutable $periodStart, CarbonImmutable $periodEnd, string $invoiceReference): array
    {
        $candidates = $this->fees()->where('business_id', $businessId)
            ->where('eligibility_status', 'eligible')
            ->where(function ($query) use ($periodStart, $periodEnd, $invoiceReference) {
                $query->where(fn ($window) => $window->whereIn('collection_status', ['uncollected', 'accrued'])
                    ->where('checked_in_at', '>=', $periodStart->utc())
                    ->where('checked_in_at', '<', $periodEnd->utc()))
                    ->orWhere(fn ($reserved) => $reserved->where('collection_status', 'reserved_for_monthly_invoice')
                        ->where('reservation_reference', $invoiceReference));
            })
            ->orderBy('id')->get();

        $prepared = [];
        foreach ($candidates as $fee) {
            $bookingId = (int) $fee->booking_id;
            if ($fee->collection_status === 'uncollected') {
                $this->accrueOffline($bookingId, $periodStart, $periodEnd, 'renewal-accrual:' . $invoiceReference . ':' . $bookingId);
            }
            $this->reserve($bookingId, 'subscription_invoice', $invoiceReference);
            $fresh = $this->fees()->where('booking_id', $bookingId)->first();
            if ($fresh && $fresh->collection_status === 'reserved_for_monthly_invoice'
                && $fresh->reservation_reference === $invoiceReference) {
                $prepared[] = $fresh;
            }
        }

        return $prepared;
    }

    /**
     * How much is waiting to be invoiced for the period, without reserving anything. Read-only on purpose:
     * a caller deciding whether a cycle is worth scheduling must not lock the fees it is asking about.
     *
     * @return array{count: int, net_minor: int, gross_minor: int}
     */
    public function pendingInvoiceFees(int $businessId, CarbonImmutable $periodStart, CarbonImmutable $periodEnd): array
    {
        if (!Schema::hasTable('hub_booking_fees')) {
            return ['count' => 0, 'net_minor' => 0, 'gross_minor' => 0];
        }

        $rows = $this->fees()->where('business_id', $businessId)
            ->where('eligibility_status', 'eligible')
            ->whereIn('collection_status', ['uncollected', 'accrued'])
            ->where('checked_in_at', '>=', $periodStart->utc())
            ->where('checked_in_at', '<', $periodEnd->utc())
            ->get(['net_minor', 'vat_minor']);

        return [
            'count' => $rows->count(),
            'net_minor' => (int) $rows->sum('net_minor'),
            'gross_minor' => (int) $rows->sum(fn (object $fee) => (int) $fee->net_minor + (int) $fee->vat_minor),
        ];
    }

    /** Call after the held invoice has finalized with the reserved fee lines attached. */
    public function confirmInvoiceFinalized(string $invoiceReference): void
    {
        $bookingIds = $this->fees()->where('collection_status', 'reserved_for_monthly_invoice')
            ->where('reservation_reference', $invoiceReference)->pluck('booking_id');
        foreach ($bookingIds as $bookingId) {
            $this->confirmMonthlyInvoice((int) $bookingId, $invoiceReference, $invoiceReference);
        }
    }

    /** Call once Stripe (or the collection scheduler) confirms the invoice is paid. */
    public function confirmInvoiceCollected(string $invoiceReference): void
    {
        $bookingIds = $this->fees()->where('collection_status', 'invoiced')
            ->where('collection_reference', $invoiceReference)->pluck('booking_id');
        foreach ($bookingIds as $bookingId) {
            $this->confirmMonthlyCollection((int) $bookingId, $invoiceReference);
        }
    }

    private function collected(string $reference): array
    {
        return [
            'collection_status' => 'collected',
            'collection_reference' => $reference,
            'reservation_reference' => null,
        ];
    }

    public function reverseErroneousCheckIn(int $bookingId, int $actorId, string $reason, string $operation): bool
    {
        abort_if(trim($reason) === '', 422, 'A reversal reason is required.');

        return $this->change($bookingId, $operation, 'check_in_reversed', function (stdClass $fee) {
            if ($fee->eligibility_status !== 'eligible') {
                return null;
            }

            $now = CarbonImmutable::now('UTC');
            $checkIn = CarbonImmutable::parse($fee->checked_in_at, 'UTC');
            if ($fee->collection_status !== 'accrued' || !$fee->period_end
                || $now < $checkIn || $now > $checkIn->addHours(24)
                || $now >= CarbonImmutable::parse($fee->period_end, 'UTC')) {
                return ['eligibility_status' => 'under_review'];
            }

            return [
                'eligibility_status' => 'voided',
                'collection_status' => 'uncollected',
                'collection_method' => null,
                'accrued_at' => null,
                'period_start' => null,
                'period_end' => null,
            ];
        }, ['actor_id' => $actorId, 'reason' => $reason]);
    }

    private function change(int $bookingId, string $operation, string $type, callable $transition, array $context = []): bool
    {
        return DB::transaction(function () use ($bookingId, $operation, $type, $transition, $context) {
            $fee = $this->fees()->where('booking_id', $bookingId)->lockForUpdate()->first();
            if (!$fee) {
                return false;
            }

            $previous = DB::table('hub_booking_fee_events')->where('operation_reference', $operation)->first();
            if ($previous) {
                abort_unless((int) $previous->fee_id === (int) $fee->id && $previous->event_type === $type, 409);

                return false;
            }

            $updates = $transition($fee);
            if ($updates === null) {
                return false;
            }

            $this->fees()->where('id', $fee->id)->update($updates + ['updated_at' => now()]);
            $this->event($fee->id, $type, $operation, $context + [
                'previous_eligibility' => $fee->eligibility_status,
                'previous_collection' => $fee->collection_status,
                'original_check_in' => $fee->checked_in_at,
                'period_start' => $fee->period_start,
                'period_end' => $fee->period_end,
                'original_gross_minor' => $fee->net_minor + $fee->vat_minor,
                'changes' => $updates,
            ]);

            return true;
        }, 3);
    }

    private function fees(): \Illuminate\Database\Query\Builder
    {
        return DB::table('hub_booking_fees');
    }

    private function event(int $feeId, string $type, string $operation, array $details): void
    {
        DB::table('hub_booking_fee_events')->insert([
            'fee_id' => $feeId,
            'event_type' => $type,
            'operation_reference' => $operation,
            'details' => json_encode($details, JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);
    }
}
