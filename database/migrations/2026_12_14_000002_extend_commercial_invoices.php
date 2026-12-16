<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

/**
 * Phase 7: the Stripe invoice mirror becomes the Motonos invoice entity. Every column is added
 * with a default that describes the rows that already exist (they were mirrored from Stripe, so
 * their number is Stripe's and they are already in sync). No historical amount is rewritten and
 * no existing column is changed.
 */
return new class extends Migration {
    private const TABLE = 'commercial_subscription_invoices';

    public function up(): void
    {
        if (!Schema::hasTable(self::TABLE)) {
            return;
        }

        Schema::table(self::TABLE, function (Blueprint $table) {
            if (!Schema::hasColumn(self::TABLE, 'business_id')) {
                $table->unsignedInteger('business_id')->nullable()->after('business_subscription_id');
            }
            if (!Schema::hasColumn(self::TABLE, 'number_source')) {
                $table->string('number_source', 12)->default('stripe')->after('number');
            }
            if (!Schema::hasColumn(self::TABLE, 'invoice_kind')) {
                $table->string('invoice_kind', 20)->default('subscription')->after('number_source');
            }
            if (!Schema::hasColumn(self::TABLE, 'issued_at')) {
                $table->timestamp('issued_at')->nullable()->after('period_end');
            }
            if (!Schema::hasColumn(self::TABLE, 'net_minor')) {
                $table->bigInteger('net_minor')->default(0)->after('subtotal_minor');
            }
            if (!Schema::hasColumn(self::TABLE, 'discount_minor')) {
                $table->bigInteger('discount_minor')->default(0)->after('net_minor');
            }
            if (!Schema::hasColumn(self::TABLE, 'credit_applied_minor')) {
                $table->bigInteger('credit_applied_minor')->default(0)->after('discount_minor');
            }
            if (!Schema::hasColumn(self::TABLE, 'supplier_snapshot')) {
                $table->json('supplier_snapshot')->nullable()->after('credit_applied_minor');
            }
            if (!Schema::hasColumn(self::TABLE, 'customer_snapshot')) {
                $table->json('customer_snapshot')->nullable()->after('supplier_snapshot');
            }
            if (!Schema::hasColumn(self::TABLE, 'tax_snapshot')) {
                $table->json('tax_snapshot')->nullable()->after('customer_snapshot');
            }
            if (!Schema::hasColumn(self::TABLE, 'sync_status')) {
                $table->string('sync_status', 20)->default('synced')->after('tax_snapshot');
            }
            if (!Schema::hasColumn(self::TABLE, 'payment_state')) {
                $table->string('payment_state', 24)->default('payment_pending')->after('sync_status');
            }
            if (!Schema::hasColumn(self::TABLE, 'finalized_at')) {
                $table->timestamp('finalized_at')->nullable()->after('paid_at');
            }
            if (!Schema::hasColumn(self::TABLE, 'document_path')) {
                $table->text('document_path')->nullable()->after('finalized_at');
            }
            if (!Schema::hasColumn(self::TABLE, 'calculation_reference')) {
                $table->string('calculation_reference', 64)->nullable()->after('document_path');
            }
            if (!Schema::hasColumn(self::TABLE, 'idempotency_key')) {
                $table->string('idempotency_key', 160)->nullable()->after('calculation_reference');
            }
            if (!Schema::hasColumn(self::TABLE, 'needs_review')) {
                $table->boolean('needs_review')->default(false)->after('idempotency_key');
            }
            if (!Schema::hasColumn(self::TABLE, 'stripe_updated_at')) {
                $table->timestamp('stripe_updated_at')->nullable()->after('needs_review');
            }
            // What Stripe and Motonos disagreed on, kept on the document so an admin can see why a finalize was
            // blocked without re-running the comparison. Never used to recompute an amount.
            if (!Schema::hasColumn(self::TABLE, 'sync_notes')) {
                $table->json('sync_notes')->nullable()->after('stripe_updated_at');
            }
            // The figures Stripe is expected to show for this document. They are not the accounting columns: when
            // VAT is carried inside a line amount (no approved Stripe tax rate exists for it) Stripe's subtotal
            // includes that VAT and its tax reads zero. A webhook therefore reconciles against this recorded view
            // rather than against net/tax/total, so a correctly issued document is not flagged for a difference
            // that is only a difference of representation.
            if (!Schema::hasColumn(self::TABLE, 'stripe_view')) {
                $table->json('stripe_view')->nullable()->after('sync_notes');
            }
        });

        Schema::table(self::TABLE, function (Blueprint $table) {
            if (! $this->hasIndex('commercial_invoice_business_index')) {
                $table->index('business_id', 'commercial_invoice_business_index');
            }
            if (! $this->hasIndex('commercial_invoice_sync_index')) {
                $table->index(['sync_status', 'payment_state'], 'commercial_invoice_sync_index');
            }
            if (! $this->hasIndex('commercial_invoice_idempotency_unique')) {
                $table->unique('idempotency_key', 'commercial_invoice_idempotency_unique');
            }
        });

        // Duplicate prevention for the consolidated cycle invoice of a subscription period. Only
        // applied when the existing data actually allows it, so upgrading never fails on rows the
        // pre-Phase-7 webhook created twice; those rows are reported by the audit command instead.
        if (! $this->hasIndex('commercial_invoice_period_unique') && $this->periodsAreUnique()) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->unique(['business_subscription_id', 'period_start', 'period_end'], 'commercial_invoice_period_unique');
            });
        }

        $this->backfillBusinessId();
    }

    private function hasIndex(string $name): bool
    {
        if (DB::getDriverName() === 'sqlite') {
            foreach ((array) DB::select("PRAGMA index_list('" . self::TABLE . "')") as $index) {
                if (($index->name ?? '') === $name) {
                    return true;
                }
            }

            return false;
        }

        return (bool) DB::selectOne(
            'SELECT 1 AS found FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ? LIMIT 1',
            [self::TABLE, $name]
        );
    }

    private function periodsAreUnique(): bool
    {
        $duplicates = DB::table(self::TABLE)
            ->selectRaw('business_subscription_id, period_start, period_end, count(*) as aggregates')
            ->whereNotNull('period_start')->whereNotNull('period_end')
            ->groupBy('business_subscription_id', 'period_start', 'period_end')
            ->havingRaw('count(*) > 1')->get();

        return $duplicates->isEmpty();
    }

    private function backfillBusinessId(): void
    {
        // Correlated subquery so the statement is valid on both MySQL and sqlite.
        DB::statement('UPDATE ' . self::TABLE . ' SET business_id = (SELECT business_subscriptions.business_id FROM business_subscriptions WHERE business_subscriptions.id = ' . self::TABLE . '.business_subscription_id) WHERE business_id IS NULL AND business_subscription_id IS NOT NULL');
    }

    public function down(): void
    {
        if (!Schema::hasTable(self::TABLE) || DB::getDriverName() !== 'mysql') {
            // sqlite (the test driver) cannot drop individual columns on older versions; the
            // tables are recreated wholesale by migrate:fresh.
            return;
        }

        Schema::table(self::TABLE, function (Blueprint $table) {
            foreach (['commercial_invoice_period_unique', 'commercial_invoice_idempotency_unique', 'commercial_invoice_sync_index', 'commercial_invoice_business_index'] as $index) {
                $table->dropIndex($index);
            }

            foreach (['business_id', 'number_source', 'invoice_kind', 'issued_at', 'net_minor', 'discount_minor', 'credit_applied_minor', 'supplier_snapshot', 'customer_snapshot', 'tax_snapshot', 'sync_status', 'payment_state', 'finalized_at', 'document_path', 'calculation_reference', 'idempotency_key', 'needs_review', 'stripe_updated_at', 'sync_notes', 'stripe_view'] as $column) {
                if (Schema::hasColumn(self::TABLE, $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
