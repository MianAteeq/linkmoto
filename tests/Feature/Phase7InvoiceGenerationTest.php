<?php

namespace Tests\Feature;

use App\Models\Commercial\BusinessInvoice;
use App\Models\Commercial\BusinessSubscription;
use App\Models\Commercial\InvoiceItem;
use App\Services\Commercial\FinancialSettings;
use App\Services\Commercial\InvoiceGenerationService;
use App\Services\Commercial\InvoiceFinalizationService;
use App\Services\Commercial\InvoicePdfService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\FakeStripeClient;
use Tests\Support\Phase7Schema;
use Tests\TestCase;
use UnexpectedValueException;

/**
 * Turning a computed billing period into a document that exists, is agreed with Stripe, and can be printed.
 *
 * These tests pin the behaviour that makes slice 4 safe to run against a real account: one document per period
 * however often it is retried, a Stripe-raised recurring line is adopted rather than billed twice, a disagreement
 * with Stripe blocks presentation instead of being rounded away, a cycle that bills nothing is settled without any
 * collection attempt, and a finalized document is history that a later price change cannot move. Every Stripe
 * interaction goes through Tests\Support\FakeStripeClient, which computes its own totals from what was attached,
 * so agreement here means the two systems genuinely arrived at the same money independently.
 */
class Phase7InvoiceGenerationTest extends TestCase
{
    private const BUSINESS = 501;
    private const PERIOD_START = '2026-12-14 00:00:00';
    private const PERIOD_END = '2027-01-14 00:00:00';

    private FakeStripeClient $stripe;

