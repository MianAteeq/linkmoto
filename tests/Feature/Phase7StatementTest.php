<?php

namespace Tests\Feature;

use App\Models\Commercial\BusinessCredit;
use App\Models\Commercial\BusinessInvoice;
use App\Models\Commercial\BusinessSubscription;
use App\Models\Commercial\CreditNote;
use App\Models\Commercial\InvoiceItem;
use App\Models\Commercial\PaymentTransaction;
use App\Services\Commercial\AdjustmentActor;
use App\Services\Commercial\BusinessCreditService;
use App\Services\Commercial\CreditNoteService;
use App\Services\Commercial\FinancialAdjustmentService;
use App\Services\Commercial\FinancialLedgerService;
use App\Services\Commercial\FinancialSettings;
use App\Services\Commercial\InvoiceFinalizationService;
use App\Services\Commercial\InvoiceGenerationService;
use App\Services\Commercial\PaymentLedgerService;
use App\Services\Commercial\RefundService;
use App\Services\Commercial\SubscriptionStatementService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\FakeStripeClient;
use Tests\Support\Phase7Schema;
use Tests\TestCase;

/**
 * The statement of account, which is the place where every other Phase 7 document has to agree.
 *
 * A statement is the only reader of the ledger that a customer and Motonos both look at, so the tests here are
 * built around one identity - opening balance plus every listed movement equals the closing balance - and check it
 * against a second, independently written SQL sum, because a statement that balances only against itself proves
 * nothing. The rest of the suite protects the properties that make that identity worth trusting: balances come
 * from posted entries and never from a document status, reading a statement writes nothing, and a filter can
 * shorten the list but cannot hide money.
 */
class Phase7StatementTest extends TestCase
{
    private const BUSINESS = 714;
    private const PERIOD_START = '2026-12-14 00:00:00';
    private const PERIOD_END = '2027-01-14 00:00:00';

    /** The generated invoice: net 11600, VAT 2320, total 13920. */
    private const TOTAL = 13920;

    /** The additional-trade-unit line, small enough to credit or refund whole. */
    private const UNIT_GROSS = 1920;

    private FakeStripeClient $stripe;

