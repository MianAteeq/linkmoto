<?php

namespace App\Services\Commercial;

use InvalidArgumentException;

class DiscountCalculationService
{
    public const ELIGIBLE_CHARGE_TYPES = [
        'base_subscription',
        'additional_trade_unit',
        'recurring_add_on',
        'subscription_proration',
    ];

    /**
     * Candidates must already be eligible for this business, charge and billing date.
     * The caller supplies candidates in stable priority order for equal rates.
     *
     * @param iterable<array{programme_id: int, rate_bps: int}> $candidates
     */
    public function calculate(int $minor, string $chargeType, int $vatRateBps, iterable $candidates): array
    {
        if ($minor < 0 || $vatRateBps < 0 || $vatRateBps > 10000 || $minor > intdiv(PHP_INT_MAX, 10000)) {
            throw new InvalidArgumentException('Invalid charge amount or VAT rate.');
        }

        $winner = null;
        if (in_array($chargeType, self::ELIGIBLE_CHARGE_TYPES, true)) {
            foreach ($candidates as $candidate) {
                $rate = $candidate['rate_bps'];
                if ($rate < 0 || $rate > 10000) {
                    throw new InvalidArgumentException('Discount rate must be between 0 and 10000 basis points.');
                }
                if ($rate > ($winner['rate_bps'] ?? 0)) {
                    $winner = $candidate;
                }
            }
        }

        $rate = $winner['rate_bps'] ?? 0;
        $discount = $this->percentage($minor, $rate);
        $net = $minor - $discount;
        $vat = $this->percentage($net, $vatRateBps);

        return [
            'original_minor' => $minor,
            'programme_id' => $winner['programme_id'] ?? null,
            'discount_rate_bps' => $rate,
            'discount_minor' => $discount,
            'discounted_minor' => $net,
            'vat_minor' => $vat,
            'payable_minor' => $net + $vat,
        ];
    }

    /**
     * The single round-half-up basis-point rule used across commercial billing. VAT is computed through this
     * same method (see TaxCalculationService) so a discount and its tax can never be rounded differently.
     */
    public function percentage(int $minor, int $basisPoints): int
    {
        $scaled = $minor * $basisPoints;

        return intdiv($scaled, 10000) + (int) ($scaled % 10000 >= 5000);
    }

    /**
     * The same half-up rule for an arbitrary ratio, so "credit part of this line" and "discount this line"
     * round identically instead of producing two answers a penny apart. A zero denominator gives zero: a
     * stored amount of nothing has no share to take.
     */
    public static function share(int $amount, int $numerator, int $denominator): int
    {
        if ($denominator <= 0 || $numerator === 0 || $amount === 0) {
            return 0;
        }

        $scaled = $amount * $numerator;
        $sign = $scaled < 0 ? -1 : 1;
        $scaled = abs($scaled);
        $quotient = intdiv($scaled, $denominator);

        if (($scaled % $denominator) * 2 >= $denominator) {
            $quotient++;
        }

        return $sign * $quotient;
    }
}
