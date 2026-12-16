<?php

namespace Tests\Feature;

use App\Models\Commercial\BusinessSubscription;
use App\Models\Commercial\InvoiceItem;
use App\Services\Commercial\FinancialSettings;
use App\Services\Commercial\HubBookingFeeService;
use App\Services\Commercial\InvoiceCalculationService;
use App\Services\Commercial\InvoiceFinalizationService;
use App\Services\Commercial\InvoiceGenerationService;
use App\Services\Commercial\ScheduledSubscriptionCollection;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FakeStripeClient;
use Tests\Support\Phase7Schema;
use Tests\TestCase;

/**
 * Hub booking fees on the consolidated invoice, and the race between that invoice and an electronic settlement.
 *
 * A booking fee can be collected two ways: paid electronically at the hub, or accrued offline and billed with the
 * renewal. Both paths already exist and both write the same ledger, so the behaviour these tests pin is the one
 * that protects money: an accrued fee is invoiced exactly once however often generation is retried, an
 * already-collected fee is reported and never added to the payable, a fee one path has reserved cannot be taken by
 * the other, and a cycle that bills nothing is settled without ever entering the collection schedule - unless a fee
 * is waiting, in which case the schedule must still run or the fee would be dropped.
 */
class Phase7HubBookingFeeInvoiceTest extends TestCase
{
    private const BUSINESS = 501;
    private const PERIOD_START = '2026-12-14 00:00:00';
    private const PERIOD_END = '2027-01-14 00:00:00';
    private const CHECKED_IN = '2026-12-20 10:00:00';

    private FakeStripeClient $stripe;

