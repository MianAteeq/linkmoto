<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Commercial\BusinessInvoice;
use App\Models\Commercial\CreditNote;
use App\Models\Commercial\DebitNote;
use App\Models\Commercial\InvoiceItem;
use App\Models\Commercial\PaymentTransaction;
use App\Services\Commercial\AdjustmentActor;
use App\Services\Commercial\CreditNoteService;
use App\Services\Commercial\DebitNoteService;
use App\Services\Commercial\FinancialAdjustmentService;
use App\Services\Commercial\FinancialSettings;
use App\Services\Commercial\InvoiceFinalizationService;
use App\Services\Commercial\InvoiceGenerationService;
use App\Services\Commercial\PaymentLedgerService;
use Carbon\CarbonImmutable;
use App\Models\Commercial\BusinessSubscription;
use App\Services\Commercial\RefundService;
use App\Services\Commercial\SubscriptionStatementService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Admin\Http\Controllers\Admin\Finance\FinanceController;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\FakeStripeClient;
use Tests\Support\Phase7Schema;
use Tests\TestCase;
use Throwable;

/**
 * Every Phase 7 finance page, rendered.
 *
 * The other Phase 7 suites prove the services; this one proves the operator surface. Two things are checked on each
 * page. First that it renders at all, which matters because these views read through the admin layout, a global view
 * composer and eleven permission-gated nav entries, and a missing table or a mistyped variable is a 500 rather than a
 * page. Second that what it prints is the stored figure: the assertions quote the exact strings the money convention
 * produces (£139.20, £43.20) so a page that quietly recomputed an amount, or printed a raw minor-unit integer, fails
 * here instead of in front of an accountant.
 *
 * Nothing here posts money. The one write path exercised is the drafting form, which creates documents in `draft`
 * and `pending_approval` and is refused by the state machine beyond that.
 */
class Phase7AdminPagesTest extends TestCase
{
    private const BUSINESS = 714;
    private const ADMIN = 1;
    private const PERIOD_START = '2026-12-14 00:00:00';
    private const PERIOD_END = '2027-01-14 00:00:00';

    /** Generated invoice: net 11600, VAT 2320, total 13920. */
    private const TOTAL = 13920;
    private const NET = '£116.00';
    private const VAT = '£23.20';
    private const GROSS = '£139.20';

    /** Collected so far, leaving the invoice open and past its due date. */
    private const COLLECTED = 9600;
    private const OPEN = '£43.20';

    /** The additional-trade-unit line, which is what the credit note is raised against. */
    private const UNIT_GROSS = 1920;

    /** A missed charge of £25.00 as listed, so £30.00 with VAT on top. */
    private const DEBIT_LISTED = 2500;

    private FakeStripeClient $stripe;
    private BusinessInvoice $invoice;
    private PaymentTransaction $payment;
    private CreditNote $credit;
    private DebitNote $debit;
    private PaymentTransaction $refund;

    protected function setUp(): void
    {
        parent::setUp();
        Phase7Schema::migrate(withDiscounts: true);
        $this->stripe = new FakeStripeClient();

        config([
            'commercial_billing.merchant_name' => 'Motonos Ltd',
            'commercial_billing.mode' => 'test',
            // No key: the pages must be usable and honest without one, and a test must never reach Stripe.
            'commercial_billing.enabled' => false,
            'commercial_billing.phase7.invoice_ledger' => true,
            'commercial_billing.phase7.tax_enabled' => true,
            'commercial_billing.phase7.documents' => true,
            'commercial_billing.phase7.settlement_ledger' => false,
            'commercial_billing.phase7.auto_collect' => false,
            'commercial_billing.phase7.mid_period_prorate' => false,
        ]);

        $this->adminTables();

        DB::table('users')->insert([
            'id' => self::BUSINESS, 'name' => 'Alpha Motorworks', 'email' => 'alpha@example.test',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        Schema::create('vendor_profiles', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('vender_id');
            $table->string('company_name')->nullable();
            $table->timestamps();
        });
        DB::table('vendor_profiles')->insert([
            'vender_id' => self::BUSINESS, 'company_name' => 'Alpha Motorworks', 'created_at' => now(), 'updated_at' => now(),
        ]);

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
        for ($unit = 1; $unit <= 3; $unit++) {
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

        $this->actingAs(Admin::find(self::ADMIN), 'admin');
    }

    // ---------------------------------------------------------------- fixtures

    /** The admin-guard tables: the ones the module migrations own plus the five Spatie v6 needs. */
    private function adminTables(): void
    {
        Schema::create('admins', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name')->nullable();
            $table->string('email')->nullable();
            $table->string('password')->nullable();
            $table->timestamps();
        });
        Schema::create('permissions', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name');
            $table->string('guard_name');
            $table->timestamps();
        });
        Schema::create('roles', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name');
            $table->string('guard_name');
            $table->timestamps();
        });
        Schema::create('model_has_permissions', function (Blueprint $table) {
            $table->unsignedInteger('permission_id');
            $table->string('model_type');
            $table->unsignedInteger('model_id');
        });
        Schema::create('model_has_roles', function (Blueprint $table) {
            $table->unsignedInteger('role_id');
            $table->string('model_type');
            $table->unsignedInteger('model_id');
        });
        Schema::create('role_has_permissions', function (Blueprint $table) {
            $table->unsignedInteger('permission_id');
            $table->unsignedInteger('role_id');
        });

