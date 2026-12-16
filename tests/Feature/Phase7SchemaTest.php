<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\Phase7Schema;
use Tests\TestCase;

/**
 * The Phase 7 schema is where the invariants are actually enforced, so each one is asserted against the
 * database rather than only in application code: a charge cannot be attached twice, a subscription period
 * cannot be invoiced twice, a replayed movement cannot double-post and a replayed webhook cannot re-email.
 */
class Phase7SchemaTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Phase7Schema::migrate();
    }

    public function test_every_phase_seven_table_exists(): void
    {
        foreach ([
            'commercial_financial_settings', 'commercial_invoice_items', 'commercial_tax_rates',
            'commercial_financial_ledger', 'commercial_document_sequences', 'commercial_credit_notes',
            'commercial_credit_note_lines', 'commercial_debit_notes', 'commercial_payment_transactions',
            'commercial_business_credits', 'commercial_credit_applications', 'commercial_payment_settlements',
            'commercial_reconciliation_findings', 'commercial_notification_log',
        ] as $table) {
            self::assertTrue(Schema::hasTable($table), "{$table} is missing");
        }
    }

    public function test_the_invoice_mirror_is_extended_rather_than_replaced(): void
    {
        foreach (['subtotal_minor', 'tax_minor', 'total_minor', 'paid_minor', 'remaining_minor', 'status', 'stripe_invoice_id'] as $column) {
            self::assertTrue(Schema::hasColumn('commercial_subscription_invoices', $column), "existing column {$column} must survive");
        }

        foreach ([
            'business_id', 'number_source', 'invoice_kind', 'issued_at', 'net_minor', 'discount_minor',
            'credit_applied_minor', 'supplier_snapshot', 'customer_snapshot', 'tax_snapshot', 'sync_status',
            'payment_state', 'finalized_at', 'document_path', 'calculation_reference', 'idempotency_key',
        ] as $column) {
            self::assertTrue(Schema::hasColumn('commercial_subscription_invoices', $column), "phase 7 column {$column} is missing");
        }
    }

    public function test_pre_existing_mirror_rows_are_described_as_synced_stripe_documents(): void
    {
        DB::table('business_subscriptions')->insert([
            'id' => 1, 'business_id' => 7, 'product_area' => 'motonos', 'access_status' => 'active',
            'starts_at' => '2026-01-01 00:00:00', 'created_at' => now(), 'updated_at' => now(),
        ]);
        // A row created by the pre-Phase-7 webhook.
        DB::table('commercial_subscription_invoices')->insert([
            'business_subscription_id' => 1, 'stripe_invoice_id' => 'in_old', 'currency' => 'GBP',
            'subtotal_minor' => 10000, 'tax_minor' => 0, 'total_minor' => 10000, 'paid_minor' => 10000,
            'remaining_minor' => 0, 'status' => 'paid', 'created_at' => now(), 'updated_at' => now(),
        ]);

        Phase7Schema::migration('2026_12_14_000002_extend_commercial_invoices.php');
        $row = DB::table('commercial_subscription_invoices')->where('stripe_invoice_id', 'in_old')->first();

        self::assertSame('stripe', $row->number_source, 'its number came from Stripe, so no second number is minted');
        self::assertSame('synced', $row->sync_status, 'history is not queued for re-sync');
        self::assertSame('subscription', $row->invoice_kind);
        self::assertSame(7, (int) $row->business_id, 'business_id is derived from the subscription, not guessed');
        self::assertSame(10000, (int) $row->total_minor, 'historical amounts are untouched');
    }

    public function test_a_subscription_period_cannot_be_invoiced_twice(): void
    {
        DB::table('business_subscriptions')->insert([
            'id' => 2, 'business_id' => 8, 'product_area' => 'motonos', 'access_status' => 'active',
            'starts_at' => '2026-01-01 00:00:00', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $invoice = fn (string $reference) => [
            'business_subscription_id' => 2, 'stripe_invoice_id' => $reference, 'business_id' => 8,
            'currency' => 'GBP', 'subtotal_minor' => 5000, 'tax_minor' => 1000, 'total_minor' => 6000,
            'paid_minor' => 0, 'remaining_minor' => 6000, 'status' => 'draft',
            'period_start' => '2026-05-01 00:00:00', 'period_end' => '2026-06-01 00:00:00',
            'created_at' => now(), 'updated_at' => now(),
        ];

        DB::table('commercial_subscription_invoices')->insert($invoice('in_first'));

        $this->expectException(QueryException::class);
        DB::table('commercial_subscription_invoices')->insert($invoice('in_second'));
    }

    public function test_a_charge_can_only_be_attached_to_an_invoice_once(): void
    {
        $itemId = $this->addItem('in_line_test', 'hub_booking_fee', 'hub_booking_fee', 501);

        self::assertGreaterThan(0, $itemId);

        $this->expectException(QueryException::class);
        $this->addItem('in_line_test', 'hub_booking_fee', 'hub_booking_fee', 501);
    }

    private function addItem(string $stripeInvoiceId, string $chargeType, string $sourceType, int $sourceId): int
    {
        $invoiceId = DB::table('commercial_subscription_invoices')->where('stripe_invoice_id', $stripeInvoiceId)->value('id');
        if ($invoiceId === null) {
            $invoiceId = DB::table('commercial_subscription_invoices')->insertGetId([
                'business_subscription_id' => 3, 'stripe_invoice_id' => $stripeInvoiceId, 'business_id' => 9,
                'currency' => 'GBP', 'subtotal_minor' => 0, 'tax_minor' => 0, 'total_minor' => 0,
                'paid_minor' => 0, 'remaining_minor' => 0, 'status' => 'draft',
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return (int) DB::table('commercial_invoice_items')->insertGetId([
            'invoice_id' => $invoiceId, 'business_id' => 9, 'charge_type' => $chargeType,
            'source_type' => $sourceType, 'source_id' => $sourceId, 'quantity' => 1,
            'unit_amount' => 100, 'original_amount' => 100, 'net_amount' => 100, 'gross_amount' => 100,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_an_invoice_line_stores_the_amount_and_tax_that_applied_at_issue_time(): void
    {
        DB::table('commercial_plan_prices')->insert([
            'id' => 55, 'plan_id' => 1, 'phase' => 'beta', 'price_type' => 'additional_trade_unit',
            'currency' => 'GBP', 'billing_interval' => 'month', 'amount_minor' => 800,
            'effective_from' => '2026-12-01 00:00:00', 'status' => 'active',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $itemId = $this->addItem('in_snapshot', 'additional_trade_unit', 'trade_unit', 900);
        DB::table('commercial_invoice_items')->where('id', $itemId)->update([
            'price_id' => 55, 'discount_rate_bps' => 3000, 'discount_amount' => 240, 'net_amount' => 560,
            'tax_rate_bps' => 2000, 'tax_classification' => 'standard', 'tax_amount' => 112, 'gross_amount' => 672,
        ]);

        $line = DB::table('commercial_invoice_items')->find($itemId);

        self::assertSame(55, (int) $line->price_id, 'the price row that priced this line is pinned');
        self::assertSame(560, (int) $line->net_amount);
        self::assertSame('standard', $line->tax_classification);
        self::assertSame(2000, (int) $line->tax_rate_bps);

        // A later repricing of the plan must not be able to move the stored line.
        DB::table('commercial_plan_prices')->where('id', 55)->update(['amount_minor' => 1200]);
        self::assertSame(560, (int) DB::table('commercial_invoice_items')->find($itemId)->net_amount);
    }

    public function test_a_document_number_period_has_only_one_counter_row(): void
    {
        DB::table('commercial_document_sequences')->insert(['prefix' => 'INV', 'period' => '2026', 'last_value' => 4, 'created_at' => now(), 'updated_at' => now()]);

        $this->expectException(QueryException::class);
        DB::table('commercial_document_sequences')->insert(['prefix' => 'INV', 'period' => '2026', 'last_value' => 0, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_a_replayed_ledger_key_and_a_replayed_webhook_are_both_refused(): void
    {
        foreach (['commercial_financial_ledger' => 'idempotency_key', 'commercial_payment_transactions' => 'idempotency_key', 'commercial_credit_notes' => 'idempotency_key'] as $table => $column) {
            self::assertTrue(Schema::hasColumn($table, $column), "{$table} needs {$column}");
        }

        $entry = [
            'idempotency_key' => 'group:once', 'entry_group' => 'group', 'business_id' => 1,
            'document_type' => 'invoice', 'account' => 'receivable', 'sign' => 1,
            'amount_minor' => 100, 'currency' => 'GBP', 'occurred_at' => now(), 'created_at' => now(),
        ];
        DB::table('commercial_financial_ledger')->insert($entry);
        $this->expectException(QueryException::class);
        DB::table('commercial_financial_ledger')->insert($entry);
    }

    public function test_a_replayed_webhook_cannot_send_the_same_notification_twice(): void
    {
        $notification = ['event' => 'invoice.finalized', 'document_type' => 'invoice', 'document_id' => 44, 'business_id' => 9, 'created_at' => now(), 'updated_at' => now()];

        DB::table('commercial_notification_log')->insert($notification);

        $this->expectException(QueryException::class);
        DB::table('commercial_notification_log')->insert($notification);
    }
}
