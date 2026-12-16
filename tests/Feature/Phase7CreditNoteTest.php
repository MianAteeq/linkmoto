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
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\FakeStripeClient;
use Tests\Support\Phase7Schema;
use Tests\TestCase;

/**
 * Taking money back off a document that has already been presented.
 *
 * A credit note is the only honest way to reduce an issued invoice, which makes it the most attractive thing in
 * Phase 7 to get wrong: over-credit a line and the platform has paid out money it never took, settle a note twice
 * and one correction becomes two movements, let the raiser approve their own note and the approval means nothing.
 * Every test here therefore checks the arithmetic against a second witness - the ledger for what Motonos recorded,
 * and FakeStripeClient's own ceilings for what Stripe was told - rather than against the figures the service
 * under test chose.
 */
class Phase7CreditNoteTest extends TestCase
{
    private const BUSINESS = 711;
    private const PERIOD_START = '2026-12-14 00:00:00';
    private const PERIOD_END = '2027-01-14 00:00:00';

    /** The two lines the generated invoice carries: base 10000+2000 VAT, additional units 1600+320. */
    private const BASE_GROSS = 12000;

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
            // Left closed on purpose: an ordinary Motonos refund must never need the settlement approval.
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

    /** A presented invoice: net 11600, VAT 2320, total 13920, with the ledger saying the same. */
    private function issued(): BusinessInvoice
    {
        $subscription = $this->subscription();
        $document = app(InvoiceGenerationService::class)
            ->forSubscription($subscription, $this->stripe, null, CarbonImmutable::parse(self::PERIOD_START, 'UTC'))['document'];

        return app(InvoiceFinalizationService::class)->finalize($document, $this->stripe)['document'];
    }

    /** @return array<int, InvoiceItem> the stored lines, in billing order */
    private function items(int $invoiceId): array
    {
        return InvoiceItem::query()->where('invoice_id', $invoiceId)->orderBy('id')->get()->all();
    }

    /** Somebody who may put a note in the queue, and may not sign it off. */
    private function raiser(): AdjustmentActor
    {
        return AdjustmentActor::of(41, ['Credit Notes', FinancialAdjustmentService::REQUEST]);
    }

    /** A second account that holds the approval permission, so separation of duties can be shown at all. */
    private function approver(): AdjustmentActor
    {
        return AdjustmentActor::of(42, ['Credit Notes', FinancialAdjustmentService::REQUEST, FinancialAdjustmentService::APPROVE]);
    }

    /**
     * Raise a note and walk it to `approved`, which is the only state it may be issued from.
     *
     * @param array<int, array{invoice_item_id: int, amount_minor: int}> $lines
     */
    private function approved(BusinessInvoice $document, array $lines, string $settlement, ?AdjustmentActor $raiser = null): CreditNote
    {
        $notes = app(CreditNoteService::class);
        $note = $notes->raise($document, $lines, $settlement, $raiser ?? $this->raiser(), ['reason' => 'adjustment']);
        $notes->submit($note, $raiser ?? $this->raiser(), 'Correction for business ' . self::BUSINESS);
        app(FinancialAdjustmentService::class)->approve('credit_note', (int) $note->id, $this->approver());

        return $note->refresh();
    }

    /**
     * A succeeded payment for the whole invoice, with the cash leg the webhook would have posted, so the ledger
     * tells a true story: the money arrived before anything can be given back.
     */
    private function paid(BusinessInvoice $document): PaymentTransaction
    {
        $this->stripe->seedObject('customer', ['id' => 'cus_alpha', 'balance' => 0, 'currency' => 'gbp']);
        $this->stripe->seedObject('charge', [
            'id' => 'ch_alpha_paid', 'amount' => 13920, 'amount_captured' => 13920, 'amount_refunded' => 0,
            'payment_intent' => 'pi_alpha_paid', 'status' => 'succeeded', 'currency' => 'gbp',
        ]);

        $payment = PaymentTransaction::create([
            'transaction_type' => 'payment', 'business_id' => self::BUSINESS, 'invoice_id' => (int) $document->id,
            'business_subscription_id' => (int) $document->business_subscription_id,
            'stripe_payment_intent_id' => 'pi_alpha_paid', 'stripe_charge_id' => 'ch_alpha_paid',
            'amount_minor' => 13920, 'currency' => 'GBP', 'status' => 'succeeded', 'processed_at' => now(),
            'idempotency_key' => 'p7-payment-ch_alpha_paid', 'created_at' => now(), 'updated_at' => now(),
        ]);

        app(PaymentLedgerService::class)->recordCollection($document, 13920, 'ch_alpha_paid', (int) $payment->id);
        $document->forceFill(['paid_minor' => 13920, 'remaining_minor' => 0, 'status' => 'paid'])->save();

        return $payment;
    }