    protected function setUp(): void
    {
        parent::setUp();
        Phase7Schema::migrate(withDiscounts: true);
        Storage::fake('local');

        config([
            'commercial_billing.merchant_name' => 'Motonos Ltd',
            'commercial_billing.mode' => 'test',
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
        // Three active Trade Units against one included: the additional-unit line is what proves a per-unit price
        // is multiplied rather than billed once.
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

    /** @return array{document: BusinessInvoice, calculation: \App\Services\Commercial\InvoiceCalculationResult, sync: array<string, mixed>|null} */
    private function generate(BusinessSubscription $subscription, ?object $invoice = null): array
    {
        return app(InvoiceGenerationService::class)->forSubscription(
            $subscription,
            $this->stripe,
            $invoice,
            CarbonImmutable::parse(self::PERIOD_START, 'UTC')
        );
    }

    /** Writes that hit one exact endpoint, so a path fragment cannot be counted twice. */
    private function writesTo(string $path): int
    {
        return count(array_filter($this->stripe->writes, fn (array $write) => $write['path'] === $path));
    }

    /** Everything a printed document is built from, so a test can prove none of it moved. */
    private function snapshot(int $invoiceId): string
    {
        return json_encode([
            DB::table('commercial_subscription_invoices')->where('id', $invoiceId)->first(),
            DB::table('commercial_invoice_items')->where('invoice_id', $invoiceId)->orderBy('id')->get(),
            DB::table('commercial_financial_ledger')->where('invoice_id', $invoiceId)->orderBy('id')->get(),
        ], JSON_THROW_ON_ERROR);
    }

    public function test_a_billing_period_becomes_one_document_that_stripe_agrees_with(): void
    {
        $result = $this->generate($this->subscription());
        $document = $result['document'];

        self::assertSame('draft', $document->status);
        self::assertSame('motono', $document->number_source);
        self::assertSame('subscription', $document->invoice_kind);
        self::assertSame(11600, (int) $document->subtotal_minor);
        self::assertSame(11600, (int) $document->net_minor);
        self::assertSame(2320, (int) $document->tax_minor);
        self::assertSame(13920, (int) $document->total_minor);
        self::assertSame(13920, (int) $document->remaining_minor);
        self::assertSame('synced', $document->sync_status);
        self::assertFalse((bool) $document->needs_review);
        self::assertSame(1, $this->writesTo('/v1/invoices'), 'only one Stripe invoice may be opened for a period');
        self::assertSame(2, $result['sync']['attached']);

        // Stripe was expected to show the VAT inside the line amounts, because no stripe_tax_rate_id is
        // configured for the approved rate. That recorded view is what later reconciliations compare against.
        self::assertSame(
            ['subtotal_minor' => 13920, 'tax_minor' => 0, 'total_minor' => 13920],
            (array) $document->fresh()->stripe_view
        );

        $items = InvoiceItem::query()->where('invoice_id', $document->id)->orderBy('id')->get();
        self::assertSame(['base_subscription', 'additional_trade_unit'], $items->pluck('charge_type')->all());
        self::assertSame([12000, 1920], $items->pluck('gross_amount')->map(fn ($v) => (int) $v)->all());
        self::assertSame([2000, 320], $items->pluck('tax_amount')->map(fn ($v) => (int) $v)->all());
        self::assertSame('standard', $items[0]->tax_classification);
        self::assertNotNull($items[0]->stripe_invoice_line_id);
        self::assertSame(2, (int) $items[1]->quantity, 'two additional Trade Units must bill twice');
        // The printed basis names the catalogue row the price came from, so a later reprice can be traced.
        self::assertSame(
            '2 additional Trade Units x £8.00, price #2',
            (string) $items[1]->metadata['calculation']
        );
        self::assertSame(800, (int) $items[1]->unit_amount, 'the document shows the unit price, not the split total');
    }

    public function test_generating_the_same_period_again_writes_nothing_new_to_stripe(): void
    {
        $subscription = $this->subscription();
        $first = $this->generate($subscription)['document'];
        $writes = count($this->stripe->writes);

        $second = $this->generate($subscription)['document'];

        self::assertSame($first->id, $second->id, 'a retry must reuse the document rather than raise a second one');
        self::assertSame(1, $this->writesTo('/v1/invoices'));
        self::assertSame(2, $this->writesTo('/v1/invoice_items'));
        self::assertSame($writes, count($this->stripe->writes), 'a retry that has nothing to correct must not call Stripe again');
        self::assertSame(2, InvoiceItem::query()->where('invoice_id', $second->id)->count());
        self::assertSame('synced', $second->sync_status);
    }

    public function test_a_recurring_line_stripe_raised_is_adopted_instead_of_billed_a_second_time(): void
    {
        $subscription = $this->subscription();
        // Stripe raises the subscription's own line when the cycle starts. Motonos must not add a second charge
        // for it, and must not invent an adjustment line to cover the difference either.
        $invoice = $this->stripe->seedInvoice([
            'customer' => $subscription->stripe_customer_id,
            'subscription' => $subscription->stripe_subscription_id,
            'billing_reason' => 'subscription_cycle',
            'period_start' => CarbonImmutable::parse(self::PERIOD_START, 'UTC')->timestamp,
            'period_end' => CarbonImmutable::parse(self::PERIOD_END, 'UTC')->timestamp,
            'lines' => [[
                'type' => 'subscription',
                'amount' => 12000,
                'unit_amount' => 12000,
                'quantity' => 1,
                'price' => ['id' => 'price_connected_12m'],
                'subscription' => $subscription->stripe_subscription_id,
                'description' => 'Motonos Connected subscription',
            ]],
        ]);

        $result = $this->generate($subscription, $invoice);

        self::assertSame(1, $result['sync']['adopted']);
        self::assertSame(1, $result['sync']['attached']);
        self::assertSame(1, $this->writesTo('/v1/invoice_items'), 'the adopted line must never be re-raised');
        self::assertSame(0, $this->writesTo('/v1/invoices'), 'an invoice Stripe already raised must not be opened again');
        self::assertSame('synced', $result['document']->sync_status);
        self::assertStringContainsString(
            'is carried by Stripe line',
            implode(' ', (array) $result['sync']['notes'])
        );

        $base = InvoiceItem::query()->where('invoice_id', $result['document']->id)->where('charge_type', 'base_subscription')->first();
        self::assertSame($this->stripe->lineStore[$invoice->id][0]['id'], (string) $base->stripe_invoice_line_id);
    }

    public function test_a_line_stripe_taxes_itself_is_attached_as_a_net_amount_with_that_rate(): void
    {
        DB::table('commercial_tax_rates')->where('classification', 'standard')->update(['stripe_tax_rate_id' => 'txr_gb_standard_20']);
        $this->stripe->taxRates = ['txr_gb_standard_20' => 2000];

        $result = $this->generate($this->subscription());
        $document = $result['document'];

        self::assertSame([], $result['sync']['notes'] ?? []);
        self::assertArrayNotHasKey('embedded_tax', $result['sync']['tax_modes']);
        self::assertSame(2, $result['sync']['tax_modes']['stripe_tax_rate']);
        self::assertSame('synced', $document->sync_status);
        // Net plus Stripe's own VAT, which is the other way to make the two systems agree.
        self::assertSame(
            ['subtotal_minor' => 11600, 'tax_minor' => 2320, 'total_minor' => 13920],
            (array) $document->stripe_view
        );
        self::assertSame(1, $this->writesTo('/v1/invoices/' . $document->stripe_invoice_id), 'the approved rate is applied to the invoice once');
    }

    public function test_a_disagreement_with_stripe_is_reported_and_blocks_presentation(): void
    {
        $this->stripe->taxAdjustment = 100;

        $document = $this->generate($this->subscription())['document'];

        self::assertSame('sync_failed', $document->sync_status);
        self::assertTrue((bool) $document->needs_review);
        self::assertStringContainsString('Stripe reports', implode(' ', (array) $document->sync_notes));
        // The issued amounts are frozen history: a disagreement must never rewrite them.
        self::assertSame(2320, (int) $document->tax_minor);
        self::assertSame(13920, (int) $document->total_minor);

        try {
            app(InvoiceFinalizationService::class)->finalize($document, $this->stripe);
            self::fail('A document Stripe does not agree with must never be presented.');
        } catch (UnexpectedValueException $exception) {
            self::assertStringContainsString('does not agree with Stripe', $exception->getMessage());
            self::assertStringContainsString('Stripe reports', $exception->getMessage());
        }

        self::assertNull($document->fresh()->finalized_at);
        self::assertSame('draft', $document->fresh()->status);
        self::assertSame(0, $this->writesTo('/v1/invoices/' . $document->stripe_invoice_id . '/finalize'));
    }

    public function test_a_cycle_that_bills_nothing_is_settled_without_anything_being_charged(): void
    {
        DB::table('commercial_plan_prices')->where('price_type', 'base')->update(['amount_minor' => 0]);
        DB::table('trading_units')->where('vender_id', self::BUSINESS)->delete();
        $subscription = $this->subscription(['included_trade_units' => 3]);

        $result = $this->generate($subscription);
        self::assertTrue($result['calculation']->isZeroValue());
        self::assertSame('synced', $result['document']->sync_status);
        self::assertSame(0, $this->writesTo('/v1/invoice_items'), 'a zero charge is shown on the document, not billed through Stripe');

        $finalized = app(InvoiceFinalizationService::class)->finalize($result['document'], $this->stripe);

        self::assertTrue($finalized['zero_value']);
        self::assertSame(0, $finalized['ledger'], 'a document with no financial effect must post no movement');
        self::assertSame('paid', $finalized['document']->status);
        self::assertSame(0, (int) $finalized['document']->remaining_minor);
        self::assertSame('payment_pending', $finalized['document']->payment_state, 'settled is what status says, not a fifth payment lane');
        self::assertSame(0, DB::table('commercial_financial_ledger')->count());
        self::assertSame(0, DB::table('commercial_payment_transactions')->count(), 'nothing was charged, so no payment may be recorded');
        self::assertMatchesRegularExpression('/^INV-\d{4}-\d{6}$/', (string) $finalized['number']);
    }

    public function test_generating_a_period_charges_nothing_until_the_document_is_finalized(): void
    {
        $document = $this->generate($this->subscription())['document'];

        self::assertSame(0, DB::table('commercial_financial_ledger')->count(), 'a draft must leave no receivable behind');
        self::assertSame(0, DB::table('commercial_notification_log')->count());
        self::assertNull($document->number, 'a number is consumed at presentation, so an abandoned draft cannot burn one');

        $finalized = app(InvoiceFinalizationService::class)->finalize($document, $this->stripe);

        self::assertSame('open', $finalized['document']->status);
        self::assertSame(3, $finalized['ledger'], 'the receivable, the revenue and the VAT are three movements');
        self::assertSame(
            ['receivable', 'subscription_revenue', 'vat_control'],
            DB::table('commercial_financial_ledger')->orderBy('id')->pluck('account')->all()
        );
        self::assertSame(
            [13920, 11600, 2320],
            DB::table('commercial_financial_ledger')->orderBy('id')->pluck('amount_minor')->map(fn ($v) => (int) $v)->all()
        );
        self::assertSame(1, DB::table('commercial_notification_log')->count());
        self::assertNotNull($finalized['document']->document_path);
    }

    public function test_a_finalized_document_is_not_moved_by_a_later_price_change(): void
    {
        $subscription = $this->subscription();
        $document = $this->generate($subscription)['document'];
        app(InvoiceFinalizationService::class)->finalize($document, $this->stripe);
        $before = $this->snapshot((int) $document->id);
        $writes = count($this->stripe->writes);

        DB::table('commercial_plan_prices')->where('price_type', 'base')->update(['amount_minor' => 15000]);
        $again = $this->generate($subscription);

        self::assertSame($document->id, $again['document']->id);
        self::assertNull($again['sync'], 'a presented document is never re-synced');
        self::assertSame($before, $this->snapshot((int) $document->id), 'a reprice must not touch an issued document');
        self::assertSame($writes, count($this->stripe->writes));
        // The new price does change what the next period will bill, which is the whole point of not editing history.
        self::assertSame(16600, $again['calculation']->netMinor());
        self::assertSame(19920, $again['calculation']->totalMinor());
    }

    public function test_the_printed_document_shows_the_stored_figures_and_where_they_came_from(): void
    {
        $document = $this->generate($this->subscription())['document'];
        app(InvoiceFinalizationService::class)->finalize($document, $this->stripe);
        $pdf = app(InvoicePdfService::class);
        $data = $pdf->data($document);

        self::assertSame('£116.00', $data['totals']['net']);
        self::assertSame('£23.20', $data['totals']['tax']);
        self::assertSame('£139.20', $data['totals']['total']);
        self::assertSame('£139.20', $data['totals']['due']);
        self::assertSame('Motonos Ltd', $data['supplier']['legal_name']);
        self::assertSame(2, count($data['lines']));
        self::assertStringContainsString('price #1', $data['lines'][0]['basis']);
        self::assertSame('standard', $data['tax']['summary'][0]['classification']);
        self::assertSame('20%', $data['tax']['summary'][0]['rate']);

        $html = $pdf->html($document);
        self::assertStringContainsString('£139.20', $html);
        self::assertStringContainsString((string) $document->fresh()->number, $html);

        // The Motonos PDF is the presented document; Stripe's own copy stays linked beside it for the payment.
        $path = (string) $document->fresh()->document_path;
        self::assertNotSame('', $path);
        Storage::disk('local')->assertExists($path);
        self::assertStringStartsWith(InvoicePdfService::DIRECTORY . '/', $path);
        self::assertStringEndsWith('.pdf', $path);
    }

    public function test_generation_refuses_to_run_while_the_ledger_gate_is_closed(): void
    {
        config(['commercial_billing.phase7.invoice_ledger' => false]);
        $this->expectException(HttpException::class);
        $this->expectExceptionMessage('COMMERCIAL_P7_LEDGER');
        $this->generate($this->subscription());
    }

    public function test_generation_refuses_to_run_without_the_supplier_identity_it_needs(): void
    {
        config(['commercial_billing.merchant_name' => null]);
        $this->expectException(HttpException::class);
        $this->expectExceptionMessage('supplier.legal_name');
        $this->generate($this->subscription());
    }
}
