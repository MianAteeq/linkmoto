<?php

namespace Tests\Feature;

use App\Models\Commercial\BusinessInvoice;
use App\Models\Commercial\BusinessSubscription;
use App\Services\Commercial\AdjustmentActor;
use App\Services\Commercial\FinancialLedgerService;
use App\Services\Commercial\FinancialSettings;
use App\Services\Commercial\InvoiceFinalizationService;
use App\Services\Commercial\InvoiceGenerationService;
use App\Services\Commercial\PaymentLedgerService;
use App\Services\Commercial\PaymentReconciliationService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\FakeStripeClient;
use Tests\Support\Phase7Schema;
use Tests\TestCase;

/**
 * Reconciliation: fourteen questions about whether the two billing systems agree, and one rule about what happens
 * when they do not - the answer is recorded, never applied.
 *
 * Every test here introduces exactly one disagreement into an otherwise agreeing document and asserts two things:
 * that the comparison names it with both figures, and that nothing else moved. The second half is the important half.
 * A scheduled job that "fixed" a local row by copying whatever Stripe returned would destroy the evidence an
 * accountant needs in order to say afterwards which side was wrong, so the sweep may only insert a finding, and only
 * a person holding the Reconciliation permission may close one - and even then only after the comparison stops
 * reproducing. Findings also have to be stable: a sweep that runs hourly must not file the same disagreement twice,
 * and must not turn an unreachable Stripe into a hundred false money findings during an outage.
 */
class Phase7PaymentReconciliationTest extends TestCase
{
    private const BUSINESS = 715;
    private const PERIOD_START = '2026-12-14 00:00:00';
    private const PERIOD_END = '2027-01-14 00:00:00';

    /** The generated invoice: net 11600, VAT 2320, total 13920, presented as gross lines with the tax inside. */
    private const TOTAL = 13920;

    private FakeStripeClient $stripe;

    private int $rows = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Phase7Schema::migrate(withDiscounts: true);
        Storage::fake('local');
        $this->stripe = new FakeStripeClient();

