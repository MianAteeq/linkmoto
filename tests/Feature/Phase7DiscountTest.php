<?php

namespace Tests\Feature;

use App\Models\Commercial\BusinessSubscription;
use App\Services\Commercial\FinancialSettings;
use App\Services\Commercial\InvoiceCalculationResult;
use App\Services\Commercial\InvoiceCalculationService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\Phase7Schema;
use Tests\TestCase;

/**
 * A discount is a commercial promise, so the consolidated invoice has to honour it exactly the way the rest of
 * the system does: one rate per charge, the highest the business is entitled to, never stacked, never applied to
 * a booking fee or a payment processing fee, and always taken off before VAT is computed. All of it comes out of
 * BusinessDiscounts::quote(); the invoice does not get its own discount logic.
 */
class Phase7DiscountTest extends TestCase
{
    private const BUSINESS = 501;

    protected function setUp(): void
    {
        parent::setUp();
        Phase7Schema::migrate(withDiscounts: true);

        config([
            'commercial_billing.merchant_name' => 'Motonos Ltd',
            'commercial_billing.phase7.tax_enabled' => false,
            'commercial_billing.phase7.mid_period_prorate' => false,
        ]);

        DB::table('users')->insert(['id' => self::BUSINESS, 'name' => 'Alpha Motorworks', 'email' => 'alpha@example.test', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('commercial_subscription_plans')->insert([
            'id' => 1, 'code' => 'connected', 'name' => 'Connected', 'currency' => 'GBP', 'billing_interval' => 'month',
            'included_trade_units' => 1, 'active' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('commercial_plan_prices')->insert([
            ['plan_id' => 1, 'phase' => 'standard', 'price_type' => 'base', 'currency' => 'GBP', 'billing_interval' => 'month',
                'amount_minor' => 999, 'effective_from' => '2026-01-01 00:00:00', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()],
            ['plan_id' => 1, 'phase' => 'standard', 'price_type' => 'additional_trade_unit', 'currency' => 'GBP', 'billing_interval' => 'month',
                'amount_minor' => 800, 'effective_from' => '2026-01-01 00:00:00', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()],
        ]);
    }

    private function subscription(int $units = 2): BusinessSubscription
    {
        $subscription = BusinessSubscription::create([
            'business_id' => self::BUSINESS, 'plan_id' => 1, 'price_id' => 1, 'product_area' => 'motonos',
            'access_status' => 'active', 'starts_at' => '2026-01-14 00:00:00', 'currency' => 'GBP',
            'base_price_snapshot' => 999, 'included_trade_units' => 1, 'billing_anchor_at' => '2026-01-14 09:00:00',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        for ($i = 1; $i <= $units; $i++) {
            DB::table('trading_units')->insert(['vender_id' => self::BUSINESS, 'status' => 'ACTIVE', 'created_at' => now(), 'updated_at' => now()]);
        }

        return $subscription;
    }

    private function programme(string $code, int $rateBps, array $chargeTypes = ['base_subscription', 'additional_trade_unit', 'recurring_add_on']): int
    {
        $programmeId = DB::table('discount_programmes')->insertGetId([
            'code' => $code, 'name' => ucfirst($code), 'status' => 'live', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('discount_programme_versions')->insert([
            'programme_id' => $programmeId, 'version' => 1, 'rate_bps' => $rateBps,
            'eligible_charge_types' => json_encode($chargeTypes), 'policy' => json_encode(['plan_ids' => [1]]),
            'reason' => 'Test policy', 'created_at' => now(),
        ]);

        return (int) DB::table('discount_programme_versions')->where('programme_id', $programmeId)->value('id');
    }

    private function entitlement(int $programmeId, int $rateBps, int $versionId, string $status = 'active', ?string $until = null): void
    {
        DB::table('business_discounts')->insert([
            'programme_id' => $programmeId, 'programme_version_id' => $versionId, 'business_id' => self::BUSINESS,
            'rate_bps' => $rateBps, 'status' => $status, 'qualified_at' => '2026-01-01 10:00:00',
            'effective_from' => '2026-01-01 10:00:00', 'effective_until' => $until, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function calculate(BusinessSubscription $subscription): InvoiceCalculationResult
    {
        return app(InvoiceCalculationService::class)->calculate(
            $subscription,
            CarbonImmutable::parse('2026-12-14 00:00:00', 'UTC'),
            CarbonImmutable::parse('2027-01-14 00:00:00', 'UTC'),
            true
        );
    }

    private function line(InvoiceCalculationResult $result, string $chargeType): array
    {
        return collect($result->lines)->firstWhere('charge_type', $chargeType) ?? [];
    }

    public function test_only_the_highest_single_rate_applies_and_nothing_is_stacked(): void
    {
        [$betaId, $betaVersion] = [DB::table('discount_programmes')->where('code', 'founding_50')->value('id'), 1];
        $this->entitlement((int) $betaId, 3000, $betaVersion);
        $promoVersion = $this->programme('winter_promo', 5000);
        $this->entitlement((int) DB::table('discount_programme_versions')->where('id', $promoVersion)->value('programme_id'), 5000, $promoVersion);

        $result = $this->calculate($this->subscription());
        $base = $this->line($result, 'base_subscription');

        self::assertSame(5000, (int) $base['discount_rate_bps'], 'the best single rate, not 80% off');
        self::assertSame(500, (int) $base['discount_amount'], '999 x 50% = 499.5, rounded half up');
        self::assertSame(499, (int) $base['net_amount']);
        // founding_50 is seeded as programme 1, so the promotion that wins is programme 2 and the line says so.
        self::assertSame(2, (int) $base['discount_programme_id'], 'the winning programme is named on the line');
        self::assertSame(5000, (int) $this->line($result, 'additional_trade_unit')['discount_rate_bps']);
    }

    public function test_a_subscription_entitlement_never_discounts_a_hub_booking_fee(): void
    {
        $programmeVersion = $this->programme('winter_promo', 5000);
        $this->entitlement((int) DB::table('discount_programme_versions')->where('id', $programmeVersion)->value('programme_id'), 5000, $programmeVersion);
        DB::table('hub_booking_fees')->insert([
            'booking_id' => 701, 'business_id' => self::BUSINESS, 'trade_unit_id' => 9, 'origin_subscription_id' => 1,
            'origin_plan_code' => 'connected', 'eligibility_status' => 'eligible', 'collection_status' => 'accrued',
            'net_minor' => 100, 'vat_minor' => 0, 'vat_rate_bps' => 0, 'checked_in_at' => '2026-12-20 10:00:00',
            'accrued_at' => '2026-12-20 10:00:00', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $result = $this->calculate($this->subscription());
        $fee = $this->line($result, 'hub_booking_fee');

        self::assertSame(0, (int) $fee['discount_rate_bps'], 'a booking fee is not a recurring subscription charge');
        self::assertSame(100, (int) $fee['net_amount']);
        self::assertSame(0, (int) $fee['discount_amount']);
        self::assertSame(
            (int) $this->line($result, 'base_subscription')['discount_amount']
                + (int) $this->line($result, 'additional_trade_unit')['discount_amount'],
            $result->discountMinor(),
            'only the recurring subscription lines may reduce the total'
        );
    }

    public function test_a_hundred_percent_promotion_produces_a_zero_value_invoice(): void
    {
        $version = $this->programme('launch_gift', 10000);
        $this->entitlement((int) DB::table('discount_programme_versions')->where('id', $version)->value('programme_id'), 10000, $version);
        $subscription = $this->subscription(1);

        $result = $this->calculate($subscription);

        self::assertSame(999, $result->subtotalMinor());
        self::assertSame(999, $result->discountMinor());
        self::assertSame(0, $result->netMinor());
        self::assertSame(0, $result->totalMinor());
        self::assertTrue($result->isZeroValue(), 'nothing may be collected for a fully discounted period');
        self::assertSame(0, $result->amountDueMinor());
    }

    public function test_an_expired_promotion_falls_back_to_the_underlying_entitlement(): void
    {
        $founding = DB::table('discount_programmes')->where('code', 'founding_50')->value('id');
        $this->entitlement((int) $founding, 3000, 1);
        $version = $this->programme('summer_promo', 10000);
        $this->entitlement((int) DB::table('discount_programme_versions')->where('id', $version)->value('programme_id'), 10000, $version, 'active', '2026-09-01 00:00:00');

        $base = $this->line($this->calculate($this->subscription(1)), 'base_subscription');

        self::assertSame(3000, (int) $base['discount_rate_bps'], 'the promotion has ended, the Founding 50 entitlement survives');
        self::assertSame(300, (int) $base['discount_amount']);
    }

    public function test_a_forfeited_entitlement_is_not_applied(): void
    {
        $founding = (int) DB::table('discount_programmes')->where('code', 'founding_50')->value('id');
        $this->entitlement($founding, 3000, 1, 'forfeited');

        $base = $this->line($this->calculate($this->subscription(1)), 'base_subscription');

        self::assertSame(0, (int) $base['discount_rate_bps']);
        self::assertSame(999, (int) $base['net_amount']);
        self::assertNull($base['discount_programme_id']);
    }

    public function test_an_entitlement_still_under_retention_is_quoted_exactly_as_the_engine_returns_it(): void
    {
        $founding = (int) DB::table('discount_programmes')->where('code', 'founding_50')->value('id');
        $this->entitlement($founding, 3000, 1, 'revoked');

        $base = $this->line($this->calculate($this->subscription(1)), 'base_subscription');

        // The invoice never keeps its own opinion about entitlements: a revoked row is still inside the retention
        // window BusinessDiscounts quotes, so the discount survives until that engine withdraws it.
        self::assertSame(3000, (int) $base['discount_rate_bps']);
        self::assertSame($founding, (int) $base['discount_programme_id']);
    }

    public function test_vat_is_computed_on_the_discounted_amount_and_rounds_half_up(): void
    {
        config(['commercial_billing.phase7.tax_enabled' => true]);
        (new FinancialSettings())->put('tax_policy', [
            'pricing_mode' => 'tax_exclusive',
            'tax_configuration_approved' => true,
            'charge_classifications' => ['base_subscription' => 'standard', 'additional_trade_unit' => 'standard'],
        ]);
        DB::table('commercial_tax_rates')->insert([
            'name' => 'UK standard 20%', 'jurisdiction' => 'GB', 'classification' => 'standard', 'rate_bps' => 2000,
            'inclusive' => false, 'effective_from' => '2026-01-01', 'status' => 'active', 'policy_version' => 'fin26',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $version = $this->programme('half_off', 3333);
        $this->entitlement((int) DB::table('discount_programme_versions')->where('id', $version)->value('programme_id'), 3333, $version);

        $base = $this->line($this->calculate($this->subscription(1)), 'base_subscription');

        // 999 at 33.33% is 332.97 off, rounded half up to 333, leaving 666 net; 20% of 666 is 133.2, so 133.
        self::assertSame(333, (int) $base['discount_amount']);
        self::assertSame(666, (int) $base['net_amount']);
        self::assertSame(133, (int) $base['tax_amount'], 'VAT follows the discount, never the list price');
        self::assertSame(799, (int) $base['gross_amount']);
        self::assertSame(799, $base['tax']['gross_minor']);
    }

    public function test_recomputing_a_discounted_period_returns_the_same_document(): void
    {
        $version = $this->programme('half_off', 5000);
        $programmeId = (int) DB::table('discount_programme_versions')->where('id', $version)->value('programme_id');
        $this->entitlement($programmeId, 5000, $version);
        $subscription = $this->subscription();

        $first = $this->calculate($subscription);
        $second = $this->calculate($subscription);

        self::assertSame($first->reference(), $second->reference());
        self::assertSame($first->totals, $second->totals);
    }
}
