<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Commercial\PromotionalDiscountService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class VendorPromoRedemptionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'commercial_billing.mode' => 'test',
        ]);
        DB::purge('sqlite');

        Schema::create('users', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('vender_id')->default(0);
            $table->string('application_status')->default('ACCEPTED');
        });
        Schema::create('vendor_profiles', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('vender_id');
            $table->string('company_name')->nullable();
        });
        Schema::create('business_subscriptions', function (Blueprint $table) {
            $table->id();
            $table->integer('business_id');
            $table->unsignedInteger('plan_id')->nullable();
            $table->string('product_area');
            $table->string('access_status');
            $table->dateTime('starts_at');
            $table->dateTime('ends_at')->nullable();
        });
        // The global view composer plucks settings and services even for error pages.
        Schema::create('settings', function (Blueprint $table) {
            $table->increments('id');
            $table->string('key');
            $table->text('value')->nullable();
        });
        Schema::create('services', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('parent_id')->default(0);
            $table->string('name')->nullable();
        });

        $first = require database_path('migrations/2026_12_11_000001_create_commercial_discount_entitlements.php');
        $second = require database_path('migrations/2026_12_11_000002_create_founding50_qualification_queue.php');
        $first->up();
        $second->up();
        $third = require database_path('migrations/2026_12_11_000003_add_plan_waiver_to_business_discounts.php');
        $third->up();
        DB::table('users')->insert([['id' => 101], ['id' => 102]]);
        DB::table('vendor_profiles')->insert([
            ['vender_id' => 101, 'company_name' => 'Alpha Motors'],
            ['vender_id' => 102, 'company_name' => 'Beta Garage'],
        ]);
        foreach ([101, 102] as $id) {
            DB::table('business_subscriptions')->insert([
                'business_id' => $id, 'plan_id' => 1, 'product_area' => 'motonos',
                'access_status' => 'active', 'starts_at' => '2026-12-01 00:00:00',
            ]);
        }
    }

    private function createPromo(array $overrides = []): void
    {
        app(PromotionalDiscountService::class)->create(array_merge([
            'name' => 'Winter offer', 'code' => 'winter25', 'percentage' => 30,
            'months' => null, 'plan_ids' => [], 'max_redemptions' => null,
            'expires_on' => null, 'business_id' => null, 'reason' => 'Test promotion.',
        ], $overrides), 1);
    }

    public function test_business_can_apply_a_promotion_code_from_billing(): void
    {
        $this->createPromo();

        $response = $this->actingAs(User::find(101))
            ->post(route('vender.commercial.billing.promotion'), ['promo_code' => 'WINTER25']);

        $response->assertRedirect(route('vender.commercial.billing'));
        $response->assertSessionHas('billing_message', 'Promotion code applied to your business.');
        $this->assertDatabaseHas('business_discounts', [
            'business_id' => 101, 'status' => 'active', 'rate_bps' => 3000, 'plan_restriction_waived' => false,
        ]);
    }

    public function test_restricted_code_reports_the_reserved_business(): void
    {
        $this->createPromo(['business_id' => 101]);

        $response = $this->actingAs(User::find(102))
            ->post(route('vender.commercial.billing.promotion'), ['promo_code' => 'winter25']);

        $response->assertSessionHasErrors('promo_code');
        self::assertStringContainsString('reserved for Alpha Motors (#101)', session('errors')->first('promo_code'));
        $this->assertDatabaseCount('business_discounts', 0);
    }

    public function test_plan_restricted_code_reports_the_plan_gate(): void
    {
        $this->createPromo(['plan_ids' => [2]]);

        $response = $this->actingAs(User::find(101))
            ->post(route('vender.commercial.billing.promotion'), ['promo_code' => 'winter25']);

        $response->assertSessionHasErrors('promo_code');
        self::assertStringContainsString('not available on your current plan', session('errors')->first('promo_code'));
    }

    public function test_promotion_route_is_unavailable_outside_test_mode(): void
    {
        config(['commercial_billing.mode' => 'live']);

        $this->actingAs(User::find(101))
            ->post(route('vender.commercial.billing.promotion'), ['promo_code' => 'winter25'])
            ->assertNotFound();
    }
}