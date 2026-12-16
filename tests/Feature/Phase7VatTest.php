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
 * VAT rules the accounts must be able to rely on: tax is computed after the discount, on the line it belongs to,
 * using the rate that was effective when the cycle was invoiced, and an amount that has already been issued can
 * never be moved by a later rate change. Everything here is read back from stored rows, because a report that
 * recomputes history is a report that changes when the policy does.
 */
class Phase7VatTest extends TestCase
{
    private const BUSINESS = 501;

    protected function setUp(): void
    {
        parent::setUp();
        Phase7Schema::migrate(withDiscounts: true);

        config([
            'commercial_billing.merchant_name' => 'Motonos Ltd',
            'commercial_billing.phase7.tax_enabled' => true,
            'commercial_billing.phase7.mid_period_prorate' => false,
            'commercial_billing.phase7.invoice_ledger' => true,
        ]);

        DB::table('users')->insert(['id' => self::BUSINESS, 'name' => 'Alpha Motorworks', 'email' => 'alpha@example.test', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('commercial_subscription_plans')->insert([
            'id' => 1, 'code' => 'connected', 'name' => 'Connected', 'currency' => 'GBP', 'billing_interval' => 'month',
            'included_trade_units' => 1, 'active' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('commercial_plan_prices')->insert([
            'plan_id' => 1, 'phase' => 'standard', 'price_type' => 'base', 'currency' => 'GBP', 'billing_interval' => 'month',
            'amount_minor' => 10000, 'effective_from' => '2026-01-01 00:00:00', 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('trading_units')->insert(['vender_id' => self::BUSINESS, 'status' => 'ACTIVE', 'created_at' => now(), 'updated_at' => now()]);

        $this->taxPolicy();
    }

    private function taxPolicy(string $mode = 'tax_exclusive', ?array $classifications = null): void
    {
        (new FinancialSettings())->put('tax_policy', [
            'pricing_mode' => $mode,
            'tax_configuration_approved' => true,
            'charge_classifications' => $classifications ?? [
                'base_subscription' => 'standard',
                'additional_trade_unit' => 'standard',
                'hub_booking_fee' => 'standard',
                'subscription_proration' => 'standard',
                'adjustment' => 'standard',
            ],
        ]);
    }

    private function rate(int $bps, string $from, ?string $until = null, string $classification = 'standard', bool $inclusive = false): int
    {
        return (int) DB::table('commercial_tax_rates')->insertGetId([
            'name' => $classification . ' ' . $bps / 100 . '%', 'jurisdiction' => 'GB', 'classification' => $classification,
            'rate_bps' => $bps, 'inclusive' => $inclusive, 'effective_from' => $from, 'effective_until' => $until,
            'status' => 'active', 'policy_version' => 'fin26', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function subscription(?string $anchor = '2026-01-14 09:00:00'): BusinessSubscription
    {
        return BusinessSubscription::create([
            'business_id' => self::BUSINESS, 'plan_id' => 1, 'price_id' => 1, 'product_area' => 'motonos',
            'access_status' => 'active', 'starts_at' => '2026-01-14 00:00:00', 'currency' => 'GBP',
            'base_price_snapshot' => 10000, 'included_trade_units' => 1, 'billing_anchor_at' => $anchor,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function calculate(BusinessSubscription $subscription, string $start, string $end): InvoiceCalculationResult
    {
        return app(InvoiceCalculationService::class)->calculate(
            $subscription,
            CarbonImmutable::parse($start . ' 00:00:00', 'UTC'),
            CarbonImmutable::parse($end . ' 00:00:00', 'UTC'),
            true
        );
    }

    /**
     * Writes the document the way the generation service will: the computed lines are copied out into rows and a
     * tax snapshot, and nothing about the invoice is derived again afterwards.
     */
    private function persist(InvoiceCalculationResult $result, string $stripeId, string $number): int
    {
        $invoiceId = (int) DB::table('commercial_subscription_invoices')->insertGetId([
            'business_subscription_id' => $result->subscriptionId,
            'business_id' => $result->businessId,
            'stripe_invoice_id' => $stripeId,
            'number' => $number,
            'number_source' => 'motono',
            'invoice_kind' => 'subscription',
            'currency' => $result->currency,
            'subtotal_minor' => $result->subtotalMinor(),
            'net_minor' => $result->netMinor(),
            'discount_minor' => $result->discountMinor(),
            'tax_minor' => $result->taxMinor(),
            'total_minor' => $result->totalMinor(),
            'paid_minor' => 0,
            'remaining_minor' => $result->totalMinor(),
            'status' => 'open',
            'period_start' => $result->periodStart,
            'period_end' => $result->periodEnd,
            'tax_snapshot' => json_encode($result->taxSnapshot),
            'calculation_reference' => $result->reference(),
            'idempotency_key' => 'p7-' . $stripeId,
            'finalized_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach ($result->lines as $line) {
            DB::table('commercial_invoice_items')->insert([
                'invoice_id' => $invoiceId,
                'business_id' => $result->businessId,
                'charge_type' => $line['charge_type'],
                'source_type' => $line['source_type'] ?? null,
                'source_id' => $line['source_id'] ?? null,
                'price_id' => $line['price_id'] ?? null,
                'quantity' => $line['quantity'],
                'unit_amount' => $line['unit_amount'],
                'original_amount' => $line['original_amount'],
                'discount_rate_bps' => $line['discount_rate_bps'],
                'discount_amount' => $line['discount_amount'],
                'net_amount' => $line['net_amount'],
                'tax_rate_bps' => $line['tax_rate_bps'],
                'tax_classification' => $line['tax_classification'],
                'tax_amount' => $line['tax_amount'],
                'gross_amount' => $line['gross_amount'],
                'currency' => $line['currency'] ?? $result->currency,
                'description' => $line['description'] ?? null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return $invoiceId;
    }

    private function dump(int $invoiceId): string
    {
        return json_encode([
            DB::table('commercial_subscription_invoices')->where('id', $invoiceId)->first(),
            DB::table('commercial_invoice_items')->where('invoice_id', $invoiceId)->orderBy('id')->get(),
        ], JSON_THROW_ON_ERROR);
    }

    public function test_a_standard_rate_is_applied_to_the_net_amount_of_the_line(): void
    {
        $this->rate(2000, '2026-01-01');

        $result = $this->calculate($this->subscription(), '2026-12-14', '2027-01-14');
        $base = $result->lines[0];

        self::assertSame('standard', $base['tax_classification']);
        self::assertSame(2000, (int) $base['tax_rate_bps']);
        self::assertSame(10000, $result->netMinor());
        self::assertSame(2000, $result->taxMinor());
        self::assertSame(12000, $result->totalMinor());
        self::assertSame([], $result->blockers());
        self::assertTrue($result->isFinalizable());
    }

    public function test_vat_is_computed_on_the_discounted_amount_and_never_on_the_list_price(): void
    {
        $this->rate(2000, '2026-01-01');
        $founding = (int) DB::table('discount_programmes')->where('code', 'founding_50')->value('id');
        DB::table('business_discounts')->insert([
            'programme_id' => $founding, 'programme_version_id' => 1, 'business_id' => self::BUSINESS, 'rate_bps' => 1500,
            'status' => 'active', 'qualified_at' => '2026-01-01 10:00:00', 'effective_from' => '2026-01-01 10:00:00',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $base = $this->calculate($this->subscription(), '2026-12-14', '2027-01-14')->lines[0];

        // 15% off £100.00 is £85.00, and 20% of that is £17.00 - not the £20.00 the list price would suggest.
        self::assertSame(1500, (int) $base['discount_amount']);
        self::assertSame(8500, (int) $base['net_amount']);
        self::assertSame(1700, (int) $base['tax_amount']);
        self::assertSame(10200, (int) $base['gross_amount']);
    }

    public function test_an_invoice_that_has_been_issued_is_byte_identical_after_the_rate_changes(): void
    {
        $this->rate(2000, '2026-01-01', '2026-12-31');
        $subscription = $this->subscription();
        $before = $this->dump($this->persist($this->calculate($subscription, '2026-12-14', '2027-01-14'), 'in_issued_vat', 'INV-2026-000001'));
        $issued = json_decode($before, true, 512, JSON_THROW_ON_ERROR);

        // The VAT rate drops and the old row is closed off, which is exactly what must not touch history.
        $this->rate(500, '2027-01-01');
        DB::table('commercial_tax_rates')->where('rate_bps', 2000)->update(['status' => 'retired']);

        self::assertSame($before, $this->dump((int) $issued[0]['id']), 'an issued document never moves');
        self::assertSame(2000, json_decode($issued[0]['tax_snapshot'], true)['by_classification'][0]['rate_bps']);

        $january = $this->calculate($subscription, '2027-01-14', '2027-02-14');

        self::assertSame(500, (int) $january->lines[0]['tax_rate_bps'], 'the new rate applies to cycles raised after it');
        self::assertSame(500, $january->taxMinor());
    }

    public function test_a_rate_announced_for_the_future_does_not_apply_to_a_period_being_invoiced_now(): void
    {
        $this->rate(2000, '2026-01-01', '2026-12-31');
        $this->rate(500, '2026-12-20');

        $base = $this->calculate($this->subscription(), '2026-12-14', '2027-01-14')->lines[0];

        self::assertSame(2000, (int) $base['tax_rate_bps'], 'the rate in force when the cycle was raised is the rate invoiced');
        self::assertSame(2000, (int) $base['tax_amount']);
    }

    public function test_a_period_with_no_effective_rate_is_reported_instead_of_being_taxed_at_a_guess(): void
    {
        $this->rate(2000, '2026-01-01', '2026-11-30');

        $result = $this->calculate($this->subscription(), '2026-12-14', '2027-01-14');
        $base = $result->lines[0];

        self::assertSame('outside_scope', $base['tax_classification'], 'a document must never read standard at 0%');
        self::assertSame(0, (int) $base['tax_amount']);
        self::assertTrue((bool) $base['tax']['needs_approval']);
        self::assertStringContainsString('No active standard VAT rate is effective on 2026-12-14', $base['tax']['reason']);
        self::assertFalse($result->isFinalizable());
        self::assertSame(10000, $result->totalMinor(), 'the estimate is still usable, it simply cannot be issued');
    }

    public function test_a_zero_rated_charge_and_a_standard_charge_are_reported_in_separate_buckets(): void
    {
        $this->rate(2000, '2026-01-01');
        $this->taxPolicy('tax_exclusive', ['base_subscription' => 'standard', 'hub_booking_fee' => 'zero', 'adjustment' => 'standard']);
        $this->rate(0, '2026-01-01', null, 'zero');
        DB::table('hub_booking_fees')->insert([
            'booking_id' => 301, 'business_id' => self::BUSINESS, 'trade_unit_id' => 9, 'origin_subscription_id' => 1,
            'origin_plan_code' => 'connected', 'eligibility_status' => 'eligible', 'collection_status' => 'accrued',
            'net_minor' => 100, 'vat_minor' => 0, 'vat_rate_bps' => 0, 'checked_in_at' => '2026-12-20 10:00:00',
            'accrued_at' => '2026-12-20 10:00:00', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('commercial_debit_notes')->insert([
            'number' => 'DN-2026-000001', 'business_id' => self::BUSINESS, 'reason' => 'incorrect_tax',
            'charge_type' => 'adjustment', 'description' => 'Undercharged VAT on INV-2026-000042', 'currency' => 'GBP',
            'net_minor' => 1500, 'tax_minor' => 300, 'total_minor' => 1800, 'tax_rate_bps' => 2000,
            'tax_classification' => 'standard', 'collection_method' => 'next_invoice', 'status' => 'issued',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $result = $this->calculate($this->subscription(), '2026-12-14', '2027-01-14');
        $buckets = $result->taxSnapshot['by_classification'];

        self::assertSame(11600, $result->netMinor());
        self::assertSame(2300, $result->taxMinor());
        self::assertSame(13900, $result->totalMinor());
        self::assertSame($result->netMinor() + $result->taxMinor(), $result->totalMinor(), 'the snapshot must add up');
        self::assertCount(2, $buckets);
        self::assertSame('standard', $buckets[0]['classification']);
        self::assertSame(2000, $buckets[0]['rate_bps']);
        self::assertSame(11500, $buckets[0]['net_minor']);
        self::assertSame(2300, $buckets[0]['tax_minor']);
        self::assertSame('zero', $buckets[1]['classification']);
        self::assertSame(100, $buckets[1]['net_minor']);
        self::assertSame(0, $buckets[1]['tax_minor']);
    }

    public function test_the_stored_tax_of_a_source_document_is_copied_and_not_recomputed(): void
    {
        $this->rate(2000, '2026-01-01');
        $this->taxPolicy('tax_exclusive', ['base_subscription' => 'standard', 'hub_booking_fee' => 'standard']);
        DB::table('hub_booking_fees')->insert([
            'booking_id' => 302, 'business_id' => self::BUSINESS, 'trade_unit_id' => 9, 'origin_subscription_id' => 1,
            'origin_plan_code' => 'connected', 'eligibility_status' => 'eligible', 'collection_status' => 'accrued',
            // The fee ledger recorded 15p of VAT on £1.00, which is not the 20% the standard rate now says.
            'net_minor' => 100, 'vat_minor' => 15, 'vat_rate_bps' => 1500, 'checked_in_at' => '2026-12-20 10:00:00',
            'accrued_at' => '2026-12-20 10:00:00', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $fee = $this->calculate($this->subscription(), '2026-12-14', '2027-01-14')
            ->lines[1];

        self::assertSame('hub_booking_fee', $fee['charge_type']);
        self::assertSame(1500, (int) $fee['tax_rate_bps'], 'the rate the fee ledger recorded is the rate invoiced');
        self::assertSame(15, (int) $fee['tax_amount']);
        self::assertSame('source_document_snapshot', $fee['tax_source']);
        self::assertFalse((bool) $fee['tax']['needs_approval']);
    }

    public function test_fees_already_collected_electronically_are_reconciled_in_memo_and_never_taxed_twice(): void
    {
        $this->rate(2000, '2026-01-01');
        foreach ([['collected', 'stripe_connect', 401], ['accrued', null, 402]] as [$status, $method, $booking]) {
            DB::table('hub_booking_fees')->insert([
                'booking_id' => $booking, 'business_id' => self::BUSINESS, 'trade_unit_id' => 9, 'origin_subscription_id' => 1,
                'origin_plan_code' => 'connected', 'eligibility_status' => 'eligible', 'collection_status' => $status,
                'collection_method' => $method, 'net_minor' => 100, 'vat_minor' => 20, 'vat_rate_bps' => 2000,
                'checked_in_at' => '2026-12-20 10:00:00', 'accrued_at' => '2026-12-20 10:00:00',
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $result = $this->calculate($this->subscription(), '2026-12-14', '2027-01-14');
        $memo = $result->memo['hub_fees_already_collected'];

        self::assertSame(1, $memo['count']);
        self::assertSame(100, $memo['net_minor']);
        self::assertSame(20, $memo['tax_minor']);
        self::assertSame(120, $memo['gross_minor']);
        self::assertSame(12120, $result->totalMinor(), 'only the offline fee is invoiced; the settled one is reconciliation');
        // 2000 VAT on the plan plus 20 on the offline fee. Had the settled fee been output again the invoice
        // would show 2040, which is the double charge this memo block exists to prevent.
        self::assertSame(2020, $result->taxMinor());
        self::assertStringContainsString('never re-invoiced', $memo['note']);
    }

    public function test_an_inclusive_catalogue_price_has_its_vat_extracted_without_losing_a_penny(): void
    {
        DB::table('commercial_plan_prices')->where('price_type', 'base')->update(['amount_minor' => 1200]);
        $this->taxPolicy('tax_inclusive');
        $this->rate(2000, '2026-01-01', null, 'standard', true);
        $subscription = $this->subscription();
        $subscription->base_price_snapshot = 1200;
        $subscription->save();

        $result = $this->calculate($subscription, '2026-12-14', '2027-01-14');
        $base = $result->lines[0];

        self::assertSame(1200, (int) $base['original_amount'], 'the customer is charged the advertised price');
        self::assertSame(1000, (int) $base['net_amount']);
        self::assertSame(200, (int) $base['tax_amount']);
        self::assertSame(1200, (int) $base['gross_amount']);
        self::assertSame(1200, $result->totalMinor());
        self::assertTrue((bool) $base['tax']['inclusive']);
        self::assertSame([], $result->blockers());
    }

    public function test_a_discount_under_inclusive_pricing_comes_off_the_gross_the_customer_pays(): void
    {
        DB::table('commercial_plan_prices')->where('price_type', 'base')->update(['amount_minor' => 1200]);
        $this->taxPolicy('tax_inclusive');
        $this->rate(2000, '2026-01-01', null, 'standard', true);
        $founding = (int) DB::table('discount_programmes')->where('code', 'founding_50')->value('id');
        DB::table('business_discounts')->insert([
            'programme_id' => $founding, 'programme_version_id' => 1, 'business_id' => self::BUSINESS, 'rate_bps' => 3333,
            'status' => 'active', 'qualified_at' => '2026-01-01 10:00:00', 'effective_from' => '2026-01-01 10:00:00',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $subscription = $this->subscription();
        $subscription->base_price_snapshot = 1200;
        $subscription->save();

        $base = $this->calculate($subscription, '2026-12-14', '2027-01-14')->lines[0];

        // £12.00 inc VAT less 33.33% is £8.00 inc VAT; the VAT inside it is £1.33, leaving £6.67 net.
        self::assertSame(400, (int) $base['discount_amount']);
        self::assertSame(667, (int) $base['net_amount']);
        self::assertSame(133, (int) $base['tax_amount']);
        self::assertSame(800, (int) $base['gross_amount']);
        self::assertSame((int) $base['net_amount'] + (int) $base['tax_amount'], (int) $base['gross_amount']);
    }

    public function test_a_supplier_that_is_not_vat_registered_charges_no_vat_and_is_not_blocked(): void
    {
        (new FinancialSettings())->put('supplier', ['vat_registered' => false]);

        $result = $this->calculate($this->subscription(), '2026-12-14', '2027-01-14');
        $base = $result->lines[0];

        self::assertSame('outside_scope', $base['tax_classification']);
        self::assertSame(0, (int) $base['tax_amount']);
        self::assertFalse((bool) $base['tax']['needs_approval']);
        self::assertSame(10000, $result->totalMinor());
        self::assertTrue($result->isFinalizable(), 'an unregistered supplier has nothing to approve');
    }

    public function test_the_document_keeps_the_rate_row_that_proved_the_figure(): void
    {
        $rateId = $this->rate(2000, '2026-01-01');
        $subscription = $this->subscription();
        $result = $this->calculate($subscription, '2026-12-14', '2027-01-14');
        $invoiceId = $this->persist($result, 'in_evidence_vat', 'INV-2026-000002');

        $line = DB::table('commercial_invoice_items')->where('invoice_id', $invoiceId)->first();
        $snapshot = json_decode(DB::table('commercial_subscription_invoices')->where('id', $invoiceId)->value('tax_snapshot'), true);

        self::assertSame(2000, (int) $line->tax_rate_bps);
        self::assertSame(2000, $snapshot['by_classification'][0]['rate_bps']);
        self::assertSame($rateId, (int) $result->lines[0]['tax']['rate_id'], 'the rate that was used stays addressable');
        self::assertSame('fin26', $result->lines[0]['tax']['policy_version']);
        self::assertSame('tax_exclusive', $snapshot['mode']);
        self::assertFalse($snapshot['needs_approval']);
    }
}