    private function balance(string $account): int
    {
        return app(FinancialLedgerService::class)->balance(self::BUSINESS, $account);
    }

    /** @return array<string, mixed> the note Stripe accepted, so its own flags can be asserted */
    private function stripeNote(CreditNote $note): array
    {
        $this->assertNotNull($note->stripe_credit_note_id, 'the note must have been mirrored to Stripe');

        return (array) $this->stripe->objectStore['credit_note'][$note->stripe_credit_note_id];
    }

    // ---------------------------------------------------------------- the ceiling

    public function test_a_credit_note_reverses_the_line_it_credits_rather_than_todays_price(): void
    {
        $document = $this->issued();
        [$base, $units] = $this->items((int) $document->id);

        $before = json_encode($this->items((int) $document->id));
        $note = $this->approved($document, [['invoice_item_id' => (int) $base->id, 'amount_minor' => self::BASE_GROSS]], 'reduce_invoice');
        $result = app(CreditNoteService::class)->issue($note, $this->stripe);
        $note->refresh();

        // The figures come off the stored line: net 10000 and its own 2000 of VAT, never a re-priced copy.
        self::assertSame(10000, (int) $note->net_minor);
        self::assertSame(2000, (int) $note->tax_minor);
        self::assertSame(self::BASE_GROSS, (int) $note->total_minor);
        self::assertSame('issued', $note->status);
        self::assertSame(3, $result['ledger'], 'revenue, VAT and the receivable are three movements');
        self::assertSame($before, json_encode($this->items((int) $document->id)), 'crediting a line must not rewrite it');

        // Every leg is undone at the rate the line was billed at, and only that much of it.
        self::assertSame(1600, $this->balance('subscription_revenue'));
        self::assertSame(320, $this->balance('vat_control'));
        self::assertSame(1920, $this->balance('receivable'));
        self::assertSame(0, $this->balance('customer_credit'), 'a reduction of the invoice must not mint account credit');
        self::assertSame(1920, (int) $document->fresh()->remaining_minor);

        $snapshot = (array) $note->tax_snapshot;
        self::assertTrue($snapshot['reversal']);
        self::assertSame([['classification' => 'standard', 'rate_bps' => 2000, 'net_minor' => 10000, 'tax_minor' => 2000]], $snapshot['by_classification']);

        // Stripe was told to reduce the invoice itself, and got the closest Stripe word for Motonos' reason.
        self::assertSame(1, $this->stripe->writeCount('/v1/credit_notes'));
        self::assertSame(false, $this->stripeNote($note)['out_of_band']);
        self::assertSame('other', $this->stripeNote($note)['reason']);
        self::assertSame('synced', $note->sync_status);
        self::assertMatchesRegularExpression('/^CN-\d{4}-\d{6}$/', (string) $note->number);
    }

