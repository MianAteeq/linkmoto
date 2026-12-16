<?php

namespace Tests\Unit;

use App\Services\Commercial\DiscountCalculationService;
use PHPUnit\Framework\TestCase;

class DiscountCalculationServiceTest extends TestCase
{
    public function test_highest_rate_wins_and_vat_applies_to_discounted_amount(): void
    {
        $calculator = new DiscountCalculationService();
        $founding = ['programme_id' => 1, 'rate_bps' => 3000];
        $complimentary = ['programme_id' => 2, 'rate_bps' => 10000];
        $result = $calculator->calculate(2500, 'base_subscription', 2000, [$founding, $complimentary]);
        self::assertSame(2, $result['programme_id']);
        self::assertSame(0, $result['payable_minor']);
        self::assertSame(2100, $calculator->calculate(2500, 'base_subscription', 2000, [$founding])['payable_minor']);
        self::assertSame(120, $calculator->calculate(100, 'hub_booking_fee', 2000, [$complimentary])['payable_minor']);
    }

    public function test_out_of_range_percentage_is_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new DiscountCalculationService())->calculate(2500, 'base_subscription', 0, [
            ['programme_id' => 1, 'rate_bps' => 10001],
        ]);
    }
}
