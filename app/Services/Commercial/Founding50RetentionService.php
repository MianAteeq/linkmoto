<?php

namespace App\Services\Commercial;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

class Founding50RetentionService
{
    public const GRACE_PERIOD = 'cancellation_grace_period';
    public const RESTORED = 'retained';
    public const FORFEITED = 'permanently_forfeited';

    public function deadline(CarbonImmutable $effectiveCancellation): CarbonImmutable
    {
        return $effectiveCancellation->utc()->addDays(Founding50EligibilityService::RETENTION_DAYS);
    }

    /**
     * Use a verified effective cancellation and, when present, the verified activation
     * time of the replacement subscription. A scheduled cancellation never enters this path.
     */
    public function evaluate(
        CarbonImmutable $effectiveCancellation,
        CarbonImmutable $asOf,
        ?CarbonImmutable $reactivatedAt = null,
    ): string {
        if ($asOf->lt($effectiveCancellation) || ($reactivatedAt
                && ($reactivatedAt->lt($effectiveCancellation) || $reactivatedAt->gt($asOf)))) {
            throw new InvalidArgumentException('The retention timestamps are out of order.');
        }

        $deadline = $this->deadline($effectiveCancellation);
        $comparison = $reactivatedAt ?? $asOf;
        if ($comparison->gt($deadline)) {
            return self::FORFEITED;
        }

        return $reactivatedAt ? self::RESTORED : self::GRACE_PERIOD;
    }
}