        config([
            'commercial_billing.merchant_name' => 'Motonos Ltd',
            'commercial_billing.mode' => 'test',
            'commercial_billing.phase7.invoice_ledger' => true,
            'commercial_billing.phase7.tax_enabled' => true,
            'commercial_billing.phase7.documents' => true,
            // Closed on purpose: the settlement lane must stay silent until the Connect feed is approved, and the
            // test that opens it says so.
            'commercial_billing.phase7.settlement_ledger' => false,
            'commercial_billing.phase7.auto_collect' => false,
            'commercial_billing.phase7.mid_period_prorate' => false,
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
    }

    // ---------------------------------------------------------------- fixtures

    private function subscription(): BusinessSubscription
    {
        return BusinessSubscription::create([
            'business_id' => self::BUSINESS, 'plan_id' => 1, 'price_id' => 1, 'product_area' => 'motonos',
            'access_status' => 'active', 'starts_at' => '2026-01-14 00:00:00', 'currency' => 'GBP',
            'base_price_snapshot' => 10000, 'included_trade_units' => 1, 'billing_anchor_at' => '2026-12-14 09:00:00',
            'stripe_customer_id' => 'cus_alpha', 'stripe_subscription_id' => 'sub_alpha',
            'stripe_price_id' => 'price_connected_12m', 'current_period_start' => self::PERIOD_START,
            'current_period_end' => self::PERIOD_END, 'activated_at' => '2026-01-14 00:00:00',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * One billing cycle, generated and finalized the way production does it, with the Stripe side agreeing.
     *
     * The periods are aligned deliberately. A real Stripe takes them from the subscription cycle; this fake stamps
     * the instant it finalizes, which would leave every test starting from a period disagreement and hide the one
     * variable it is trying to introduce.
     */
    private function issued(): BusinessInvoice
    {
        $document = app(InvoiceGenerationService::class)
            ->forSubscription($this->subscription(), $this->stripe, null, CarbonImmutable::parse(self::PERIOD_START, 'UTC'))['document'];
        $document = app(InvoiceFinalizationService::class)->finalize($document, $this->stripe)['document'];

        $this->stripe->patchInvoice((string) $document->stripe_invoice_id, [
            'period_start' => CarbonImmutable::parse(self::PERIOD_START, 'UTC')->getTimestamp(),
            'period_end' => CarbonImmutable::parse(self::PERIOD_END, 'UTC')->getTimestamp(),
        ]);

        return $document;
    }

    /** The whole invoice paid, with the cash leg the webhook would have posted. */
    private function paid(BusinessInvoice $document, string $charge = 'ch_alpha_paid'): void
    {
        $this->stripe->seedObject('customer', ['id' => 'cus_alpha', 'balance' => 0, 'currency' => 'gbp']);
        $this->stripe->seedObject('charge', [
            'id' => $charge, 'amount' => self::TOTAL, 'amount_captured' => self::TOTAL, 'amount_refunded' => 0,
            'payment_intent' => 'pi_' . $charge, 'status' => 'succeeded', 'currency' => 'gbp',
        ]);

        $payment = DB::table('commercial_payment_transactions')->insertGetId([
            'transaction_type' => 'payment', 'business_id' => self::BUSINESS, 'invoice_id' => (int) $document->id,
            'business_subscription_id' => (int) $document->business_subscription_id,
            'stripe_payment_intent_id' => 'pi_' . $charge, 'stripe_charge_id' => $charge,
            'amount_minor' => self::TOTAL, 'currency' => 'GBP', 'status' => 'succeeded', 'processed_at' => now(),
            'idempotency_key' => 'p7-payment-' . $charge, 'created_at' => now(), 'updated_at' => now(),
        ]);

        app(PaymentLedgerService::class)->recordCollection($document, self::TOTAL, $charge, $payment);
        $document->forceFill(['paid_minor' => self::TOTAL, 'remaining_minor' => 0, 'status' => 'paid'])->save();

        // Stripe collected it too. A fixture that settles only the Motonos side would start every refund test from
        // a payment-status disagreement and blame the comparison for it.
        $this->stripe->patchInvoice((string) $document->stripe_invoice_id, ['status' => 'paid', 'amount_paid' => self::TOTAL]);
    }

    /**
     * A second Motonos document written directly rather than through the billing cycle, for the tests that need the
     * platform to hold (or not hold) a row the generation path would never have produced.
     *
     * It is deliberately inert: its number fits the approved pattern, it has no stored lines for the line lane to
     * read, and its Stripe reference points at nothing the fake has ever seen - so an unreadable object is counted
     * as unreachable work instead of being reported as a disagreement about money.
     */
    private function row(array $attributes = []): BusinessInvoice
    {
        $seq = ++$this->rows;

        $id = DB::table('commercial_subscription_invoices')->insertGetId(array_merge([
            'business_id' => self::BUSINESS, 'business_subscription_id' => 1,
            'stripe_invoice_id' => 'in_unreachable_' . $seq,
            'number' => 'INV-2026-' . str_pad((string) $seq, 6, '0', STR_PAD_LEFT), 'number_source' => 'motono',
            'currency' => 'GBP', 'subtotal_minor' => 11600, 'net_minor' => 11600, 'discount_minor' => 0,
            'tax_minor' => 2320, 'total_minor' => self::TOTAL, 'paid_minor' => 0, 'remaining_minor' => self::TOTAL,
            'status' => 'open', 'sync_status' => 'synced', 'finalized_at' => '2026-12-14 09:00:00',
            'issued_at' => '2026-12-14 09:00:00', 'created_at' => now(), 'updated_at' => now(),
        ], $attributes));

        return BusinessInvoice::findOrFail($id);
    }

    /** A refund row, as an approved-and-executed refund would have left it. */
    private function refundRow(BusinessInvoice $document, array $attributes = []): int
    {
        return (int) DB::table('commercial_payment_transactions')->insertGetId(array_merge([
            'transaction_type' => 'refund', 'business_id' => self::BUSINESS, 'invoice_id' => (int) $document->id,
            'amount_minor' => 1920, 'currency' => 'GBP', 'status' => 'succeeded', 'processed_at' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ], $attributes));
    }

    /** Post a credit into the ledger by hand, which is the only way to test a balance nobody granted. */
    private function postCredit(int $amountMinor, string $group, ?int $documentId = null): void
    {
        app(FinancialLedgerService::class)->postGroup($group, [[
            'idempotency_key' => $group,
            'business_id' => self::BUSINESS,
            'document_type' => 'business_credit',
            'document_id' => $documentId,
            'account' => 'customer_credit',
            'sign' => 1,
            'amount_minor' => $amountMinor,
            'currency' => 'GBP',
            'occurred_at' => '2026-12-15 09:00:00',
            'description' => 'Credit granted by a decision this test is about to audit',
        ]]);
    }

    private function books(): PaymentReconciliationService
    {
        return app(PaymentReconciliationService::class);
    }

    /** An accountant: a person, holding exactly the permission the closing workflow asks for. */
    private function accountant(): AdjustmentActor
    {
        return AdjustmentActor::of(61, [PaymentReconciliationService::PERMISSION], 'accountant');
    }

    /** A person who may look at the reconciliation page and nothing more. */
    private function clerk(): AdjustmentActor
    {
        return AdjustmentActor::of(62, ['Invoices View'], 'clerk');
    }

    // ---------------------------------------------------------------- helpers

    /**
     * Every disagreement the comparison currently reports, labelled, so a test can say what came back when it
     * expected nothing.
     *
     * @param array<string, mixed> $filters
     * @return array<int, string> e.g. 'amount/invoice.subtotal_minor'
     */
    private function reported(array $filters = []): array
    {
        return array_map(
            fn (array $gap) => $gap['type'] . '/' . $gap['document_type'] . '.' . $gap['facts']['field'],
            $this->books()->discrepancies($this->stripe, $filters)
        );
    }

    /**
     * The one disagreement about a field, so a test can assert on both recorded sides. Asserting that there is only
     * one is the point: a comparison that reports a field twice has two answers to the same question. Some fields
     * are legitimately answered twice by different lanes, which is what `$type` narrows.
     *
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    private function report(string $field, array $filters = [], ?string $type = null): array
    {
        $matches = array_values(array_filter($this->books()->discrepancies($this->stripe, $filters),
            fn (array $gap) => $gap['facts']['field'] === $field && ($type === null || $gap['type'] === $type)));

        self::assertCount(1, $matches, 'expected exactly one disagreement about ' . $field . ', saw: ' . implode(', ', $this->reported($filters)));

        return $matches[0];
    }

    /** @return array<int, string> the fields of every finding the sweep has filed */
    private function fields(): array
    {
        return DB::table('commercial_reconciliation_findings')->orderBy('id')->pluck('field')->all();
    }

    /** The single filed finding about one field, so the workflow tests can name it. */
    private function filed(string $field): object
    {
        $rows = DB::table('commercial_reconciliation_findings')->where('field', $field)->get();

        self::assertCount(1, $rows, 'expected one filed finding about ' . $field . ', saw: ' . implode(', ', $this->fields()));

        return $rows[0];
    }

    /**
     * File exactly one finding, by the least exotic route: a healthy paid invoice that Stripe happens to hold in
     * the wrong currency. The workflow tests need a stored row to act on, not another comparison.
     */
    private function filedGap(string $field = 'currency'): object
    {
        $document = $this->issued();
        $this->paid($document);
        $this->stripe->patchInvoice((string) $document->stripe_invoice_id, ['currency' => 'eur']);
        $this->books()->run($this->stripe);

        return $this->filed($field);
    }

    /**
     * Everything a sweep could be tempted to change, hashed. The findings table is deliberately not in here: it is
     * the only table reconciliation is allowed to write to.
     *
     * @return array<string, string>
     */
    private function snapshot(): array
    {
        $tables = [
            'commercial_subscription_invoices', 'commercial_invoice_items', 'commercial_financial_ledger',
            'commercial_payment_transactions', 'commercial_credit_notes', 'commercial_business_credits',
            'commercial_payment_settlements', 'commercial_document_sequences', 'commercial_financial_settings',
            'hub_booking_fees', 'business_subscriptions',
        ];

        $out = [];
        foreach ($tables as $table) {
            $out[$table] = md5(json_encode(DB::table($table)->orderByRaw('id')->get()->map(fn ($row) => (array) $row)->all()));
        }

        return $out;
    }

    // ---------------------------------------------------------------- existence

    public function test_a_document_both_systems_agree_with_produces_no_findings(): void
    {
        $document = $this->issued();
        $this->paid($document);
        $before = $this->snapshot();

        // The baseline every other test relies on: a healthy document must produce silence, not near-misses.
        self::assertSame([], $this->reported());
        self::assertSame(['disagreements' => 0], array_intersect_key($this->books()->run($this->stripe), ['disagreements' => null]));
        self::assertSame(0, DB::table('commercial_reconciliation_findings')->count());
        self::assertSame($before, $this->snapshot(), 'a sweep that finds nothing may still not settle, post or rewrite anything');
    }

    public function test_a_document_stripe_taxes_itself_still_agrees_with_the_recorded_view(): void
    {
        DB::table('commercial_tax_rates')->where('classification', 'standard')->update(['stripe_tax_rate_id' => 'txr_gb_standard_20']);
        $this->stripe->taxRates = ['txr_gb_standard_20' => 2000];

        $document = $this->issued();

        // The other representation of the same money: net lines plus Stripe's own VAT. Both are correct, so neither
        // may read as a disagreement, which is why the recorded view rather than the accounting columns is compared.
        self::assertSame(['subtotal_minor' => 11600, 'tax_minor' => 2320, 'total_minor' => 13920], (array) $document->stripe_view);
        self::assertSame([], $this->reported());
    }

    public function test_a_stripe_invoice_that_vanished_is_reported_without_touching_the_document(): void
    {
        $document = $this->issued();
        $before = $this->snapshot();
        $this->stripe->vanish('invoice', (string) $document->stripe_invoice_id);

        $gap = $this->report('stripe_invoice_id');

        self::assertSame('missing_stripe', $gap['type']);
        self::assertSame('warning', $gap['facts']['severity'], 'a missing remote object is a question, not a verdict');
        self::assertSame('not found', $gap['facts']['remote']);
        self::assertSame($before, $this->snapshot(), 'a document is never deleted because one side is currently unreadable');
    }

    public function test_a_finalized_document_with_no_stripe_reference_says_it_was_never_billed(): void
    {
        $document = $this->issued();
        DB::table('commercial_subscription_invoices')->where('id', $document->id)->update(['stripe_invoice_id' => '']);

        $gap = $this->report('stripe_invoice_id', [], 'missing_stripe');

        self::assertSame('missing_stripe', $gap['type']);
        self::assertSame('critical', $gap['facts']['severity'], 'a presented invoice nobody was ever billed for is the worst kind of silence');
        self::assertSame('no reference stored', $gap['facts']['remote']);
        // The orphan lane has to agree: the Stripe invoice the document used to point at is still out there with no
        // Motonos row claiming it, which is the same accident seen from the other side.
        self::assertContains('missing_local/invoice.stripe_invoice_id', $this->reported());
    }

    public function test_an_unreachable_stripe_is_counted_and_never_written_as_a_disagreement(): void
    {
        $this->row();
        $before = $this->snapshot();

        $summary = $this->books()->run($this->stripe);

        // During an outage the honest answer is "I could not check", not a list of invented money findings.
        self::assertSame(1, $summary['unreachable']);
        self::assertSame(0, $summary['disagreements']);
        self::assertSame(0, $summary['recorded']);
        self::assertSame([], $this->fields());
        self::assertSame($before, $this->snapshot());
    }

    public function test_an_invoice_only_stripe_holds_is_reported_as_missing_locally(): void
    {
        $this->issued();
        $this->stripe->seedInvoice([
            'customer' => 'cus_alpha', 'status' => 'open',
            'lines' => [['amount' => 5000, 'description' => 'A charge Motonos has never heard of']],
        ]);

        $gap = $this->report('stripe_invoice_id');

        self::assertSame('missing_local', $gap['type']);
        self::assertSame('critical', $gap['facts']['severity']);
        self::assertSame(self::BUSINESS, $gap['facts']['business_id'], 'the customer the invoice belongs to identifies the business');
        self::assertSame('5000', $gap['facts']['remote'], 'the amount the customer was billed has to be in the finding');
    }

    // ---------------------------------------------------------------- money

    public function test_a_currency_disagreement_is_critical(): void
    {
        $document = $this->issued();
        $this->stripe->patchInvoice((string) $document->stripe_invoice_id, ['currency' => 'eur']);

        $gap = $this->report('currency');

        self::assertSame('currency', $gap['type']);
        self::assertSame('GBP', $gap['facts']['local']);
        self::assertSame('EUR', $gap['facts']['remote'], 'both sides are normalised so the difference is readable');
        self::assertSame('critical', $gap['facts']['severity']);
    }

    public function test_money_stripe_computes_differently_is_reported_for_net_and_vat(): void
    {
        $document = $this->issued();
        $this->stripe->subtotalAdjustment = 500;
        $this->stripe->taxAdjustment = 120;

        $net = $this->report('subtotal_minor');
        $vat = $this->report('tax_minor');

        self::assertSame('13920', $net['facts']['local'], 'the recorded Stripe view is the figure compared, not the net column');
        self::assertSame('14420', $net['facts']['remote']);
        self::assertSame('amount', $net['type']);
        self::assertSame('0', $vat['facts']['local']);
        self::assertSame('120', $vat['facts']['remote']);
        self::assertSame('vat', $vat['type']);
        self::assertSame(self::TOTAL, (int) $document->fresh()->total_minor, 'a Stripe total that moved did not move the document');
    }

    public function test_a_discount_header_the_lines_do_not_support_is_reported(): void
    {
        $document = $this->issued();
        DB::table('commercial_subscription_invoices')->where('id', $document->id)->update(['discount_minor' => 750]);

        $gap = $this->report('discount_minor');

        self::assertSame('discount', $gap['type']);
        self::assertSame('0', $gap['facts']['local'], 'what the lines actually discount');
        self::assertSame('0', $gap['facts']['remote'], 'what Stripe shows');
        self::assertStringContainsString('750', $gap['facts']['detail'], 'the header figure the document claims belongs in the evidence');
    }

    public function test_a_billing_period_stripe_dates_differently_is_reported_and_a_same_day_skew_is_not(): void
    {
        $document = $this->issued();
        $reference = (string) $document->stripe_invoice_id;
        $start = CarbonImmutable::parse(self::PERIOD_START, 'UTC')->getTimestamp();

        // Stripe stamps period boundaries with the instant it computed them, so an hour of skew is not a
        // disagreement about which month a business is being billed for. A different day is.
        $this->stripe->patchInvoice($reference, ['period_start' => $start + 3600]);
        self::assertSame([], $this->reported(), 'clock skew must not read as a billing period difference');

        $this->stripe->patchInvoice($reference, ['period_start' => $start + (14 * 86400)]);
        $gap = $this->report('period_start');

        self::assertSame('period', $gap['type']);
        self::assertSame('2026-12-14', $gap['facts']['local']);
        self::assertSame('2026-12-28', $gap['facts']['remote']);
        self::assertSame('warning', $gap['facts']['severity']);
    }

    // ---------------------------------------------------------------- payment status

    public function test_money_that_arrived_without_being_posted_is_found_three_ways(): void
    {
        $document = $this->issued();
        // Stripe collected the invoice and no webhook ever told Motonos: status, the outstanding amount and the
        // receivable the ledger still carries all disagree, and the ledger is not quietly adjusted to match.
        $this->stripe->patchInvoice((string) $document->stripe_invoice_id, ['status' => 'paid', 'amount_paid' => self::TOTAL]);

        self::assertSame('critical', $this->report('status')['facts']['severity']);
        self::assertSame('warning', $this->report('remaining_minor')['facts']['severity']);
        $receivable = $this->report('ledger_receivable');
        self::assertSame('critical', $receivable['facts']['severity']);
        self::assertSame((string) self::TOTAL, $receivable['facts']['local']);
        self::assertSame('0', $receivable['facts']['remote']);
        self::assertSame((string) self::TOTAL, (string) app(PaymentLedgerService::class)->receivable((int) $document->id));
    }

    // ---------------------------------------------------------------- lines

    public function test_a_line_only_one_system_carries_is_named_on_both_sides(): void
    {
        $document = $this->issued();
        $item = (object) DB::table('commercial_invoice_items')->where('invoice_id', $document->id)->orderBy('id')->first();

        // One update produces both halves of the truth: the Motonos line has no Stripe counterpart, and the Stripe
        // line it used to match has no document behind it. A comparison that only looked one way would find half.
        DB::table('commercial_invoice_items')->where('id', $item->id)->update(['stripe_invoice_line_id' => 'il_never_attached']);

        $local = $this->report('stripe_invoice_line_id');
        $remote = $this->report('stripe_line_without_document');

        self::assertSame('line_count', $local['type']);
        self::assertSame('invoice_item', $local['document_type']);
        self::assertSame('no such line', $remote['facts']['local']);
        self::assertSame('critical', $remote['facts']['severity']);
        self::assertSame('12000', $remote['facts']['remote']);
    }

    public function test_a_line_worth_a_different_amount_on_each_side_is_critical(): void
    {
        $document = $this->issued();
        $reference = (string) $document->stripe_invoice_id;
        $this->stripe->lineStore[$reference][0]['amount_excluding_tax'] += 100;

        $gap = $this->report('amount', ['invoice_id' => (int) $document->id]);

        self::assertSame('line_amount', $gap['type']);
        self::assertSame('invoice_item', $gap['document_type']);
        self::assertSame('12000', $gap['facts']['local']);
        self::assertSame('12100', $gap['facts']['remote']);
        self::assertSame('critical', $gap['facts']['severity']);
        // The invoice-level money still agrees, because only the line moved: both facts belong in the findings list.
        self::assertSame([], array_values(array_filter($this->reported(), fn (string $label) => str_contains($label, '.subtotal_minor'))));
    }

    // ---------------------------------------------------------------- booking fees

    public function test_a_booking_fee_billed_without_the_fee_ledger_backing_it_is_reported(): void
    {
        $document = $this->issued();
        DB::table('commercial_invoice_items')->insert([
            'invoice_id' => (int) $document->id, 'business_id' => self::BUSINESS, 'charge_type' => 'hub_booking_fee',
            'source_type' => 'hub_booking_fee', 'source_id' => 9001, 'quantity' => 1, 'unit_amount' => 500,
            'net_amount' => 500, 'tax_amount' => 100, 'gross_amount' => 600, 'currency' => 'GBP',
            'description' => 'Hub booking fee nobody accrued', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $gap = $this->report('hub_booking_fee_lines');

        self::assertSame('booking_fee', $gap['type']);
        self::assertSame('1', $gap['facts']['local']);
        self::assertSame('no fee accrued', $gap['facts']['remote']);
        self::assertSame('critical', $gap['facts']['severity'], 'a business that believes it charged a fee it never accrued');
    }

    public function test_a_fee_reserved_for_an_invoice_and_never_billed_on_it_is_reported(): void
    {
        $document = $this->issued();
        DB::table('hub_booking_fees')->insert([
            'booking_id' => 5001, 'business_id' => self::BUSINESS, 'trade_unit_id' => 1, 'origin_subscription_id' => 1,
            'origin_plan_code' => 'connected', 'eligibility_status' => 'eligible', 'net_minor' => 500, 'vat_minor' => 100,
            'vat_rate_bps' => 2000, 'collection_status' => 'reserved_for_monthly_invoice', 'collection_method' => 'invoice',
            'reservation_reference' => (string) $document->stripe_invoice_id, 'accrued_at' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $gap = $this->report('hub_booking_fee_lines');

        self::assertSame('0', $gap['facts']['local'], 'the document bills no fee line');
        self::assertSame('5001', $gap['facts']['remote'], 'the fee ledger reserved exactly this booking to this invoice');
        self::assertSame('critical', $gap['facts']['severity']);
    }

    // ---------------------------------------------------------------- settlement

    public function test_the_settlement_lane_is_only_measured_once_the_connect_feed_is_open(): void
    {
        $settlement = [
            'stripe_payment_intent_id' => 'pi_set_alpha', 'stripe_charge_id' => 'ch_set_alpha', 'business_id' => self::BUSINESS,
            'currency' => 'GBP', 'gross_minor' => 20000, 'fee_minor' => 500, 'stripe_processing_fee_minor' => 300,
            'settlement_minor' => 19200, 'refunded_minor' => 0, 'collection_status' => 'settled',
            'created_at' => now(), 'updated_at' => now(),
        ];
        $this->stripe->seedObject('charge', [
            'id' => 'ch_set_alpha', 'amount' => 21000, 'amount_captured' => 21000, 'amount_refunded' => 0,
            'currency' => 'gbp', 'status' => 'succeeded',
        ]);
        DB::table('commercial_payment_settlements')->insert($settlement);

        // The gate is closed in setUp, so the lane is not run at all: reporting nothing about a feed that does not
        // exist would be worse than saying it was never measured.
        self::assertSame([], $this->reported());

        config(['commercial_billing.phase7.settlement_ledger' => true]);
        $gap = $this->report('gross_minor');

        self::assertSame('settlement', $gap['type']);
        self::assertSame('20000', $gap['facts']['local']);
        self::assertSame('21000', $gap['facts']['remote']);
        self::assertSame('critical', $gap['facts']['severity']);
    }

    // ---------------------------------------------------------------- refunds

    public function test_a_refund_stripe_has_never_heard_of_is_reported_as_money_that_never_left(): void
    {
        $document = $this->issued();
        $this->paid($document);
        $this->stripe->seedObject('refund', ['id' => 're_alpha_gone', 'amount' => 1920, 'status' => 'succeeded', 'charge' => 'ch_alpha_paid']);
        $this->refundRow($document, ['stripe_refund_id' => 're_alpha_gone', 'stripe_charge_id' => 'ch_alpha_paid', 'amount_minor' => 1920]);
        $this->stripe->vanish('refund', 're_alpha_gone');

        $gap = $this->report('stripe_refund_id');

        self::assertSame('missing_stripe', $gap['type']);
        self::assertSame('refund', $gap['document_type']);
        self::assertSame('critical', $gap['facts']['severity']);
        self::assertStringContainsString('has not been given that money back', $gap['facts']['detail']);
    }

    public function test_a_refund_whose_amount_stripe_disagrees_with_is_critical(): void
    {
        $document = $this->issued();
        $this->paid($document);
        $this->stripe->seedObject('refund', ['id' => 're_alpha_short', 'amount' => 900, 'status' => 'succeeded', 'charge' => 'ch_alpha_paid']);
        $this->refundRow($document, ['stripe_refund_id' => 're_alpha_short', 'stripe_charge_id' => 'ch_alpha_paid', 'amount_minor' => 1920]);

        self::assertSame('1920', $this->report('amount')['facts']['local']);
        self::assertSame('900', $this->report('amount')['facts']['remote']);
        $charge = $this->report('amount_refunded');
        self::assertSame('1920', $charge['facts']['local']);
        self::assertSame('0', $charge['facts']['remote'], 'Stripe itself says it gave nothing back on that charge');
    }

    public function test_more_refunded_than_collected_is_found_without_a_stripe_call(): void
    {
        $document = $this->issued();
        $this->paid($document);
        // The ceiling RefundService is built to enforce, checked on the local rows alone: if it is broken, the
        // money has left the platform however Stripe answers.
        $this->refundRow($document, ['stripe_refund_id' => 're_alpha_extra', 'amount_minor' => 14000, 'stripe_charge_id' => 'ch_never_seeded']);
        $this->stripe->seedObject('refund', ['id' => 're_alpha_extra', 'amount' => 14000, 'status' => 'succeeded']);

        $gap = $this->report('refunded_beyond_collected');

        self::assertSame('refund', $gap['type']);
        self::assertSame('invoice', $gap['document_type']);
        self::assertSame((string) self::TOTAL, $gap['facts']['remote'], 'what was collected');
        self::assertSame('14000', $gap['facts']['local']);
        self::assertSame('critical', $gap['facts']['severity']);
    }

    // ---------------------------------------------------------------- credit

    public function test_credit_the_ledger_holds_but_stripe_will_not_honour_is_critical(): void
    {
        $this->subscription();
        $this->stripe->seedObject('customer', ['id' => 'cus_alpha', 'balance' => 0, 'currency' => 'gbp']);
        $this->postCredit(5000, 'p7-test-credit-orphan');

        $gap = $this->report('customer_credit_balance');

        self::assertSame('credit', $gap['type']);
        self::assertSame('business_credit', $gap['document_type']);
        self::assertSame('5000', $gap['facts']['local'], 'the ledger owes the business this much');
        self::assertSame('0', $gap['facts']['remote'], 'Stripe will not pay it');
        self::assertSame('critical', $gap['facts']['severity'], 'a liability the platform cannot honour is escalated');
    }

    public function test_a_credit_row_with_no_ledger_behind_it_is_reported(): void
    {
        // Stripe and the ledger agree at zero, so the only thing left to audit is the credit row itself: a balance
        // that exists on paper and nowhere else is exactly what this table can be edited to claim.
        $this->subscription();
        $this->stripe->seedObject('customer', ['id' => 'cus_alpha', 'balance' => 0, 'currency' => 'gbp']);
        $credit = DB::table('commercial_business_credits')->insertGetId([
            'business_id' => self::BUSINESS, 'source_type' => 'adjustment', 'currency' => 'GBP',
            'original_amount_minor' => 4000, 'status' => 'available', 'issued_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $gap = $this->report('granted_minor');

        self::assertSame('credit', $gap['type']);
        self::assertSame('4000', $gap['facts']['local']);
        self::assertSame('0', $gap['facts']['remote']);
        self::assertSame('critical', $gap['facts']['severity']);
        self::assertSame($credit, $gap['facts']['document_id'], 'the finding points at the row it audited');
    }

    public function test_a_credit_note_that_was_never_mirrored_is_reported(): void
    {
        $document = $this->issued();
        $this->paid($document);
        DB::table('commercial_credit_notes')->insert([
            'number' => 'CN-2026-000009', 'business_id' => self::BUSINESS, 'invoice_id' => (int) $document->id,
            'reason' => 'goodwill', 'currency' => 'GBP', 'net_minor' => 1600, 'tax_minor' => 320, 'total_minor' => 1920,
            'settlement_method' => 'customer_credit', 'status' => 'issued', 'issued_at' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $gap = $this->report('stripe_credit_note_id');

        self::assertSame('missing_stripe', $gap['type']);
        self::assertSame('credit_note', $gap['document_type']);
        self::assertSame('1920', $gap['facts']['local']);
        self::assertSame('warning', $gap['facts']['severity'], 'an unmirrored note is a real difference, not a lost document');
    }

    // ---------------------------------------------------------------- numbering

    public function test_a_number_that_ignores_the_approved_pattern_is_reported_and_a_stripe_number_is_not(): void
    {
        $this->issued();

        // The number Motonos allocated itself fits the pattern it was allocated from, and that has to be proved
        // before the same check can be trusted to flag one that does not.
        self::assertSame([], $this->reported());

        $local = $this->row(['number' => 'FREE-FORM-1']);
        $gap = $this->report('number_pattern');

        self::assertSame('numbering', $gap['type']);
        self::assertSame('FREE-FORM-1', $gap['facts']['local']);
        self::assertSame('INV-{Y}-{SEQ:6}', $gap['facts']['remote'], 'the pattern an admin approved is quoted back');
        self::assertSame($local->id, $gap['facts']['document_id']);
        self::assertSame('warning', $gap['facts']['severity']);

        // A number adopted from Stripe is Stripe's to format: the same freedom must not read as a defect.
        $this->row(['number' => 'stripe-style-9', 'number_source' => 'stripe']);
        self::assertCount(1, array_values(array_filter($this->reported(), fn (string $label) => str_contains($label, '.number_pattern'))));
    }

    public function test_repointing_the_approved_pattern_makes_existing_numbers_visible(): void
    {
        $document = $this->issued();
        (new FinancialSettings())->put('numbering', ['invoice' => 'MOT-{Y}-{SEQ:6}']);

        $gap = $this->report('number_pattern');

        self::assertSame((int) $document->id, $gap['facts']['document_id']);
        self::assertSame('MOT-{Y}-{SEQ:6}', $gap['facts']['remote'], 'the comparison follows the setting, not a hardcoded format');
    }

    public function test_an_issued_invoice_with_no_legal_number_is_a_numbering_finding(): void
    {
        $document = $this->row(['number' => '']);

        $gap = $this->report('number_missing');

        self::assertSame('critical', $gap['facts']['severity'], 'a VAT invoice nobody can quote by number');
        self::assertSame('none', $gap['facts']['local']);
        self::assertSame((int) $document->id, $gap['facts']['document_id']);
    }

    public function test_two_documents_sharing_one_legal_number_are_named_together(): void
    {
        $first = $this->row();
        $second = $this->row(['number' => (string) $first->number]);

        $gap = $this->report('number', [], 'duplicate');

        self::assertSame('critical', $gap['facts']['severity']);
        self::assertSame((string) $first->number, $gap['facts']['local']);
        self::assertSame('invoice ' . $first->id, $gap['facts']['remote']);
        self::assertSame((int) $second->id, $gap['facts']['document_id'], 'the later row is the one that should not exist');
    }

    public function test_one_billing_period_billed_twice_is_reported_as_a_duplicate(): void
    {
        // Migration 000002 only applies the period constraint to a deployment whose existing rows allow it, so the
        // comparison has to keep looking for duplicates rather than trusting the index. Same here: the test drops it
        // to stand in for the installs that never got it.
        Schema::table('commercial_subscription_invoices', fn (Blueprint $table) => $table->dropIndex('commercial_invoice_period_unique'));

        $this->row(['business_subscription_id' => 9, 'period_start' => self::PERIOD_START, 'period_end' => self::PERIOD_END]);
        $second = $this->row(['business_subscription_id' => 9, 'period_start' => self::PERIOD_START, 'period_end' => self::PERIOD_END]);

        $gap = $this->report('billing_period');

        self::assertSame('duplicate', $gap['type']);
        self::assertSame('critical', $gap['facts']['severity']);
        self::assertSame((int) $second->id, $gap['facts']['document_id']);
        self::assertStringContainsString('may only be billed once', $gap['facts']['detail']);
    }

    public function test_one_stripe_charge_claimed_by_two_payment_rows_is_reported(): void
    {
        $document = $this->issued();
        $this->paid($document, 'ch_alpha_twice');
        // A replayed webhook that got past the idempotency key: the same money counted twice, which no unique index
        // catches because 000014 deliberately lets several refunds share one charge.
        DB::table('commercial_payment_transactions')->insert([
            'transaction_type' => 'payment', 'business_id' => self::BUSINESS, 'invoice_id' => (int) $document->id,
            'stripe_payment_intent_id' => 'pi_alpha_other_intent', 'stripe_charge_id' => 'ch_alpha_twice',
            'amount_minor' => self::TOTAL, 'currency' => 'GBP', 'status' => 'succeeded', 'processed_at' => now(),
            'idempotency_key' => 'p7-payment-replayed', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $gap = $this->report('stripe_reference');

        self::assertSame('duplicate', $gap['type']);
        self::assertSame('payment', $gap['document_type']);
        self::assertSame('2', $gap['facts']['remote']);
        self::assertSame('critical', $gap['facts']['severity'], 'settlements that claim one charge would book the cash twice');
    }

    // ---------------------------------------------------------------- sweeping safely

    public function test_two_sweeps_of_an_unchanged_table_file_one_copy_of_the_disagreement(): void
    {
        $first = $this->filedGap();
        $before = $this->snapshot();
        $again = $this->books()->run($this->stripe);

        self::assertSame('open', $first->status);
        self::assertSame(0, $again['recorded'], 'an hourly job must not file a finding it has already filed');
        self::assertSame(1, DB::table('commercial_reconciliation_findings')->count());
        self::assertSame($before, $this->snapshot(), 'and re-running it may not touch what it compared');
    }

    public function test_dismissing_a_finding_does_not_silence_the_problem_forever(): void
    {
        $finding = $this->filedGap();
        $closed = $this->books()->dismiss((int) $finding->id, $this->accountant(), 'the business genuinely bills in euros; agreed');

        self::assertSame('dismissed', $closed['status']);

        // The disagreement has not gone anywhere, so the next sweep files a fresh open row: one dismissal is not a
        // permanent exemption for a field.
        $again = $this->books()->run($this->stripe);

        self::assertSame(1, $again['recorded']);
        self::assertSame(['dismissed', 'open'], DB::table('commercial_reconciliation_findings')->where('field', 'currency')->orderBy('id')->pluck('status')->all());
    }

    public function test_open_findings_come_back_worst_first_and_the_counts_add_up(): void
    {
        $critical = $this->filedGap();
        DB::table('commercial_credit_notes')->insert([
            'number' => 'CN-2026-000044', 'business_id' => self::BUSINESS, 'invoice_id' => (int) $critical->document_id,
            'reason' => 'goodwill', 'currency' => 'GBP', 'net_minor' => 1600, 'tax_minor' => 320, 'total_minor' => 1920,
            'settlement_method' => 'customer_credit', 'status' => 'issued', 'issued_at' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->books()->run($this->stripe);

        // A finance admin works down the list: the money at the top, and the order has to be stable between reloads.
        self::assertSame(['critical', 'warning'], array_map(fn (object $row) => $row->severity, $this->books()->open()));
        self::assertSame(['currency', 'stripe_credit_note_id'], array_map(fn (object $row) => $row->field, $this->books()->open()));
        self::assertSame(1, count($this->books()->open(['severity' => 'critical'])));

        $this->books()->review((int) $critical->id, $this->accountant(), 'checking with the business');

        self::assertSame(['open' => 1, 'reviewing' => 1, 'dismissed' => 0, 'corrected' => 0], $this->books()->counts());
        // Taking a finding into review does not remove it from the work in progress - only closing one does.
        self::assertCount(2, $this->books()->open());
        self::assertCount(1, $this->books()->open(['status' => 'open']));
    }

    public function test_a_scoped_sweep_never_reads_the_lanes_it_was_not_asked_about(): void
    {
        $this->row();
        // The document above points at an invoice Stripe has never seen. A credit-only sweep must not read it, or
        // the nightly job would be billed for a hundred invoice lookups it is not going to report on.
        $credit = $this->books()->run($this->stripe, ['dimensions' => ['credit']]);
        $full = $this->books()->run($this->stripe);

        self::assertSame(0, $credit['unreachable'], 'a credit sweep never reads invoices');
        self::assertSame(0, $credit['disagreements']);
        self::assertSame(1, $full['unreachable']);
        self::assertSame(0, $full['disagreements'], 'an unreadable Stripe object is still not a disagreement');
    }

    public function test_reconciliation_refuses_to_run_while_the_invoice_ledger_gate_is_closed(): void
    {
        config(['commercial_billing.phase7.invoice_ledger' => false]);
        $before = $this->snapshot();

        foreach (['discrepancies', 'run'] as $entry) {
            try {
                $this->books()->$entry($this->stripe);
                self::fail('a closed ledger gate must stop reconciliation, not let it answer with silence');
            } catch (HttpException $exception) {
                self::assertSame(503, $exception->getStatusCode());
                self::assertStringContainsString('invoice_ledger', $exception->getMessage());
            }
        }

        self::assertSame($before, $this->snapshot());
    }

    // ---------------------------------------------------------------- closing a finding

    public function test_a_scheduler_is_refused_the_power_to_close_a_finding(): void
    {
        $finding = $this->filedGap();
        $scheduler = AdjustmentActor::system('scheduler');

        foreach (['dismiss', 'correct'] as $verb) {
            try {
                $verb === 'dismiss'
                    ? $this->books()->dismiss((int) $finding->id, $scheduler, 'the job gave up on this one')
                    : $this->books()->correct($this->stripe, (int) $finding->id, $scheduler, 'auto-fixed');
                self::fail('a scheduled job may not declare a financial disagreement resolved');
            } catch (RuntimeException $exception) {
                self::assertStringContainsString('automated actor', $exception->getMessage());
            }
        }

        self::assertSame('open', DB::table('commercial_reconciliation_findings')->where('id', $finding->id)->value('status'));
    }

    public function test_a_person_without_the_reconciliation_permission_is_refused(): void
    {
        $finding = $this->filedGap();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('needs the Reconciliation permission');

        $this->books()->review((int) $finding->id, $this->clerk(), 'just taking a look');
    }

    public function test_a_closure_without_a_note_is_refused(): void
    {
        $finding = $this->filedGap();

        foreach (['', '   ', "\n"] as $note) {
            try {
                $this->books()->dismiss((int) $finding->id, $this->accountant(), $note);
                self::fail('an empty note would erase the only record of why this difference was accepted');
            } catch (RuntimeException $exception) {
                self::assertStringContainsString('note is required', $exception->getMessage());
            }
        }

        self::assertSame('open', DB::table('commercial_reconciliation_findings')->where('id', $finding->id)->value('status'));
    }

    public function test_correcting_a_finding_needs_the_comparison_to_stop_and_keeps_both_figures(): void
    {
        $document = $this->issued();
        $this->paid($document);
        DB::table('commercial_subscription_invoices')->where('id', $document->id)->update(['discount_minor' => 750]);
        $this->books()->run($this->stripe);

        $finding = $this->filed('discount_minor');
        $actor = $this->accountant();

        $reviewed = $this->books()->review((int) $finding->id, $actor, 'checking the calculation with the business');
        self::assertSame('reviewing', $reviewed['status']);
        self::assertSame(61, (int) $reviewed['resolved_by']);
        self::assertNotNull($reviewed['resolved_at']);

        // "I stopped caring" is not "the two sides agree": correction is refused while the comparison reproduces.
        try {
            $this->books()->correct($this->stripe, (int) $finding->id, $actor, 'looks fine to me');
            self::fail('a finding that still disagrees cannot be marked corrected');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('still disagrees', $exception->getMessage());
        }

        // The document is put right first, through the normal edit path. Only then does the finding close.
        DB::table('commercial_subscription_invoices')->where('id', $document->id)->update(['discount_minor' => 0]);
        $closed = $this->books()->correct($this->stripe, (int) $finding->id, $actor, 'reversed by adjustment ADJ-14');

        self::assertSame('corrected', $closed['status']);
        self::assertSame(
            [$finding->local_value, $finding->stripe_value],
            [$closed['local_value'], $closed['stripe_value']],
            'the evidence is kept exactly as the sweep read it'
        );
        // Both decisions are still readable, each under the name that made it: appended, not overwritten.
        self::assertStringContainsString('reviewing by accountant (#61): checking the calculation with the business', (string) $closed['resolution_note']);
        self::assertStringContainsString('corrected by accountant (#61): reversed by adjustment ADJ-14', (string) $closed['resolution_note']);
        self::assertSame([], $this->reported(['invoice_id' => (int) $document->id]), 'the disagreement really has gone');
    }

    public function test_a_closed_finding_cannot_be_reopened_by_the_same_person_twice(): void
    {
        $finding = $this->filedGap();
        $this->books()->dismiss((int) $finding->id, $this->accountant(), 'agreed with the business');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('already dismissed');

        $this->books()->dismiss((int) $finding->id, $this->accountant(), 'changed my mind');
    }

    // ---------------------------------------------------------------- the scheduled jobs

    public function test_both_sweeps_do_nothing_before_the_gate_is_open(): void
    {
        config(['commercial_billing.phase7.invoice_ledger' => false]);

        self::assertSame(0, Artisan::call('commercial:reconcile-payments'));
        self::assertStringContainsString('invoice_ledger is not open', Artisan::output());
        self::assertSame(0, Artisan::call('commercial:reconcile-credits'));
        self::assertStringContainsString('invoice_ledger is not open', Artisan::output());
        self::assertSame(0, DB::table('commercial_reconciliation_findings')->count());

        // Second guard: even with the gate on, a deployment that has not switched Stripe billing on must not have
        // the sweep reach for live credentials. Getting here without failing proves it never built a client.
        config([
            'commercial_billing.phase7.invoice_ledger' => true,
            'commercial_billing.enabled' => false,
            'commercial_billing.phase7.settlement_ledger' => false,
        ]);

        self::assertSame(0, Artisan::call('commercial:reconcile-payments', ['--dry-run' => true]));
        self::assertStringContainsString('not enabled', Artisan::output());
        self::assertSame(0, Artisan::call('commercial:reconcile-credits'));
        self::assertStringContainsString('not enabled', Artisan::output());
        self::assertSame(0, DB::table('commercial_reconciliation_findings')->count());
    }

    public function test_both_sweeps_are_on_the_scheduler(): void
    {
        $kernel = app(\Illuminate\Contracts\Console\Kernel::class);
        $kernel->call('list');
        $events = app(Schedule::class)->events();
        $commands = implode("\n", array_map(fn ($event) => (string) $event->command, $events));

        self::assertStringContainsString('commercial:reconcile-payments', $commands);
        self::assertStringContainsString('commercial:reconcile-credits', $commands);
    }
}