    public function test_a_line_can_never_be_credited_more_than_it_was_billed_for(): void
    {
        $document = $this->issued();
        [$base, $units] = $this->items((int) $document->id);
        $notes = app(CreditNoteService::class);

        $first = $notes->raise($document, [['invoice_item_id' => (int) $base->id, 'amount_minor' => self::BASE_GROSS]], 'provide_credit', $this->raiser(), ['reason' => 'duplicate']);
        self::assertSame(self::BASE_GROSS, (int) $first->total_minor);
        self::assertSame(0, $notes->creditableFor($base), 'the whole line is now spoken for, draft included');

        try {
            $notes->raise($document, [['invoice_item_id' => (int) $base->id, 'amount_minor' => 1]], 'provide_credit', $this->approver(), ['reason' => 'duplicate']);
            self::fail('A second note must not be able to claim the same money.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('still creditable', $exception->getMessage());
            self::assertStringContainsString('never be credited more than it was charged for', $exception->getMessage());
        }

        // A draft in the queue already consumes the ceiling, so two queued notes cannot each promise the same credit.
        self::assertSame(1, DB::table('commercial_credit_notes')->count());
        self::assertSame(0, DB::table('commercial_financial_ledger')->where('document_type', 'credit_note')->count());
    }

    public function test_the_document_ceiling_holds_even_when_a_stored_line_no_longer_adds_up(): void
    {
        $document = $this->issued();
        [$base] = $this->items((int) $document->id);

        // Deliberate corruption of the history: the line now claims more than the invoice was ever issued for.
        // The per-line test cannot catch this, so the invoice has the final word.
        DB::table('commercial_invoice_items')->where('id', $base->id)->update(['net_amount' => 999999]);

        try {
            app(CreditNoteService::class)->raise(
                $document,
                [['invoice_item_id' => (int) $base->id, 'amount_minor' => 1001999]],
                'provide_credit',
                $this->raiser(),
                ['reason' => 'adjustment']
            );
            self::fail('A note bigger than the invoice must be refused.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('cannot be credited', $exception->getMessage());
            self::assertStringContainsString('13920', $exception->getMessage());
        }

        self::assertSame(0, DB::table('commercial_credit_notes')->count());
    }

    public function test_partial_credits_cannot_round_their_way_past_the_lines_vat(): void
    {
        $document = $this->issued();
        [$base] = $this->items((int) $document->id);
        $notes = app(CreditNoteService::class);

        // Nine equal credits of one line: each is legal, and the VAT they reverse must never exceed the VAT the
        // line was actually billed with, however the individual shares round.
        for ($i = 0; $i < 9; $i++) {
            $notes->raise($document, [['invoice_item_id' => (int) $base->id, 'amount_minor' => 1300]], 'provide_credit', $this->raiser(), [
                'reason' => 'adjustment',
                'idempotency_key' => 'p7-test-partial-' . $i,
            ]);
        }

        self::assertSame(1953, (int) DB::table('commercial_credit_notes')->sum('tax_minor'));
        self::assertSame(9747, (int) DB::table('commercial_credit_notes')->sum('net_minor'));
        self::assertSame(300, $notes->creditableFor($base));

        // The remainder closes the line exactly: the last credit takes only the 47 of VAT still unaccounted for
        // rather than its own 50, so the ten notes together reverse the line and nothing more.
        $notes->raise($document, [['invoice_item_id' => (int) $base->id, 'amount_minor' => 300]], 'provide_credit', $this->raiser(), [
            'reason' => 'adjustment',
            'idempotency_key' => 'p7-test-partial-final',
        ]);

        self::assertSame(2000, (int) DB::table('commercial_credit_notes')->sum('tax_minor'));
        self::assertSame(10000, (int) DB::table('commercial_credit_notes')->sum('net_minor'));
        self::assertSame(0, $notes->creditableFor($base));
    }

    // ---------------------------------------------------------------- settlements

    public function test_exactly_one_settlement_method_is_accepted_and_only_that_one_executes(): void
    {
        $document = $this->issued();
        [$base] = $this->items((int) $document->id);
        $notes = app(CreditNoteService::class);

        try {
            $notes->raise($document, [['invoice_item_id' => (int) $base->id, 'amount_minor' => 1000]], 'reduce_invoice_and_refund', $this->raiser(), ['reason' => 'adjustment']);
            self::fail('An invented settlement must be refused.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('reduce_invoice, provide_credit, refund, external', $exception->getMessage());
        }

        try {
            $notes->raise($document, [['invoice_item_id' => (int) $base->id, 'amount_minor' => 1000]], 'refund', $this->raiser(), ['reason' => 'not_a_real_reason']);
            self::fail('A reason outside the approved list must be refused.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('not_a_real_reason', $exception->getMessage());
        }

        self::assertSame(0, DB::table('commercial_credit_notes')->count(), 'a refusal must not leave a draft behind');
    }

    public function test_account_credit_moves_the_credit_balance_and_not_the_cash(): void
    {
        config(['commercial_billing.phase7.auto_collect' => true]);
        $document = $this->issued();
        $this->stripe->seedObject('customer', ['id' => 'cus_alpha', 'balance' => 0, 'currency' => 'gbp']);
        [$base, $units] = $this->items((int) $document->id);

        $note = $this->approved($document, [['invoice_item_id' => (int) $units->id, 'amount_minor' => self::UNIT_GROSS]], 'provide_credit');
        app(CreditNoteService::class)->issue($note, $this->stripe);
        $note->refresh();

        self::assertSame(self::UNIT_GROSS, $this->balance('customer_credit'));
        self::assertSame(13920, $this->balance('receivable'), 'the customer still owes the invoice; credit is how they pay it');
        self::assertSame(10000, $this->balance('subscription_revenue'));
        self::assertSame(0, $this->balance('cash'), 'no money left the account when credit was granted');

        $credit = DB::table('commercial_business_credits')->where('credit_note_id', $note->id)->first();
        self::assertNotNull($credit, 'an issued credit note is the only source a credit may come from');
        self::assertSame(self::UNIT_GROSS, (int) $credit->original_amount_minor);
        self::assertSame('available', $credit->status);
        self::assertNull($credit->expires_at, 'credit does not expire until an expiry policy is approved');
        self::assertSame((int) $credit->id, (int) $note->business_credit_id);

        // The note is out-of-band because Motonos performs the settlement: Stripe must not also credit the customer.
        self::assertTrue($this->stripeNote($note)['out_of_band']);
        self::assertSame(1, $this->stripe->writeCount('/v1/customers/cus_alpha/balance_transactions'));

        // And the two systems agree: the reconciliation finds no difference, which is only true because the balance
        // transaction was raised alongside the ledger entry.
        $report = app(BusinessCreditService::class)->reconcile($this->stripe, self::BUSINESS);
        self::assertSame('agrees', $report['action']);
        self::assertSame(self::UNIT_GROSS, $report['stripe_minor']);
        self::assertSame(self::UNIT_GROSS, $report['local_minor']);
        self::assertSame(0, DB::table('commercial_reconciliation_findings')->count());
    }

    public function test_a_refund_settlement_moves_cash_once_and_never_reverses_the_revenue_twice(): void
    {
        $document = $this->issued();
        [$base, $units] = $this->items((int) $document->id);
        $payment = $this->paid($document);
        self::assertSame(0, $this->balance('receivable'), 'the invoice was paid in full before anything is given back');

        $note = $this->approved($document, [['invoice_item_id' => (int) $units->id, 'amount_minor' => self::UNIT_GROSS]], 'refund');
        app(CreditNoteService::class)->issue($note, $this->stripe);
        $note->refresh();

        // Revenue and VAT are unwound by the note; the refund contributes the cash leg and nothing else.
        self::assertSame(12000, $this->balance('cash'), '13920 came in and the 1920 that went back out is the only cash movement');
        self::assertSame(10000, $this->balance('subscription_revenue'));
        self::assertSame(2000, $this->balance('vat_control'));
        self::assertSame(0, $this->balance('customer_credit'), 'a refunded note must not also mint credit');
        self::assertSame(0, $this->balance('receivable'));

        $refunds = DB::table('commercial_payment_transactions')->where('transaction_type', 'refund')->get();
        self::assertCount(1, $refunds, 'one credit note is one refund, whatever the retry count');
        self::assertSame('succeeded', $refunds[0]->status);
        self::assertSame((int) $note->id, (int) $refunds[0]->credit_note_id);
        self::assertSame((int) $refunds[0]->id, (int) $note->payment_transaction_id);
        self::assertSame(self::UNIT_GROSS, (int) $refunds[0]->amount_minor);

        // The ceiling moved with it: 13920 was captured and 1920 has gone back out.
        self::assertSame(12000, app(RefundService::class)->refundable($payment));
        self::assertSame(1, $this->stripe->writeCount('/v1/refunds'));
        $remote = (array) $this->stripe->objectStore['refund'][$refunds[0]->stripe_refund_id];
        self::assertFalse($remote['refund_application_fee'], 'Motonos money must not touch a Connect fee');
        self::assertFalse($remote['reverse_transfer']);
    }

    public function test_a_settlement_that_is_executed_elsewhere_records_the_reversal_and_moves_no_money(): void
    {
        $document = $this->issued();
        [$base, $units] = $this->items((int) $document->id);

        $note = $this->approved($document, [['invoice_item_id' => (int) $units->id, 'amount_minor' => self::UNIT_GROSS]], 'external');
        app(CreditNoteService::class)->issue($note, $this->stripe);

        self::assertSame(10000, $this->balance('subscription_revenue'));
        self::assertSame(2000, $this->balance('vat_control'));
        self::assertSame(13920, $this->balance('receivable'), 'an external settlement cannot reduce what the customer owes us');
        self::assertSame(0, $this->balance('customer_credit'));
        self::assertSame(0, $this->balance('cash'));
        self::assertSame(0, DB::table('commercial_payment_transactions')->count());
        self::assertTrue($this->stripeNote($note->refresh())['out_of_band']);
        self::assertSame(13920, (int) $document->fresh()->remaining_minor);
    }

    // ---------------------------------------------------------------- approvals

    public function test_the_person_who_raised_a_note_cannot_approve_it(): void
    {
        $document = $this->issued();
        [$base] = $this->items((int) $document->id);
        $notes = app(CreditNoteService::class);
        $adjustments = app(FinancialAdjustmentService::class);

        // The raiser even holds the approval permission: the rule is about duties, not about missing grants.
        $both = AdjustmentActor::of(43, ['Credit Notes', FinancialAdjustmentService::REQUEST, FinancialAdjustmentService::APPROVE]);
        $note = $notes->raise($document, [['invoice_item_id' => (int) $base->id, 'amount_minor' => 5000]], 'reduce_invoice', $both, ['reason' => 'duplicate']);
        $notes->submit($note, $both);

        try {
            $adjustments->approve('credit_note', (int) $note->id, $both);
            self::fail('Self-approval must be refused on the row, not only in the form.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('cannot be approved by the same account', $exception->getMessage());
        }

        self::assertSame('pending_approval', $adjustments->stage('credit_note', (int) $note->id));
        self::assertSame(43, (int) $note->fresh()->requested_by);

        // A scheduler or webhook has no approval right at all, so a bug cannot mint approvals.
        try {
            $adjustments->approve('credit_note', (int) $note->id, AdjustmentActor::system('scheduler'));
            self::fail('An automated actor must not be able to approve.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('may not', $exception->getMessage());
        }

        // Somebody who may create notes but not sign them is refused too.
        try {
            $adjustments->approve('credit_note', (int) $note->id, $this->raiser());
            self::fail('The creation permission must not buy the approval permission.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('Adjustment Approve', $exception->getMessage());
        }

        self::assertSame(0, DB::table('commercial_financial_ledger')->where('document_type', 'credit_note')->count());
        self::assertSame(0, $this->stripe->writeCount('/v1/credit_notes'));

        // A different account can approve it, and the trail says who.
        self::assertSame('approved', $adjustments->approve('credit_note', (int) $note->id, $this->approver()));
        self::assertSame(42, (int) $note->fresh()->approved_by);
        self::assertNotNull($note->fresh()->approved_at);
        self::assertSame(
            ['pending_approval', 'approved'],
            array_column($adjustments->history('credit_note', (int) $note->id), 'to')
        );
    }

    public function test_issuing_revalidates_the_source_and_refuses_a_note_that_no_longer_matches(): void
    {
        $document = $this->issued();
        [$base] = $this->items((int) $document->id);
        $notes = app(CreditNoteService::class);

        $note = $this->approved($document, [['invoice_item_id' => (int) $base->id, 'amount_minor' => self::BASE_GROSS]], 'reduce_invoice');

        // The line grew while the note sat in the queue, so the approved figures are now the wrong ones.
        DB::table('commercial_invoice_items')->where('id', $base->id)->update(['net_amount' => 12000]);

        try {
            $notes->issue($note, $this->stripe);
            self::fail('A note that drifted from its source must not be issued on the old numbers.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('no longer matches its source invoice', $exception->getMessage());
        }

        self::assertSame('approved', $note->fresh()->status, 'a refused issue leaves the note where the approver left it');
        self::assertNull($note->fresh()->number, 'a note that never landed may not burn a number');
        self::assertSame(0, $this->stripe->writeCount('/v1/credit_notes'));
        self::assertSame(3, DB::table('commercial_financial_ledger')->count(), 'only the three invoice legs exist');

        // And when the source shrank, the ceiling catches it rather than the drift check.
        DB::table('commercial_invoice_items')->where('id', $base->id)->update(['net_amount' => 5000]);
        try {
            $notes->issue($note, $this->stripe);
            self::fail('A note bigger than what is left on the line must be refused.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('still creditable', $exception->getMessage());
        }

        self::assertSame(3, DB::table('commercial_financial_ledger')->count());
    }

    public function test_a_note_can_only_be_issued_once_and_a_replay_writes_nothing(): void
    {
        $document = $this->issued();
        [$base, $units] = $this->items((int) $document->id);
        $notes = app(CreditNoteService::class);

        $draft = $notes->raise($document, [['invoice_item_id' => (int) $units->id, 'amount_minor' => self::UNIT_GROSS]], 'reduce_invoice', $this->raiser(), ['reason' => 'duplicate']);
        self::assertSame($draft->id, $notes->raise(
            $document,
            [['invoice_item_id' => (int) $units->id, 'amount_minor' => self::UNIT_GROSS]],
            'reduce_invoice',
            $this->raiser(),
            ['reason' => 'duplicate']
        )->id, 'the same request from the same person is one draft, not two');
        self::assertSame(1, DB::table('commercial_credit_notes')->count());

        // Nothing at all is written until the note has been approved by somebody else. The invoice's own three
        // legs are already on the ledger from finalization, so the check is scoped to credit-note movements.
        self::assertSame(0, DB::table('commercial_financial_ledger')->where('document_type', 'credit_note')->count());
        self::assertNull($draft->number);

        $note = $this->approved($document, [['invoice_item_id' => (int) $units->id, 'amount_minor' => self::UNIT_GROSS]], 'reduce_invoice');
        $first = $notes->issue($note, $this->stripe);
        $writes = count($this->stripe->writes);
        $again = $notes->issue($note->refresh(), $this->stripe);

        self::assertSame(3, $first['ledger']);
        self::assertSame(0, $again['ledger'], 'an issued note is a replay, not a second movement');
        self::assertSame($writes, count($this->stripe->writes), 'a replay must not call Stripe again');
        self::assertSame(1, $this->stripe->writeCount('/v1/credit_notes'));
        self::assertSame(6, DB::table('commercial_financial_ledger')->count());
        self::assertSame('CN-2026-000001', (string) $again['number']);
    }

    // ---------------------------------------------------------------- voiding

    public function test_a_void_leaves_the_original_movement_and_its_reversal_both_visible(): void
    {
        $document = $this->issued();
        [$base, $units] = $this->items((int) $document->id);
        $notes = app(CreditNoteService::class);

        $note = $this->approved($document, [['invoice_item_id' => (int) $units->id, 'amount_minor' => self::UNIT_GROSS]], 'reduce_invoice');
        $notes->issue($note, $this->stripe);
        $note->refresh();
        self::assertSame(12000, (int) $document->fresh()->remaining_minor);
        $issuedRows = DB::table('commercial_financial_ledger')->where('entry_group', 'credit-note:' . $note->id . ':issued')->pluck('id')->all();

        $result = $notes->void($note, $this->approver(), 'Raised in error', $this->stripe);

        self::assertSame(3, $result['ledger'], 'the reversal undoes each of the three legs');
        self::assertSame('void', $note->fresh()->status);
        self::assertNotNull($note->fresh()->voided_at);
        self::assertSame(1, $this->stripe->writeCount('void'));

        // The reversal puts every leg back where it was, and the original rows are still on file: a correction is an
        // opposing entry, never an edit.
        $survivors = DB::table('commercial_financial_ledger')->whereIn('id', $issuedRows)->count();
        self::assertSame(count($issuedRows), $survivors);
        self::assertSame(11600, $this->balance('subscription_revenue'));
        self::assertSame(2320, $this->balance('vat_control'));
        self::assertSame(13920, $this->balance('receivable'));
        self::assertSame(13920, (int) $document->fresh()->remaining_minor);

        // A voided note stops counting against the ceiling, so the same line can be credited correctly once more.
        self::assertSame(self::UNIT_GROSS, $notes->creditableFor($units));
        $second = $notes->raise($document, [['invoice_item_id' => (int) $units->id, 'amount_minor' => self::UNIT_GROSS]], 'reduce_invoice', $this->raiser(), ['reason' => 'duplicate']);
        self::assertSame(self::UNIT_GROSS, (int) $second->total_minor);
    }

    public function test_money_that_has_already_left_or_been_spent_is_never_un_written_by_a_void(): void
    {
        config(['commercial_billing.phase7.auto_collect' => true]);
        $notes = app(CreditNoteService::class);

        // Cash that went out with a refund cannot be pulled back by voiding the note that authorised it.
        $document = $this->issued();
        [$base, $units] = $this->items((int) $document->id);
        $this->paid($document);
        $refunded = $this->approved($document, [['invoice_item_id' => (int) $units->id, 'amount_minor' => self::UNIT_GROSS]], 'refund');
        $notes->issue($refunded, $this->stripe);

        try {
            $notes->void($refunded->refresh(), $this->approver(), 'Operator changed their mind', $this->stripe);
            self::fail('A refunded note must be corrected by a debit note, not erased.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('cannot be voided', $exception->getMessage());
            self::assertStringContainsString('debit note', $exception->getMessage());
        }

        self::assertSame('issued', $refunded->fresh()->status);
        self::assertSame(0, $this->stripe->writeCount('void'));

        // Account credit that has been spent cannot be taken back either.
        $other = $this->issued();
        $this->stripe->seedObject('customer', ['id' => 'cus_alpha', 'balance' => 0, 'currency' => 'gbp']);
        $creditNote = $this->approved($other, [['invoice_item_id' => (int) $this->items((int) $other->id)[1]->id, 'amount_minor' => self::UNIT_GROSS]], 'provide_credit');
        $notes->issue($creditNote, $this->stripe);
        $creditNote->refresh();

        $credit = BusinessCredit::query()->findOrFail((int) $creditNote->business_credit_id);
        app(BusinessCreditService::class)->apply($credit, $other, self::UNIT_GROSS, $this->approver());

        try {
            $notes->void($creditNote->refresh(), $this->approver(), 'Too late', $this->stripe);
            self::fail('Spent credit cannot be revoked by a void.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('has been spent', $exception->getMessage());
        }

        self::assertSame('issued', $creditNote->fresh()->status);
    }

    // ---------------------------------------------------------------- gates and Stripe's own refusal

    public function test_a_draft_that_was_never_presented_cannot_be_credited(): void
    {
        $document = app(InvoiceGenerationService::class)
            ->forSubscription($this->subscription(), $this->stripe, null, CarbonImmutable::parse(self::PERIOD_START, 'UTC'))['document'];

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('has not been presented');
        app(CreditNoteService::class)->raise(
            $document,
            [['invoice_item_id' => (int) $this->items((int) $document->id)[0]->id, 'amount_minor' => 1000]],
            'reduce_invoice',
            $this->raiser(),
            ['reason' => 'duplicate']
        );
    }

    public function test_no_document_is_raised_while_the_documents_gate_is_closed(): void
    {
        $document = $this->issued();
        [$base] = $this->items((int) $document->id);
        $writes = count($this->stripe->writes);

        config(['commercial_billing.phase7.documents' => false]);

        try {
            app(CreditNoteService::class)->raise($document, [['invoice_item_id' => (int) $base->id, 'amount_minor' => 1000]], 'reduce_invoice', $this->raiser(), ['reason' => 'duplicate']);
            self::fail('A closed documents gate must stop a credit note being raised.');
        } catch (HttpException $exception) {
            self::assertSame(503, $exception->getStatusCode());
            self::assertStringContainsString('COMMERCIAL_P7_DOCUMENTS', $exception->getMessage());
        }

        self::assertSame(0, DB::table('commercial_credit_notes')->count());
        self::assertSame($writes, count($this->stripe->writes), 'a closed gate must not even reach Stripe');
    }

    public function test_stripe_applies_its_own_ceiling_independently_of_the_service(): void
    {
        $document = $this->issued();
        [$base] = $this->items((int) $document->id);
        $remoteInvoice = (string) $document->stripe_invoice_id;
        $line = $this->stripe->lineStore[$remoteInvoice][0];

        // The fake has never seen CreditNoteService's arithmetic, so its refusal is a second witness that the
        // ceiling is real rather than a number the service chose to believe.
        try {
            $this->stripe->creditNotes->create([
                'invoice' => $remoteInvoice,
                'lines' => [['invoice_line' => $line['id'], 'amount' => (int) $line['amount'] + $this->stripe->lineTax($remoteInvoice, $line) + 1]],
                'out_of_band' => true,
            ], []);
            self::fail('Stripe must refuse to credit more than the line is worth.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('is still creditable', $exception->getMessage());
        }

        try {
            $this->stripe->creditNotes->create(['invoice' => $remoteInvoice, 'amount' => 13921, 'out_of_band' => true], []);
            self::fail('Stripe must refuse to credit more than the invoice was issued for.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('will not credit', $exception->getMessage());
        }

        try {
            $this->stripe->creditNotes->create(['invoice' => 'in_not_mine', 'amount' => 100], []);
            self::fail('A note against an unknown invoice must be refused.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('no invoice', $exception->getMessage());
        }

        self::assertSame(0, $this->stripe->writeCount('/v1/credit_notes'));
    }
}
