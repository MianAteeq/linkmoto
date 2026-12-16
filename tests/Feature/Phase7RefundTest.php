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
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\FakeStripeClient;
use Tests\Support\Phase7Schema;
use Tests\TestCase;

/**
 * Money going back out, and the account credit that has not gone out yet.
 *
 * A refund is the only Phase 7 document that reduces cash, so every test here checks the movement against two
 * witnesses that never saw the code under test: the ledger, which records what Motonos believes happened, and
 * FakeStripeClient's own charge ceiling, which refuses a refund it would not accept in reality. The credit half of
 * the suite exists because a balance that is stored rather than derived is a balance that drifts, and both halves
 * share the rule that an automated path can process what a human approved but can never approve anything.
 */
class Phase7RefundTest extends TestCase
{
    private const BUSINESS = 713;
    private const PERIOD_START = '2026-12-14 00:00:00';
    private const PERIOD_END = '2027-01-14 00:00:00';

    /** The generated invoice: net 11600, VAT 2320, total 13920. */
    private const TOTAL = 13920;

    /** The additional-trade-unit line, which is the one small enough to credit or refund whole. */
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
            // Both closed on purpose: an ordinary Motonos refund needs neither the settlement approval nor the
            // collection approval, and tests that open them say which rule they are proving.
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
        $document = app(InvoiceGenerationService::class)
            ->forSubscription($this->subscription(), $this->stripe, null, CarbonImmutable::parse(self::PERIOD_START, 'UTC'))['document'];

