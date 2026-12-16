<?php

namespace Tests\Unit;

use App\Services\Commercial\TradeUnitProration;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class TradeUnitProrationTest extends TestCase
{
    /**
     * @dataProvider periodExamples
     */
    public function test_calendar_day_charges(string $start, string $end, string $activation, int $quantity, int $days, int $remaining, int $amount): void
    {
        $date = fn (string $value) => CarbonImmutable::parse($value, 'Europe/London')->utc();
        $actual = (new TradeUnitProration())->calculate(1000, $quantity, $date($start), $date($end), $date($activation));
        self::assertSame(['total_days' => $days, 'remaining_days' => $remaining, 'amount_minor' => $amount], $actual);
    }

    public function periodExamples(): array
    {
        return [
            ['2026-04-01', '2026-05-01', '2026-04-11', 1, 30, 20, 667],
            ['2026-04-01', '2026-05-01', '2026-04-16', 1, 30, 15, 500],
            ['2026-04-01', '2026-05-01', '2026-04-30', 1, 30, 1, 33],
            ['2026-01-01', '2026-02-01', '2026-01-12', 1, 31, 20, 645],
            ['2026-02-01', '2026-03-01', '2026-02-15', 1, 28, 14, 500],
            ['2028-02-01', '2028-03-01', '2028-02-15', 1, 29, 15, 517],
            ['2026-04-01', '2026-05-01', '2026-04-11', 2, 30, 20, 1333],
            ['2026-03-10 15:00', '2026-04-10 15:00', '2026-03-10 15:00', 1, 31, 31, 1000],
            ['2026-03-10 15:00', '2026-04-10 15:00', '2026-04-10 14:59', 1, 31, 1, 32],
            // A 31-day anchor clamps into February and back out again, and the summer/winter clock changes
            // must not shift a single day because the maths is done on billing days, not on hours.
            ['2026-01-31', '2026-02-28', '2026-02-14', 1, 28, 14, 500],
            ['2024-01-31', '2024-02-29', '2024-02-15', 1, 29, 14, 483],
            ['2026-03-29', '2026-04-29', '2026-04-01', 1, 31, 28, 903],
            ['2026-10-25', '2026-11-25', '2026-10-31', 1, 31, 25, 806],
        ];
    }

    public function test_renewal_boundary_is_exclusive(): void
    {
        $start = CarbonImmutable::parse('2026-04-01T00:00:00Z');
        $end = CarbonImmutable::parse('2026-05-01T00:00:00Z');
        $this->expectException(InvalidArgumentException::class);
        (new TradeUnitProration())->calculate(1000, 1, $start, $end, $end);
    }

    public function test_zero_units_keep_base_and_missing_pricing_is_distinct_from_zero(): void
    {
        $calculator = new TradeUnitProration();
        self::assertSame(2500, $calculator->monthlyAmount(2500, null, 0));
        self::assertSame(2500, $calculator->monthlyAmount(2500, null, 1));
        self::assertNull($calculator->monthlyAmount(2500, null, 2));
        self::assertSame(2500, $calculator->monthlyAmount(2500, 0, 2));
        self::assertSame(4500, $calculator->monthlyAmount(2500, 1000, 3));
    }
}
