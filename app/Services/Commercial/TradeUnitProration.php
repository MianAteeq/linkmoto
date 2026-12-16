<?php

namespace App\Services\Commercial;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use InvalidArgumentException;
use OverflowException;

class TradeUnitProration
{
    public const TIMEZONE = 'Europe/London';

    public function calculate(
        int $monthlyUnitMinor,
        int $chargeableUnits,
        DateTimeInterface $start,
        DateTimeInterface $end,
        DateTimeInterface $activation,
    ): array {
        if ($monthlyUnitMinor < 0 || $chargeableUnits < 0 || $end <= $start || $activation < $start || $activation >= $end) {
            throw new InvalidArgumentException('The activation must be inside the billing period and the charge cannot be negative.');
        }

        $startDay = $this->billingDay($start);
        $endDay = $this->billingDay($end);
        $activationDay = $this->billingDay($activation);
        $totalDays = $startDay->diff($endDay)->days;
        if (!$totalDays) {
            throw new InvalidArgumentException('The billing period must span at least one calendar day.');
        }
        // A unit activated before a non-midnight renewal on the renewal date still uses the current period.
        $remainingDays = max(1, $activationDay->diff($endDay)->days);
        $monthly = $this->multiply($monthlyUnitMinor, $chargeableUnits);
        $numerator = $this->multiply($monthly, $remainingDays);
        $amount = intdiv($numerator, $totalDays)
            + (2 * ($numerator % $totalDays) >= $totalDays ? 1 : 0);

        return ['total_days' => $totalDays, 'remaining_days' => $remainingDays, 'amount_minor' => $amount];
    }

    public function monthlyAmount(int $baseMinor, ?int $unitMinor, int $activeUnits, int $includedUnits = 1): ?int
    {
        if ($baseMinor < 0 || ($unitMinor !== null && $unitMinor < 0) || $activeUnits < 0 || $includedUnits < 1) {
            throw new InvalidArgumentException('Pricing and capacity must be non-negative and include at least one unit.');
        }
        $additional = max(0, $activeUnits - $includedUnits);
        if ($additional && $unitMinor === null) {
            return null;
        }
        $extra = $this->multiply($unitMinor ?? 0, $additional);
        if ($extra > PHP_INT_MAX - $baseMinor) {
            throw new OverflowException('Subscription amount exceeds supported bounds.');
        }
        return $baseMinor + $extra;
    }

    private function billingDay(DateTimeInterface $instant): CarbonImmutable
    {
        return CarbonImmutable::instance($instant)->setTimezone(self::TIMEZONE)->startOfDay();
    }

    private function multiply(int $amount, int $quantity): int
    {
        if ($quantity && $amount > intdiv(PHP_INT_MAX, $quantity)) {
            throw new OverflowException('Subscription amount exceeds supported bounds.');
        }
        return $amount * $quantity;
    }
}
