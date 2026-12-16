<?php

namespace Tests\Feature;

use App\Models\Commercial\BusinessSubscription;
use App\Services\Commercial\FinancialSettings;
use App\Services\Commercial\InvoiceGenerationService;
use App\Services\Commercial\StripeBilling;
use App\Services\Commercial\StripeEventProjectionService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\FakeStripeClient;
use Tests\Support\Phase7Schema;
use Tests\TestCase;

/**
 * The single webhook processor, under replay, tampering and disorder.
 *
 * Stripe sends events more than once, in the wrong order, and about things the platform has already settled, so
 * the behaviour pinned here is the one that keeps money honest: nothing is trusted from the payload (the invoice is
 * re-retrieved, and a body that does not match its signature is refused), an event id is processed once, two
 * deliveries of the same payment still produce one receipt, and a late event cannot rewrite a document that a newer
 * one already settled. Where Stripe and Motonos genuinely disagree, the issued amounts stay frozen and the
 * disagreement becomes a reconciliation finding an accountant has to close.
 */
class Phase7WebhookTest extends TestCase
{
    private const BUSINESS = 501;
    private const SECRET = 'whsec_phase7_test_secret';
    private const PERIOD_START = '2026-12-14 00:00:00';
    private const PERIOD_END = '2027-01-14 00:00:00';
    private const WEBHOOK = '/api/webhooks/stripe';
    private const CONNECT_WEBHOOK = '/api/webhooks/stripe/connect';

    private FakeStripeClient $stripe;

    /** The Phase 7 document under test, and the Stripe invoice id it is bound to. */
    private string $invoiceId = '';

