<?php

namespace Tests\Support;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Builds the Phase 7 database surface on sqlite in-memory without running the whole migration history.
 *
 * The pre-Phase-7 commercial migrations mix MySQL-only statements (ALTER TABLE ... ADD CONSTRAINT, adding a
 * foreign key to an existing table) with Schema::table calls that assume earlier tables exist, so requiring
 * them on sqlite fails for reasons that have nothing to do with the code under test. Phase 7's own migrations
 * are sqlite-safe and are therefore executed for real; only the older base tables they depend on are
 * recreated here, with the same column names and types.
 */
class Phase7Schema
{
    public static function migrate(bool $withDiscounts = false, bool $withCollections = false): void
    {
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');

        static::users();
        static::platform();
        static::catalog();
        static::subscriptions();
        static::invoices();
        static::tradingUnits();

        static::migration('2026_12_05_000005_create_trade_unit_capacity_ledger.php');
        static::migration('2026_12_10_000001_create_hub_booking_fee_ledger.php');
        // One consolidated invoice reserves many accrued fees under the same reference, so the fee ledger must be
        // at the shape the pre-Phase-7 renewal path and Phase 7 both expect.
        static::migration('2026_12_11_000004_allow_shared_hub_fee_invoice_references.php');

        if ($withDiscounts) {
            static::migration('2026_12_11_000001_create_commercial_discount_entitlements.php');
            static::migration('2026_12_11_000003_add_plan_waiver_to_business_discounts.php');
        }

        // The pre-Phase-7 renewal collection schedule: needed by any test that has to prove Phase 7 does not
        // disturb the invoice the scheduler already drives.
        if ($withCollections) {
            static::vendorProfiles();
            foreach ([
                '2026_12_10_000002_add_scheduled_subscription_collection.php',
                '2026_12_10_000003_add_recurring_collection_day_to_vendor_profiles.php',
                '2026_12_10_000004_add_trade_unit_snapshot_to_scheduled_collections.php',
                '2026_12_10_000005_add_collection_retry_tracking.php',
            ] as $file) {
                static::migration($file);
            }
        }

        foreach (glob(database_path('migrations/2026_12_14_*.php')) ?: [] as $file) {
            static::migration(basename($file));
        }
    }

    public static function migration(string $file): void
    {
        (require database_path('migrations/' . $file))->up();
    }

    private static function users(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->string('email')->nullable();
            $table->timestamps();
        });
    }

    private static function subscriptions(): void
    {
        // Created without foreign keys: the helper needs the column names and types that Phase 7 code
        // reads, and nothing more.
        Schema::create('business_subscriptions', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('business_id');
            $table->unsignedBigInteger('plan_id')->nullable();
            $table->string('product_area', 40)->default('motonos');
            $table->string('access_status', 20);
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->timestamp('free_until')->nullable();
            $table->unsignedBigInteger('legacy_subscription_id')->nullable();
            // Added by 2026_12_04_000004_add_commercial_billing.
            $table->unsignedBigInteger('price_id')->nullable();
            $table->uuid('checkout_reference')->nullable();
            $table->string('stripe_checkout_id')->nullable();
            $table->string('stripe_customer_id')->nullable();
            $table->string('stripe_subscription_id')->nullable();
            $table->string('stripe_subscription_item_id')->nullable();
            $table->string('stripe_price_id')->nullable();
            $table->string('stripe_status')->nullable();
            $table->string('payment_status')->default('not_due');
            $table->char('currency', 3)->nullable();
            $table->unsignedBigInteger('base_price_snapshot')->nullable();
            $table->unsignedInteger('included_trade_units')->nullable();
            $table->unsignedInteger('trial_months')->default(0);
            foreach (['checkout_expires_at', 'activated_at', 'trial_started_at', 'trial_ends_at', 'current_period_start', 'current_period_end', 'billing_anchor_at'] as $column) {
                $table->timestamp($column)->nullable();
            }
            $table->boolean('cancel_at_period_end')->default(false);
            $table->timestamps();
        });
    }

    private static function invoices(): void
    {
        Schema::create('commercial_subscription_invoices', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('business_subscription_id');
            $table->string('stripe_invoice_id');
            $table->string('number')->nullable();
            $table->char('currency', 3);
            $table->bigInteger('subtotal_minor');
            $table->bigInteger('tax_minor');
            $table->bigInteger('total_minor');
            $table->bigInteger('paid_minor');
            $table->bigInteger('remaining_minor');
            $table->string('status');
            $table->timestamp('period_start')->nullable();
            $table->timestamp('period_end')->nullable();
            $table->timestamp('due_date')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->text('invoice_pdf')->nullable();
            $table->text('hosted_invoice_url')->nullable();
            $table->timestamps();
            // Present in the real table via 2026_12_04_000004_add_commercial_billing.
            $table->unique('stripe_invoice_id', 'commercial_invoice_stripe_id_unique');
        });

        Schema::create('commercial_stripe_events', function (Blueprint $table) {
            $table->string('stripe_event_id')->primary();
            $table->string('type');
            $table->timestamp('processed_at');
        });
    }

    private static function tradingUnits(): void
    {
        // Only the columns the billing code counts on: an invoice must price the same set of active Trade Units
        // that the vendor's own page shows, so the real status vocabulary is kept.
        Schema::create('trading_units', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('vender_id');
            $table->string('status')->default('PENDING');
            $table->timestamps();
        });
    }

    /** Only the columns the renewal scheduler reads; the Vender module owns the full table. */
    private static function vendorProfiles(): void
    {
        Schema::create('vendor_profiles', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('vender_id')->nullable();
            $table->timestamps();
        });
    }

    /**
     * The two legacy tables any Blade render touches. AppServiceProvider's global view composer plucks the
     * platform settings and pages the service catalogue before a template runs, so a test that renders the
     * invoice PDF, a statement or an admin page fails on a missing table long before the document is wrong.
     * Only the columns that composer queries exist here; Phase 7 never writes either of them.
     */
    private static function platform(): void
    {
        Schema::create('settings', function (Blueprint $table) {
            $table->id();
            $table->string('key');
            $table->text('value')->nullable();
            $table->timestamps();
        });

        Schema::create('services', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('parent_id')->default(0);
            $table->string('name')->nullable();
            $table->timestamps();
        });
    }

    private static function catalog(): void
    {
        Schema::create('commercial_subscription_plans', function (Blueprint $table) {
            $table->id();
            $table->string('code', 100)->unique();
            $table->string('name');
            $table->char('currency', 3)->default('GBP');
            $table->string('billing_interval', 20)->default('month');
            $table->unsignedInteger('free_period_months')->default(0);
            $table->unsignedInteger('included_trade_units')->default(1);
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        Schema::create('commercial_plan_prices', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('plan_id');
            $table->string('phase', 20);
            $table->string('price_type', 30);
            $table->char('currency', 3);
            $table->string('billing_interval', 20);
            $table->unsignedBigInteger('amount_minor');
            $table->timestamp('effective_from');
            $table->timestamp('effective_until')->nullable();
            $table->string('status', 20)->default('active');
            $table->string('stripe_price_id')->nullable();
            $table->timestamps();
        });
    }
}
