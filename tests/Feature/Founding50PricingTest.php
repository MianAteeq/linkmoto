<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Commercial\BusinessDiscounts;
use App\Services\Commercial\Founding50AllocationService;
use App\Services\Commercial\Founding50EligibilityService;
use App\Services\Commercial\Founding50RetentionService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class Founding50PricingTest extends TestCase
{
    private const EFFECTIVE = '2027-05-01 00:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');

        Schema::create('users', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('vender_id')->default(0);
            $table->string('application_status')->default('ACCEPTED');
        });
        Schema::create('business_subscriptions', function (Blueprint $table) {
            $table->id();
            $table->integer('business_id');
            $table->unsignedInteger('plan_id')->nullable();
            $table->unsignedInteger('price_id')->nullable();
            $table->string('product_area');
            $table->string('access_status');
            $table->dateTime('activated_at')->nullable();
            $table->dateTime('starts_at');
            $table->dateTime('ends_at')->nullable();
        });
        Schema::create('commercial_subscription_plans', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('code');
            $table->string('currency')->default('GBP');
            $table->string('billing_interval')->default('month');
            $table->boolean('active')->default(true);
            $table->boolean('public')->default(true);
            $table->unsignedInteger('included_trade_units')->default(1);
            $table->unsignedInteger('free_period_months')->default(0);
            $table->unsignedInteger('display_order')->default(0);
        });
        Schema::create('commercial_plan_prices', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('plan_id');
            $table->string('phase');
            $table->string('price_type');
            $table->unsignedInteger('amount_minor');
            $table->string('currency')->default('GBP');
            $table->string('billing_interval')->default('month');
            $table->string('status')->default('active');
            $table->dateTime('effective_from')->nullable();
            $table->dateTime('effective_until')->nullable();
            $table->string('stripe_price_id')->nullable();
            $table->timestamps();
        });
        Schema::create('commercial_products', function (Blueprint $table) {
            $table->id();
            $table->string('code')->nullable();
            $table->string('name')->nullable();
            $table->boolean('active')->default(true);
        });
        Schema::create('commercial_features', function (Blueprint $table) {
            $table->id();
            $table->string('code')->nullable();
            $table->string('name')->nullable();
            $table->boolean('active')->default(true);
        });
        Schema::create('commercial_plan_products', fn (Blueprint $t) => $t->id());
        Schema::table('commercial_plan_products', fn (Blueprint $t) => $t->unsignedInteger('plan_id')->nullable());
        Schema::table('commercial_plan_products', fn (Blueprint $t) => $t->unsignedInteger('product_id')->nullable());
        Schema::create('commercial_product_features', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('product_id')->nullable();
            $table->unsignedInteger('feature_id')->nullable();
        });
        Schema::create('vendor_profiles', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('vender_id');
            $table->string('company_name')->nullable();
            $table->string('address_line_1')->nullable();
            $table->string('city')->nullable();
            $table->string('postcode')->nullable();
        });
        Schema::create('trading_units', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('vender_id');
            $table->string('status')->default('PENDING');
        });
        Schema::create('trading_unit_job_types', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('trading_id')->nullable();
            $table->unsignedInteger('job_type_id')->nullable();
        });
        Schema::create('job_types', fn (Blueprint $t) => $t->id());

        $first = require database_path('migrations/2026_12_11_000001_create_commercial_discount_entitlements.php');
        $second = require database_path('migrations/2026_12_11_000002_create_founding50_qualification_queue.php');
        $first->up();
        $second->up();
        $third = require database_path('migrations/2026_12_11_000003_add_plan_waiver_to_business_discounts.php');
        $third->up();
        DB::table('users')->insert([['id' => 101], ['id' => 102], ['id' => 103]]);
    }

    /** Seed a beta £15 / standard £100 Essentials-style plan and an awarded membership. */
    private function givenDiscountedBusiness(int $businessId = 101): void
    {
        $planId = DB::table('commercial_subscription_plans')->insertGetId([
            'name' => 'Essentials', 'code' => 'essentials', 'currency' => 'GBP', 'billing_interval' => 'month',
        ]);
        $beta = DB::table('commercial_plan_prices')->insertGetId([
            'plan_id' => $planId, 'phase' => 'beta', 'price_type' => 'base', 'amount_minor' => 1500,
        ]);
        $standard = DB::table('commercial_plan_prices')->insertGetId([
            'plan_id' => $planId, 'phase' => 'standard', 'price_type' => 'base', 'amount_minor' => 10000,
        ]);
        DB::table('business_subscriptions')->insert([
            'business_id' => $businessId, 'plan_id' => $planId, 'price_id' => $standard,
            'product_area' => 'motonos', 'access_status' => 'active', 'starts_at' => '2026-12-05 00:00:00',
            'activated_at' => '2026-12-05 00:00:00',
        ]);
        $programme = DB::table('discount_programmes')->where('code', 'founding_50')->first();
        DB::table('business_discounts')->insert([
            'programme_id' => $programme->id, 'programme_version_id' => 1,
            'business_id' => $businessId, 'membership_number' => 1, 'rate_bps' => 3000,
            'status' => 'awarded_pending_post_beta', 'qualified_at' => '2026-12-05 10:00:00',
            'effective_from' => '2026-12-05 10:00:00', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function quote(int $minor, string $charge, ?int $priceId = null, string $at = self::EFFECTIVE): array
    {
        $subscription = DB::table('business_subscriptions')->where('business_id', 101)->first();
        $model = new \App\Models\Commercial\BusinessSubscription();
        $model->forceFill((array) $subscription);
        if ($priceId !== null) {
            $model->price_id = $priceId;
        }

        return app(BusinessDiscounts::class)
            ->quote($model, $minor, $charge, 0, CarbonImmutable::parse($at, 'UTC'));
    }

    public function test_first_eligible_business_is_awarded_with_the_30_percent_policy(): void
    {
        $programme = DB::table('discount_programmes')->where('code', 'founding_50')->first();
        DB::table('discount_programmes')->where('id', $programme->id)->update(['status' => 'accepting']);
        DB::table('founding50_qualifications')->insert([
            'business_id' => 101, 'programme_version_id' => 1, 'completed_at' => '2026-12-05 10:00:00', 'evidence' => '{}',
        ]);

        self::assertSame(1, app(Founding50AllocationService::class)->allocate());
        $this->assertDatabaseHas('business_discounts', [
            'business_id' => 101, 'rate_bps' => 3000, 'status' => 'awarded_pending_post_beta',
            'membership_number' => 1, 'effective_from' => '2026-12-05 10:00:00',
        ]);
    }

    public function test_51st_qualifying_business_is_not_awarded(): void
    {
        $programme = DB::table('discount_programmes')->where('code', 'founding_50')->first();
        DB::table('discount_programmes')->where('id', $programme->id)->update(['status' => 'accepting', 'original_awards' => 50]);
        DB::table('founding50_qualifications')->insert([
            'business_id' => 102, 'programme_version_id' => 1, 'completed_at' => '2026-12-05 10:00:00', 'evidence' => '{}',
        ]);

        self::assertSame(0, app(Founding50AllocationService::class)->allocate());
        $this->assertDatabaseCount('business_discounts', 0);
    }

    public function test_allocation_is_idempotent_across_runs(): void
    {
        $programme = DB::table('discount_programmes')->where('code', 'founding_50')->first();
        DB::table('discount_programmes')->where('id', $programme->id)->update(['status' => 'accepting']);
        foreach ([101, 102] as $id) {
            DB::table('founding50_qualifications')->insert([
                'business_id' => $id, 'programme_version_id' => 1, 'completed_at' => '2026-12-05 10:00:00', 'evidence' => '{}',
            ]);
        }

        $allocation = app(Founding50AllocationService::class);
        self::assertSame(2, $allocation->allocate());
        self::assertSame(0, $allocation->allocate());
        $this->assertDatabaseCount('business_discounts', 2);
        $this->assertDatabaseCount('discount_events', 2);
    }

    public function test_beta_and_post_beta_charges_are_discounted_from_their_own_bases(): void
    {
        $this->givenDiscountedBusiness();

        $standardQuote = $this->quote(10000, 'base_subscription', at: '2027-05-02 00:00:00');
        self::assertSame(3000, $standardQuote['discount_minor']);
        self::assertSame(7000, $standardQuote['discounted_minor']);

        $betaPrice = DB::table('commercial_plan_prices')->where('phase', 'beta')->value('id');
        $betaQuote = $this->quote(1500, 'base_subscription', (int) $betaPrice, at: '2027-01-15 00:00:00');
        self::assertSame(1050, $betaQuote['discounted_minor'], 'Beta charges are discounted from the beta price.');
    }

    public function test_discount_applies_immediately_from_qualification_during_beta(): void
    {
        $this->givenDiscountedBusiness();
        $betaPrice = DB::table('commercial_plan_prices')->where('phase', 'beta')->value('id');

        $after = $this->quote(1500, 'base_subscription', (int) $betaPrice, at: '2026-12-06 00:00:00');
        self::assertSame(1050, $after['discounted_minor']);

        $before = $this->quote(1500, 'base_subscription', (int) $betaPrice, at: '2026-12-04 00:00:00');
        self::assertSame(0, $before['discount_minor'], 'No discount before the qualification date.');
    }

    public function test_trade_unit_and_recurring_add_on_charges_receive_the_discount(): void
    {
        $this->givenDiscountedBusiness();

        self::assertSame(1050, $this->quote(1500, 'additional_trade_unit')['discounted_minor']);
        self::assertSame(1400, $this->quote(2000, 'recurring_add_on')['discounted_minor']);
    }

    public function test_booking_payment_usage_and_transaction_fees_never_receive_the_discount(): void
    {
        $this->givenDiscountedBusiness();

        foreach (['hub_booking_fee', 'payment_processing_fee', 'usage_charge', 'transaction_fee'] as $charge) {
            self::assertSame(0, $this->quote(1000, $charge)['discount_minor'], "Charge {$charge} must not be discounted.");
        }
    }

    public function test_entitlement_follows_the_business_across_plan_upgrades_and_downgrades(): void
    {
        $this->givenDiscountedBusiness();
        $upgradePlanId = DB::table('commercial_subscription_plans')->insertGetId([
            'name' => 'Connected', 'code' => 'connected', 'currency' => 'GBP', 'billing_interval' => 'month',
        ]);
        $upgradePrice = DB::table('commercial_plan_prices')->insertGetId([
            'plan_id' => $upgradePlanId, 'phase' => 'standard', 'price_type' => 'base', 'amount_minor' => 15000,
        ]);

        DB::table('business_subscriptions')->where('business_id', 101)->update(['plan_id' => $upgradePlanId, 'price_id' => $upgradePrice]);
        $quote = $this->quote(15000, 'base_subscription');
        self::assertSame(10500, $quote['discounted_minor']);
        self::assertSame(3000, $quote['discount_rate_bps']);
    }

    public function test_registration_without_an_activated_subscription_does_not_qualify(): void
    {
        $owner = (new User())->forceFill(['id' => 101, 'vender_id' => 0, 'application_status' => 'ACCEPTED']);
        $evidence = app(Founding50EligibilityService::class)->evaluate($owner->id);

        self::assertFalse($evidence['eligible']);
        self::assertSame('subscription_not_activated', $evidence['reason']);
    }

    public function test_subscription_without_required_setup_does_not_qualify(): void
    {
        $programme = DB::table('discount_programmes')->where('code', 'founding_50')->first();
        DB::table('discount_programmes')->where('id', $programme->id)->update(['status' => 'accepting']);
        DB::table('discount_programme_versions')->where('id', 1)->update([
            'qualification_starts_at' => '2026-12-01 00:00:00', 'qualification_ends_at' => '2027-04-30 23:00:00',
            'discount_effective_at' => self::EFFECTIVE,
        ]);
        $planId = DB::table('commercial_subscription_plans')->insertGetId([
            'name' => 'Essentials', 'code' => 'essentials', 'currency' => 'GBP', 'billing_interval' => 'month',
        ]);
        DB::table('business_subscriptions')->insert([
            'business_id' => 101, 'plan_id' => $planId, 'product_area' => 'motonos', 'access_status' => 'active',
            'activated_at' => '2026-12-05 00:00:00', 'starts_at' => '2026-12-05 00:00:00',
        ]);

        $evidence = app(Founding50EligibilityService::class)->evaluate(101);
        self::assertFalse($evidence['eligible']);
        self::assertSame('pending_setup', $evidence['reason']);
        self::assertFalse($evidence['requirements']['operations_workspace']);
    }

    public function test_cancellation_within_thirty_days_retains_and_later_forfeits(): void
    {
        $retention = app(Founding50RetentionService::class);
        $cancelled = CarbonImmutable::parse('2027-06-01 09:00:00', 'UTC');

        self::assertSame(Founding50RetentionService::GRACE_PERIOD, $retention->evaluate($cancelled, $cancelled->addDays(3)));
        self::assertSame(Founding50RetentionService::RESTORED, $retention->evaluate($cancelled, $cancelled->addDays(29), $cancelled->addDays(20)));
        self::assertSame(Founding50RetentionService::FORFEITED, $retention->evaluate($cancelled, $cancelled->addDays(31), $cancelled->addDays(31)));
        self::assertSame(Founding50RetentionService::FORFEITED, $retention->evaluate($cancelled, $cancelled->addDays(60)));
    }

    public function test_frontend_quote_matches_backend_discount_math_for_each_approved_plan(): void
    {
        $this->givenDiscountedBusiness();
        $calculator = app(\App\Services\Commercial\DiscountCalculationService::class);

        // The register card previews use the identical service call the invoice path uses.
        foreach (['essentials' => 10000, 'discovery' => 4000, 'classic' => 12000, 'connected' => 15000] as $code => $standard) {
            $quote = $calculator->calculate($standard, 'base_subscription', 0,
                [['programme_id' => 1, 'rate_bps' => Founding50EligibilityService::RATE_BPS]]);
            self::assertSame(intdiv($standard * 70, 100), $quote['discounted_minor'], "{$code} post-beta price");
        }

        // Beta prices use the beta base: Essentials £15 -> £10.50.
        $betaQuote = $calculator->calculate(1500, 'base_subscription', 0,
            [['programme_id' => 1, 'rate_bps' => Founding50EligibilityService::RATE_BPS]]);
        self::assertSame(1050, $betaQuote['discounted_minor']);

        // And the entitlement-backed quote agrees for the real standard base price row.
        self::assertSame(7000, $this->quote(10000, 'base_subscription', at: '2027-05-02 00:00:00')['discounted_minor']);
    }
}
