<?php

namespace Tests\Unit;

use App\Services\Commercial\Founding50RetentionService;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

class Founding50RetentionServiceTest extends TestCase
{
    public function test_effective_cancellation_has_a_thirty_day_retention_window(): void
    {
        $service = new Founding50RetentionService();
        $cancelled = CarbonImmutable::parse('2027-03-15 12:00:00', 'UTC');
        $deadline = $service->deadline($cancelled);
        self::assertSame('2027-04-14 12:00:00', $deadline->toDateTimeString());
        self::assertSame($service::GRACE_PERIOD, $service->evaluate($cancelled, $deadline->subSecond()));
        self::assertSame($service::RESTORED, $service->evaluate($cancelled, $deadline->addDay(), $deadline->subSecond()));
        self::assertSame($service::GRACE_PERIOD, $service->evaluate($cancelled, $deadline));
        self::assertSame($service::RESTORED, $service->evaluate($cancelled, $deadline->addDay(), $deadline));
        self::assertSame($service::FORFEITED, $service->evaluate($cancelled, $deadline->addSecond()));
        self::assertSame($service::FORFEITED, $service->evaluate($cancelled, $deadline->addDay(), $deadline->addSecond()));
    }
}