        DB::table('admins')->insert([
            'id' => self::ADMIN, 'name' => 'Finance Admin', 'email' => 'admin@example.test',
            'password' => 'secret', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * Grant permissions the way the seeder's rows do, and drop Spatie's cache so the next `can()` re-reads them: a
     * test that granted a permission and still saw a 403 would otherwise blame the controller.
     *
     * @param array<int, string> $names
     */
    private function grant(array $names): void
    {
        foreach ($names as $name) {
            $id = DB::table('permissions')->where('name', $name)->where('guard_name', 'admin')->value('id');
            if ($id === null) {
                $id = DB::table('permissions')->insertGetId([
                    'name' => $name, 'guard_name' => 'admin', 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            DB::table('model_has_permissions')->insertOrIgnore([
                'permission_id' => (int) $id, 'model_type' => Admin::class, 'model_id' => self::ADMIN,
            ]);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        // Re-bind a fresh Admin: setUp holds one model instance for the whole test and Spatie caches the permissions
        // relation on it, so a grant made after the first request would otherwise never be seen.
        $this->actingAs(Admin::find(self::ADMIN), 'admin');
    }

    /** A finalized invoice with one partial collection, one credit note, one debit note and one drafted refund. */
    private function ledger(): void
    {
        $subscription = DB::table('business_subscriptions')->insertGetId([
            'business_id' => self::BUSINESS, 'plan_id' => 1, 'price_id' => 1, 'product_area' => 'motonos',
            'access_status' => 'active', 'starts_at' => '2026-01-14 00:00:00', 'currency' => 'GBP',
            'base_price_snapshot' => 10000, 'included_trade_units' => 1, 'billing_anchor_at' => '2026-12-14 09:00:00',
            'stripe_customer_id' => 'cus_alpha', 'stripe_subscription_id' => 'sub_alpha',
            'stripe_price_id' => 'price_connected_12m', 'current_period_start' => self::PERIOD_START,
            'current_period_end' => self::PERIOD_END, 'activated_at' => '2026-01-14 00:00:00',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->invoice = app(InvoiceGenerationService::class)
            ->forSubscription(BusinessSubscription::find($subscription), $this->stripe, null, CarbonImmutable::parse(self::PERIOD_START, 'UTC'))['document'];
        $this->invoice = app(InvoiceFinalizationService::class)->finalize($this->invoice, $this->stripe)['document'];

        // Part-collected and past due: the two lanes the overview and the register must keep apart.
        $this->stripe->seedObject('customer', ['id' => 'cus_alpha', 'balance' => 0, 'currency' => 'gbp']);
        $this->stripe->seedObject('charge', [
            'id' => 'ch_alpha_part', 'amount' => self::COLLECTED, 'amount_captured' => self::COLLECTED,
            'amount_refunded' => 0, 'payment_intent' => 'pi_alpha_part', 'status' => 'succeeded', 'currency' => 'gbp',
        ]);
        $this->payment = PaymentTransaction::create([
            'transaction_type' => 'payment', 'business_id' => self::BUSINESS, 'invoice_id' => (int) $this->invoice->id,
            'business_subscription_id' => $subscription, 'stripe_payment_intent_id' => 'pi_alpha_part',
            'stripe_charge_id' => 'ch_alpha_part', 'amount_minor' => self::COLLECTED, 'currency' => 'GBP',
            'status' => 'succeeded', 'processed_at' => now(), 'idempotency_key' => 'p7-page-payment',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        app(PaymentLedgerService::class)->recordCollection($this->invoice, self::COLLECTED, 'ch_alpha_part', (int) $this->payment->id);
        $this->invoice->forceFill([
            'paid_minor' => self::COLLECTED, 'remaining_minor' => self::TOTAL - self::COLLECTED,
            'payment_state' => 'partially_paid', 'due_date' => CarbonImmutable::now('UTC')->subDays(4)->toDateTimeString(),
        ])->save();

        $notes = app(CreditNoteService::class);
        $line = InvoiceItem::query()->where('invoice_id', (int) $this->invoice->id)->orderBy('id')->get()[1];
        $this->credit = $notes->raise($this->invoice, [['invoice_item_id' => (int) $line->id, 'amount_minor' => self::UNIT_GROSS]], 'provide_credit', $this->serviceActor(), ['reason' => 'adjustment']);
        $notes->submit($this->credit, $this->serviceActor());
        app(FinancialAdjustmentService::class)->approve('credit_note', (int) $this->credit->id, $this->serviceActor(true));
        $notes->issue($this->credit->refresh(), $this->stripe);
        $this->credit = $this->credit->refresh();

        $debits = app(DebitNoteService::class);
        $this->debit = $debits->raise($this->invoice, self::DEBIT_LISTED, $this->serviceActor(), [
            'reason' => 'incorrect_charge', 'description' => 'Two hub booking fees accrued after the cycle was priced.',
            'charge_type' => 'hub_booking_fee', 'collection_method' => 'next_invoice',
        ]);
        $debits->submit($this->debit, $this->serviceActor(), 'Queued for a second pair of eyes.');
        // submit() moves the stored row and returns its new status; the object in hand still reads as a draft.
        $this->debit = $this->debit->refresh();

        $this->refund = app(RefundService::class)->request($this->invoice, $this->payment, 5000, $this->serviceActor(), [
            'reason' => 'adjustment', 'description' => 'Over-collected on the second collection attempt.',
        ]);

        DB::table('commercial_reconciliation_findings')->insert([
            'type' => 'amount', 'business_id' => self::BUSINESS, 'document_type' => 'invoice', 'document_id' => (int) $this->invoice->id,
            'stripe_reference' => 'in_alpha_page', 'field' => 'total_minor', 'local_value' => (string) self::TOTAL,
            'stripe_value' => '13921', 'severity' => 'critical', 'status' => 'open',
            'detail' => 'The mirrored Stripe total is one minor unit above the Motonos total.',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** A separate person raises and approves, so the fixtures themselves never trip the no-self-approval rule. */
    private function serviceActor(bool $approve = false): AdjustmentActor
    {
        return AdjustmentActor::of($approve ? 52 : 51, array_values(array_unique(array_filter([
            'Credit Notes', 'Debit Notes', 'Refunds', FinancialAdjustmentService::REQUEST,
            $approve ? FinancialAdjustmentService::APPROVE : null,
        ]))));
    }

    /** Every permission the section gates on, which is what the Administrator role gets from the seeder. */
    private function grantAll(): void
    {
        $this->grant(FinanceController::PERMISSIONS);
    }

    // ---------------------------------------------------------------- the pages

    public function test_every_finance_page_renders_for_an_admin_who_holds_the_permission(): void
    {
        $this->ledger();
        $this->grantAll();

        $pages = [
            'admin.finance.overview' => 'Finance overview',
            'admin.finance.invoices.index' => 'Invoices',
            'admin.finance.payments.index' => 'Payments and refunds',
            'admin.finance.statements.index' => 'Statements',
            'admin.finance.credit-notes.index' => 'Credit notes',
            'admin.finance.debit-notes.index' => 'Debit notes',
            'admin.finance.refunds.index' => 'Refunds',
            'admin.finance.adjustments' => 'Approval queue',
            'admin.finance.vat-reports' => 'VAT working paper',
            'admin.finance.settings' => 'Financial settings',
            'admin.finance.reconciliation' => 'Reconciliation',
        ];
        foreach ($pages as $route => $title) {
            $response = $this->get(route($route));
            $response->assertOk();
            $response->assertSee($title, false);
        }

        // The document pages, which take an id rather than a filter bag.
        $this->get(route('admin.finance.invoices.show', $this->invoice->id))->assertOk()->assertSee((string) $this->invoice->number, false);
        $this->get(route('admin.finance.payments.show', $this->payment->id))->assertOk()->assertSee('Transaction #' . $this->payment->id, false);
        $this->get(route('admin.finance.statements.show', self::BUSINESS))->assertOk()->assertSee('Alpha Motorworks', false);
        $this->get(route('admin.finance.credit-notes.show', $this->credit->id))->assertOk()->assertSee('Credit note', false);
        $this->get(route('admin.finance.debit-notes.show', $this->debit->id))->assertOk()->assertSee('Debit note', false);
        $this->get(route('admin.finance.refunds.show', $this->refund->id))->assertOk()->assertSee('Refund', false);
    }

    public function test_the_section_nav_offers_only_what_this_admin_may_open(): void
    {
        $this->ledger();
        $this->grant(['Commercial Invoices', 'Statements']);

        $response = $this->get(route('admin.finance.invoices.index'))->assertOk();
        $response->assertSee('Invoices', false);
        // A link that leads to a 403 is worse than no link: the nav is gated by the same names the middleware uses.
        $response->assertDontSee('VAT reports', false);
        $response->assertDontSee('Billing and tax settings', false);

        $this->grant(['VAT Configuration']);
        $this->get(route('admin.finance.invoices.index'))->assertOk()->assertSee('VAT reports', false);
    }

    public function test_the_invoice_register_prints_stored_figures_rather_than_rederived_ones(): void
    {
        $this->ledger();
        $this->grantAll();

        $response = $this->get(route('admin.finance.invoices.index'))->assertOk();
        $response->assertSee((string) $this->invoice->number, false);
        $response->assertSee('Alpha Motorworks', false);
        $response->assertSee(self::GROSS, false);
        $response->assertSee(self::NET, false);
        $response->assertSee(self::VAT, false);
        $response->assertSee(self::OPEN, false);
        // The lanes are printed as the stored vocabulary, and the overdue document is still open, not paid.
        $response->assertSee('partially_paid', false);

        // A minor-unit integer must never leak onto the page.
        $response->assertDontSee('13920', false);
    }

    public function test_the_invoice_page_ties_the_printed_document_to_collections_and_links(): void
    {
        $this->ledger();
        $this->grantAll();

        $response = $this->get(route('admin.finance.invoices.show', $this->invoice->id))->assertOk();
        $response->assertSee(self::NET, false);
        $response->assertSee(self::VAT, false);
        $response->assertSee(self::GROSS, false);
        $response->assertSee('£96.00', false);
        $response->assertSee(self::OPEN, false);
        // The corrections that point at this invoice are linked, in both directions.
        $response->assertSee((string) $this->credit->number, false);
        $response->assertSee((string) $this->debit->number, false);
        $response->assertSee('Motonos Ltd', false);
    }

    public function test_the_statement_page_and_its_downloads_agree_with_the_service(): void
    {
        $this->ledger();
        $this->grantAll();

        $built = app(SubscriptionStatementService::class)->data(self::BUSINESS);

        $response = $this->get(route('admin.finance.statements.show', self::BUSINESS))->assertOk();
        $response->assertSee('Statement — Alpha Motorworks', false);
        $response->assertSee(self::GROSS, false);

        $csv = $this->get(route('admin.finance.statements.csv', self::BUSINESS))
            ->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8')->streamedContent();
        // The export carries the same reference the page prints, so a row in a spreadsheet ties to a row on screen.
        $this->assertStringContainsString((string) $built['reference'], $csv);
        $this->assertStringContainsString('Alpha Motorworks', $csv);

        $pdf = $this->get(route('admin.finance.statements.pdf', self::BUSINESS))
            ->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', (string) $pdf->getContent());
    }

    public function test_the_payments_pages_keep_money_in_separate_from_money_out(): void
    {
        $this->ledger();
        $this->grantAll();

        $list = $this->get(route('admin.finance.payments.index'))->assertOk();
        $list->assertSee('£96.00', false);
        $list->assertSee('£50.00', false);
        // The two directions are listed apart and never netted into a single figure.
        $list->assertSee('payment', false);
        $list->assertSee('refund', false);
        $list->assertDontSee('£46.00', false);

        $this->get(route('admin.finance.payments.show', $this->payment->id))->assertOk()
            ->assertSee('£96.00', false)
            // The Stripe identifiers are on the page that has to prove the money moved.
            ->assertSee('ch_alpha_part', false);

        $csv = $this->get(route('admin.finance.payments.export'))
            ->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
        $this->assertStringContainsString('Stripe reference', (string) $csv->getContent());
    }

    public function test_a_credit_note_page_shows_its_lines_and_where_the_credit_went(): void
    {
        $this->ledger();
        $this->grantAll();

        $response = $this->get(route('admin.finance.credit-notes.show', $this->credit->id))->assertOk();
        $response->assertSee((string) $this->credit->number, false);
        $response->assertSee('£19.20', false);
        $response->assertSee('£16.00', false);
        // The VAT this note reversed, not the VAT the whole invoice carried.
        $response->assertSee('£3.20', false);
        // 20% reversed, named as a rate rather than as a percentage-shaped number.
        $response->assertSee('20%', false);
        // The stored vocabulary is humanised on the page, so the lane reads as words an operator wrote.
        $response->assertSee('provide credit', false);
    }

    public function test_a_debit_note_page_separates_an_unapproved_charge_from_money_owed(): void
    {
        $this->ledger();
        $this->grantAll();

        $response = $this->get(route('admin.finance.debit-notes.show', $this->debit->id))->assertOk();
        $response->assertSee('£25.00', false);
        $response->assertSee('£30.00', false);
        $response->assertSee('pending approval', false);
        // The status explains itself: an approver sees why the Issue button is not there yet.
        $response->assertSee('Awaiting a decision', false);
        $response->assertSee('incorrect charge', false);

        $json = $this->getJson(route('admin.finance.debit-notes.pending', self::BUSINESS))->assertOk()->json();
        $this->assertSame(self::BUSINESS, $json['business_id']);
        // Nothing is owed yet: outstanding means issued and uncollected, so a note that is still waiting for a
        // decision cannot be quoted at the customer as money due.
        $this->assertSame(0, $json['outstanding_minor']);
        $this->assertSame([], $json['notes']);
    }

    public function test_the_approval_queue_lists_each_pending_document_and_who_raised_it(): void
    {
        $this->ledger();
        $this->grantAll();

        $response = $this->get(route('admin.finance.adjustments'))->assertOk();
        $response->assertSee('Approval queue', false);
        $response->assertSee('Debit note', false);
        $response->assertSee('£30.00', false);
        $response->assertSee('Refund', false);
        // The raiser is named so an approver can see that their own request has no button.
        $response->assertSee('admin #51', false);
        $response->assertSee('Business #714', false);

        // The credit note is already issued, so it is not in the pending queue.
        $this->assertStringNotContainsString((string) $this->credit->number, $response->getContent());
    }

    public function test_the_vat_working_paper_reads_the_control_account(): void
    {
        $this->ledger();
        $this->grantAll();

        $response = $this->get(route('admin.finance.vat-reports'))->assertOk();
        $response->assertSee('VAT working paper', false);
        $response->assertSee('20%', false);
        // £23.20 charged on the invoice, minus the VAT the issued credit note reversed.
        $response->assertSee(self::VAT, false);
        $response->assertSee('£3.20', false);
        // The taxable value is deliberately absent until box 6/7 mapping is approved: the page admits it instead of
        // printing a figure the ledger cannot support.
        $response->assertSee('Not available', false);

        $csv = $this->get(route('admin.finance.vat-reports.csv'))->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
        $this->assertStringContainsString('output_minor', $csv->getContent() ?: '');
    }

    public function test_the_reconciliation_page_quotes_both_sides_of_a_disagreement(): void
    {
        $this->ledger();
        $this->grantAll();

        $response = $this->get(route('admin.finance.reconciliation'))->assertOk();
        $response->assertSee('Reconciliation', false);
        $response->assertSee('£139.20 (13920)', false);
        $response->assertSee('£139.21 (13921)', false);
        $response->assertSee('Alpha Motorworks', false);
        $response->assertSee('critical', false);
        // No key is configured, so the page says the sweep is unavailable rather than implying it ran.
        $response->assertSee('Stripe', false);
    }

    public function test_the_settings_page_names_the_fields_that_open_each_gate(): void
    {
        $this->ledger();
        $this->grantAll();

        $response = $this->get(route('admin.finance.settings'))->assertOk();
        $response->assertSee('Financial settings', false);
        foreach (['Who the supplier is', 'Tax policy'] as $group) {
            $response->assertSee($group, false);
        }
        $response->assertSee('Standard 20%', false);
        $response->assertSee('GBP', false);
        // Recording a value and signing it off are separate acts, and the page offers them as two controls.
        $response->assertSee('Sign off as approved', false);
        $response->assertSee('not signed off', false);
    }

    // ---------------------------------------------------------------- the forms

    public function test_drafting_forms_land_on_the_document_they_created(): void
    {
        $this->ledger();
        $this->grantAll();

        // The base line: the additional-unit line is already fully credited by the issued note in the fixture, and a
        // second note against it is exactly what the per-line ceiling is there to refuse.
        $line = InvoiceItem::query()->where('invoice_id', (int) $this->invoice->id)->orderBy('id')->get()->first();

        $credit = $this->from(route('admin.finance.invoices.show', $this->invoice->id))
            ->post(route('admin.finance.invoices.credit-notes', $this->invoice->id), [
                'reason' => 'incorrect_charge', 'settlement' => 'provide_credit', 'memo' => 'Charged one unit too many.',
                'lines' => [['invoice_item_id' => (int) $line->id, 'amount' => '8.00']], 'queue' => '0',
            ])
            ->assertRedirect();
        $this->assertStringContainsString('credit-notes/', $credit->headers->get('Location'));
        $this->assertSame('draft', DB::table('commercial_credit_notes')->latest('id')->value('status'));

        $debit = $this->from(route('admin.finance.debit-notes.index'))
            ->post(route('admin.finance.debit-notes.store'), [
                'reason' => 'incorrect_charge', 'collection_method' => 'next_invoice', 'charge_type' => 'hub_booking_fee',
                'amount' => '12.50', 'description' => 'Handset fee accrued after the cycle was priced.',
                'business_id' => self::BUSINESS, 'queue' => '1',
            ])->assertRedirect();
        $this->assertStringContainsString('debit-notes/', $debit->headers->get('Location'));
        $this->assertSame('pending_approval', DB::table('commercial_debit_notes')->latest('id')->value('status'));

        $refund = $this->from(route('admin.finance.invoices.show', $this->invoice->id))
            ->post(route('admin.finance.invoices.refunds', $this->invoice->id), [
                'payment_id' => (int) $this->payment->id, 'amount' => '10.00', 'reason' => 'adjustment',
                'description' => 'Duplicate collection attempt.', 'queue' => '0',
            ])->assertRedirect();
        $this->assertStringContainsString('refunds/', $refund->headers->get('Location'));
        $this->assertSame('draft', DB::table('commercial_payment_transactions')->where('transaction_type', 'refund')->latest('id')->value('status'));
    }

    public function test_a_refusal_returns_the_operator_to_the_page_that_sent_it(): void
    {
        $this->ledger();
        $this->grantAll();

        $noteRoute = route('admin.finance.credit-notes.show', $this->credit->id);

        // Approving needs a reason the audit trail can carry.
        $this->from($noteRoute)->post(route('admin.finance.credit-notes.approve', $this->credit->id), [])
            ->assertRedirect($noteRoute)->assertSessionHasErrors('reason');

        // A drafted note cannot be issued, and the page is told why in the service's own words.
        $draft = $this->draftNote();
        $this->from($noteRoute)
            ->post(route('admin.finance.credit-notes.issue', $draft->id), [])
            ->assertRedirect($noteRoute)
            ->assertSessionHas('error', fn ($message) => str_contains((string) $message, 'must be'))
        ;

        // The acting admin raised this one and queued it themselves, so their own approval is refused. Only a
        // submitted note carries a raiser, which is what the segregation rule reads.
        $self = $this->draftNote();
        app(CreditNoteService::class)->submit($self, AdjustmentActor::of(self::ADMIN, ['Credit Notes', FinancialAdjustmentService::REQUEST]), 'Queued by its raiser.');
        $self = $self->refresh();
        $selfRoute = route('admin.finance.credit-notes.show', $self->id);
        $this->from($selfRoute)
            ->post(route('admin.finance.credit-notes.approve', $self->id), ['reason' => 'Looks right to me.'])
            ->assertRedirect($selfRoute)
            ->assertSessionHas('error', fn ($message) => str_contains((string) $message, 'cannot be approved by the same account'));

        // The approval queue is the same door, not a side door.
        $this->from(route('admin.finance.adjustments'))
            ->post(route('admin.finance.adjustments.decide'), [
                'type' => 'credit_note', 'id' => (int) $self->id, 'action' => 'approve', 'reason' => 'Second attempt.',
            ])
            ->assertRedirect(route('admin.finance.adjustments'))
            ->assertSessionHas('error', fn ($message) => str_contains((string) $message, 'cannot be approved by the same account'));

        // Saving a group with nothing in it writes nothing.
        $this->from(route('admin.finance.settings'))
            ->post(route('admin.finance.settings.save', 'supplier'), [])
            ->assertRedirect(route('admin.finance.settings'))
            ->assertSessionHas('error', fn ($message) => str_contains((string) $message, 'nothing was saved'));

        // A sweep with no Stripe key reports the obstacle instead of pretending the books agree.
        $this->from(route('admin.finance.reconciliation'))
            ->post(route('admin.finance.reconciliation.run'), [])
            ->assertRedirect(route('admin.finance.reconciliation'))
            ->assertSessionHas('error', fn ($message) => str_contains((string) $message, 'No Stripe key is configured'));
    }

    public function test_a_missing_table_reads_as_an_explanation_and_an_absent_document_as_a_404(): void
    {
        $this->ledger();
        $this->grantAll();

        Schema::drop('commercial_credit_notes');

        $this->get(route('admin.finance.credit-notes.index'))->assertOk()
            ->assertSee('The credit note table has not been created on this installation yet', false);
        $this->get(route('admin.finance.credit-notes.show', $this->credit->id))->assertNotFound();

        // The other registers keep working: one absent table is not a broken section.
        $this->get(route('admin.finance.debit-notes.index'))->assertOk()->assertSee('Debit notes', false);
    }

    public function test_a_closed_gate_is_refused_in_words_that_name_the_missing_approval(): void
    {
        $this->ledger();
        $this->grantAll();
        config(['commercial_billing.phase7.documents' => false]);

        // Issuing moves money, so it is a 503 that names the flag rather than a form the operator cannot complete.
        // The flag rides on the HttpException: a 503 renders Laravel's generic status page, not the abort reason.
        $refused = $this->post(route('admin.finance.credit-notes.issue', $this->credit->id), []);
        $refused->assertStatus(503);
        $this->assertStringContainsString('COMMERCIAL_P7_DOCUMENTS', $this->abortMessage($refused));

        // A statement is a read of the ledger, so the list still renders and explains what it cannot do.
        $this->get(route('admin.finance.statements.index'))->assertOk()
            ->assertSee('No statement can be produced while the documents gate is closed.', false);
        $blocked = $this->get(route('admin.finance.statements.pdf', self::BUSINESS));
        $blocked->assertStatus(503);
        $this->assertStringContainsString('COMMERCIAL_P7_DOCUMENTS', $this->abortMessage($blocked));
    }

    /** The message behind an aborted response, which is where a gate refusal actually puts its words. */
    private function abortMessage($response): string
    {
        $exception = $response->exception instanceof Throwable ? $response->exception : null;

        return (string) ($exception ? $exception->getMessage() : '');
    }

    /** Raised by the acting admin, so the no-self-approval rule applies to it. */
    private function draftNote(): CreditNote
    {
        $line = InvoiceItem::query()->where('invoice_id', (int) $this->invoice->id)->orderBy('id')->get()->first();

        $note = app(CreditNoteService::class)->raise($this->invoice, [['invoice_item_id' => (int) $line->id, 'amount_minor' => 800]], 'provide_credit', AdjustmentActor::of(self::ADMIN, ['Credit Notes', FinancialAdjustmentService::REQUEST]), ['reason' => 'adjustment']);

        return $note instanceof CreditNote ? $note->refresh() : $note;
    }
}