    protected function setUp(): void
    {
        parent::setUp();
        Phase7Schema::migrate(withDiscounts: true);
        $this->stripe = new FakeStripeClient();

        config([
            'commercial_billing.merchant_name' => 'Motonos Ltd',
            'commercial_billing.mode' => 'test',
            'commercial_billing.phase7.invoice_ledger' => true,
            'commercial_billing.phase7.tax_enabled' => true,
            'commercial_billing.phase7.documents' => true,
            // Closed on purpose: a statement is a reader, so it must be available without the settlement or
            // collection approvals, and tests that open them say which rule they are exercising.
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

    /** A presented invoice: receivable raised for the full total. */
    private function issued(): BusinessInvoice
    {
        $document = app(InvoiceGenerationService::class)
            ->forSubscription($this->subscription(), $this->stripe, null, CarbonImmutable::parse(self::PERIOD_START, 'UTC'))['document'];

        return app(InvoiceFinalizationService::class)->finalize($document, $this->stripe)['document'];
    }

    /** The whole invoice paid, with the cash leg the webhook would have posted. */
    private function paid(BusinessInvoice $document, string $charge = 'ch_alpha_paid'): PaymentTransaction
    {
        $this->stripe->seedObject('customer', ['id' => 'cus_alpha', 'balance' => 0, 'currency' => 'gbp']);
        $this->stripe->seedObject('charge', [
            'id' => $charge, 'amount' => self::TOTAL, 'amount_captured' => self::TOTAL, 'amount_refunded' => 0,
            'payment_intent' => 'pi_' . $charge, 'status' => 'succeeded', 'currency' => 'gbp',
        ]);

        $payment = PaymentTransaction::create([
            'transaction_type' => 'payment', 'business_id' => self::BUSINESS, 'invoice_id' => (int) $document->id,
            'business_subscription_id' => (int) $document->business_subscription_id,
            'stripe_payment_intent_id' => 'pi_' . $charge, 'stripe_charge_id' => $charge,
            'amount_minor' => self::TOTAL, 'currency' => 'GBP', 'status' => 'succeeded', 'processed_at' => now(),
            'idempotency_key' => 'p7-payment-' . $charge, 'created_at' => now(), 'updated_at' => now(),
        ]);

        app(PaymentLedgerService::class)->recordCollection($document, self::TOTAL, $charge, (int) $payment->id);
        $document->forceFill(['paid_minor' => self::TOTAL, 'remaining_minor' => 0, 'status' => 'paid'])->save();

        return $payment;
    }

    /** Raise, approve and issue a credit note against the additional-unit line. */
    private function issuedNote(BusinessInvoice $document, int $amountMinor, string $settlement): CreditNote
    {
        $line = InvoiceItem::query()->where('invoice_id', (int) $document->id)->orderBy('id')->get()[1];
        $notes = app(CreditNoteService::class);
        $this->stripe->seedObject('customer', ['id' => 'cus_alpha', 'balance' => 0, 'currency' => 'gbp']);

        $note = $notes->raise($document, [['invoice_item_id' => (int) $line->id, 'amount_minor' => $amountMinor]], $settlement, $this->requester(), ['reason' => 'adjustment']);
        $notes->submit($note, $this->requester());
        app(FinancialAdjustmentService::class)->approve('credit_note', (int) $note->id, $this->approver());
        $notes->issue($note->refresh(), $this->stripe);

        return $note->refresh();
    }

    private function requester(): AdjustmentActor
    {
        return AdjustmentActor::of(51, ['Refunds', 'Credit Notes', FinancialAdjustmentService::REQUEST]);
    }

    private function approver(): AdjustmentActor
    {
        return AdjustmentActor::of(52, [
            'Refunds', 'Credit Notes', FinancialAdjustmentService::REQUEST, FinancialAdjustmentService::APPROVE,
        ]);
    }

    /**
     * A balance carried in from before Phase 7, posted the only legitimate way: as an opening_balance ledger
     * entry at a date the statement window can then fall either side of.
     */
    private function opening(int $amountMinor, string $account, string $at, string $group): void
    {
        app(FinancialLedgerService::class)->postGroup($group, [[
            'idempotency_key' => $group,
            'business_id' => self::BUSINESS,
            'document_type' => 'opening_balance',
            'account' => $account,
            'sign' => 1,
            'amount_minor' => $amountMinor,
            'currency' => 'GBP',
            'occurred_at' => $at,
            'description' => 'Balance brought forward from the pre-Phase-7 records',
        ]]);
    }

    private function statement(): SubscriptionStatementService
    {
        return app(SubscriptionStatementService::class);
    }

    /**
     * The identity every statement must satisfy, checked three ways: against the rows it prints, against a
     * separately written SQL sum over the ledger, and against the movement totals.
     *
     * @param array<string, mixed> $statement
     */
    private function assertBalances(array $statement): void
    {
        $owed = $statement['opening']['owed'];
        $credit = $statement['opening']['credit'];
        $charged = $settled = $granted = $spent = 0;

        foreach ($statement['rows'] as $row) {
            $running = ($row['lane'] === 'owed' ? $owed : $credit) + $row['movement'];
            $printed = $row['lane'] === 'owed' ? $row['balance_owed'] : $row['balance_credit'];
            self::assertSame($running, $printed, 'the printed running balance must be the running total of the lines above it');

            if ($row['lane'] === 'owed') {
                $owed += $row['movement'];
                if ($row['movement'] > 0) {
                    $charged += $row['movement'];
                } else {
                    $settled -= $row['movement'];
                }
            } else {
                $credit += $row['movement'];
                if ($row['movement'] > 0) {
                    $granted += $row['movement'];
                } else {
                    $spent -= $row['movement'];
                }
            }
        }

        self::assertSame($owed, $statement['closing']['owed'], 'opening plus charges minus payments must be the closing balance');
        self::assertSame($credit, $statement['closing']['credit'], 'opening plus credit granted minus credit spent must be the closing balance');
        self::assertSame($charged, $statement['totals']['charged']);
        self::assertSame($settled, $statement['totals']['settled']);
        self::assertSame($granted, $statement['totals']['granted']);
        self::assertSame($spent, $statement['totals']['spent']);
        self::assertTrue($statement['balanced'], 'a statement that does not balance has to say so');
        self::assertSame($statement['closing'], $statement['ledger_check'], 'the statement must agree with the ledger read directly');
    }

    // ---------------------------------------------------------------- the identity

    public function test_the_opening_balance_plus_every_movement_equals_the_closing_balance(): void
    {
        $this->opening(3000, 'receivable', CarbonImmutable::now()->subMonths(2)->toDateTimeString(), 'stmt-brought-forward');
        $document = $this->issued();
        $this->paid($document);
        $this->issuedNote($document, self::UNIT_GROSS, 'provide_credit');

        $statement = $this->statement()->build(self::BUSINESS, ['from' => CarbonImmutable::now()->startOfDay()->toDateTimeString()]);

        // The 3000 brought forward two months ago is the opening balance rather than a line of this period;
        // everything that happened today is a movement, and the closing balance is the sum of the two.
        self::assertSame(3000, $statement['opening']['owed']);
        self::assertSame(0, $statement['opening']['credit']);
        self::assertSame(self::TOTAL, $statement['totals']['charged']);
        self::assertSame(self::TOTAL, $statement['totals']['settled']);
        self::assertSame(self::UNIT_GROSS, $statement['totals']['granted']);
        self::assertSame(3000, $statement['closing']['owed']);
        self::assertSame(self::UNIT_GROSS, $statement['closing']['credit']);
        self::assertSame(3, count($statement['rows']), 'the invoice, the payment and the credit grant');
        $this->assertBalances($statement);

        // Read straight from the ledger, with no help from the service under test.
        self::assertSame(0, app(PaymentLedgerService::class)->receivable((int) $document->id), 'the invoice itself is settled');
        self::assertSame(3000, app(FinancialLedgerService::class)->balance(self::BUSINESS, 'receivable'), 'the account total still carries what was brought forward');
        self::assertSame(self::UNIT_GROSS, app(BusinessCreditService::class)->available(self::BUSINESS));

        // The same account read as of yesterday: everything below is history or future, so the period has no lines
        // at all and the closing balance is exactly the opening one.
        $history = $this->statement()->build(self::BUSINESS, [
            'from' => CarbonImmutable::now()->subWeeks(1)->startOfDay()->toDateTimeString(),
            'to' => CarbonImmutable::now()->subDay()->toDateString(),
        ]);
        self::assertSame(3000, $history['opening']['owed']);
        self::assertSame([], $history['rows']);
        self::assertSame(3000, $history['closing']['owed'], 'movements after the period are not in the balance either');
        $this->assertBalances($history);
    }

    public function test_a_balance_comes_from_posted_entries_and_never_from_a_document_status(): void
    {
        $document = $this->issued();

        // The row claims it has been paid and cleared. Nothing was ever posted, so the statement has to disagree,
        // because a status is an opinion and a ledger entry is a movement.
        $document->forceFill(['status' => 'paid', 'paid_minor' => self::TOTAL, 'remaining_minor' => 0])->save();

        $claim = $this->statement()->build(self::BUSINESS);
        self::assertSame(self::TOTAL, $claim['closing']['owed'], 'a status label cannot settle an invoice');
        $this->assertBalances($claim);

        // Now the money actually arrives, and the invoice row is left saying 'open'.
        $this->paid($document);
        $truth = $this->statement()->build(self::BUSINESS);
        self::assertSame(0, $truth['closing']['owed'], 'the ledger settling an invoice is what ends the debt');
        self::assertSame('paid', $document->fresh()->status);
        self::assertSame(self::TOTAL, $truth['totals']['settled']);
        $this->assertBalances($truth);
    }

    public function test_each_line_keeps_the_balance_as_it_stood_and_points_at_its_document(): void
    {
        $document = $this->issued();
        $payment = $this->paid($document);
        $note = $this->issuedNote($document, self::UNIT_GROSS, 'provide_credit');
        $credit = BusinessCredit::query()->findOrFail((int) $note->business_credit_id);

        $rows = $this->statement()->build(self::BUSINESS)['rows'];

        self::assertSame(['invoice', 'payment', 'business_credit'], array_column($rows, 'document_type'));
        self::assertSame([self::TOTAL, -self::TOTAL, self::UNIT_GROSS], array_column($rows, 'movement'));
        self::assertSame([$document->number, $payment->stripe_charge_id, 'CREDIT-' . $credit->id], array_column($rows, 'reference'));

        // The running figures, as the reader would have seen them at each step.
        self::assertSame(self::TOTAL, $rows[0]['balance_owed']);
        self::assertSame(0, $rows[0]['balance_credit']);
        self::assertSame(0, $rows[1]['balance_owed']);
        self::assertSame(self::UNIT_GROSS, $rows[2]['balance_credit']);
        self::assertSame(self::UNIT_GROSS, $rows[2]['movement']);
        self::assertSame(0, $rows[2]['charge'], 'a credit grant is not a charge or a payment');

        // Every line is traceable: it names the document it came from and the ledger group that wrote it.
        self::assertSame('invoice:' . $document->id . ':issued', $rows[0]['entry_group']);
        self::assertSame('invoice:' . $document->id . ':collected:ch_alpha_paid', $rows[1]['entry_group']);
        self::assertSame((int) $document->id, $rows[0]['invoice_id']);
    }

    public function test_reading_a_statement_writes_nothing_and_consumes_no_document_number(): void
    {
        $document = $this->issued();
        $this->paid($document);

        $before = $this->snapshot();
        $first = $this->statement()->build(self::BUSINESS);

        $this->statement()->data(self::BUSINESS);
        $this->statement()->html(self::BUSINESS);
        $csv = TestResponse::fromBaseResponse($this->statement()->csv(self::BUSINESS))->streamedContent();
        $pdf = $this->statement()->pdf(self::BUSINESS);

        self::assertNotSame('', $csv);
        self::assertStringStartsWith('%PDF', (string) $pdf->getContent());
        self::assertSame($before, $this->snapshot(), 'a statement is a view, not an event');

        // Numbers are legal evidence: a counter advanced because somebody looked at a screen would leave a gap
        // that reads as a deleted document, so the sequence table has to be untouched by all four renders.
        self::assertSame($before['commercial_document_sequences'], $this->snapshot()['commercial_document_sequences']);
        self::assertSame($first['reference'], $this->statement()->build(self::BUSINESS)['reference'], 'the same period must produce the same paper');
    }

    // ---------------------------------------------------------------- what is shown

    public function test_settled_documents_can_be_folded_out_without_hiding_money(): void
    {
        $settled = $this->issued();
        $this->paid($settled);
        $open = $this->issued();

        $full = $this->statement()->build(self::BUSINESS);
        $filtered = $this->statement()->build(self::BUSINESS, ['open_items_only' => true]);

        self::assertCount(3, $full['rows'], 'two invoices and one payment');
        self::assertCount(1, $filtered['rows']);
        self::assertSame(1, $filtered['folded']['groups']);
        self::assertSame([(int) $open->id], array_values(array_unique(array_column($filtered['rows'], 'invoice_id'))));

        // Dropping a document drops its whole story, so what is hidden nets to zero and the balance cannot move.
        self::assertSame($full['closing'], $filtered['closing']);
        self::assertSame($full['totals']['charged'], $filtered['totals']['charged'] + self::TOTAL);
        self::assertSame(0, $filtered['folded']['owed']);
        $this->assertBalances($filtered);

        // A part-paid invoice is not settled and must stay visible.
        app(PaymentLedgerService::class)->recordCollection($open, 4000, 'ch_partial_fold', null);
        $partial = $this->statement()->build(self::BUSINESS, ['open_items_only' => true]);
        self::assertSame(1, $partial['folded']['groups'], 'the fully paid invoice is still the only one folded out');
        self::assertSame(self::TOTAL - 4000, $partial['closing']['owed']);
        $this->assertBalances($partial);
    }

    public function test_a_statement_can_be_scoped_to_one_invoice_without_losing_the_identity(): void
    {
        $first = $this->issued();
        $this->paid($first);
        $second = $this->issued();

        $scoped = $this->statement()->build(self::BUSINESS, ['invoice_id' => (int) $second->id]);

        self::assertSame(0, $scoped['opening']['owed'], 'another invoice is not this invoice history');
        self::assertSame(self::TOTAL, $scoped['closing']['owed']);
        self::assertSame([$second->number], array_values(array_unique(array_column($scoped['rows'], 'reference'))));
        self::assertSame(self::TOTAL, app(PaymentLedgerService::class)->receivable((int) $second->id));
        $this->assertBalances($scoped);

        // The business total includes both documents, of which one has been paid.
        self::assertSame(self::TOTAL, $this->statement()->build(self::BUSINESS)['closing']['owed']);
    }

    public function test_account_credit_is_a_lane_of_its_own_and_granting_it_settles_nothing(): void
    {
        $source = $this->issued();
        $target = $this->issued();
        $note = $this->issuedNote($source, self::UNIT_GROSS, 'provide_credit');
        $credit = BusinessCredit::query()->findOrFail((int) $note->business_credit_id);

        $granted = $this->statement()->build(self::BUSINESS);
        self::assertSame(2 * self::TOTAL, $granted['closing']['owed'], 'credit that has not been spent has paid nothing');
        self::assertSame(self::UNIT_GROSS, $granted['closing']['credit']);
        self::assertSame(self::UNIT_GROSS, $granted['totals']['granted']);
        self::assertSame(0, $granted['totals']['spent']);
        self::assertSame([0, 0, self::UNIT_GROSS], array_column($granted['rows'], 'balance_credit'));
        $this->assertBalances($granted);

        // Spending it is a settlement of the target invoice and a movement of the credit lane, once each.
        config(['commercial_billing.phase7.auto_collect' => true]);
        app(BusinessCreditService::class)->apply($credit, $target, self::UNIT_GROSS, $this->approver(), 'Goodwill');

        $spent = $this->statement()->build(self::BUSINESS);
        self::assertSame(2 * self::TOTAL - self::UNIT_GROSS, $spent['closing']['owed']);
        self::assertSame(0, $spent['closing']['credit'], 'the lane is empty now that the credit has been used');
        self::assertSame(self::UNIT_GROSS, $spent['totals']['spent']);
        // The application writes one receivable leg and one credit leg, so each lane moves exactly once.
        self::assertSame(['owed', 'owed', 'credit', 'owed', 'credit'], array_column($spent['rows'], 'lane'));
        self::assertSame([self::TOTAL, self::TOTAL, self::UNIT_GROSS, -self::UNIT_GROSS, -self::UNIT_GROSS], array_column($spent['rows'], 'movement'));
        self::assertSame(2 * self::TOTAL - self::UNIT_GROSS, $spent['ledger_check']['owed']);
        $this->assertBalances($spent);
    }

    public function test_a_cash_refund_is_not_treated_as_a_new_debt_on_the_statement(): void
    {
        $document = $this->issued();
        $payment = $this->paid($document);
        $before = $this->statement()->build(self::BUSINESS);
        self::assertSame(0, $before['closing']['owed']);

        $refund = app(RefundService::class)->request($document, $payment, 5000, $this->requester());
        app(FinancialAdjustmentService::class)->submit('refund', (int) $refund->id, $this->requester());
        app(FinancialAdjustmentService::class)->approve('refund', (int) $refund->id, $this->approver());
        app(RefundService::class)->issue($refund->refresh(), $this->stripe);

        $after = $this->statement()->build(self::BUSINESS);

        // Giving money back reverses cash, earnings and VAT; it does not make the business owe again, and it is not
        // a payment of anything. Putting the cash leg in this balance would count every payment twice.
        self::assertSame(0, $after['closing']['owed']);
        self::assertSame(0, $after['closing']['credit']);
        self::assertSame($before['rows'], $after['rows'], 'the statement of account lists what is owed, not the cash account');
        self::assertSame(self::TOTAL - 5000, app(FinancialLedgerService::class)->balance(self::BUSINESS, 'cash'), 'the refund is real and lives in the cash account');
        $this->assertBalances($after);
    }

    public function test_amounts_in_another_currency_are_never_added_to_a_balance(): void
    {
        $document = $this->issued();
        app(FinancialLedgerService::class)->postGroup('stmt-foreign', [[
            'idempotency_key' => 'stmt-foreign', 'business_id' => self::BUSINESS, 'document_type' => 'invoice',
            'document_id' => (int) $document->id, 'invoice_id' => (int) $document->id, 'account' => 'receivable',
            'sign' => 1, 'amount_minor' => 999900, 'currency' => 'EUR', 'description' => 'A euro-denominated charge',
        ]]);

        $pounds = $this->statement()->build(self::BUSINESS);
        self::assertSame(self::TOTAL, $pounds['closing']['owed'], 'a euro amount cannot be part of a pound balance');
        self::assertSame(1, $pounds['totals']['foreign']);
        self::assertCount(1, $pounds['rows']);
        $this->assertBalances($pounds);

        $euros = $this->statement()->build(self::BUSINESS, ['currency' => 'EUR']);
        self::assertSame(999900, $euros['closing']['owed']);
        self::assertSame('EUR', $euros['currency']);
        self::assertSame(1, $euros['totals']['foreign'], 'the pounds are the foreign money on a euro statement');
        $this->assertBalances($euros);
    }

    public function test_an_account_with_no_financial_history_produces_a_zero_statement_not_an_error(): void
    {
        $statement = $this->statement()->build(999);

        self::assertSame([], $statement['rows']);
        self::assertSame(['owed' => 0, 'credit' => 0], $statement['opening']);
        self::assertSame(['owed' => 0, 'credit' => 0], $statement['closing']);
        self::assertTrue($statement['balanced']);
        self::assertSame('ST-999-', substr($statement['reference'], 0, 7));
        self::assertSame(['id' => 999, 'name' => '', 'email' => ''], $statement['customer']);
    }

    public function test_a_period_that_ends_before_it_starts_is_refused(): void
    {
        $this->issued();

        try {
            $this->statement()->build(self::BUSINESS, ['from' => '2026-12-20', 'to' => '2026-12-01']);
            self::fail('An impossible period must be refused rather than answered with an empty statement.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('cannot end before it starts', $exception->getMessage());
        }
    }

    public function test_a_statement_needs_the_documents_approval_before_it_can_be_read(): void
    {
        $this->issued();
        config(['commercial_billing.phase7.documents' => false]);

        // Every entry point goes through the same approval, because an export is the same document in another
        // format: a closed approval that still lets a CSV out is not a closed approval.
        foreach (['build', 'csv', 'pdf'] as $entry) {
            try {
                $this->statement()->{$entry}(self::BUSINESS);
                self::fail("A statement {$entry} must not be produced while its gate is closed.");
            } catch (HttpException $exception) {
                self::assertSame(503, $exception->getStatusCode());
                self::assertStringContainsString('COMMERCIAL_P7_DOCUMENTS', (string) $exception->getMessage());
            }
        }

        self::assertSame(0, DB::table('commercial_financial_ledger')->where('account', 'cash')->count(), 'a refusal writes nothing');

        config(['commercial_billing.phase7.documents' => true]);
        // The other approvals are irrelevant here: reading a balance is not moving money.
        $opened = $this->statement()->build(self::BUSINESS);
        self::assertSame(self::TOTAL, $opened['closing']['owed']);
        self::assertTrue($opened['balanced']);
    }

    // ---------------------------------------------------------------- the exports

    public function test_the_csv_carries_the_same_numbers_as_the_statement_and_streams_them(): void
    {
        $this->opening(3000, 'receivable', CarbonImmutable::now()->subWeek()->toDateTimeString(), 'stmt-brought-forward-csv');
        $document = $this->issued();
        $this->paid($document);
        $window = ['from' => CarbonImmutable::now()->startOfDay()->toDateTimeString()];
        $statement = $this->statement()->build(self::BUSINESS, $window);
        $before = $this->snapshot();

        $response = $this->statement()->csv(self::BUSINESS, $window);
        $body = TestResponse::fromBaseResponse($response)->streamedContent();

        self::assertSame('text/csv; charset=UTF-8', $response->headers->get('Content-Type'));
        self::assertMatchesRegularExpression('/^attachment; filename=?"?ST-\d+-\d{8}-\d{8}\.csv/', (string) $response->headers->get('Content-Disposition'));
        self::assertSame($statement['reference'], $response->headers->get('X-Statement-Reference'));
        self::assertStringStartsWith("\xEF\xBB\xBF", $body, 'a spreadsheet needs the byte order mark to read the £ signs');

        $lines = array_values(array_filter(explode("\n", trim($body)), fn (string $line): bool => trim($line, "\r\n ,") !== ''));

        self::assertStringContainsString($statement['reference'], $lines[0]);
        self::assertStringStartsWith('Date,', $lines[2], 'the table header comes after the two identification lines');
        self::assertStringContainsString('Opening balance', $lines[3]);
        self::assertStringContainsString('30.00', $lines[3], 'the brought-forward balance is the first figure in the table');

        // One row per movement, in the same order, carrying the running balances the statement computed.
        $data = array_slice($lines, 4, count($statement['rows']));
        self::assertCount(count($statement['rows']), $data);
        self::assertStringContainsString('139.20', $data[0]);
        self::assertStringContainsString('30.00', (string) end($data), 'the balance returns to the opening figure once paid');
        self::assertStringContainsString('Charged in the period', $lines[4 + count($statement['rows'])]);
        self::assertStringContainsString('Closing balance', $lines[count($lines) - 2]);
        self::assertStringContainsString('yes', $lines[count($lines) - 1], 'the export states out loud that it balances');
        self::assertSame($before, $this->snapshot(), 'streaming a file is still not a financial event');
    }

    public function test_the_page_and_the_pdf_show_the_figures_the_ledger_holds(): void
    {
        $document = $this->issued();
        $this->paid($document);
        $this->issuedNote($document, self::UNIT_GROSS, 'provide_credit');

        $data = $this->statement()->data(self::BUSINESS);
        self::assertSame('£139.20', $data['totals_text']['charged']);
        self::assertSame('£139.20', $data['totals_text']['settled']);
        self::assertSame('£19.20', $data['closing_text']['credit']);
        self::assertSame('£0.00', $data['closing_text']['owed']);
        self::assertSame('£139.20', $data['rows'][0]['charge_text']);
        self::assertSame('', $data['rows'][0]['payment_text']);

        $html = $this->statement()->html(self::BUSINESS);
        self::assertStringContainsString('Statement of account', $html);
        self::assertStringContainsString($data['reference'], $html);
        self::assertStringContainsString('£139.20', $html);
        self::assertStringContainsString('Alpha Motorworks', $html);

        $pdf = $this->statement()->pdf(self::BUSINESS);
        $content = (string) $pdf->getContent();
        self::assertStringStartsWith('%PDF', $content);
        self::assertSame('application/pdf', $pdf->headers->get('Content-Type'));
        self::assertSame((string) strlen($content), $pdf->headers->get('Content-Length'));
        self::assertSame($data['reference'], $pdf->headers->get('X-Statement-Reference'));

        // The warning block only appears when there is something to warn about.
        self::assertStringNotContainsString('does not agree with the ledger', $html);
    }

    // ---------------------------------------------------------------- helpers

    /** @return array<string, string> every financial table this suite could touch, hashed */
    private function snapshot(): array
    {
        $tables = [
            'commercial_financial_ledger', 'commercial_subscription_invoices', 'commercial_invoice_items',
            'commercial_payment_transactions', 'commercial_credit_notes', 'commercial_business_credits',
            'commercial_document_sequences', 'commercial_financial_settings',
        ];

        $out = [];
        foreach ($tables as $table) {
            $out[$table] = md5(json_encode(DB::table($table)->orderByRaw('id')->get()->map(fn ($row) => (array) $row)->all()));
        }

        return $out;
    }
}
