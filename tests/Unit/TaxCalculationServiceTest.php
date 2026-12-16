<?php

namespace Tests\Unit;

use App\Models\Commercial\TaxRate;
use App\Services\Commercial\DiscountCalculationService;
use App\Services\Commercial\FinancialSettings;
use App\Services\Commercial\Phase7Gates;
use App\Services\Commercial\TaxCalculationService;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use Tests\Support\Phase7Schema;
use Tests\TestCase;

/**
 * VAT is the part of an invoice that an auditor reads first, so the engine is tested on its arithmetic and on
 * what it refuses to do. It never defaults a rate: an unapproved policy produces outside_scope at zero with a
 * recorded reason, and a finalized document may not carry one.
 */
class TaxCalculationServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Phase7Schema::migrate();
    }

    private function service(): TaxCalculationService
    {
        $settings = new FinancialSettings();

        return new TaxCalculationService(new DiscountCalculationService(), new Phase7Gates($settings), $settings);
    }

    /** Opens the tax gate exactly the way the admin screen does: flag on, policy approved. */
    private function approveTaxPolicy(array $classifications = [], string $mode = 'tax_exclusive'): void
    {
        config(['commercial_billing.phase7.tax_enabled' => true]);
        (new FinancialSettings())->put('tax_policy', [
            'pricing_mode' => $mode,
            'tax_configuration_approved' => true,
            'charge_classifications' => $classifications ?: ['base_subscription' => 'standard'],
        ]);
    }

    private function rate(string $classification, int $bps, string $from, ?string $until = null, array $extra = []): TaxRate
    {
        return TaxRate::query()->create($extra + [
            'name' => strtoupper($classification) . ' ' . $from,
            'jurisdiction' => 'GB',
            'classification' => $classification,
            'rate_bps' => $bps,
            'inclusive' => false,
            'effective_from' => $from,
            'effective_until' => $until,
            'status' => 'active',
            'policy_version' => $extra['policy_version'] ?? 'v1',
        ]);
    }

    public function test_a_closed_tax_gate_reports_outside_scope_instead_of_guessing_a_rate(): void
    {
        config(['commercial_billing.phase7.tax_enabled' => false]);

        $decision = $this->service()->classify('base_subscription', ['at' => CarbonImmutable::parse('2026-12-14', 'UTC')]);

        self::assertSame('outside_scope', $decision['classification']);
        self::assertSame(0, $decision['rate_bps']);
        self::assertTrue($decision['needs_approval'], 'No VAT may be charged while the policy is unapproved.');
        self::assertStringContainsString('COMMERCIAL_P7_TAX_ENABLED', (string) $decision['reason']);
    }

    public function test_an_unapproved_tax_configuration_blocks_tax_even_when_the_flag_is_on(): void
    {
        config(['commercial_billing.phase7.tax_enabled' => true]);

        $decision = $this->service()->classify('base_subscription', ['at' => CarbonImmutable::parse('2026-12-14', 'UTC')]);

        self::assertSame('outside_scope', $decision['classification']);
        self::assertTrue($decision['needs_approval']);
        self::assertStringContainsString('tax_policy.tax_configuration_approved', (string) $decision['reason']);
    }

    public function test_an_approved_policy_without_a_rate_for_the_charge_type_still_needs_approval(): void
    {
        $this->approveTaxPolicy(['base_subscription' => 'standard']);

        $decision = $this->service()->classify('base_subscription', ['at' => CarbonImmutable::parse('2026-12-14', 'UTC')]);

        // No tax is charged and the classification falls back to outside_scope rather than inventing a rate for
        // the intended one, so a document can never read "standard 0%" when the standard rate is simply absent.
        self::assertSame('outside_scope', $decision['classification']);
        self::assertSame(0, $decision['rate_bps']);
        self::assertTrue($decision['needs_approval']);
        self::assertStringContainsString('No active standard VAT rate', (string) $decision['reason']);
    }

    public function test_an_unmapped_charge_type_is_never_silently_treated_as_zero_rated(): void
    {
        $this->approveTaxPolicy(['base_subscription' => 'standard']);
        $this->rate('standard', 2000, '2026-01-01');

        $decision = $this->service()->classify('hub_booking_fee', ['at' => CarbonImmutable::parse('2026-12-14', 'UTC')]);

        self::assertSame('outside_scope', $decision['classification']);
        self::assertTrue($decision['needs_approval']);
        self::assertStringContainsString('hub_booking_fee', (string) $decision['reason']);
    }

    public function test_a_supplier_that_is_not_vat_registered_charges_no_output_tax(): void
    {
        $this->approveTaxPolicy();
        $this->rate('standard', 2000, '2026-01-01');
        (new FinancialSettings())->put('supplier', ['vat_registered' => false, 'vat_number' => null]);

        $decision = $this->service()->classify('base_subscription', ['at' => CarbonImmutable::parse('2026-12-14', 'UTC')]);

        self::assertSame('outside_scope', $decision['classification']);
        self::assertFalse($decision['needs_approval'], 'A registration fact is a decision, not a missing approval.');
    }

    public function test_tax_exclusive_pricing_adds_vat_on_top_of_the_net_amount(): void
    {
        $this->approveTaxPolicy();
        $rate = $this->rate('standard', 2000, '2026-01-01');

        $quote = $this->service()->quote(10000, 'standard', $rate, 'tax_exclusive');

        self::assertSame(10000, $quote['net_minor']);
        self::assertSame(2000, $quote['tax_minor']);
        self::assertSame(12000, $quote['gross_minor']);
        self::assertSame(2000, $quote['rate_bps']);
        self::assertFalse($quote['inclusive']);
    }

    public function test_tax_inclusive_pricing_extracts_vat_without_losing_a_penny(): void
    {
        $this->approveTaxPolicy(classifications: ['base_subscription' => 'standard'], mode: 'tax_inclusive');
        $rate = $this->rate('standard', 2000, '2026-01-01');

        $quote = $this->service()->quote(12000, 'standard', $rate, 'tax_inclusive');

        self::assertSame(10000, $quote['net_minor']);
        self::assertSame(2000, $quote['tax_minor']);
        self::assertSame(12000, $quote['gross_minor']);

        // 10.00 gross at 20% is 8.33 net + 1.67 tax: the remainder goes to tax so the listed total is exact.
        $odd = $this->service()->quote(1000, 'standard', $rate, 'tax_inclusive');
        self::assertSame(833, $odd['net_minor']);
        self::assertSame(167, $odd['tax_minor']);
        self::assertSame(1000, $odd['gross_minor']);
    }

    public function test_vat_rounds_half_up_with_the_same_rule_the_discount_engine_uses(): void
    {
        $this->approveTaxPolicy();
        $rate = $this->rate('standard', 2000, '2026-01-01');
        $engine = new DiscountCalculationService();

        // 0.13 at 20% is 0.026, which must round up to 0.03 rather than truncate.
        $quote = $this->service()->quote(13, 'standard', $rate, 'tax_exclusive');
        self::assertSame(3, $quote['tax_minor']);
        self::assertSame($engine->percentage(13, 2000), $quote['tax_minor'], 'VAT and discount rounding cannot diverge.');

        self::assertSame(2, $this->service()->quote(12, 'standard', $rate, 'tax_exclusive')['tax_minor']);
    }

    public function test_zero_and_exempt_classifications_carry_no_output_tax_even_if_misconfigured(): void
    {
        $this->approveTaxPolicy(['base_subscription' => 'zero', 'recurring_add_on' => 'reverse_charge']);
        $zero = $this->rate('zero', 0, '2026-01-01');
        // A data-entry error: a reverse-charge rate row that still carries a percentage.
        $reverse = $this->rate('reverse_charge', 2000, '2026-01-01');

        self::assertSame(0, $this->service()->quote(5000, 'zero', $zero, 'tax_exclusive')['tax_minor']);

        $quote = $this->service()->quote(5000, 'reverse_charge', $reverse, 'tax_exclusive');
        self::assertSame(0, $quote['tax_minor'], 'The customer accounts for reverse-charge VAT, not Motonos.');
        self::assertSame(5000, $quote['gross_minor']);
    }

    public function test_a_rate_change_only_applies_from_its_effective_date(): void
    {
        $this->approveTaxPolicy();
        $this->rate('standard', 2000, '2026-01-01', '2026-11-30');
        $this->rate('standard', 1750, '2026-12-01');
        $service = $this->service();

        $before = $service->classify('base_subscription', ['at' => CarbonImmutable::parse('2026-11-15', 'UTC')]);
        $after = $service->classify('base_subscription', ['at' => CarbonImmutable::parse('2026-12-14', 'UTC')]);

        self::assertSame(2000, $before['rate_bps']);
        self::assertSame(1750, $after['rate_bps']);
        self::assertFalse($before['needs_approval']);
        self::assertFalse($after['needs_approval']);

        // A finalized invoice is unaffected because its own snapshot is what is read back, proven by quoting
        // the old rate row directly.
        $old = TaxRate::findOrFail($before['rate_id']);
        self::assertSame(2000, $service->quote(10000, 'standard', $old, 'tax_exclusive')['tax_minor']);
    }

    public function test_a_settled_electronic_fee_is_taxed_as_memo_only(): void
    {
        $this->approveTaxPolicy();
        $this->rate('standard', 2000, '2026-01-01');

        $decision = $this->service()->classify('platform_fee', ['at' => CarbonImmutable::parse('2026-12-14', 'UTC')]);

        self::assertSame('outside_scope', $decision['classification']);
        self::assertSame(0, $decision['rate_bps']);
        self::assertTrue($decision['needs_approval'], 'Section 17 needs accounting approval before these are output-taxed.');
    }

    public function test_a_negative_taxable_amount_is_refused(): void
    {
        $this->approveTaxPolicy();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('cannot be negative');
        $this->service()->quote(-100, 'standard', null, 'tax_exclusive');
    }

    public function test_an_unknown_classification_or_pricing_mode_is_refused(): void
    {
        $this->approveTaxPolicy();

        try {
            $this->service()->quote(1000, 'super_reduced', null, 'tax_exclusive');
            self::fail('An unknown classification must not be accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('Unknown VAT classification', $exception->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        $this->service()->quote(1000, 'standard', null, 'gross');
    }

    public function test_the_snapshot_groups_tax_per_rate_so_a_multi_rate_invoice_still_adds_up(): void
    {
        $this->approveTaxPolicy(['base_subscription' => 'standard', 'recurring_add_on' => 'zero']);
        $standard = $this->rate('standard', 2000, '2026-01-01');
        $zero = $this->rate('zero', 0, '2026-01-01');
        $service = $this->service();

        $snapshot = $service->summarise([
            $service->quote(10000, 'standard', $standard, 'tax_exclusive'),
            $service->quote(2500, 'standard', $standard, 'tax_exclusive'),
            $service->quote(999, 'zero', $zero, 'tax_exclusive'),
        ]);

        self::assertSame(3, $snapshot['lines']);
        self::assertSame(13499, $snapshot['total_net_minor']);
        self::assertSame(2500, $snapshot['total_tax_minor']);
        self::assertSame(15999, $snapshot['total_gross_minor']);
        self::assertFalse($snapshot['needs_approval']);
        self::assertCount(2, $snapshot['by_classification']);

        $standardBucket = collect($snapshot['by_classification'])->firstWhere('rate_bps', 2000);
        self::assertSame(12500, $standardBucket['net_minor']);
        self::assertSame(2500, $standardBucket['tax_minor']);
        self::assertSame('standard', $standardBucket['classification']);
    }
}
