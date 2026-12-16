<?php

namespace Tests\Feature;

use App\Models\Commercial\BusinessInvoice;
use App\Models\Commercial\BusinessSubscription;
use App\Models\Commercial\DebitNote;
use App\Models\Commercial\InvoiceItem;
use App\Models\Commercial\PaymentTransaction;
use App\Services\Commercial\AdjustmentActor;
use App\Services\Commercial\DebitNoteService;
use App\Services\Commercial\FinancialAdjustmentService;
use App\Services\Commercial\FinancialLedgerService;
use App\Services\Commercial\FinancialSettings;
use App\Services\Commercial\InvoiceCalculationService;
use App\Services\Commercial\InvoiceFinalizationService;
use App\Services\Commercial\InvoiceGenerationService;
use App\Services\Commercial\PaymentLedgerService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\FakeStripeClient;
use Tests\Support\Phase7Schema;
use Tests\TestCase;

/**
 * Charging a customer for something an issued invoice missed.
 *
 * A debit note is dangerous in the opposite way to a credit note: nothing stops an eager operator raising a second
 * one for the same undercharge, or raising one that the billing engine also sweeps into the consolidated invoice,
 * and the customer then pays the correction twice. The tests therefore follow the charge all the way to the invoice
 * that presents it and count it there, because the ledger and the stored lines - not the document's own status -
 * are what prove the money was asked for once.
 */
class Phase7DebitNoteTest extends TestCase
{
    private const BUSINESS = 712;
    private const PERIOD_START = '2026-12-14 00:00:00';
    private const NEXT_START = '2027-01-14 00:00:00';
    private const AFTER_START = '2027-02-14 00:00:00';

    /** The invoice the fixtures produce: net 11600, VAT 2320, total 13920. */
    private const INVOICE_TOTAL = 13920;

    /** A 1500 correction on a line billed at 20% VAT: net 1500, VAT 300, total 1800. */
    private const DEBIT_NET = 1500;

    private const DEBIT_TOTAL = 1800;

    private FakeStripeClient $stripe;

    private array $memo = [];