    protected function setUp(): void
    {
        parent::setUp();
        Phase7Schema::migrate(withDiscounts: true, withCollections: true);
        Storage::fake('local');

        config([
            'commercial_billing.merchant_name' => 'Motonos Ltd',
            'commercial_billing.mode' => 'test',
            'commercial_billing.scheduled_collection' => true,
            'commercial_billing.test_invoice_discounts' => false,
            'commercial_billing.phase7.invoice_ledger' => true,
            'commercial_billing.phase7.tax_enabled' => true,
            'commercial_billing.phase7.mid_period_prorate' => false,
            'commercial_billing.phase7.auto_collect' => false,
        ]);

        DB::table('users')->insert(['id' => self::BUSINESS, 'name' => 'Alpha Motorworks', 'email' => 'alpha@example.test', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('commercial_subscription_plans')->insert([
            'id' => 1, 'code' => 'connected', 'name' => 'Connected', 'currency' => 'GBP', 'billing_interval' => 'month',
            'included_trade_units' => 1, 'active' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('commercial_plan_prices')->insert([
            ['plan_id' => 1, 'phase' => 'standard', 'price_type' => 'base', 'currency' => 'GBP', 'billing_interval' => 'month',
                'amount_minor' => 10000, 'effective_from' => '2026-01-01 00:00:00', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()],
            ['plan_id' => 1, 'phase' => 'standard', 'price_type' => 'additional_trade_unit', 'currency' => 'GBP', 'billing_interval' => 'month',
                'amount_minor' => 800, 'effective_from' => '2026-01-01 00:00:00', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()],
        ]);
        foreach ([1, 2, 3] as $unit) {
            DB::table('trading_units')->insert(['vender_id' => self::BUSINESS, 'status' => 'ACTIVE', 'created_at' => now(), 'updated_at' => now()]);
        }

        (new FinancialSettings())->put('tax_policy', [
            'pricing_mode' => 'tax_exclusive',
            'tax_configuration_approved' => true,
            'charge_classifications' => [
                'base_subscription' => 'standard',
                'additional_trade_unit' => 'standard',
                'hub_booking_fee' => 'standard',
                'subscription_proration' => 'standard',
                'adjustment' => 'standard',
            ],
        ]);
        DB::table('commercial_tax_rates')->insert([
            'name' => 'Standard 20%', 'jurisdiction' => 'GB', 'classification' => 'standard', 'rate_bps' => 2000,
            'inclusive' => 0, 'effective_from' => '2026-01-01 00:00:00', 'effective_until' => null,
            'status' => 'active', 'policy_version' => 'fin26', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->stripe = new FakeStripeClient();
    }

    private function subscription(array $attributes = []): BusinessSubscription
    {
        return BusinessSubscription::create(array_merge([
            'business_id' => self::BUSINESS, 'plan_id' => 1, 'price_id' => 1, 'product_area' => 'motonos',
            'access_status' => 'active', 'starts_at' => '2026-01-14 00:00:00', 'currency' => 'GBP',
            'base_price_snapshot' => 10000, 'included_trade_units' => 1, 'billing_anchor_at' => '2026-12-14 09:00:00',
            'stripe_customer_id' => 'cus_alpha', 'stripe_subscription_id' => 'sub_alpha',
            'stripe_price_id' => 'price_connected_12m', 'current_period_start' => self::PERIOD_START,
            'current_period_end' => self::PERIOD_END, 'activated_at' => '2026-01-14 00:00:00',
            'created_at' => now(), 'updated_at' => now(),
        ], $attributes));
    }

    /**
     * A booking fee as the hub ledger leaves it: £1.00 plus 20p VAT, checked in inside the billing period.
     *
     * @param array<string, mixed> $attributes
     */
    private function fee(int $bookingId, array $attributes = []): int
    {
        return (int) DB::table('hub_booking_fees')->insertGetId(array_merge([
            'booking_id' => $bookingId,
            'business_id' => self::BUSINESS,
            'trade_unit_id' => 1,
            'origin_subscription_id' => 1,
            'origin_plan_code' => 'connected',
            'eligibility_status' => 'eligible',
            'collection_status' => 'uncollected',
            'collection_method' => null,
            'net_minor' => 100,
            'vat_minor' => 20,
            'vat_rate_bps' => 2000,
            'checked_in_at' => self::CHECKED_IN,
            'accrued_at' => null,
            'period_start' => null,
            'period_end' => null,
            'reservation_reference' => null,
            'collection_reference' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ], $attributes));
    }

    /** @return array<string, mixed> the stored fee row, so a test can assert on the ledger rather than a model */
    private function feeRow(int $bookingId): array
    {
        return (array) DB::table('hub_booking_fees')->where('booking_id', $bookingId)->first();
    }

    /** @return array{document: \App\Models\Commercial\BusinessInvoice, calculation: \App\Services\Commercial\InvoiceCalculationResult, sync: array<string, mixed>|null} */
    private function generate(BusinessSubscription $subscription): array
    {
        return app(InvoiceGenerationService::class)->forSubscription(
            $subscription,
            $this->stripe,
            null,
            CarbonImmutable::parse(self::PERIOD_START, 'UTC')
        );
    }

    /** @return array<int, array<string, mixed>> the Stripe lines carrying a Phase 7 hub charge */
    private function stripeHubLines(string $invoiceId): array
    {
        return array_values(array_filter(
            $this->stripe->lineStore[$invoiceId] ?? [],
            fn (array $line) => ($line['metadata']['motonos_p7_charge_type'] ?? null) === 'hub_booking_fee'
        ));
    }

    private function writesTo(string $path): int
    {
        return count(array_filter($this->stripe->writes, fn (array $write) => $write['path'] === $path));
    }

    public function test_an_offline_fee_accrued_for_the_period_is_invoiced_once_and_reserved(): void
    {
        $feeId = $this->fee(9001);

        $result = $this->generate($this->subscription());
        $document = $result['document'];

        // The fee arrives at the same total the ledger already recorded for it, and nothing is re-derived.
        self::assertSame(11700, (int) $document->net_minor);
        self::assertSame(2340, (int) $document->tax_minor);
        self::assertSame(14040, (int) $document->total_minor);
        self::assertSame(14040, (int) $document->remaining_minor);
        self::assertSame('synced', $document->sync_status);

        $items = InvoiceItem::query()->where('invoice_id', $document->id)->orderBy('id')->get();
        self::assertSame(['base_subscription', 'additional_trade_unit', 'hub_booking_fee'], $items->pluck('charge_type')->all());
        $hub = $items[2];
        self::assertSame('hub_booking_fee', $hub->source_type);
        self::assertSame($feeId, (int) $hub->source_id);
        self::assertSame(1, (int) $hub->trade_unit_id);
        self::assertSame([100, 20, 120], [(int) $hub->net_amount, (int) $hub->tax_amount, (int) $hub->gross_amount]);
        self::assertSame(2000, (int) $hub->tax_rate_bps);
        self::assertSame('standard', $hub->tax_classification);
        self::assertSame('source_document_snapshot', $hub->metadata['tax_source']);
        self::assertStringContainsString('booking 9001', (string) $hub->description);

        // Reserved for this invoice and this invoice only, with the accrual written to the fee ledger.
        $fee = $this->feeRow(9001);
        self::assertSame('reserved_for_monthly_invoice', $fee['collection_status']);
        self::assertSame((string) $document->stripe_invoice_id, $fee['reservation_reference']);
        self::assertSame('subscription_invoice', $fee['collection_method']);
        self::assertNotNull($fee['accrued_at']);
        self::assertSame(
            ['offline_accrued', 'collection_reserved'],
            DB::table('hub_booking_fee_events')->where('fee_id', $feeId)->orderBy('id')->pluck('event_type')->all()
        );

        // VAT rides inside the Stripe amount, because a ledger-snapshotted fee has no approved tax rate id.
        self::assertSame(3, $this->writesTo('/v1/invoice_items'));
        self::assertSame(['embedded_tax' => 3], $result['sync']['tax_modes']);
        $lines = $this->stripeHubLines((string) $document->stripe_invoice_id);
        self::assertCount(1, $lines);
        self::assertSame(120, (int) $lines[0]['amount']);
        self::assertSame('100', $lines[0]['metadata']['motonos_p7_net_minor']);
        self::assertSame('20', $lines[0]['metadata']['motonos_p7_tax_minor']);

        // Presenting the document hands the fee from reserved to invoiced, still exactly once.
        app(InvoiceFinalizationService::class)->finalize($document, $this->stripe);
        $fee = $this->feeRow(9001);
        self::assertSame('invoiced', $fee['collection_status']);
        self::assertSame((string) $document->stripe_invoice_id, $fee['collection_reference']);
    }

    public function test_a_fee_already_collected_electronically_is_reported_but_never_rebilled(): void
    {
        $feeId = $this->fee(9002, [
            'collection_status' => 'collected',
            'collection_method' => 'stripe_connect',
            'collection_reference' => 'pi_fake_9002',
            'accrued_at' => self::CHECKED_IN,
            'period_start' => self::PERIOD_START,
            'period_end' => self::PERIOD_END,
        ]);

        $result = $this->generate($this->subscription());
        $document = $result['document'];

        self::assertSame(11600, (int) $document->net_minor, 'an already-collected fee must not move the payable');
        self::assertSame(13920, (int) $document->total_minor);
        self::assertSame(
            0,
            InvoiceItem::query()->where('invoice_id', $document->id)->where('charge_type', 'hub_booking_fee')->count()
        );
        self::assertSame(2, $this->writesTo('/v1/invoice_items'));

        $memo = $result['calculation']->memo['hub_fees_already_collected'];
        self::assertSame(1, $memo['count']);
        self::assertSame(100, $memo['net_minor']);
        self::assertSame(20, $memo['tax_minor']);
        self::assertSame(120, $memo['gross_minor']);
        self::assertStringContainsString('never re-invoiced', $memo['note']);

        // The settlement that already happened is left exactly as it was.
        $fee = $this->feeRow(9002);
        self::assertSame('collected', $fee['collection_status']);
        self::assertSame('pi_fake_9002', $fee['collection_reference']);
        self::assertNull($fee['reservation_reference']);
        self::assertSame(0, DB::table('hub_booking_fee_events')->where('fee_id', $feeId)->count());
    }

    public function test_every_booking_checked_in_during_the_period_rides_the_one_invoice(): void
    {
        $this->fee(9101);
        $this->fee(9102, ['collection_status' => 'accrued', 'accrued_at' => self::CHECKED_IN, 'collection_method' => 'subscription_invoice']);
        // Checked in before the period opened, so it belongs to last month's invoice instead.
        $this->fee(9103, ['checked_in_at' => '2026-12-01 09:00:00']);

        $result = $this->generate($this->subscription());
        $document = $result['document'];

        $hub = InvoiceItem::query()->where('invoice_id', $document->id)->where('charge_type', 'hub_booking_fee')->orderBy('id')->get();
        self::assertCount(2, $hub, 'two bookings are two lines, not one combined charge');
        self::assertSame([100, 100], $hub->pluck('net_amount')->map(fn ($v) => (int) $v)->all());
        self::assertSame([20, 20], $hub->pluck('tax_amount')->map(fn ($v) => (int) $v)->all());
        self::assertSame(11800, (int) $document->net_minor);
        self::assertSame(2360, (int) $document->tax_minor);
        self::assertSame(14160, (int) $document->total_minor);
        self::assertSame(4, $this->writesTo('/v1/invoice_items'));
        self::assertCount(2, $this->stripeHubLines((string) $document->stripe_invoice_id));
        self::assertSame('synced', $document->sync_status);

        self::assertSame('reserved_for_monthly_invoice', $this->feeRow(9101)['collection_status']);
        self::assertSame('reserved_for_monthly_invoice', $this->feeRow(9102)['collection_status']);
        self::assertSame('uncollected', $this->feeRow(9103)['collection_status'], 'a fee outside the period is not this invoice to bill');
    }

    public function test_a_retry_never_bills_a_fee_twice_and_the_next_period_cannot_claim_it(): void
    {
        $subscription = $this->subscription();
        $this->fee(9201);
        $first = $this->generate($subscription)['document'];
        $writes = count($this->stripe->writes);

        $second = $this->generate($subscription)['document'];
        $third = $this->generate($subscription)['document'];

        self::assertSame($first->id, $second->id);
        self::assertSame($first->id, $third->id);
        self::assertSame(3, $this->writesTo('/v1/invoice_items'), 'a retried generation may not attach the fee again');
        self::assertSame($writes, count($this->stripe->writes), 'a retry with nothing to correct must not call Stripe again');
        self::assertSame(
            1,
            InvoiceItem::query()->where('invoice_id', $second->id)->where('charge_type', 'hub_booking_fee')->count()
        );
        self::assertSame(14040, (int) $second->total_minor);
        self::assertSame((string) $second->stripe_invoice_id, $this->feeRow(9201)['reservation_reference']);

        // The next cycle previews clean: a fee held by the December invoice is invisible to January's document,
        // so the same booking can never appear on two invoices.
        $preview = app(InvoiceCalculationService::class)->calculate(
            $subscription,
            CarbonImmutable::parse(self::PERIOD_END, 'UTC'),
            CarbonImmutable::parse('2027-02-14 00:00:00', 'UTC'),
            true,
            ['invoice_reference' => 'in_next_cycle']
        );
        self::assertSame(
            0,
            count(array_filter($preview->lines, fn (array $line) => $line['charge_type'] === 'hub_booking_fee'))
        );
        self::assertSame(11600, $preview->netMinor());
        self::assertSame('reserved_for_monthly_invoice', $this->feeRow(9201)['collection_status']);
    }

    public function test_a_fee_the_invoice_is_presenting_cannot_be_taken_by_a_settlement(): void
    {
        $this->fee(9301);
        $document = $this->generate($this->subscription())['document'];
        $fees = app(HubBookingFeeService::class);

        // The offline booking was accrued, then the customer produces a card at the hub: the monthly invoice already
        // holds the fee, so the electronic path must be refused rather than racing it onto a second charge.
        self::assertFalse($fees->reserve(9301, 'stripe_connect', 'pi_race_9301'));
        self::assertFalse($fees->confirmElectronicCollection(9301, 'pi_race_9301', 'ch_race_9301'));

        $fee = $this->feeRow(9301);
        self::assertSame('reserved_for_monthly_invoice', $fee['collection_status']);
        self::assertSame((string) $document->stripe_invoice_id, $fee['reservation_reference']);
        self::assertNull($fee['collection_reference']);
        self::assertSame(14040, (int) $document->fresh()->total_minor);
        self::assertSame(3, $this->writesTo('/v1/invoice_items'));
    }

    public function test_a_settlement_that_won_the_race_is_invoiced_only_after_it_fails_and_releases(): void
    {
        $this->fee(9401);
        $releasedFeeId = $this->fee(9402);
        $subscription = $this->subscription();
        $fees = app(HubBookingFeeService::class);
        $fees->accrueOffline(9401, CarbonImmutable::parse(self::PERIOD_START, 'UTC'), CarbonImmutable::parse(self::PERIOD_END, 'UTC'), 'hub-accrual:9401');
        self::assertTrue($fees->reserve(9401, 'stripe_connect', 'pi_electronic_9401'));
        $fees->accrueOffline(9402, CarbonImmutable::parse(self::PERIOD_START, 'UTC'), CarbonImmutable::parse(self::PERIOD_END, 'UTC'), 'hub-accrual:9402');
        self::assertTrue($fees->reserve(9402, 'stripe_connect', 'pi_electronic_9402'));

        $document = $this->generate($subscription)['document'];

        // Neither fee is the invoice's to bill while an electronic attempt holds it.
        self::assertSame(11600, (int) $document->net_minor);
        self::assertSame([], $this->stripeHubLines((string) $document->stripe_invoice_id));
        self::assertSame('reserved_for_electronic_payment', $this->feeRow(9401)['collection_status']);
        self::assertSame('pi_electronic_9401', $this->feeRow(9401)['reservation_reference']);
        self::assertSame(2, $this->writesTo('/v1/invoice_items'));

        // One settles, the other fails and goes back to the invoice.
        self::assertTrue($fees->confirmElectronicCollection(9401, 'pi_electronic_9401', 'ch_settled_9401'));
        self::assertSame('collected', $this->feeRow(9401)['collection_status']);
        self::assertTrue($fees->releaseElectronic(9402, 'pi_electronic_9402'));
        self::assertSame('accrued', $this->feeRow(9402)['collection_status']);

        $again = $this->generate($subscription)['document'];

        // The failed attempt is now the invoice's, and the settled one is still only a memo line.
        self::assertSame($document->id, $again->id);
        self::assertSame(11700, (int) $again->net_minor);
        self::assertSame(14040, (int) $again->total_minor);
        self::assertSame(3, $this->writesTo('/v1/invoice_items'));
        $hub = InvoiceItem::query()->where('invoice_id', $again->id)->where('charge_type', 'hub_booking_fee')->get();
        self::assertSame([$releasedFeeId], $hub->pluck('source_id')->map(fn ($v) => (int) $v)->all());
        self::assertSame('reserved_for_monthly_invoice', $this->feeRow(9402)['collection_status']);
        self::assertSame('collected', $this->feeRow(9401)['collection_status'], 'a collected fee never reappears as a charge');

        // The retried document is presentable: its header, its lines and the fee ledger all say the same money.
        app(InvoiceFinalizationService::class)->finalize($again, $this->stripe);
        self::assertSame(3, InvoiceItem::query()->where('invoice_id', $again->id)->count());
        self::assertSame('invoiced', $this->feeRow(9402)['collection_status']);
    }

    public function test_a_cycle_that_bills_nothing_never_enters_the_collection_schedule(): void
    {
        DB::table('commercial_plan_prices')->where('price_type', 'base')->update(['amount_minor' => 0]);
        $this->stripe->stripeModels = true;
        $this->subscription(['included_trade_units' => 3, 'base_price_snapshot' => 0]);
        $invoice = $this->stripe->seedInvoice([
            'customer' => 'cus_alpha',
            'subscription' => 'sub_alpha',
            'billing_reason' => 'subscription_cycle',
            'collection_method' => 'charge_automatically',
            'period_start' => CarbonImmutable::parse(self::PERIOD_START, 'UTC')->timestamp,
            'period_end' => CarbonImmutable::parse(self::PERIOD_END, 'UTC')->timestamp,
        ]);

        app(ScheduledSubscriptionCollection::class)->prepare($this->stripe, $invoice);

        self::assertSame(0, DB::table('commercial_scheduled_collections')->count(), 'nobody owes anything, so nothing may be scheduled');
        self::assertSame(0, DB::table('commercial_scheduled_collections')->where('stripe_invoice_id', $invoice->id)->count());
        $finalized = array_values(array_filter($this->stripe->writes, fn (array $write) => str_ends_with($write['path'], '/finalize')));
        self::assertCount(1, $finalized);
        self::assertFalse((bool) $finalized[0]['params']['auto_advance'], 'the zero cycle is settled without Stripe ever attempting a payment');
        self::assertSame('motonos-zero-cycle-' . $invoice->id, $finalized[0]['key']);
        self::assertSame('paid', $this->stripe->invoiceStore[$invoice->id]['status']);
        self::assertSame(0, $this->writesTo('/v1/invoice_items'), 'Phase 7 must not invent adjustment lines on a renewal draft');
    }

    public function test_a_zero_subscription_line_still_schedules_when_a_hub_fee_is_waiting(): void
    {
        DB::table('commercial_plan_prices')->where('price_type', 'base')->update(['amount_minor' => 0]);
        $this->stripe->stripeModels = true;
        $this->subscription(['included_trade_units' => 3, 'base_price_snapshot' => 0]);
        $this->fee(9501);
        $invoice = $this->stripe->seedInvoice([
            'customer' => 'cus_alpha',
            'subscription' => 'sub_alpha',
            'billing_reason' => 'subscription_cycle',
            'collection_method' => 'charge_automatically',
            'period_start' => CarbonImmutable::parse(self::PERIOD_START, 'UTC')->timestamp,
            'period_end' => CarbonImmutable::parse(self::PERIOD_END, 'UTC')->timestamp,
        ]);

        app(ScheduledSubscriptionCollection::class)->prepare($this->stripe, $invoice);

        $schedule = DB::table('commercial_scheduled_collections')->where('stripe_invoice_id', $invoice->id)->first();
        self::assertNotNull($schedule, 'a zero subscription line with an accrued fee still has money to collect');
        self::assertSame('scheduled', $schedule->status);
        self::assertSame(1, $this->writesTo('/v1/invoice_items'));
        // The pre-Phase-7 renewal path attaches the net amount and lets Stripe's invoice tax add the VAT, which is
        // the other representation Phase 7 accepts, so the line is £1.00 rather than the £1.20 the document shows.
        self::assertSame(100, (int) $this->stripe->lineStore[$invoice->id][0]['amount']);
        self::assertSame('invoiced', $this->feeRow(9501)['collection_status'], 'the renewal path still confirms its own fee lines');
        self::assertSame($invoice->id, $this->feeRow(9501)['collection_reference']);
    }

    public function test_a_renewal_that_owes_money_is_still_driven_by_the_existing_scheduler(): void
    {
        $this->stripe->stripeModels = true;
        $this->subscription(['included_trade_units' => 3]);
        $invoice = $this->stripe->seedInvoice([
            'customer' => 'cus_alpha',
            'subscription' => 'sub_alpha',
            'billing_reason' => 'subscription_cycle',
            'collection_method' => 'charge_automatically',
            'period_start' => CarbonImmutable::parse(self::PERIOD_START, 'UTC')->timestamp,
            'period_end' => CarbonImmutable::parse(self::PERIOD_END, 'UTC')->timestamp,
            'lines' => [[
                'type' => 'subscription',
                'amount' => 12000,
                'unit_amount' => 12000,
                'quantity' => 1,
                'price' => ['id' => 'price_connected_12m'],
                'subscription' => 'sub_alpha',
            ]],
        ]);

        app(ScheduledSubscriptionCollection::class)->prepare($this->stripe, $invoice);

        $schedule = DB::table('commercial_scheduled_collections')->where('stripe_invoice_id', $invoice->id)->first();
        self::assertNotNull($schedule);
        self::assertSame('scheduled', $schedule->status);
        self::assertSame(0, (int) $schedule->additional_trade_units);
        // Phase 7 does not raise the recurring document from this path, so there is still exactly one generator.
        self::assertSame(0, DB::table('commercial_subscription_invoices')->count());
        self::assertSame(0, DB::table('commercial_invoice_items')->count());
        self::assertSame(0, DB::table('commercial_financial_ledger')->count());
        self::assertSame(0, $this->writesTo('/v1/invoices'), 'the renewal draft Stripe raised is never opened a second time');
    }
}
