<?php

namespace Tests\Feature;

use App\Models\Commercial\BusinessSubscription;
use App\Services\Commercial\FinancialLedgerService;
use App\Services\Commercial\FinancialSettings;
use App\Services\Commercial\InvoiceCalculationResult;
use App\Services\Commercial\InvoiceCalculationService;
use App\Services\Commercial\Phase7Gates;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\Phase7Schema;
use Tests\TestCase;

/**
 * One consolidated invoice per billing period: the base plan, the additional Trade Units that were active, the
 * mid-period capacity changes, the Hub booking fees that accrued, the debit notes the policy collects on the next
 * invoice, minus account credit, each taxed on its own line. These tests pin the composition of that document and
 * the two rules that matter most: an estimate must not change anything, and an amount that is not backed by an
 * approved figure is reported rather than invented.
 */
class Phase7ConsolidatedInvoiceTest extends TestCase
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
            'commercial_billing.phase7.invoice_ledger' => true,
        ]);

        DB::table('users')->insert(['id' => self::BUSINESS, 'name' => 'Alpha Motorworks', 'email' => 'alpha@example.test', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('commercial_subscription_plans')->insert([
            'id' => 1, 'code' => 'connected', 'name' => 'Connected', 'currency' => 'GBP', 'billing_interval' => 'month',
            'included_trade_units' => 1, 'active' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        // £100.00 base and £8.00 per additional Trade Unit, both effective for the whole of December 2026.
        DB::table('commercial_plan_prices')->insert([
            ['plan_id' => 1, 'phase' => 'standard', 'price_type' => 'base', 'currency' => 'GBP', 'billing_interval' => 'month',
                'amount_minor' => 10000, 'effective_from' => '2026-01-01 00:00:00', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()],
            ['plan_id' => 1, 'phase' => 'standard', 'price_type' => 'additional_trade_unit', 'currency' => 'GBP', 'billing_interval' => 'month',
                'amount_minor' => 800, 'effective_from' => '2026-01-01 00:00:00', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()],
        ]);
    }

    private function subscription(array $overrides = []): BusinessSubscription
    {
        return BusinessSubscription::create(array_merge([
            'business_id' => self::BUSINESS,
            'plan_id' => 1,
            'price_id' => 1,
            'product_area' => 'motonos',
            'access_status' => 'active',
            'starts_at' => '2026-01-14 00:00:00',
            'currency' => 'GBP',
            'base_price_snapshot' => 10000,
            'included_trade_units' => 1,
            'billing_anchor_at' => '2026-01-14 09:00:00',
            'created_at' => now(),
            'updated_at' => now(),
        ], $overrides));
    }

    /** @param int $count number of Trade Units to leave ACTIVE for the business */
    private function activeUnits(int $count): void
    {
        DB::table('trading_units')->where('vender_id', self::BUSINESS)->delete();
        for ($i = 1; $i <= max(0, $count); $i++) {
            DB::table('trading_units')->insert([
                'vender_id' => self::BUSINESS, 'status' => 'ACTIVE', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    private function calculate(BusinessSubscription $subscription, ?CarbonImmutable $start = null, ?CarbonImmutable $end = null, bool $preview = true, array $context = []): InvoiceCalculationResult
    {
        $service = app(InvoiceCalculationService::class);
        $start = $start ?? CarbonImmutable::parse('2026-12-14 00:00:00', 'UTC');
        $end = $end ?? CarbonImmutable::parse('2027-01-14 00:00:00', 'UTC');

        return $service->calculate($subscription, $start, $end, $preview, $context);
    }

    public function test_a_plain_period_invoices_only_the_base_subscription(): void
    {
        $this->activeUnits(1);

        $result = $this->calculate($this->subscription());

        self::assertSame(['base_subscription'], array_column($result->lines, 'charge_type'));
        self::assertSame(10000, $result->subtotalMinor());
        self::assertSame(0, $result->discountMinor());
        self::assertSame(10000, $result->totalMinor());
        self::assertSame(10000, $result->amountDueMinor());
        self::assertSame('GBP', $result->currency);
        self::assertStringContainsString('price #1', $result->lines[0]['calculation']);
    }

    public function test_additional_trade_units_are_priced_from_the_catalogue_row_effective_for_the_period(): void
    {
        $this->activeUnits(4);

        $result = $this->calculate($this->subscription());
        $units = collect($result->lines)->firstWhere('charge_type', 'additional_trade_unit');

        self::assertSame(3, (int) $units['quantity'], 'one unit is included in the plan');
        self::assertSame(800, (int) $units['unit_amount']);
        self::assertSame(2400, (int) $units['original_amount']);
        self::assertSame(12400, $result->totalMinor());
        // Section 43: every computed figure has to say where it came from.
        self::assertSame('3 additional Trade Units x £8.00, price #2', $units['calculation']);
        self::assertSame(2, $units['price_id']);
    }

    public function test_a_later_repricing_does_not_move_a_period_that_was_priced_before_it(): void
    {
        $this->activeUnits(4);
        $subscription = $this->subscription();
        $december = $this->calculate($subscription);

        // The plan is repriced from 1 January 2027.
        DB::table('commercial_plan_prices')->insert([
            'plan_id' => 1, 'phase' => 'standard', 'price_type' => 'base', 'currency' => 'GBP', 'billing_interval' => 'month',
            'amount_minor' => 12000, 'effective_from' => '2027-01-01 00:00:00', 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $january = $this->calculate($subscription, CarbonImmutable::parse('2027-01-14 00:00:00', 'UTC'), CarbonImmutable::parse('2027-02-14 00:00:00', 'UTC'));

        self::assertSame(10000, collect($december->lines)->firstWhere('charge_type', 'base_subscription')['original_amount']);
        self::assertSame(12400, $december->subtotalMinor());
        self::assertSame(12000, collect($january->lines)->firstWhere('charge_type', 'base_subscription')['original_amount']);
        self::assertSame(1, $december->lines[0]['price_id']);
        self::assertSame(3, $january->lines[0]['price_id']);
    }

    public function test_a_business_with_no_active_trade_unit_is_still_invoiced_for_its_plan(): void
    {
        $this->activeUnits(0);

        $result = $this->calculate($this->subscription());

        self::assertSame(['base_subscription'], array_column($result->lines, 'charge_type'));
        self::assertSame(10000, $result->totalMinor());
    }

    public function test_an_unpriced_additional_unit_is_withheld_and_reported_instead_of_being_guessed(): void
    {
        $this->activeUnits(3);
        DB::table('commercial_plan_prices')->where('price_type', 'additional_trade_unit')->update(['status' => 'retired']);

        $result = $this->calculate($this->subscription());

        self::assertSame(['base_subscription'], array_column($result->lines, 'charge_type'));
        self::assertSame(10000, $result->totalMinor());
        self::assertArrayHasKey('unpriced_trade_units', $result->memo);
        self::assertSame(2, $result->memo['unpriced_trade_units']['quantity']);
        self::assertNotEmpty($result->sources['warnings']);
        self::assertStringContainsString('no additional_trade_unit price', $result->sources['warnings'][0]);
    }

    public function test_hub_booking_fees_are_invoiced_once_and_settled_fees_are_memo_only(): void
    {
        $this->activeUnits(1);
        $fee = function (int $booking, int $net, int $vat, string $status, string $checkedIn, ?string $method = null) {
            DB::table('hub_booking_fees')->insert([
                'booking_id' => $booking, 'business_id' => self::BUSINESS, 'trade_unit_id' => 9, 'origin_subscription_id' => 1,
                'origin_plan_code' => 'connected', 'eligibility_status' => 'eligible', 'collection_status' => $status,
                'collection_method' => $method, 'net_minor' => $net, 'vat_minor' => $vat, 'vat_rate_bps' => 0,
                'checked_in_at' => $checkedIn, 'accrued_at' => $status === 'accrued' ? $checkedIn : null,
                'period_start' => '2026-12-14 00:00:00', 'period_end' => '2027-01-14 00:00:00',
                'created_at' => now(), 'updated_at' => now(),
            ]);
        };
        $fee(101, 100, 0, 'accrued', '2026-12-20 10:00:00');
        $fee(102, 100, 0, 'uncollected', '2026-12-21 10:00:00');
        $fee(103, 100, 0, 'collected', '2026-12-22 10:00:00', 'stripe_connect');
        $fee(104, 100, 0, 'accrued', '2026-11-30 10:00:00');   // previous period
        $fee(105, 100, 0, 'voided', '2026-12-23 10:00:00');    // never billable

        $result = $this->calculate($this->subscription());
        $hub = collect($result->lines)->where('charge_type', 'hub_booking_fee');

        self::assertCount(2, $hub, 'two offline fees are due; an already-collected and a voided one are not');
        self::assertSame(10200, $result->totalMinor());
        self::assertSame(1, $result->memo['hub_fees_already_collected']['count']);
        self::assertSame(100, $result->memo['hub_fees_already_collected']['gross_minor']);
        self::assertStringContainsString('never re-invoiced', $result->memo['hub_fees_already_collected']['note']);
    }

    public function test_a_fee_reserved_by_an_earlier_attempt_is_picked_up_again_on_retry(): void
    {
        $this->activeUnits(1);
        DB::table('hub_booking_fees')->insert([
            'booking_id' => 201, 'business_id' => self::BUSINESS, 'trade_unit_id' => 9, 'origin_subscription_id' => 1,
            'origin_plan_code' => 'connected', 'eligibility_status' => 'eligible', 'collection_status' => 'reserved_for_monthly_invoice',
            'collection_method' => 'subscription_invoice', 'net_minor' => 100, 'vat_minor' => 0, 'vat_rate_bps' => 0,
            'checked_in_at' => '2026-11-01 10:00:00', 'accrued_at' => '2026-11-01 10:00:00', 'period_start' => '2026-11-14 00:00:00',
            'period_end' => '2026-12-14 00:00:00', 'reservation_reference' => 'INV-2026-000001', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $without = $this->calculate($this->subscription());
        $retry = $this->calculate($this->subscription(), context: ['invoice_reference' => 'INV-2026-000001']);

        self::assertSame(10000, $without->totalMinor());
        self::assertSame(10100, $retry->totalMinor(), 'a retried generation must re-attach the fee it already reserved');
    }

    public function test_capacity_charges_wait_for_the_proration_approval_and_then_bill_once(): void
    {
        $subscription = $this->subscription();
        $this->activeUnits(1);
        DB::table('commercial_billing_periods')->insert([
            'business_subscription_id' => 1, 'starts_at' => '2026-12-14 00:00:00', 'ends_at' => '2027-01-14 00:00:00',
            'billing_timezone' => 'Europe/London', 'currency' => 'GBP', 'base_price_minor' => 10000, 'unit_price_minor' => 800,
            'included_units' => 1, 'opening_active_units' => 1, 'peak_units' => 6, 'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach ([['2026-12-20', 400, null], ['2027-01-04', 350, 70]] as $index => [$day, $amount, $tax]) {
            DB::table('commercial_capacity_events')->insert([
                'billing_period_id' => 1, 'operation_reference' => 'op-' . $index, 'trade_unit_ids' => json_encode([10 + $index]),
                'event_type' => 'activation', 'effective_at' => $day . ' 09:00:00', 'prior_active' => 1, 'new_active' => 2,
                'prior_peak' => 6, 'new_peak' => 6, 'chargeable_units' => 1, 'unit_price_minor' => 800, 'remaining_days' => 25,
                'total_days' => 31, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $charge = ['capacity_event_id' => $index + 1, 'amount_minor' => $amount, 'currency' => 'GBP', 'status' => 'awaiting_policy', 'created_at' => now(), 'updated_at' => now()];
            if ($tax !== null) {
                $charge['tax_minor'] = $tax;
            }
            DB::table('commercial_capacity_charges')->insert($charge);
        }

        $closed = $this->calculate($subscription);
        self::assertSame(10000, $closed->totalMinor(), 'nothing may be billed off the capacity ledger before the policy is approved');
        self::assertSame(2, $closed->memo['capacity_charges_awaiting_approval']['count']);
        self::assertSame(750, $closed->memo['capacity_charges_awaiting_approval']['net_minor']);

        config(['commercial_billing.phase7.mid_period_prorate' => true]);
        // Tax is approved as well, so the only thing still blocked is the charge that stores no VAT figure at all.
        config(['commercial_billing.phase7.tax_enabled' => true]);
        (new FinancialSettings())->put('tax_policy', [
            'pricing_mode' => 'tax_exclusive',
            'tax_configuration_approved' => true,
            'charge_classifications' => [
                'base_subscription' => 'standard', 'additional_trade_unit' => 'standard',
                'subscription_proration' => 'standard', 'hub_booking_fee' => 'zero',
            ],
        ]);
        DB::table('commercial_tax_rates')->insert([
            'name' => 'UK standard 20%', 'jurisdiction' => 'GB', 'classification' => 'standard', 'rate_bps' => 2000,
            'inclusive' => false, 'effective_from' => '2026-01-01', 'status' => 'active', 'policy_version' => 'fin26',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $open = $this->calculate($subscription);
        $prorations = collect($open->lines)->where('charge_type', 'subscription_proration');

        self::assertCount(2, $prorations);
        self::assertSame(750, $prorations->sum('net_amount'));
        self::assertSame(10750, $open->netMinor());
        self::assertSame(1, $prorations->where('tax.needs_approval', true)->count(), 'the charge with no stored VAT cannot be finalized');
        self::assertSame(70, $prorations->sum('tax_amount'), 'the stored VAT figure is copied, never recomputed');
        self::assertNotSame([], $open->blockers());
    }

    public function test_debit_notes_due_on_the_next_invoice_are_added_once(): void
    {
        $this->activeUnits(1);
        foreach ([
            ['DN-2026-000001', 'incorrect_tax', 'Undercharged VAT on invoice INV-2026-000042', 1500, 300, 1800, 2000, 'standard', 'next_invoice', 'issued', null],
            ['DN-2026-000002', 'adjustment', 'Collected on its own invoice', 9900, 0, 9900, 0, 'outside_scope', 'standalone', 'issued', null],
            ['DN-2026-000003', 'adjustment', 'Already collected on an earlier invoice', 500, 0, 500, 0, 'outside_scope', 'next_invoice', 'collected', 77],
        ] as [$number, $reason, $description, $net, $tax, $total, $bps, $classification, $method, $status, $collectedOn]) {
            DB::table('commercial_debit_notes')->insert([
                'number' => $number, 'business_id' => self::BUSINESS, 'reason' => $reason, 'charge_type' => 'adjustment',
                'description' => $description, 'currency' => 'GBP', 'net_minor' => $net, 'tax_minor' => $tax, 'total_minor' => $total,
                'tax_rate_bps' => $bps, 'tax_classification' => $classification, 'collection_method' => $method,
                'status' => $status, 'collection_invoice_id' => $collectedOn, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $result = $this->calculate($this->subscription());
        $debit = collect($result->lines)->firstWhere('charge_type', 'adjustment');

        self::assertNotNull($debit);
        self::assertSame('debit_note', $debit['source_type']);
        self::assertSame(1500, (int) $debit['net_amount']);
        self::assertSame(300, (int) $debit['tax_amount']);
        self::assertSame(11800, $result->totalMinor());
        self::assertStringContainsString('DN-2026-000001', $debit['calculation']);
    }

    public function test_account_credit_settles_the_invoice_as_a_payment_and_never_as_a_discount(): void
    {
        $this->activeUnits(1);
        (new FinancialLedgerService(app(Phase7Gates::class)))->postGroup('credit:opening', [[
            'business_id' => self::BUSINESS, 'document_type' => 'business_credit', 'account' => 'customer_credit',
            'sign' => 1, 'amount_minor' => 4000, 'currency' => 'GBP', 'description' => 'Approved opening balance',
        ]]);

        $result = $this->calculate($this->subscription());

        self::assertSame(0, $result->discountMinor(), 'credit must not be confused with a discount');
        self::assertSame(4000, $result->creditAppliedMinor());
        self::assertSame(6000, $result->amountDueMinor());
        self::assertCount(1, $result->payments());
        self::assertSame('business_credit', $result->payments()[0]['type']);
        $result->assertInternallyConsistent();
    }

    public function test_credit_can_never_overpay_an_invoice(): void
    {
        $this->activeUnits(1);
        (new FinancialLedgerService(app(Phase7Gates::class)))->postGroup('credit:generous', [[
            'business_id' => self::BUSINESS, 'document_type' => 'business_credit', 'account' => 'customer_credit',
            'sign' => 1, 'amount_minor' => 90000, 'currency' => 'GBP',
        ]]);

        $result = $this->calculate($this->subscription());

        self::assertSame(10000, $result->creditAppliedMinor(), 'only the invoice total may be settled');
        self::assertSame(0, $result->amountDueMinor());
        self::assertTrue($result->isZeroValue());
    }

    public function test_a_preview_changes_nothing_and_matches_the_generation_input(): void
    {
        $this->activeUnits(3);
        $subscription = $this->subscription();
        DB::table('hub_booking_fees')->insert([
            'booking_id' => 301, 'business_id' => self::BUSINESS, 'trade_unit_id' => 9, 'origin_subscription_id' => 1,
            'origin_plan_code' => 'connected', 'eligibility_status' => 'eligible', 'collection_status' => 'accrued',
            'net_minor' => 100, 'vat_minor' => 0, 'vat_rate_bps' => 0, 'checked_in_at' => '2026-12-20 10:00:00',
            'accrued_at' => '2026-12-20 10:00:00', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $watched = [
            'commercial_subscription_invoices', 'commercial_invoice_items', 'commercial_financial_ledger',
            'commercial_document_sequences', 'commercial_credit_notes', 'commercial_debit_notes',
            'commercial_payment_transactions', 'commercial_business_credits', 'commercial_notification_log',
            'hub_booking_fees', 'hub_booking_fee_events', 'commercial_capacity_charges',
        ];
        $before = [];
        foreach ($watched as $table) {
            $before[$table] = Schema::hasTable($table) ? DB::table($table)->count() : -1;
        }

        $preview = $this->calculate($subscription, preview: true);
        $committed = $this->calculate($subscription, preview: false);

        foreach ($before as $table => $count) {
            self::assertSame($count, DB::table($table)->count(), "previewing an estimate wrote to {$table}");
        }
        self::assertTrue($preview->preview);
        self::assertFalse($committed->preview);
        self::assertSame($preview->reference(), $committed->reference(), 'the estimate shown to a business is the figure that is invoiced');
        self::assertSame(11700, $preview->totalMinor(), 'two additional units plus one accrued Hub fee on top of the plan');
    }

    public function test_two_calculations_of_one_period_are_identical_so_a_retry_cannot_drift(): void
    {
        $this->activeUnits(2);
        $subscription = $this->subscription();

        $first = $this->calculate($subscription);
        $second = $this->calculate($subscription);

        self::assertSame($first->reference(), $second->reference());
        self::assertSame($first->toArray()['totals'], $second->toArray()['totals']);
    }

    public function test_a_charge_cannot_be_attached_to_the_same_invoice_twice(): void
    {
        $subscription = $this->subscription();
        $this->activeUnits(1);
        $invoiceId = DB::table('commercial_subscription_invoices')->insertGetId([
            'business_subscription_id' => $subscription->id, 'stripe_invoice_id' => 'in_consolidated', 'business_id' => self::BUSINESS,
            'currency' => 'GBP', 'subtotal_minor' => 0, 'tax_minor' => 0, 'total_minor' => 0, 'paid_minor' => 0,
            'remaining_minor' => 0, 'status' => 'draft', 'period_start' => '2026-12-14 00:00:00', 'period_end' => '2027-01-14 00:00:00',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $item = [
            'invoice_id' => $invoiceId, 'business_id' => self::BUSINESS, 'charge_type' => 'hub_booking_fee',
            'source_type' => 'hub_booking_fee', 'source_id' => 401, 'quantity' => 1, 'unit_amount' => 100,
            'original_amount' => 100, 'net_amount' => 100, 'gross_amount' => 100, 'created_at' => now(), 'updated_at' => now(),
        ];

        DB::table('commercial_invoice_items')->insert($item);

        $this->expectException(QueryException::class);
        DB::table('commercial_invoice_items')->insert($item);
    }

    public function test_each_subscription_is_billed_on_its_own_anniversary(): void
    {
        $service = app(InvoiceCalculationService::class);
        $at = CarbonImmutable::parse('2026-12-20 12:00:00', 'UTC');

        $cases = [
            // anchor, expected start, expected end (Europe/London day of month must be preserved)
            ['2026-01-05 09:00:00', '2026-12-05', '2027-01-05'],
            ['2026-01-14 09:00:00', '2026-12-14', '2027-01-14'],
            ['2026-01-20 09:00:00', '2026-12-20', '2027-01-20'],
        ];

        foreach ($cases as [$anchor, $start, $end]) {
            $subscription = $this->subscription(['billing_anchor_at' => $anchor, 'current_period_start' => null, 'current_period_end' => null]);
            [$periodStart, $periodEnd] = $service->billingPeriod($subscription, $at);

            self::assertSame($start, $periodStart->setTimezone('UTC')->toDateString(), "anchor {$anchor}");
            self::assertSame($end, $periodEnd->setTimezone('UTC')->toDateString(), "anchor {$anchor}");
        }
    }

    public function test_month_end_and_leap_year_anniversaries_do_not_slip(): void
    {
        $service = app(InvoiceCalculationService::class);

        // A 31 January anchor has no 31 February: the period must end on the last day of February and then
        // return to the 31st, rather than walking the anchor down to the 28th permanently.
        $february = $this->subscription(['billing_anchor_at' => '2026-01-31 09:00:00', 'current_period_start' => null, 'current_period_end' => null]);
        [$start, $end] = $service->billingPeriod($february, CarbonImmutable::parse('2026-02-15 12:00:00', 'UTC'));
        self::assertSame('2026-01-31', $start->setTimezone('UTC')->toDateString());
        self::assertSame('2026-02-28', $end->setTimezone('UTC')->toDateString());

        [$marchStart, $marchEnd] = $service->billingPeriod($february, CarbonImmutable::parse('2026-03-15 12:00:00', 'UTC'));
        self::assertSame('2026-02-28', $marchStart->setTimezone('UTC')->toDateString());
        self::assertSame('2026-03-31', $marchEnd->setTimezone('UTC')->toDateString());

        $leap = $this->subscription(['billing_anchor_at' => '2024-01-31 09:00:00', 'current_period_start' => null, 'current_period_end' => null]);
        [, $leapEnd] = $service->billingPeriod($leap, CarbonImmutable::parse('2024-02-15 12:00:00', 'UTC'));
        self::assertSame('2024-02-29', $leapEnd->setTimezone('UTC')->toDateString());
    }

    public function test_stripes_own_period_is_preferred_over_a_derived_anniversary(): void
    {
        $service = app(InvoiceCalculationService::class);
        $subscription = $this->subscription([
            'billing_anchor_at' => '2026-01-14 09:00:00',
            'current_period_start' => '2026-12-16 08:00:00',
            'current_period_end' => '2027-01-16 08:00:00',
        ]);

        [$start, $end] = $service->billingPeriod($subscription, CarbonImmutable::parse('2026-12-20 12:00:00', 'UTC'));

        self::assertSame('2026-12-16 08:00:00', $start->utc()->toDateTimeString(), 'the date Stripe will charge is the date invoiced for');
        self::assertSame('2027-01-16 08:00:00', $end->utc()->toDateTimeString());
    }

    public function test_tax_is_computed_per_line_after_discount_and_the_document_still_adds_up(): void
    {
        $this->activeUnits(4);
        config(['commercial_billing.phase7.tax_enabled' => true]);
        (new FinancialSettings())->put('tax_policy', [
            'pricing_mode' => 'tax_exclusive',
            'tax_configuration_approved' => true,
            'charge_classifications' => ['base_subscription' => 'standard', 'additional_trade_unit' => 'standard', 'hub_booking_fee' => 'zero'],
        ]);
        DB::table('commercial_tax_rates')->insert([
            'name' => 'UK standard 20%', 'jurisdiction' => 'GB', 'classification' => 'standard', 'rate_bps' => 2000,
            'inclusive' => false, 'effective_from' => '2026-01-01', 'status' => 'active', 'policy_version' => 'fin26',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('commercial_tax_rates')->insert([
            'name' => 'Zero rated', 'jurisdiction' => 'GB', 'classification' => 'zero', 'rate_bps' => 0,
            'inclusive' => false, 'effective_from' => '2026-01-01', 'status' => 'active', 'policy_version' => 'fin26',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $result = $this->calculate($this->subscription());

        self::assertSame(12400, $result->netMinor());
        self::assertSame(2480, $result->taxMinor());
        self::assertSame(14880, $result->totalMinor());
        self::assertSame(14880, $result->subtotalMinor() + $result->taxMinor());
        self::assertSame([], $result->blockers(), 'an approved policy makes the document finalizable: ' . implode(' | ', $result->blockers()));
        self::assertSame('standard', collect($result->taxSnapshot['by_classification'])->firstWhere('classification', 'standard')['classification']);
        $result->assertInternallyConsistent();
    }

    public function test_a_line_with_unapproved_tax_blocks_finalization_without_blocking_the_estimate(): void
    {
        $this->activeUnits(1);

        $result = $this->calculate($this->subscription());

        self::assertSame(10000, $result->totalMinor(), 'a business may always see an estimate');
        self::assertFalse($result->isFinalizable());
        self::assertStringContainsString('COMMERCIAL_P7_TAX_ENABLED', $result->blockers()[0]);
    }

    public function test_hub_settlements_are_reported_as_memo_and_never_added_to_the_payable(): void
    {
        $this->activeUnits(1);
        DB::table('commercial_payment_settlements')->insert([
            'stripe_payment_intent_id' => 'pi_settled_1', 'business_id' => self::BUSINESS, 'booking_id' => 900, 'currency' => 'GBP',
            'gross_minor' => 20000, 'fee_minor' => 150, 'stripe_processing_fee_minor' => 50, 'platform_fee_minor' => 150,
            'booking_fee_minor' => 100, 'vat_minor' => 30, 'settlement_minor' => 19700, 'collection_status' => 'settled',
            'settled_at' => '2026-12-20 10:00:00', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $result = $this->calculate($this->subscription());

        self::assertSame(10000, $result->totalMinor(), 'a payment the customer already made is not a new charge');
        self::assertSame(20000, $result->memo['settlements']['gross_minor']);
        self::assertSame(150, $result->memo['settlements']['platform_fee_minor']);
        self::assertStringContainsString('Memo only', $result->memo['settlements']['note']);
    }
}