    protected function setUp(): void
    {
        parent::setUp();
        Phase7Schema::migrate(withDiscounts: true);
        $this->stripe = new FakeStripeClient();
        $this->memo = [];

        config([
            'commercial_billing.merchant_name' => 'Motonos Ltd',
            'commercial_billing.mode' => 'test',
            'commercial_billing.phase7.invoice_ledger' => true,
            'commercial_billing.phase7.tax_enabled' => true,
            'commercial_billing.phase7.documents' => true,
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
        return $this->memo['sub'] ??= BusinessSubscription::create([
            'business_id' => self::BUSINESS, 'plan_id' => 1, 'price_id' => 1, 'product_area' => 'motonos',
            'access_status' => 'active', 'starts_at' => '2026-01-14 00:00:00', 'currency' => 'GBP',
            'base_price_snapshot' => 10000, 'included_trade_units' => 1, 'billing_anchor_at' => '2026-12-14 09:00:00',
            'stripe_customer_id' => 'cus_alpha', 'stripe_subscription_id' => 'sub_alpha',
            'stripe_price_id' => 'price_connected_12m', 'current_period_start' => self::PERIOD_START,
            'current_period_end' => '2027-01-14 00:00:00', 'activated_at' => '2026-01-14 00:00:00',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** The presented invoice every test starts from. */
    private function issued(): BusinessInvoice
    {
        return $this->memo['invoice'] ??= app(InvoiceFinalizationService::class)
            ->finalize(app(InvoiceGenerationService::class)->forSubscription(
                $this->subscription(), $this->stripe, null, CarbonImmutable::parse(self::PERIOD_START, 'UTC')
            )['document'], $this->stripe)['document'];
    }

    /**
     * The following cycle's invoice, which is the document that collects an outstanding debit note.
     *
     * The subscription's stored period moves first, exactly as the renewal projection moves it in production:
     * billingPeriod() honours the period already on the subscription, so asking for the next cycle without that
     * step would just hand back the invoice that has already been presented.
     */
    private function nextInvoice(): BusinessInvoice
    {
        if (!isset($this->memo['next'])) {
            $this->subscription()->forceFill([
                'current_period_start' => self::NEXT_START,
                'current_period_end' => self::AFTER_START,
            ])->save();

            $this->memo['next'] = app(InvoiceFinalizationService::class)->finalize(app(InvoiceGenerationService::class)->forSubscription(
                $this->subscription(), $this->stripe, null, CarbonImmutable::parse(self::NEXT_START, 'UTC')
            )['document'], $this->stripe)['document'];
        }

        return $this->memo['next'];
    }

    /** @return array<int, InvoiceItem> the stored lines of an invoice, in billing order */
    private function items(int $invoiceId): array
    {
        return InvoiceItem::query()->where('invoice_id', $invoiceId)->orderBy('id')->get()->all();
    }

    /** Somebody who may queue a charge, and may not sign it off. */
    private function raiser(): AdjustmentActor
    {
        return AdjustmentActor::of(44, ['Debit Notes', FinancialAdjustmentService::REQUEST]);
    }

    /** A second account holding the approval permission, so separation of duties can be shown at all. */
    private function approver(): AdjustmentActor
    {
        return AdjustmentActor::of(45, ['Debit Notes', FinancialAdjustmentService::REQUEST, FinancialAdjustmentService::APPROVE]);
    }

    /**
     * Raise a debit note and walk it to `approved`, the only state it may be issued from.
     *
     * @param array<string, mixed> $options
     */
    private function approved(?BusinessInvoice $document, int $amount, array $options = []): DebitNote
    {
        $debts = app(DebitNoteService::class);
        $note = $debts->raise($document, $amount, $this->raiser(), $options + ['reason' => 'adjustment']);
        $debts->submit($note, $this->raiser(), 'Correction for business ' . self::BUSINESS);
        app(FinancialAdjustmentService::class)->approve('debit_note', (int) $note->id, $this->approver());

        return $note->refresh();
    }

    private function balance(string $account): int
    {
        return app(FinancialLedgerService::class)->balance(self::BUSINESS, $account);
    }

    /** @return array<int, object> every ledger row this document type has ever written */
    private function debitEntries(): array
    {
        return DB::table('commercial_financial_ledger')->where('document_type', 'debit_note')->get()->all();
    }

    /** Pay an invoice in full through the same lane the webhook uses, so the ledger really is settled. */
    private function pay(BusinessInvoice $document, string $chargeId): void
    {
        $payment = PaymentTransaction::create([
            'transaction_type' => 'payment', 'business_id' => self::BUSINESS, 'invoice_id' => (int) $document->id,
            'business_subscription_id' => (int) $document->business_subscription_id,
            'stripe_payment_intent_id' => 'pi_' . $chargeId, 'stripe_charge_id' => $chargeId,
            'amount_minor' => (int) $document->total_minor, 'currency' => 'GBP', 'status' => 'succeeded',
            'processed_at' => now(), 'idempotency_key' => 'p7-payment-' . $chargeId,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        app(PaymentLedgerService::class)->recordCollection($document, (int) $document->total_minor, $chargeId, (int) $payment->id);
        $document->forceFill(['paid_minor' => (int) $document->total_minor, 'remaining_minor' => 0, 'status' => 'paid'])->save();
    }

    // ---------------------------------------------------------------- the promise, not the movement

    public function test_a_debit_note_is_a_document_that_moves_no_money_until_an_invoice_carries_it(): void
    {
        $document = $this->issued();
        [$base] = $this->items((int) $document->id);
        $debts = app(DebitNoteService::class);

        $before = count($this->stripe->writes);
        $note = $this->approved($document, self::DEBIT_NET, [
            'invoice_item_id' => (int) $base->id,
            'description' => 'Undercharged VAT on invoice ' . $document->number,
        ]);
        $result = $debts->issue($note);
        $note->refresh();

        self::assertSame('issued', $note->status);
        self::assertSame(self::DEBIT_NET, (int) $note->net_minor);
        self::assertSame(300, (int) $note->tax_minor);
        self::assertSame(self::DEBIT_TOTAL, (int) $note->total_minor);
        self::assertMatchesRegularExpression('/^DN-\d{4}-\d{6}$/', (string) $note->number);
        self::assertSame(0, $result['ledger'], 'a charge that has not been presented cannot also be earned');

        // Nothing moved: the invoice that has not been raised yet is the document that will bill this money.
        self::assertSame([], $this->debitEntries());
        self::assertSame(11600, $this->balance('subscription_revenue'));
        self::assertSame(2320, $this->balance('vat_control'));
        self::assertSame(self::INVOICE_TOTAL, $this->balance('receivable'));
        self::assertSame($before, count($this->stripe->writes), 'Stripe has no debit note object to be told about');
        self::assertSame(self::DEBIT_TOTAL, $debts->outstanding(self::BUSINESS));
    }

    public function test_the_charge_appears_on_the_next_invoice_once_and_never_twice(): void
    {
        $document = $this->issued();
        [$base] = $this->items((int) $document->id);
        $note = $this->approved($document, self::DEBIT_NET, ['invoice_item_id' => (int) $base->id]);
        app(DebitNoteService::class)->issue($note);

        $next = $this->nextInvoice();
        $note->refresh();

        $lines = InvoiceItem::query()->where('source_type', 'debit_note')->get();
        self::assertCount(1, $lines, 'one debit note is one line, however often the period is recomputed');
        self::assertSame((int) $note->id, (int) $lines[0]->source_id);
        self::assertSame(self::DEBIT_NET, (int) $lines[0]->net_amount);
        self::assertSame(300, (int) $lines[0]->tax_amount);

        // The collecting invoice really carries the charge, and the debit is bound to exactly that document.
        self::assertSame(13100, (int) $next->net_minor);
        self::assertSame(2620, (int) $next->tax_minor);
        self::assertSame(15720, (int) $next->total_minor);
        self::assertSame('collecting', $note->status);
        self::assertSame((int) $next->id, (int) $note->collection_invoice_id);
        self::assertSame(0, app(DebitNoteService::class)->outstanding(self::BUSINESS), 'it is on an invoice now, not waiting for one');

        // A later cycle cannot see it any more, which is the "never both" half of the collection decision.
        $third = app(InvoiceCalculationService::class)->calculate(
            $this->subscription(),
            CarbonImmutable::parse(self::AFTER_START, 'UTC'),
            CarbonImmutable::parse('2027-03-14 00:00:00', 'UTC'),
            true
        );
        self::assertSame([], array_values(array_filter($third->lines, fn (array $line) => ($line['source_type'] ?? null) === 'debit_note')));
        self::assertSame([], $this->debitEntries(), 'the invoice carries the charge; the debit note itself never posts twice');
    }

    public function test_a_debit_note_is_only_collected_when_the_ledger_says_the_invoice_is_paid(): void
    {
        $document = $this->issued();
        [$base] = $this->items((int) $document->id);
        $debts = app(DebitNoteService::class);
        $note = $this->approved($document, self::DEBIT_NET, ['invoice_item_id' => (int) $base->id]);
        $debts->issue($note);
        $next = $this->nextInvoice();

        // Claimed but still owed: the invoice exists, the money does not.
        self::assertSame(0, $debts->collect($next), 'an unpaid invoice has collected nothing');
        self::assertSame('collecting', $note->refresh()->status);
        self::assertNull($note->collected_at);

        $this->pay($next, 'ch_beta');
        self::assertSame(1, $debts->collect($next));
        $note->refresh();

        self::assertSame('collected', $note->status);
        self::assertNotNull($note->collected_at);
        self::assertSame(15720, $this->balance('cash'));
        self::assertSame(13920, $this->balance('receivable'), 'the first invoice is still owed, so the account is not settled');
        self::assertContains('collected', array_column(app(FinancialAdjustmentService::class)->history('debit_note', (int) $note->id), 'to'));

        // A replayed webhook closes nothing twice.
        self::assertSame(0, $debts->collect($next));
        self::assertSame('collected', $note->refresh()->status);
    }

    public function test_an_invoice_that_never_happened_hands_its_debit_note_back(): void
    {
        $document = $this->issued();
        [$base] = $this->items((int) $document->id);
        $debts = app(DebitNoteService::class);
        $note = $this->approved($document, self::DEBIT_NET, ['invoice_item_id' => (int) $base->id]);
        $debts->issue($note);
        $next = $this->nextInvoice();
        self::assertSame('collecting', $note->refresh()->status);

        $released = $debts->release($next, $this->approver(), 'Collection invoice was voided');
        $note->refresh();

        self::assertSame(1, $released);
        self::assertSame('issued', $note->status, 'the charge was never presented, so it goes back to the lane');
        self::assertNull($note->collection_invoice_id);
        self::assertSame(self::DEBIT_TOTAL, $debts->outstanding(self::BUSINESS));
        self::assertSame([], $this->debitEntries(), 'releasing a claim reverses nothing because it posted nothing');
    }

    public function test_a_debit_note_already_billed_is_corrected_with_a_credit_note_not_a_void(): void
    {
        $document = $this->issued();
        [$base] = $this->items((int) $document->id);
        $debts = app(DebitNoteService::class);
        $note = $this->approved($document, self::DEBIT_NET, ['invoice_item_id' => (int) $base->id]);
        $debts->issue($note);
        $next = $this->nextInvoice();

        try {
            $debts->void($note->refresh(), $this->approver(), 'Operator changed their mind');
            self::fail('A charge the customer has been billed for cannot be quietly withdrawn.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('credit note', $exception->getMessage());
            self::assertStringContainsString('already been billed', $exception->getMessage());
        }

        self::assertSame('collecting', $note->refresh()->status);
        self::assertNull($note->voided_at);

        // Once it has actually been paid the same refusal holds, and for the same reason.
        $this->pay($next, 'ch_beta');
        $debts->collect($next);

        try {
            $debts->void($note->refresh(), $this->approver(), 'Too late');
            self::fail('A collected charge is never erased.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('credit note', $exception->getMessage());
        }

        self::assertSame('collected', $note->refresh()->status);
    }

    public function test_a_void_of_an_unbilled_debit_note_leaves_nothing_to_reverse(): void
    {
        $document = $this->issued();
        [$base] = $this->items((int) $document->id);
        $debts = app(DebitNoteService::class);
        $note = $this->approved($document, self::DEBIT_NET, ['invoice_item_id' => (int) $base->id]);
        $debts->issue($note);

        $voided = $debts->void($note->refresh(), $this->approver(), 'Raised against the wrong invoice');

        self::assertSame('void', $voided->status);
        self::assertNotNull($voided->voided_at);
        self::assertSame([], $this->debitEntries());
        self::assertSame(11600, $this->balance('subscription_revenue'));
        self::assertSame(0, $debts->outstanding(self::BUSINESS));
        self::assertNotNull($voided->number, 'the number stays spent so the gap in the sequence is evidence');
    }

    // ---------------------------------------------------------------- VAT and the arithmetic

    public function test_a_debit_note_inherits_the_vat_of_the_line_it_corrects_not_todays_rate(): void
    {
        $document = $this->issued();
        [$base] = $this->items((int) $document->id);
        $debts = app(DebitNoteService::class);

        $note = $this->approved($document, self::DEBIT_NET, ['invoice_item_id' => (int) $base->id]);
        self::assertSame(2000, (int) $note->tax_rate_bps);
        self::assertSame('standard', $note->tax_classification);
        self::assertSame(300, (int) $note->tax_minor);

        // The rate moves while the note sits in the queue. A charge for a period must not be repriced by it.
        DB::table('commercial_tax_rates')->insert([
            'name' => 'Standard 25%', 'jurisdiction' => 'GB', 'classification' => 'standard', 'rate_bps' => 2500,
            'inclusive' => 0, 'effective_from' => '2026-12-01 00:00:00', 'effective_until' => null,
            'status' => 'active', 'policy_version' => 'fin27', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $result = $debts->issue($note);
        $note->refresh();

        self::assertSame(2000, (int) $note->tax_rate_bps);
        self::assertSame(300, (int) $note->tax_minor);
        self::assertSame(self::DEBIT_TOTAL, (int) $note->total_minor);
        self::assertSame(0, $result['ledger']);
        $snapshot = (array) $note->tax_snapshot;
        self::assertSame('source_invoice_line', $snapshot['tax_source']);
        self::assertSame(self::DEBIT_NET, (int) $snapshot['listed_minor']);
    }

    public function test_an_unapproved_vat_treatment_is_queued_rather_than_guessed(): void
    {
        config(['commercial_billing.phase7.tax_enabled' => false]);
        $debts = app(DebitNoteService::class);

        // No source line to inherit from, so the engine's own refusal decides: zero VAT, flagged, not silent.
        $note = $debts->raise(null, 5000, $this->raiser(), ['reason' => 'adjustment', 'business_id' => self::BUSINESS, 'description' => 'Unbilled usage']);
        $note->refresh();

        self::assertSame('draft', $note->status);
        self::assertTrue((bool) $note->needs_review);
        self::assertSame(0, (int) $note->tax_minor);
        self::assertSame('outside_scope', $note->tax_classification);
        self::assertSame(5000, (int) $note->total_minor);
        self::assertNotSame('', (string) ((array) $note->tax_snapshot)['reason'] ?? '', 'the refusal has to say why');

        $approved = $this->approved(null, 5000, ['business_id' => self::BUSINESS, 'idempotency_key' => 'p7-test-unapproved-2']);
        self::assertSame('approved', $approved->status);

        try {
            $debts->issue($approved);
            self::fail('A charge whose VAT treatment is unapproved must not become a document.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('needs review', $exception->getMessage());
        }

        self::assertSame('approved', $approved->refresh()->status);
        self::assertNull($approved->fresh()->number, 'a document that was refused has not been issued and burns no number');
        self::assertSame([], $this->debitEntries());
    }

    public function test_a_draft_that_no_longer_adds_up_is_not_issued(): void
    {
        $document = $this->issued();
        [$base] = $this->items((int) $document->id);
        $debts = app(DebitNoteService::class);
        $note = $this->approved($document, self::DEBIT_NET, ['invoice_item_id' => (int) $base->id]);

        // Somebody edited the draft after it was approved.
        DB::table('commercial_debit_notes')->where('id', $note->id)->update(['tax_minor' => 999, 'total_minor' => 2499]);

        try {
            $debts->issue($note->refresh());
            self::fail('An edited draft must be refused rather than issued.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('no longer adds up', $exception->getMessage());
        }

        self::assertSame('approved', $note->refresh()->status);
        self::assertNull($note->number);
        self::assertSame([], $this->debitEntries());
    }

    // ---------------------------------------------------------------- approvals and refusals

    public function test_the_person_who_raised_a_debit_note_cannot_approve_it(): void
    {
        $document = $this->issued();
        [$base] = $this->items((int) $document->id);
        $debts = app(DebitNoteService::class);
        $adjustments = app(FinancialAdjustmentService::class);

        // The raiser even holds the approval permission: the rule is about duties, not about missing grants.
        $both = AdjustmentActor::of(46, ['Debit Notes', FinancialAdjustmentService::REQUEST, FinancialAdjustmentService::APPROVE]);
        $note = $debts->raise($document, self::DEBIT_NET, $both, ['reason' => 'incorrect_charge', 'invoice_item_id' => (int) $base->id]);
        $debts->submit($note, $both);

        try {
            $adjustments->approve('debit_note', (int) $note->id, $both);
            self::fail('Self-approval must be refused on the row, not only in the form.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('cannot be approved by the same account', $exception->getMessage());
        }

        try {
            $adjustments->approve('debit_note', (int) $note->id, AdjustmentActor::system('scheduler'));
            self::fail('An automated actor must not be able to approve.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('may not', $exception->getMessage());
        }

        self::assertSame(46, (int) $note->refresh()->requested_by, 'the raiser is recorded on the document, not inferred later');
        $debts->submit($note, $this->raiser());
        $adjustments->approve('debit_note', (int) $note->id, $this->approver());

        self::assertSame('approved', $note->refresh()->status);
        self::assertSame(['pending_approval', 'approved'], array_column($adjustments->history('debit_note', (int) $note->id), 'to'));
    }

    public function test_an_invented_charge_type_reason_or_lane_is_refused_before_anything_is_written(): void
    {
        $document = $this->issued();
        [$base] = $this->items((int) $document->id);
        $debts = app(DebitNoteService::class);

        try {
            $debts->raise($document, -500, $this->raiser(), ['reason' => 'adjustment', 'invoice_item_id' => (int) $base->id]);
            self::fail('A negative debit would be a credit note wearing the wrong name.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('credit note', $exception->getMessage());
        }

        try {
            $debts->raise($document, 5000, $this->raiser(), ['reason' => 'adjustment', 'charge_type' => 'mystery_charge']);
            self::fail('An unmapped charge type has no revenue account and must be refused.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('no approved revenue account', $exception->getMessage());
        }

        try {
            $debts->raise($document, 5000, $this->raiser(), ['reason' => 'adjustment', 'collection_method' => 'both']);
            self::fail('A debit that could be collected twice is not a collection method.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('next_invoice, standalone', $exception->getMessage());
        }

        try {
            $debts->raise($document, 5000, $this->raiser(), ['reason' => 'i_fancy_it']);
            self::fail('A reason outside the approved list must be refused.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('i_fancy_it', $exception->getMessage());
        }

        self::assertSame(0, DB::table('commercial_debit_notes')->count(), 'a refusal must not leave a draft behind');
        self::assertSame(0, DB::table('commercial_financial_ledger')->where('document_type', 'debit_note')->count());
    }

    public function test_a_line_is_not_corrected_twice_while_a_debit_is_outstanding(): void
    {
        $document = $this->issued();
        [$base] = $this->items((int) $document->id);
        $debts = app(DebitNoteService::class);

        $first = $debts->raise($document, self::DEBIT_NET, $this->raiser(), ['reason' => 'adjustment', 'invoice_item_id' => (int) $base->id]);

        try {
            $debts->raise($document, 900, $this->approver(), ['reason' => 'adjustment', 'invoice_item_id' => (int) $base->id, 'idempotency_key' => 'p7-test-second-debit']);
            self::fail('A second queued correction on the same line would bill the same undercharge twice.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('already carries an outstanding debit note', $exception->getMessage());
        }

        self::assertSame(1, DB::table('commercial_debit_notes')->count());

        // Once the first one is withdrawn the line is free again, which is how a mistake is actually corrected.
        $debts->void($first, $this->approver(), 'Wrong amount; raising a new one');
        $second = $debts->raise($document, 900, $this->raiser(), ['reason' => 'adjustment', 'invoice_item_id' => (int) $base->id, 'idempotency_key' => 'p7-test-second-debit']);

        self::assertSame('cancelled', $first->refresh()->status);
        self::assertSame(900, (int) $second->net_minor);
        self::assertSame(2, DB::table('commercial_debit_notes')->count());
    }

    public function test_a_retried_request_is_one_draft_and_a_replay_issues_once(): void
    {
        $document = $this->issued();
        [$base] = $this->items((int) $document->id);
        $debts = app(DebitNoteService::class);
        $options = ['reason' => 'adjustment', 'invoice_item_id' => (int) $base->id, 'description' => 'Undercharged VAT'];

        $draft = $debts->raise($document, self::DEBIT_NET, $this->raiser(), $options);
        self::assertSame($draft->id, $debts->raise($document, self::DEBIT_NET, $this->raiser(), $options)->id, 'the same request from the same person is one draft');
        self::assertSame(1, DB::table('commercial_debit_notes')->count());
        self::assertSame(0, DB::table('commercial_financial_ledger')->where('document_type', 'debit_note')->count());

        $note = $this->approved($document, self::DEBIT_NET, $options);
        $first = $debts->issue($note);
        $trail = count(app(FinancialAdjustmentService::class)->history('debit_note', (int) $note->id));
        $again = $debts->issue($note->refresh());

        self::assertSame('DN-2026-000001', (string) $again['number']);
        self::assertSame(0, $again['ledger']);
        self::assertSame($first['number'], $again['number']);
        self::assertSame($trail, count(app(FinancialAdjustmentService::class)->history('debit_note', (int) $note->id)), 'a replay must not extend the audit trail');
        self::assertSame(1, DB::table('commercial_debit_notes')->count());
    }

    // ---------------------------------------------------------------- the two lanes, and the gate

    public function test_a_standalone_debit_note_waits_for_a_decision_that_has_not_been_made(): void
    {
        $document = $this->issued();
        [$base] = $this->items((int) $document->id);
        $debts = app(DebitNoteService::class);

        $note = $this->approved($document, 5000, ['collection_method' => 'standalone', 'invoice_item_id' => (int) $base->id]);

        try {
            $debts->issue($note);
            self::fail('Motonos has no approved adjustment-invoice document to collect a standalone debit with.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('standalone invoice', $exception->getMessage());
            self::assertStringContainsString('consolidated invoice', $exception->getMessage());
        }

        // And it is not quietly swept into the other lane either: one document, one collection path, decided up front.
        self::assertSame(0, $debts->outstanding(self::BUSINESS));
        self::assertSame(0, $debts->awaiting(self::BUSINESS)->count());
        self::assertSame('approved', $note->refresh()->status);
        self::assertSame([], $this->debitEntries());
    }

    public function test_no_debit_note_exists_while_the_documents_gate_is_closed(): void
    {
        $document = $this->issued();
        [$base] = $this->items((int) $document->id);
        $debts = app(DebitNoteService::class);
        $writes = count($this->stripe->writes);

        config(['commercial_billing.phase7.documents' => false]);

        try {
            $debts->raise($document, self::DEBIT_NET, $this->raiser(), ['reason' => 'adjustment', 'invoice_item_id' => (int) $base->id]);
            self::fail('A closed documents gate must stop a debit note being raised.');
        } catch (HttpException $exception) {
            self::assertSame(503, $exception->getStatusCode());
            self::assertStringContainsString('COMMERCIAL_P7_DOCUMENTS', $exception->getMessage());
        }

        self::assertSame(0, DB::table('commercial_debit_notes')->count());
        self::assertSame($writes, count($this->stripe->writes));
        self::assertSame(0, DB::table('commercial_financial_ledger')->where('document_type', 'debit_note')->count());
    }

    public function test_a_debit_note_never_rewrites_the_history_it_corrects(): void
    {
        $document = $this->issued();
        [$base, $units] = $this->items((int) $document->id);
        $before = json_encode($this->items((int) $document->id));

        $note = $this->approved($document, self::DEBIT_NET, ['invoice_item_id' => (int) $base->id, 'collection_method' => 'next_invoice']);
        app(DebitNoteService::class)->issue($note);
        $this->nextInvoice();

        self::assertSame($before, json_encode($this->items((int) $document->id)), 'charging more for a line must not edit what it was billed at');
        self::assertSame(self::INVOICE_TOTAL, (int) $document->fresh()->total_minor);
        self::assertSame(2, DB::table('commercial_invoice_items')->where('invoice_id', $document->id)->count());

        // The new line lives on the collecting document, and the original invoice keeps its own frozen figures.
        $debited = InvoiceItem::query()->where('source_type', 'debit_note')->first();
        self::assertSame((int) $this->nextInvoice()->id, (int) $debited->invoice_id);
        self::assertSame('adjustment', $debited->charge_type);
        self::assertSame(2000, (int) $debited->tax_rate_bps);
    }
}