        return app(InvoiceFinalizationService::class)->finalize($document, $this->stripe)['document'];
    }

    /**
     * The whole invoice paid, with the cash leg the webhook would have posted. A refund can only follow money that
     * demonstrably arrived, so this is the starting point of nearly every test here.
     */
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

    /** A Connect payment: the money was settled out to a connected account, so refunding it moves their balance. */
    private function connectPayment(BusinessInvoice $document): PaymentTransaction
    {
        $payment = $this->paid($document, 'ch_connect_paid');

        DB::table('commercial_payment_transactions')->where('id', $payment->id)->update([
            'stripe_transfer_id' => 'tr_connect_1', 'stripe_application_fee_id' => 'fee_connect_1',
        ]);
        DB::table('commercial_payment_settlements')->insert([
            'stripe_payment_intent_id' => 'pi_ch_connect_paid', 'stripe_charge_id' => 'ch_connect_paid',
            'stripe_transfer_id' => 'tr_connect_1', 'stripe_application_fee_id' => 'fee_connect_1',
            'business_id' => self::BUSINESS, 'connected_account' => 'acct_vendor', 'currency' => 'GBP',
            'gross_minor' => self::TOTAL, 'settlement_minor' => self::TOTAL - 250, 'platform_fee_minor' => 250,
            'collection_status' => 'collected', 'settled_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $payment->refresh();
    }

    /** Somebody who may ask for money back, and may not sign the request off. */
    private function requester(): AdjustmentActor
    {
        return AdjustmentActor::of(51, ['Refunds', FinancialAdjustmentService::REQUEST]);
    }

    /** A second account that holds the approval permission, so separation of duties can be shown at all. */
    private function approver(): AdjustmentActor
    {
        return AdjustmentActor::of(52, [
            'Refunds', 'Credit Notes', FinancialAdjustmentService::REQUEST, FinancialAdjustmentService::APPROVE,
        ]);
    }

    /** Request a refund and walk it to `approved`, the only stage it may be issued from. */
    private function approvedRefund(BusinessInvoice $document, PaymentTransaction $payment, int $amountMinor, array $options = []): PaymentTransaction
    {
        $adjustments = app(FinancialAdjustmentService::class);
        $refund = app(RefundService::class)->request($document, $payment, $amountMinor, $this->requester(), $options);
        $adjustments->submit('refund', (int) $refund->id, $this->requester());
        $adjustments->approve('refund', (int) $refund->id, $this->approver());

        return $refund->refresh();
    }

    /**
     * Raise, approve and issue a credit note against the additional-unit line, returning the landed note.
     */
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

    private function balance(string $account): int
    {
        return app(FinancialLedgerService::class)->balance(self::BUSINESS, $account);
    }

    /** @return array<int, object> every ledger row of one refund, in insertion order */
    private function refundRows(int $refundId): array
    {
        return DB::table('commercial_financial_ledger')->where('entry_group', 'refund:' . $refundId . ':issued')->orderBy('id')->get()->all();
    }

    // ---------------------------------------------------------------- the ceiling

    public function test_a_refund_can_never_exceed_the_money_the_platform_actually_holds(): void
    {
        $document = $this->issued();
        $payment = $this->paid($document);
        $refunds = app(RefundService::class);

        self::assertSame(self::TOTAL, $refunds->refundable($payment));

        try {
            $refunds->request($document, $payment, self::TOTAL + 1, $this->requester());
            self::fail('A refund bigger than the payment must be refused before the row exists.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('are still refundable', $exception->getMessage());
            self::assertStringContainsString((string) self::TOTAL, $exception->getMessage());
        }

        // Stripe applies the same rule from its own arithmetic, so the ceiling is not a number Motonos chose.
        try {
            $this->stripe->refunds->create(['charge' => 'ch_alpha_paid', 'amount' => self::TOTAL + 1], []);
            self::fail('Stripe must refuse to give back more than it captured.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('will not refund', $exception->getMessage());
        }

        // A draft already spends the ceiling: money is promised the moment it is asked for, not when it leaves.
        $refunds->request($document, $payment, self::TOTAL, $this->requester());
        self::assertSame(0, $refunds->refundable($payment));

        try {
            $refunds->request($document, $payment, 1, $this->requester(), ['idempotency_key' => 'p7-test-second-ask']);
            self::fail('A queued refund must not leave room for a second one.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('are still refundable', $exception->getMessage());
        }

        self::assertSame(1, DB::table('commercial_payment_transactions')->where('transaction_type', 'refund')->count());
        self::assertSame(0, $this->stripe->writeCount('/v1/refunds'), 'a refusal must never reach Stripe');
        self::assertSame(self::TOTAL, $this->balance('cash'));
    }

    public function test_partial_refunds_can_walk_down_to_the_last_unit_and_not_one_further(): void
    {
        $document = $this->issued();
        $payment = $this->paid($document);
        $refunds = app(RefundService::class);

        $first = $refunds->issue($this->approvedRefund($document, $payment, 5000), $this->stripe);
        self::assertSame(8920, $refunds->refundable($payment->refresh()));

        $second = $refunds->issue($this->approvedRefund($document, $payment, 8920), $this->stripe);
        self::assertSame(0, $refunds->refundable($payment->refresh()));

        // The two refunds together unwind exactly the invoice: 4167 + 7433 of net and 833 + 1487 of VAT, with the
        // rounding absorbed rather than repeated, because each share is taken against the stored total.
        self::assertSame(0, $this->balance('cash'), 'everything that came in has gone back out');
        self::assertSame(0, $this->balance('subscription_revenue'));
        self::assertSame(0, $this->balance('vat_control'));
        self::assertSame(0, $this->balance('receivable'));
        self::assertSame(3, $first['ledger']);
        self::assertSame(3, $second['ledger']);

        // Stripe's own record is the witness: it moved 13920 out of a charge that captured 13920, in two steps.
        self::assertSame(self::TOTAL, (int) $this->stripe->objectStore['charge']['ch_alpha_paid']['amount_refunded']);
        self::assertSame(2, $this->stripe->writeCount('/v1/refunds'));
        self::assertSame(2, DB::table('commercial_payment_transactions')->where('transaction_type', 'refund')->count());

        // Nothing is left, so even one minor unit more is refused - and the row is never created.
        try {
            $refunds->request($document, $payment, 1, $this->requester(), ['idempotency_key' => 'p7-test-overshoot']);
            self::fail('A fully refunded payment cannot carry another refund.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('are still refundable', $exception->getMessage());
        }

        self::assertSame(2, DB::table('commercial_payment_transactions')->where('transaction_type', 'refund')->count());
    }

    // ---------------------------------------------------------------- approvals

    public function test_money_cannot_go_out_on_a_refund_that_nobody_approved(): void
    {
        $document = $this->issued();
        $payment = $this->paid($document);
        $refund = app(RefundService::class)->request($document, $payment, 5000, $this->requester());

        self::assertSame('draft', $refund->status, 'a request is an intention, not a movement');

        try {
            app(RefundService::class)->issue($refund, $this->stripe);
            self::fail('An unapproved refund must not be issuable.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('must be approved', $exception->getMessage());
            self::assertStringContainsString("it is 'draft'", $exception->getMessage());
        }

        self::assertSame('draft', $refund->fresh()->status, 'a refusal leaves the document where the requester left it');
        self::assertSame(0, $this->stripe->writeCount('/v1/refunds'));
        self::assertSame(self::TOTAL, $this->balance('cash'));
        self::assertSame(0, DB::table('commercial_financial_ledger')->where('document_type', 'refund')->count());
    }

    public function test_the_person_who_asked_for_the_money_back_cannot_approve_it(): void
    {
        $document = $this->issued();
        $payment = $this->paid($document);
        $adjustments = app(FinancialAdjustmentService::class);

        // The requester holds the approval permission too: the rule is about duties, not about missing grants. And
        // because a payment row has no requested_by column, the only proof of who asked is the refund's metadata.
        $both = AdjustmentActor::of(53, ['Refunds', FinancialAdjustmentService::REQUEST, FinancialAdjustmentService::APPROVE]);
        $refund = app(RefundService::class)->request($document, $payment, 5000, $both);
        self::assertSame(53, (int) $refund->fresh()->metadata['requested_by']);
        $adjustments->submit('refund', (int) $refund->id, $both);

        try {
            $adjustments->approve('refund', (int) $refund->id, $both);
            self::fail('Self-approval must be refused on the row, not only in the form.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('cannot be approved by the same account', $exception->getMessage());
        }

        try {
            $adjustments->approve('refund', (int) $refund->id, AdjustmentActor::system('scheduler'));
            self::fail('An automated actor must not be able to approve.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('may not', $exception->getMessage());
        }

        try {
            $adjustments->approve('refund', (int) $refund->id, $this->requester());
            self::fail('The request permission must not buy the approval permission.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString(FinancialAdjustmentService::APPROVE, $exception->getMessage());
        }

        self::assertSame('pending_approval', $adjustments->stage('refund', (int) $refund->id));
        self::assertSame(0, $this->stripe->writeCount('/v1/refunds'));
        self::assertSame(0, DB::table('commercial_financial_ledger')->where('document_type', 'refund')->count());

        // A different account signs it off, and the trail says who in the order it happened.
        self::assertSame('approved', $adjustments->approve('refund', (int) $refund->id, $this->approver()));
        self::assertSame(
            ['pending_approval', 'approved'],
            array_column($adjustments->history('refund', (int) $refund->id), 'to')
        );
    }

    // ---------------------------------------------------------------- issuing

    public function test_issuing_the_same_refund_twice_moves_the_money_once(): void
    {
        $document = $this->issued();
        $payment = $this->paid($document);
        $refunds = app(RefundService::class);
        $refund = $this->approvedRefund($document, $payment, self::UNIT_GROSS);

        $first = $refunds->issue($refund, $this->stripe);
        $writes = count($this->stripe->writes);
        $again = $refunds->issue($refund->refresh(), $this->stripe);

        self::assertSame(3, $first['ledger'], 'cash out, revenue back and VAT back');
        self::assertSame(0, $again['ledger'], 'a succeeded refund is a replay, not a second movement');
        self::assertSame($first['refund']->stripe_refund_id, $again['stripe_refund_id']);
        self::assertMatchesRegularExpression('/^re_/', (string) $again['stripe_refund_id']);
        self::assertSame($writes, count($this->stripe->writes), 'a replay must not call Stripe again');
        self::assertSame(1, $this->stripe->writeCount('/v1/refunds'));
        self::assertSame(1, DB::table('commercial_payment_transactions')->where('transaction_type', 'refund')->count());
        self::assertSame('succeeded', $refund->fresh()->status);

        // Motonos money never touches a Connect fee, whatever the reason the refund was raised for.
        $remote = (array) $this->stripe->objectStore['refund'][$first['refund']->stripe_refund_id];
        self::assertFalse($remote['refund_application_fee']);
        self::assertFalse($remote['reverse_transfer']);
        self::assertSame(self::UNIT_GROSS, (int) $remote['amount']);
        self::assertSame(self::UNIT_GROSS, (int) $this->stripe->objectStore['charge']['ch_alpha_paid']['amount_refunded']);

        // The trail survives the ledger write instead of being overwritten by it: begin() appended to the same
        // json column that issue() later merges, and losing it would erase who authorised the money.
        $fresh = $refund->fresh();
        self::assertSame(51, (int) $fresh->metadata['requested_by']);
        self::assertSame('refund:' . $refund->id . ':issued', $fresh->metadata['ledger_group']);
        self::assertSame(
            ['pending_approval', 'approved', 'processing', 'succeeded'],
            array_column(app(FinancialAdjustmentService::class)->history('refund', (int) $refund->id), 'to')
        );
    }

    public function test_a_standalone_refund_unwinds_revenue_and_vat_in_the_proportion_the_invoice_was_taxed_at(): void
    {
        $document = $this->issued();
        $payment = $this->paid($document);
        $refund = $this->approvedRefund($document, $payment, 5000);

        app(RefundService::class)->issue($refund, $this->stripe);
        $refund->refresh();

        // 5000 of a 13920 invoice that carried 2320 of VAT is 833 of VAT and 4167 of net, half-up, from the stored
        // figures - not from today's rate and not from a flat 20 % of the refund.
        self::assertSame(8920, $this->balance('cash'));
        self::assertSame(7433, $this->balance('subscription_revenue'));
        self::assertSame(1487, $this->balance('vat_control'));
        self::assertSame(0, $this->balance('receivable'), 'giving back collected money does not re-open the invoice');
        self::assertSame(0, $this->balance('customer_credit'), 'a refund must not also mint credit');

        $rows = $this->refundRows((int) $refund->id);
        self::assertCount(2, $rows, 'the revenue and VAT legs; the cash leg belongs to the payment ledger');
        self::assertSame(['refund', 'refund'], array_column($rows, 'document_type'));

        $vat = $rows[1];
        self::assertSame('vat_control', $vat->account);
        self::assertSame(833, (int) $vat->amount_minor);
        self::assertSame(-1, (int) $vat->sign);
        self::assertSame(2000, (int) $vat->tax_rate_bps);
        self::assertSame('standard', $vat->tax_classification);
        self::assertSame((int) $document->id, (int) $vat->invoice_id);

        self::assertSame(4167, (int) $rows[0]->amount_minor);
        self::assertSame('subscription_revenue', $rows[0]->account);
        self::assertSame('adjustment', $rows[0]->charge_type, 'a refund is an adjustment against the earnings, not a new price');

        // No refund numbering policy has been approved, so the document stays unnumbered rather than inventing one.
        self::assertNull($refund->number);
        self::assertNotNull($refund->processed_at);
    }

    public function test_a_refund_only_gets_a_number_once_an_admin_has_approved_a_pattern(): void
    {
        (new FinancialSettings())->put('numbering', ['refund' => 'RF-{Y}-{SEQ:4}']);
        $document = $this->issued();
        $payment = $this->paid($document);
        $refunds = app(RefundService::class);

        $first = $refunds->issue($this->approvedRefund($document, $payment, 1000), $this->stripe)['refund'];
        $second = $refunds->issue($this->approvedRefund($document, $payment, 2000), $this->stripe)['refund'];

        self::assertSame('RF-2026-0001', (string) $first->number);
        self::assertSame('RF-2026-0002', (string) $second->number, 'the counter advances per refund, not per retry');
        self::assertSame(1, DB::table('commercial_document_sequences')->where('prefix', 'RF')->count());
    }

    public function test_a_refund_never_rewrites_the_payment_or_the_invoice_it_reverses(): void
    {
        $document = $this->issued();
        $payment = $this->paid($document);
        $columns = ['id', 'transaction_type', 'amount_minor', 'status', 'stripe_charge_id', 'invoice_id', 'processed_at'];
        $invoiceColumns = ['id', 'number', 'status', 'net_minor', 'tax_minor', 'total_minor', 'paid_minor', 'remaining_minor'];

        $snapshot = fn (): string => json_encode([
            'payment' => (array) DB::table('commercial_payment_transactions')->where('id', $payment->id)->first($columns),
            'invoice' => (array) DB::table('commercial_subscription_invoices')->where('id', $document->id)->first($invoiceColumns),
            'items' => DB::table('commercial_invoice_items')->where('invoice_id', $document->id)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
        ]);

        $before = $snapshot();
        $ledgerBefore = DB::table('commercial_financial_ledger')->count();

        $result = app(RefundService::class)->issue($this->approvedRefund($document, $payment, 5000), $this->stripe);
        self::assertSame(3, $result['ledger']);

        // The history is untouched: a refund is a new row and new entries, never an edit of what already happened.
        self::assertSame($before, $snapshot());
        self::assertSame($ledgerBefore + 3, DB::table('commercial_financial_ledger')->count(), 'the ledger only ever grows');

        // The refund is its own row, and the money it moved is proved by a Stripe object rather than by a claim.
        $refund = $result['refund']->refresh();
        self::assertSame('refund', $refund->transaction_type);
        self::assertNotSame((int) $payment->id, (int) $refund->id);
        self::assertSame((int) $payment->id, (int) $refund->metadata['source_transaction_id']);
        self::assertSame(51, (int) $refund->metadata['requested_by']);
        self::assertSame(13920, (int) DB::table('commercial_payment_transactions')->where('id', $payment->id)->value('amount_minor'));
    }

    // ---------------------------------------------------------------- what may be refunded

    public function test_a_refund_may_only_reverse_a_succeeded_payment_the_platform_holds_for_that_invoice(): void
    {
        $document = $this->issued();
        $other = $this->issued();
        $payment = $this->paid($document);
        $refunds = app(RefundService::class);

        $failed = PaymentTransaction::create([
            'transaction_type' => 'payment', 'business_id' => self::BUSINESS, 'invoice_id' => (int) $document->id,
            'stripe_payment_intent_id' => 'pi_alpha_failed', 'stripe_charge_id' => 'ch_alpha_failed',
            'amount_minor' => self::TOTAL, 'currency' => 'GBP', 'status' => 'failed',
            'idempotency_key' => 'p7-payment-ch_alpha_failed', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $euro = PaymentTransaction::create([
            'transaction_type' => 'payment', 'business_id' => self::BUSINESS, 'invoice_id' => (int) $document->id,
            'stripe_payment_intent_id' => 'pi_alpha_euro', 'stripe_charge_id' => 'ch_alpha_euro',
            'amount_minor' => self::TOTAL, 'currency' => 'EUR', 'status' => 'succeeded',
            'idempotency_key' => 'p7-payment-ch_alpha_euro', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $draft = $refunds->request($document, $payment, 5000, $this->requester());
        $foreignPayment = $this->paid($other, 'ch_other_paid');

        foreach ([
            'a payment that never succeeded' => [$failed, 'is not a payment that succeeded'],
            'a refund, which is not money in' => [$draft, 'is not a payment that succeeded'],
            'a payment in another currency' => [$euro, 'currency the payment was taken in'],
            'a payment for another invoice' => [$foreignPayment, 'does not belong to invoice'],
        ] as $label => $case) {
            try {
                $refunds->request($document, $case[0], 1000, $this->requester(), ['idempotency_key' => 'p7-test-' . str_replace(' ', '-', $label)]);
                self::fail(ucfirst($label) . ' must not be refundable.');
            } catch (RuntimeException $exception) {
                self::assertStringContainsString($case[1], $exception->getMessage());
            }
        }

        try {
            $refunds->request($document, $payment, 0, $this->requester(), ['idempotency_key' => 'p7-test-zero']);
            self::fail('A refund of nothing must be refused.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('positive amount', $exception->getMessage());
        }

        self::assertSame(1, DB::table('commercial_payment_transactions')->where('transaction_type', 'refund')->count());
        self::assertSame(0, $this->stripe->writeCount('/v1/refunds'));
    }

    public function test_a_credit_note_that_already_paid_itself_out_cannot_authorise_the_same_money_again(): void
    {
        $document = $this->issued();
        $payment = $this->paid($document);
        $note = $this->issuedNote($document, self::UNIT_GROSS, 'refund');

        self::assertNotNull($note->payment_transaction_id, 'issuing the note performed its own settlement');
        self::assertSame(1, $this->stripe->writeCount('/v1/refunds'));
        self::assertSame(self::TOTAL - self::UNIT_GROSS, app(RefundService::class)->refundable($payment->refresh()));

        // The note is the document a human signed, and its signature has been used. A second operator citing the
        // same note would send the money out twice on one approval.
        try {
            app(RefundService::class)->request($document, $payment, self::UNIT_GROSS, $this->requester(), [
                'authorising_note' => $note,
                'credit_note_id' => (int) $note->id,
                'idempotency_key' => 'p7-test-cite-settled-note',
            ]);
            self::fail('A settled note must not authorise a second refund.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('already settled by refund', $exception->getMessage());
            self::assertStringContainsString('cannot authorise the same money twice', $exception->getMessage());
        }

        self::assertSame(1, DB::table('commercial_payment_transactions')->where('transaction_type', 'refund')->count());
        self::assertSame(1, $this->stripe->writeCount('/v1/refunds'));
    }

    public function test_a_connect_refund_needs_the_settlement_approval_and_then_reverses_the_transfer_and_fee(): void
    {
        $document = $this->issued();
        $payment = $this->connectPayment($document);
        $refunds = app(RefundService::class);

        // Reversing a transfer takes money out of a provider's balance, so the document gate alone is not enough.
        try {
            $refunds->request($document, $payment, 5000, $this->requester());
            self::fail('A Connect refund must wait for the settlement approval.');
        } catch (HttpException $exception) {
            self::assertSame(503, $exception->getStatusCode());
            self::assertStringContainsString('COMMERCIAL_P7_SETTLEMENTS', $exception->getMessage());
        }

        self::assertSame(0, DB::table('commercial_payment_transactions')->where('transaction_type', 'refund')->count());
        self::assertSame(0, $this->stripe->writeCount('/v1/refunds'));

        config(['commercial_billing.phase7.settlement_ledger' => true]);
        $refund = $this->approvedRefund($document, $payment, 5000, ['idempotency_key' => 'p7-test-connect']);
        self::assertTrue((bool) $refund->metadata['connect']);

        $result = $refunds->issue($refund, $this->stripe);
        self::assertSame(3, $result['ledger']);

        // With the settlement approval recorded, both Connect legs are asked for - and only on this refund.
        $remote = (array) $this->stripe->objectStore['refund'][$result['refund']->stripe_refund_id];
        self::assertTrue($remote['refund_application_fee']);
        self::assertTrue($remote['reverse_transfer']);
        self::assertSame(1, $this->stripe->writeCount('/v1/refunds'));
        self::assertSame(8920, $this->balance('cash'));
    }

    // ---------------------------------------------------------------- gates

    public function test_no_refund_is_requested_or_moved_while_the_documents_gate_is_closed(): void
    {
        $document = $this->issued();
        $payment = $this->paid($document);
        $refund = $this->approvedRefund($document, $payment, 5000);
        $writes = count($this->stripe->writes);

        config(['commercial_billing.phase7.documents' => false]);
        $refunds = app(RefundService::class);

        try {
            $refunds->request($document, $payment, 1000, $this->requester(), ['idempotency_key' => 'p7-test-gated']);
            self::fail('A closed documents gate must stop a refund being requested.');
        } catch (HttpException $exception) {
            self::assertSame(503, $exception->getStatusCode());
            self::assertStringContainsString('COMMERCIAL_P7_DOCUMENTS', $exception->getMessage());
        }

        try {
            $refunds->issue($refund->refresh(), $this->stripe);
            self::fail('A closed documents gate must stop money leaving.');
        } catch (HttpException $exception) {
            self::assertSame(503, $exception->getStatusCode());
        }

        self::assertSame($writes, count($this->stripe->writes), 'a closed gate must not even reach Stripe');
        self::assertSame(1, DB::table('commercial_payment_transactions')->where('transaction_type', 'refund')->count());
        self::assertSame('approved', $refund->fresh()->status, 'the approval a human gave survives the gate closing');
        self::assertSame(self::TOTAL, $this->balance('cash'));
    }

    // ---------------------------------------------------------------- account credit

    public function test_account_credit_has_no_stored_balance_that_can_drift_from_the_entries_behind_it(): void
    {
        config(['commercial_billing.phase7.auto_collect' => true]);
        $document = $this->issued();
        $credit = BusinessCredit::query()->findOrFail((int) $this->issuedNote($document, self::UNIT_GROSS, 'provide_credit')->business_credit_id);

        foreach (['remaining_amount_minor', 'remaining_minor', 'balance_minor', 'spent_minor', 'used_amount_minor'] as $column) {
            self::assertFalse(Schema::hasColumn('commercial_business_credits', $column), "credit must not store {$column}");
        }

        self::assertSame(self::UNIT_GROSS, app(BusinessCreditService::class)->available(self::BUSINESS));

        // The stored original amount is a record of what was granted, not a number anything spends from: corrupting
        // it cannot change what the ledger allows, which is the whole reason the column does not exist.
        DB::table('commercial_business_credits')->where('id', $credit->id)->update(['original_amount_minor' => 999999]);
        self::assertSame(self::UNIT_GROSS, app(BusinessCreditService::class)->available(self::BUSINESS));
        self::assertNull($credit->fresh()->expires_at, 'credit does not expire until an expiry policy is approved');
    }

    public function test_one_credit_note_grants_one_credit_however_many_times_the_grant_runs(): void
    {
        $document = $this->issued();
        $note = $this->issuedNote($document, self::UNIT_GROSS, 'provide_credit');
        $credits = app(BusinessCreditService::class);

        $again = $credits->grant($note);
        $third = $credits->grant($note->refresh());

        self::assertSame((int) $note->business_credit_id, (int) $again->id);
        self::assertSame((int) $again->id, (int) $third->id, 'a retried issue cannot mint a second balance');
        self::assertSame(1, DB::table('commercial_business_credits')->count());
        self::assertSame(1, DB::table('commercial_financial_ledger')->where('document_type', 'business_credit')->count());
        self::assertSame(self::UNIT_GROSS, $credits->available(self::BUSINESS));
        self::assertSame('credit_note', $again->source_type, 'a credit may only come from a document, never from a form');
    }

    public function test_spending_credit_is_a_settlement_and_never_a_discount(): void
    {
        // The invoice to be settled is raised first, while no credit exists yet: once the collection gate is open,
        // the next generated invoice spends available credit on its own, and that automatic settlement would leave
        // nothing here for an explicit application to prove.
        $document = $this->issued();
        $items = DB::table('commercial_invoice_items')->where('invoice_id', $document->id)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        config(['commercial_billing.phase7.auto_collect' => true]);
        $source = $this->issued();
        $credit = BusinessCredit::query()->findOrFail((int) $this->issuedNote($source, self::UNIT_GROSS, 'provide_credit')->business_credit_id);
        $revenue = $this->balance('subscription_revenue');
        $vat = $this->balance('vat_control');

        self::assertSame(self::UNIT_GROSS, app(BusinessCreditService::class)->available(self::BUSINESS));

        $application = app(BusinessCreditService::class)->apply($credit, $document, self::UNIT_GROSS, $this->approver(), 'Loyalty credit');

        // The receivable and the credit balance move; earnings and VAT do not, because nothing was re-priced.
        self::assertSame($revenue, $this->balance('subscription_revenue'));
        self::assertSame($vat, $this->balance('vat_control'));
        self::assertSame(0, $this->balance('customer_credit'), 'the credit is spent, so it is no longer available');
        self::assertSame(0, $this->balance('cash'), 'spending credit is not a payment Stripe took');
        self::assertSame(25920, $this->balance('receivable'), 'two invoices of 13920 less the 1920 settled');
        self::assertSame(12000, app(PaymentLedgerService::class)->receivable((int) $document->id));

        $document->refresh();
        self::assertSame(self::UNIT_GROSS, (int) $document->credit_applied_minor);
        self::assertSame(12000, (int) $document->remaining_minor);
        self::assertSame(self::TOTAL, (int) $document->total_minor, 'credit cannot change the price of an invoice');
        self::assertSame($items, DB::table('commercial_invoice_items')->where('invoice_id', $document->id)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all());

        $rows = DB::table('commercial_financial_ledger')->where('entry_group', 'credit-application:' . $application->id)->orderBy('id')->get()->all();
        self::assertSame(['receivable', 'customer_credit'], array_column($rows, 'account'));
        self::assertSame([-1, -1], array_map('intval', array_column($rows, 'sign')));
        self::assertSame('applied', $application->status);
        self::assertSame(52, (int) $application->requested_by);
        self::assertSame('Loyalty credit', $application->note);
        self::assertNotNull($application->applied_at);
    }

    public function test_credit_cannot_be_spent_twice_or_beyond_what_the_ledger_holds(): void
    {
        $document = $this->issued();
        config(['commercial_billing.phase7.auto_collect' => true]);
        $source = $this->issued();
        $credit = BusinessCredit::query()->findOrFail((int) $this->issuedNote($source, self::UNIT_GROSS, 'provide_credit')->business_credit_id);
        $credits = app(BusinessCreditService::class);

        try {
            $credits->apply($credit, $document, 5000, $this->approver());
            self::fail('More credit than the ledger holds must be refused.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('Only 1920 minor units of credit are available', $exception->getMessage());
        }

        self::assertSame(0, DB::table('commercial_credit_applications')->count(), 'a refusal must not leave a request behind');
        $application = $credits->apply($credit, $document, self::UNIT_GROSS, $this->approver());
        $posted = DB::table('commercial_financial_ledger')->count();

        // The same request arriving again lands on the same row and posts nothing new. The ledger keeps exactly two
        // credit legs - the grant that minted the balance and this spend - however often the button is pressed.
        self::assertSame((int) $application->id, (int) $credits->apply($credit, $document, self::UNIT_GROSS, $this->approver())->id);
        self::assertSame($posted, DB::table('commercial_financial_ledger')->count(), 'a replay may not add a movement');
        self::assertSame(2, DB::table('commercial_financial_ledger')->where('document_type', 'business_credit')->count());
        self::assertSame(1, DB::table('commercial_credit_applications')->count());

        try {
            $credits->apply($credit->refresh(), $document, 1, $this->approver(), 'Leftover');
            self::fail('Spent credit cannot be spent again.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('Only 0 minor units of credit are available', $exception->getMessage());
        }

        self::assertSame(12000, app(PaymentLedgerService::class)->receivable((int) $document->id));
    }

    public function test_credit_that_belongs_to_another_business_can_never_settle_this_invoice(): void
    {
        config(['commercial_billing.phase7.auto_collect' => true]);
        $document = $this->issued();
        $foreign = BusinessCredit::create([
            'business_id' => 999, 'source_type' => 'credit_note', 'currency' => 'GBP',
            'original_amount_minor' => self::UNIT_GROSS, 'status' => 'available', 'issued_at' => now(),
        ]);

        try {
            app(BusinessCreditService::class)->apply($foreign, $document, 1000, $this->approver());
            self::fail('Another business credit must be refused.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('belongs to another business', $exception->getMessage());
        }

        self::assertSame(0, DB::table('commercial_credit_applications')->count());
        self::assertSame(self::TOTAL, app(PaymentLedgerService::class)->receivable((int) $document->id));
    }

    public function test_spending_credit_requires_the_collection_approval(): void
    {
        $source = $this->issued();
        $credit = BusinessCredit::query()->findOrFail((int) $this->issuedNote($source, self::UNIT_GROSS, 'provide_credit')->business_credit_id);
        $document = $this->issued();
        $writes = count($this->stripe->writes);

        try {
            app(BusinessCreditService::class)->apply($credit, $document, self::UNIT_GROSS, $this->approver());
            self::fail('A closed auto-collect gate must stop credit being spent.');
        } catch (HttpException $exception) {
            self::assertSame(503, $exception->getStatusCode());
            self::assertStringContainsString('COMMERCIAL_P7_AUTO_COLLECT', $exception->getMessage());
        }

        self::assertSame(0, DB::table('commercial_credit_applications')->count());
        self::assertSame(self::UNIT_GROSS, app(BusinessCreditService::class)->available(self::BUSINESS), 'a refusal must not consume the balance');
        self::assertSame($writes, count($this->stripe->writes));
    }

    public function test_reconciling_credit_reports_a_difference_and_never_corrects_the_balance(): void
    {
        $source = $this->issued();
        $this->issuedNote($source, self::UNIT_GROSS, 'provide_credit');
        $credits = app(BusinessCreditService::class);

        // Both systems agree, because granting the credit wrote Stripe's balance transaction as well.
        self::assertSame('agrees', $credits->reconcile($this->stripe, self::BUSINESS)['action']);

        // Stripe now holds nothing while our ledger still says the customer is owed 1920: the difference is a
        // finding for a human, never an automatic top-up in either direction.
        $this->stripe->objectStore['customer']['cus_alpha']['balance'] = 0;
        $report = $credits->reconcile($this->stripe, self::BUSINESS);

        self::assertSame('reported_difference', $report['action']);
        self::assertSame(self::UNIT_GROSS, $report['local_minor']);
        self::assertSame(0, $report['stripe_minor']);

        $finding = DB::table('commercial_reconciliation_findings')->where('type', 'credit')->first();
        self::assertNotNull($finding, 'the difference must be recorded somewhere a human will look');
        self::assertSame('critical', $finding->severity, 'owing less than we claim would hand the customer nothing');
        self::assertSame('customer_credit_balance', $finding->field);
        self::assertSame('open', $finding->status);
        self::assertSame(self::UNIT_GROSS, $credits->available(self::BUSINESS), 'reporting a difference must not change the ledger');

        // And a business with no Stripe customer cannot be reconciled at all: the answer is no opinion, not a guess.
        $missing = $credits->reconcile($this->stripe, 999);
        self::assertFalse($missing['handled']);
        self::assertSame('no_customer', $missing['action']);
        self::assertSame(0, $missing['local_minor']);
    }
}