    protected function setUp(): void
    {
        parent::setUp();
        Phase7Schema::migrate(withDiscounts: true);

        config([
            'commercial_billing.merchant_name' => 'Motonos Ltd',
            'commercial_billing.mode' => 'test',
            'commercial_billing.webhook_secret' => self::SECRET,
            'commercial_billing.phase7.invoice_ledger' => true,
            'commercial_billing.phase7.tax_enabled' => true,
            'commercial_billing.phase7.documents' => false,
            'commercial_billing.phase7.settlement_ledger' => false,
            'commercial_billing.phase7.auto_collect' => false,
            'commercial_connect.enabled' => false,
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
        // The projection walks charges->data[0] the way a real Stripe object allows, so the fake has to hand back
        // Stripe models rather than plain records.
        $this->stripe->stripeModels = true;

        $billing = $this->mock(StripeBilling::class);
        $billing->shouldReceive('client')->andReturn($this->stripe);
    }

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
     * A computed document plus the Stripe invoice it was synced to. The document is raised by Motonos, so the
     * Stripe object carries no subscription - which is also what keeps this test on the Phase 7 lanes rather than
     * the pre-Phase-7 subscription sync that other suites cover.
     */
    private function document(): \App\Models\Commercial\BusinessInvoice
    {
        if ($this->invoiceId !== '') {
            return \App\Models\Commercial\BusinessInvoice::query()->where('stripe_invoice_id', $this->invoiceId)->firstOrFail();
        }

        $document = app(InvoiceGenerationService::class)->forSubscription(
            $this->subscription(),
            $this->stripe,
            null,
            CarbonImmutable::parse(self::PERIOD_START, 'UTC')
        )['document'];
        $this->invoiceId = (string) $document->stripe_invoice_id;

        return $document;
    }

    /** Change what Stripe will report when the controller re-retrieves the invoice. */
    private function remote(array $changes): void
    {
        $this->stripe->invoiceStore[$this->invoiceId] = array_merge($this->stripe->invoiceStore[$this->invoiceId], $changes);
    }

    private function markPaid(int $paidMinor, ?int $at = null): void
    {
        $at ??= time();
        $this->remote([
            'status' => 'paid',
            'amount_paid' => $paidMinor,
            'payment_intent' => 'pi_hook_1',
            'charges' => ['data' => [['id' => 'ch_hook_1', 'object' => 'charge', 'amount' => $paidMinor, 'status' => 'succeeded']]],
            'status_transitions' => ['finalized_at' => $at - 60, 'paid_at' => $at, 'voided_at' => null],
            'attempted' => true,
            'attempt_count' => 1,
        ]);
    }

    /** @param array<string, mixed> $object */
    private function payload(string $id, string $type, array $object, array $overrides = []): string
    {
        return json_encode(array_merge([
            'id' => $id,
            'object' => 'event',
            'type' => $type,
            'api_version' => '2024-06-20',
            'livemode' => false,
            // Stripe sends this on every test-mode event, and the library refuses a test event without it.
            'request' => ['id' => 'req_hook_1', 'idempotency_key' => null],
            'created' => time(),
            'data' => ['object' => $object],
        ], $overrides), JSON_THROW_ON_ERROR);
    }

    private function signature(string $body, ?int $time = null, ?string $secret = null): string
    {
        $time ??= time();

        return 't=' . $time . ',v1=' . hash_hmac('sha256', $time . '.' . $body, $secret ?? self::SECRET);
    }

    /** @param array<string, mixed> $overrides */
    private function deliver(string $type, array $object, ?string $eventId = null, array $overrides = [], ?string $secret = null)
    {
        $body = $this->payload($eventId ?? 'evt_' . Str::random(10), $type, $object, $overrides);

        return $this->call('POST', self::WEBHOOK, [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => $this->signature($body, null, $secret),
        ], $body);
    }

    private function invoicePayload(): array
    {
        return ['id' => $this->invoiceId, 'object' => 'invoice'];
    }

    public function test_a_body_that_does_not_match_its_signature_is_refused(): void
    {
        $document = $this->document();
        $body = $this->payload('evt_forged', 'invoice.paid', $this->invoicePayload());

        // Signed correctly, then tampered with on the way in.
        $tampered = str_replace('invoice.paid', 'invoice.created', $body);
        $this->call('POST', self::WEBHOOK, [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => $this->signature($body),
        ], $tampered)->assertStatus(400);

        // Signed with somebody else's secret, and with no header at all.
        $this->deliver('invoice.paid', $this->invoicePayload(), 'evt_wrong_secret', [], 'whsec_not_mine')->assertStatus(400);
        $this->call('POST', self::WEBHOOK, [], [], [], ['CONTENT_TYPE' => 'application/json'], $body)->assertStatus(400);

        self::assertSame(0, DB::table('commercial_stripe_events')->count());
        self::assertSame(0, DB::table('commercial_payment_transactions')->count());
        self::assertSame('draft', $document->fresh()->status, 'a refused event must not move a document');
    }

    public function test_an_event_from_the_wrong_world_is_refused(): void
    {
        $this->document();

        // A live-mode event while the platform is in test mode.
        $this->deliver('invoice.paid', $this->invoicePayload(), 'evt_live', ['livemode' => true])->assertStatus(400);
        // A different API version, whose object shapes are not the ones this code was written against.
        $this->deliver('invoice.paid', $this->invoicePayload(), 'evt_old_version', ['api_version' => '2020-08-27'])->assertStatus(400);
        // No secret configured at all: the endpoint is closed rather than unsigned.
        config(['commercial_billing.webhook_secret' => null]);
        $this->deliver('invoice.paid', $this->invoicePayload(), 'evt_no_secret')->assertStatus(503);

        self::assertSame(0, DB::table('commercial_stripe_events')->count());
        self::assertSame(0, DB::table('commercial_payment_transactions')->count());
    }

    public function test_a_replayed_event_id_is_processed_exactly_once(): void
    {
        $this->document();
        $this->remote([
            'status' => 'open',
            'attempted' => true,
            'attempt_count' => 1,
            'payment_intent' => 'pi_hook_failed',
            'last_finalization_error' => ['message' => 'Your card was declined.'],
        ]);

        $first = $this->deliver('invoice.payment_failed', $this->invoicePayload(), 'evt_retry_once');
        $second = $this->deliver('invoice.payment_failed', $this->invoicePayload(), 'evt_retry_once');

        $first->assertStatus(200);
        $second->assertStatus(200);
        self::assertSame(1, DB::table('commercial_stripe_events')->where('stripe_event_id', 'evt_retry_once')->count());
        self::assertSame(1, DB::table('commercial_payment_transactions')->count(), 'a replayed failure may not add a second attempt row');
        self::assertSame('payment_failed', DB::table('commercial_subscription_invoices')->where('stripe_invoice_id', $this->invoiceId)->value('payment_state'));
        self::assertSame(1, DB::table('commercial_notification_log')->count(), 'a replayed webhook must not email twice');

        // The next genuine attempt is a different event and a different row, because the key carries the attempt.
        $this->remote(['attempt_count' => 2]);
        $this->deliver('invoice.payment_failed', $this->invoicePayload(), 'evt_retry_two')->assertStatus(200);
        self::assertSame(
            ['p7-payment-failed-' . $this->invoiceId . '-1', 'p7-payment-failed-' . $this->invoiceId . '-2'],
            DB::table('commercial_payment_transactions')->orderBy('id')->pluck('idempotency_key')->all()
        );
    }

    public function test_two_deliveries_of_the_same_payment_still_produce_one_receipt(): void
    {
        $this->document();
        $this->markPaid(13920);

        $this->deliver('invoice.paid', $this->invoicePayload(), 'evt_paid_once')->assertStatus(200);
        // Stripe retries the delivery under a fresh event id; the money is the same money.
        $this->deliver('invoice.paid', $this->invoicePayload(), 'evt_paid_again')->assertStatus(200);

        self::assertSame(2, DB::table('commercial_stripe_events')->count());
        self::assertSame(
            1,
            DB::table('commercial_payment_transactions')->where('transaction_type', 'payment')->count(),
            'the unique Stripe reference is what stops a second receipt, not the event id'
        );
        self::assertSame(
            'p7-payment-ch_hook_1',
            DB::table('commercial_payment_transactions')->value('idempotency_key')
        );
        self::assertSame(13920, (int) DB::table('commercial_payment_transactions')->value('amount_minor'));
        self::assertSame('ch_hook_1', DB::table('commercial_payment_transactions')->value('stripe_charge_id'));
        self::assertSame(1, DB::table('commercial_notification_log')->where('event', 'invoice.paid')->count());

        $settled = DB::table('commercial_subscription_invoices')->where('stripe_invoice_id', $this->invoiceId)->first();
        self::assertSame('paid', $settled->status);
        self::assertSame(0, (int) $settled->remaining_minor);
        self::assertSame('payment_pending', $settled->payment_state, 'a settled document keeps its lane rather than inventing a fifth state');
    }

    public function test_an_event_that_arrives_after_a_newer_one_cannot_rewrite_the_document(): void
    {
        $document = $this->document();
        $this->markPaid(13920, strtotime('2027-01-14 12:00:00'));
        $this->deliver('invoice.paid', $this->invoicePayload(), 'evt_newer')->assertStatus(200);
        $settled = $document->fresh();

        // Stripe now delivers an event describing the state the invoice was in before it was paid.
        $this->remote([
            'created' => strtotime('2027-01-14 11:00:00'),
            'status' => 'open',
            'amount_paid' => 0,
            'attempted' => true,
            'attempt_count' => 1,
            'payment_intent' => 'pi_hook_1',
            'status_transitions' => ['finalized_at' => strtotime('2027-01-14 10:00:00'), 'paid_at' => null, 'voided_at' => null],
        ]);

        $stale = app(StripeEventProjectionService::class)->projectInvoice(
            $this->stripe->retrieveInvoice($this->invoiceId),
            null,
            'invoice.payment_failed'
        );
        $this->deliver('invoice.payment_failed', $this->invoicePayload(), 'evt_older')->assertStatus(200);

        self::assertSame('stale_event_ignored', $stale['action']);
        $after = $document->fresh();
        self::assertSame('paid', $after->status, 'a late event must not un-pay a settled document');
        self::assertSame(13920, (int) $after->paid_minor);
        self::assertSame('payment_pending', $after->payment_state);
        self::assertSame((string) $settled->stripe_updated_at, (string) $after->stripe_updated_at);
        self::assertSame(
            1,
            DB::table('commercial_payment_transactions')->where('transaction_type', 'payment')->count(),
            'the ignored event may not record a payment attempt that already happened'
        );
        self::assertSame(0, DB::table('commercial_payment_transactions')->where('status', 'failed')->count());
    }

    public function test_a_stripe_side_change_to_a_computed_document_becomes_a_finding_not_an_overwrite(): void
    {
        $document = $this->document();
        // Someone adds a charge in the Stripe dashboard after Motonos issued its figures.
        $this->stripe->addLine($this->invoiceId, ['amount' => 500, 'description' => 'Added in the dashboard']);
        $this->remote(['status' => 'open', 'status_transitions' => ['finalized_at' => time(), 'paid_at' => null, 'voided_at' => null]]);

        $this->deliver('invoice.finalized', $this->invoicePayload(), 'evt_dashboard_change')->assertStatus(200);
        $after = $document->fresh();

        // The amounts the customer was invoiced for stay exactly as issued; the PDF and the ledger are built on them.
        self::assertSame(11600, (int) $after->net_minor);
        self::assertSame(2320, (int) $after->tax_minor);
        self::assertSame(13920, (int) $after->total_minor);
        self::assertSame('open', $after->status, 'the settlement facts Stripe owns are still copied across');
        self::assertTrue((bool) $after->needs_review);

        $findings = DB::table('commercial_reconciliation_findings')->where('type', 'amount')->orderBy('id')->get();
        // The dashboard line is untaxed, so it moves the money Stripe shows both before and after VAT. The issued
        // net and tax stay exactly as computed either way, which is why only the two Stripe-side views are reported.
        self::assertSame(['subtotal_minor', 'total_minor'], $findings->pluck('field')->all());
        self::assertSame('13920', $findings[0]->local_value);
        self::assertSame('14420', $findings[0]->stripe_value);
        self::assertSame('13920', $findings[1]->local_value);
        self::assertSame('14420', $findings[1]->stripe_value);
        self::assertSame('invoice', $findings[0]->document_type);
        self::assertSame((int) $document->id, (int) $findings[0]->document_id);

        // Identical open findings are not written again by a redelivery, so the count cannot grow.
        $this->deliver('invoice.finalized', $this->invoicePayload(), 'evt_dashboard_change_two')->assertStatus(200);
        self::assertSame(count($findings), DB::table('commercial_reconciliation_findings')->where('type', 'amount')->count());
    }

    public function test_a_refund_is_recorded_once_and_only_against_a_payment_motonos_holds(): void
    {
        $document = $this->document();
        $this->markPaid(13920);
        $this->deliver('invoice.paid', $this->invoicePayload(), 'evt_paid')->assertStatus(200);

        $this->stripe->seedObject('refund', [
            'id' => 're_hook_partial', 'payment_intent' => 'pi_hook_1', 'charge' => 'ch_hook_1',
            'amount' => 1200, 'currency' => 'gbp', 'status' => 'succeeded', 'reason' => 'duplicate',
            'created' => time(),
        ]);
        $this->deliver('refund.created', ['id' => 're_hook_partial', 'object' => 'refund'], 'evt_refund')->assertStatus(200);
        // Stripe re-sends the refund under another event id.
        $this->deliver('refund.updated', ['id' => 're_hook_partial', 'object' => 'refund'], 'evt_refund_again')->assertStatus(200);

        $refunds = DB::table('commercial_payment_transactions')->where('transaction_type', 'refund')->get();
        self::assertCount(1, $refunds, 'a refund is one movement of money, however many times Stripe reports it');
        self::assertSame(1200, (int) $refunds[0]->amount_minor);
        self::assertSame((int) $document->id, (int) $refunds[0]->invoice_id, 'the refund is tied to the document that was paid');
        self::assertSame('p7-refund-re_hook_partial', $refunds[0]->idempotency_key);
        self::assertSame(1, DB::table('commercial_notification_log')->where('event', 'refund.refunded')->count());

        // A refund against a payment Motonos never recorded is reported, not attached to a guess.
        $this->stripe->seedObject('refund', [
            'id' => 're_hook_unknown', 'payment_intent' => 'pi_not_ours', 'charge' => 'ch_not_ours',
            'amount' => 5000, 'currency' => 'gbp', 'status' => 'succeeded', 'created' => time(),
        ]);
        $this->deliver('refund.created', ['id' => 're_hook_unknown', 'object' => 'refund'], 'evt_refund_unknown')->assertStatus(200);

        self::assertSame(0, DB::table('commercial_payment_transactions')->where('stripe_refund_id', 're_hook_unknown')->count());
        $finding = DB::table('commercial_reconciliation_findings')->where('stripe_reference', 're_hook_unknown')->first();
        self::assertNotNull($finding);
        self::assertSame('missing_local', $finding->type);
        self::assertSame('refund', $finding->document_type);
        self::assertSame('5000', $finding->stripe_value);
    }

    public function test_a_dispute_and_a_dashboard_credit_note_are_reported_rather_than_applied(): void
    {
        $document = $this->document();

        $this->deliver('charge.dispute.created', [
            'id' => 'du_hook_1', 'object' => 'dispute', 'charge' => 'ch_hook_1', 'amount' => 13920,
            'status' => 'warning_needs_response', 'reason' => 'credit_not_processed', 'created' => time(),
        ], 'evt_dispute')->assertStatus(200);

        $dispute = DB::table('commercial_reconciliation_findings')->where('stripe_reference', 'du_hook_1')->first();
        self::assertNotNull($dispute);
        self::assertSame('status', $dispute->type);
        self::assertSame('critical', $dispute->severity);
        self::assertStringContainsString('credit_not_processed', (string) $dispute->detail);
        self::assertSame(0, DB::table('commercial_payment_transactions')->count(), 'a dispute moves nothing by itself');
        self::assertSame((string) $document->total_minor, (string) DB::table('commercial_subscription_invoices')->where('id', $document->id)->value('total_minor'));

        // While the documents gate is closed a credit note event is not even projected.
        $this->stripe->seedObject('credit_note', [
            'id' => 'cn_hook_dashboard', 'invoice' => $this->invoiceId, 'amount_subtotal' => 1000, 'amount_tax' => 200,
            'amount_total' => 1200, 'status' => 'issued', 'metadata' => ['business_id' => (string) self::BUSINESS], 'created' => time(),
        ]);
        $this->deliver('credit_note.created', ['id' => 'cn_hook_dashboard', 'object' => 'credit_note'], 'evt_cn_closed')->assertStatus(200);
        self::assertSame(0, DB::table('commercial_credit_notes')->count());
        self::assertSame(0, DB::table('commercial_reconciliation_findings')->where('stripe_reference', 'cn_hook_dashboard')->count());

        config(['commercial_billing.phase7.documents' => true]);
        $this->deliver('credit_note.created', ['id' => 'cn_hook_dashboard', 'object' => 'credit_note'], 'evt_cn_open')->assertStatus(200);

        // A note raised only in the Stripe dashboard has no approval trail, so it is reported, never adopted.
        self::assertSame(0, DB::table('commercial_credit_notes')->count());
        $finding = DB::table('commercial_reconciliation_findings')->where('stripe_reference', 'cn_hook_dashboard')->first();
        self::assertNotNull($finding);
        self::assertSame('missing_local', $finding->type);
        self::assertSame('credit_note', $finding->document_type);
    }

    public function test_a_credit_note_voided_in_stripe_stays_void_in_motonos(): void
    {
        config(['commercial_billing.phase7.documents' => true]);
        $document = $this->document();
        $noteId = (int) DB::table('commercial_credit_notes')->insertGetId([
            'number' => 'CN-2027-000001', 'stripe_credit_note_id' => 'cn_hook_local', 'business_id' => self::BUSINESS,
            'invoice_id' => (int) $document->id, 'reason' => 'duplicate', 'currency' => 'GBP',
            'net_minor' => 1000, 'tax_minor' => 200, 'total_minor' => 1200, 'status' => 'issued',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->stripe->seedObject('credit_note', [
            'id' => 'cn_hook_local', 'invoice' => $this->invoiceId, 'amount_subtotal' => 1000, 'amount_tax' => 200,
            'amount_total' => 1200, 'status' => 'void', 'created' => time() - 60,
        ]);

        $this->deliver('credit_note.updated', ['id' => 'cn_hook_local', 'object' => 'credit_note'], 'evt_cn_void')->assertStatus(200);

        $note = DB::table('commercial_credit_notes')->where('id', $noteId)->first();
        self::assertSame('void', $note->status);
        self::assertNotNull($note->voided_at);
        self::assertTrue((bool) $note->needs_review);
        self::assertSame(1, DB::table('commercial_notification_log')->where('event', 'credit_note.voided')->count());

        // Stripe cannot un-void a document Motonos has already voided.
        $this->stripe->seedObject('credit_note', [
            'id' => 'cn_hook_local', 'invoice' => $this->invoiceId, 'amount_subtotal' => 1000, 'amount_tax' => 200,
            'amount_total' => 1200, 'status' => 'issued', 'created' => time() + 60,
        ]);
        $this->deliver('credit_note.updated', ['id' => 'cn_hook_local', 'object' => 'credit_note'], 'evt_cn_unvoid')->assertStatus(200);
        self::assertSame('void', DB::table('commercial_credit_notes')->where('id', $noteId)->value('status'));
    }

    public function test_a_customer_balance_difference_is_reported_and_never_corrected(): void
    {
        $document = $this->document();
        $this->stripe->seedObject('customer', [
            'id' => 'cus_alpha', 'balance' => -5000, 'currency' => 'gbp', 'created' => time(),
        ]);

        $this->deliver('customer.updated', ['id' => 'cus_alpha', 'object' => 'customer'], 'evt_balance')->assertStatus(200);

        $finding = DB::table('commercial_reconciliation_findings')->where('type', 'credit')->first();
        self::assertNotNull($finding);
        self::assertSame('business_credit', $finding->document_type);
        self::assertSame('5000', $finding->stripe_value);
        self::assertSame('0', $finding->local_value);
        self::assertSame(0, DB::table('commercial_financial_ledger')->where('account', 'customer_credit')->count());
        self::assertSame((string) $document->total_minor, (string) DB::table('commercial_subscription_invoices')->where('id', $document->id)->value('total_minor'));
    }

    public function test_the_lanes_are_not_written_while_the_ledger_gate_is_closed(): void
    {
        $this->document();
        $this->markPaid(13920);
        config(['commercial_billing.phase7.invoice_ledger' => false]);

        $this->deliver('invoice.paid', $this->invoicePayload(), 'evt_gate_closed')->assertStatus(200);

        // The event is still recorded, so a replay after the gate opens is deduped like any other.
        self::assertSame(1, DB::table('commercial_stripe_events')->where('stripe_event_id', 'evt_gate_closed')->count());
        self::assertSame(0, DB::table('commercial_payment_transactions')->count());
        self::assertSame(0, DB::table('commercial_notification_log')->count());
        self::assertSame('draft', DB::table('commercial_subscription_invoices')->where('stripe_invoice_id', $this->invoiceId)->value('status'));
    }

    public function test_the_connect_endpoint_is_closed_until_it_is_configured(): void
    {
        $body = $this->payload('evt_connect', 'payment_intent.succeeded', ['id' => 'pi_connect', 'object' => 'payment_intent']);

        // Disabled by default: the endpoint refuses rather than accepting unsigned settlement traffic.
        $this->call('POST', self::CONNECT_WEBHOOK, [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => $this->signature($body, null, 'whsec_connect'),
        ], $body)->assertStatus(503);

        config([
            'commercial_connect.enabled' => true,
            'commercial_connect.mode' => 'test',
            'commercial_connect.secret' => 'whsec_connect_test',
        ]);
        $this->call('POST', self::CONNECT_WEBHOOK, [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => $this->signature($body, null, 'whsec_wrong'),
        ], $body)->assertStatus(400);
        $this->call('POST', self::CONNECT_WEBHOOK, [], [], [], ['CONTENT_TYPE' => 'application/json'], $body)->assertStatus(400);

        // Once configured, a correctly signed event that carries no settlement meaning is acknowledged and
        // stored nowhere: the Connect lanes stay shut while the settlement gate is closed.
        $idle = $this->payload('evt_connect_idle', 'payment_method.attached', ['id' => 'pm_1', 'object' => 'payment_method']);
        $this->call('POST', self::CONNECT_WEBHOOK, [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => $this->signature($idle, null, 'whsec_connect_test'),
        ], $idle)->assertStatus(200);
        self::assertSame(0, DB::table('commercial_payment_settlements')->count());
        self::assertSame(0, DB::table('commercial_payment_transactions')->count());
    }
}
