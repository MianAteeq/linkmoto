<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\User;
use App\Services\Commercial\PromotionalDiscountService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class PromotionalAdminPageTest extends TestCase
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

        Schema::create('admins', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name')->nullable();
            $table->string('email')->nullable();
            $table->string('password')->nullable();
        });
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
        Schema::create('commercial_subscription_plans', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('code');
        });
        // The admin layout composer plucks settings; the sidebar gates on Spatie permissions.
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
        Schema::create('permissions', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name');
            $table->string('guard_name');
        });
        Schema::create('roles', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name');
            $table->string('guard_name');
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

        $first = require database_path('migrations/2026_12_11_000001_create_commercial_discount_entitlements.php');
        $second = require database_path('migrations/2026_12_11_000002_create_founding50_qualification_queue.php');
        $first->up();
        $second->up();
        $third = require database_path('migrations/2026_12_11_000003_add_plan_waiver_to_business_discounts.php');
        $third->up();
        DB::table('admins')->insert(['id' => 1, 'name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'secret']);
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
        $this->actingAs(Admin::find(1), 'admin');
    }

    private function createPromo(array $overrides = []): void
    {
        app(PromotionalDiscountService::class)->create(array_merge([
            'name' => 'Winter offer', 'code' => 'winter25', 'percentage' => 30,
            'months' => null, 'plan_ids' => [], 'max_redemptions' => null,
            'expires_on' => null, 'business_id' => null, 'reason' => 'Test promotion.',
        ], $overrides), 1);
    }

    private function assign(string $code, int $businessId): void
    {
        app(PromotionalDiscountService::class)->redeem(User::find($businessId), $code, 1, 'Test assignment.');
    }

    private function programmeId(string $code): int
    {
        return (int) DB::table('discount_programmes')->where('code', $code)->value('id');
    }

    private function tableHtml(string $content): string
    {
        return substr($content, (int) strpos($content, '<table'));
    }

    public function test_index_lists_catalogue_terms_usage_and_redemption_details(): void
    {
        $this->createPromo(['max_redemptions' => 2, 'months' => 6]);
        $this->assign('winter25', 101);

        $response = $this->get(route('admin.promotions.index'));

        $response->assertOk();
        $response->assertSee('winter25');
        $response->assertSee('Alpha Motors');
        $response->assertSee('1 of 2 redemptions used');
        $response->assertSee('6 months');
        $response->assertSee('30%');
        $response->assertSee('Total redemptions');
    }

    public function test_index_search_and_status_filters_narrow_redemptions(): void
    {
        $this->createPromo();
        $this->assign('winter25', 101);
        $this->assign('winter25', 102);
        $revokedId = DB::table('business_discounts')->where('business_id', 102)->value('id');
        app(PromotionalDiscountService::class)->revoke((int) $revokedId, 1, 'Test revoke.');

        $table = $this->tableHtml($this->get(route('admin.promotions.index', ['q' => 'Beta']))->getContent());
        self::assertStringContainsString('Beta Garage', $table);
        self::assertStringNotContainsString('Alpha Motors', $table);

        $table = $this->tableHtml($this->get(route('admin.promotions.index', ['status' => 'revoked']))->getContent());
        self::assertStringContainsString('Beta Garage', $table);
        self::assertStringNotContainsString('Alpha Motors', $table);
        self::assertStringContainsString('Revoked', $table);

        $this->get(route('admin.promotions.index', ['q' => 'nomatch']))
            ->assertSee('No redemptions match this filter');
    }

    public function test_expired_and_full_promotions_cannot_be_assigned_from_select(): void
    {
        $this->createPromo([
            'code' => 'expired1', 'name' => 'Expired offer',
            'expires_on' => CarbonImmutable::now('Europe/London')->subDay()->toDateString(),
        ]);
        $this->createPromo(['code' => 'full1', 'name' => 'Full offer', 'max_redemptions' => 1]);
        $this->assign('full1', 101);

        $response = $this->get(route('admin.promotions.index'));

        $response->assertSee('— expired');
        $response->assertSee('— full');
        $response->assertSee('Expired');
        $response->assertSee('Full');
    }

    public function test_management_forms_are_disabled_outside_test_mode(): void
    {
        $this->createPromo();
        config(['commercial_billing.mode' => 'live']);

        $response = $this->get(route('admin.promotions.index'));

        $response->assertSee('Promotion creation, assignment and revocation require test billing mode');
        self::assertMatchesRegularExpression('/<fieldset\s+disabled\s*>/', $response->getContent());
    }

    public function test_assign_rejections_name_the_exact_gate_that_blocked(): void
    {
        $this->createPromo(['code' => 'reserved1', 'business_id' => 101]);
        $this->createPromo(['code' => 'gone1', 'expires_on' => CarbonImmutable::now('Europe/London')->subDay()->toDateString()]);
        $this->createPromo(['code' => 'capped1', 'max_redemptions' => 1]);
        $this->assign('capped1', 101);

        $cases = [
            ['reserved1', 102, 'reserved for Alpha Motors (#101)'],
            ['gone1', 101, 'expired on'],
            ['capped1', 102, 'reached its redemption limit'],
            ['nosuchcode', 101, 'not recognised'],
        ];
        foreach ($cases as [$code, $businessId, $expected]) {
            try {
                $this->assign($code, $businessId);
                self::fail('Expected rejection for ' . $code);
            } catch (ValidationException $e) {
                self::assertStringContainsString($expected, $e->errors()['promo_code'][0]);
            }
        }
    }

    public function test_assign_select_flags_business_restricted_promotions(): void
    {
        $this->createPromo(['code' => 'reserved1', 'business_id' => 101]);

        $response = $this->get(route('admin.promotions.index'));

        $response->assertSee('data-restricted="101"', false);
        $response->assertSee('Alpha Motors (#101) only');
        $response->assertSee('assign-guard-note', false);
    }

    public function test_admin_assigned_promotion_prices_even_when_plan_restricted(): void
    {
        // Business 101 subscribes to plan 1; the promotion only lists plan 2.
        $this->createPromo(['code' => 'vip100', 'percentage' => 100, 'plan_ids' => [2]]);
        $this->assign('vip100', 101);

        $this->assertDatabaseHas('business_discounts', [
            'business_id' => 101, 'plan_restriction_waived' => true,
        ]);
        $subscription = \App\Models\Commercial\BusinessSubscription::where('business_id', 101)->first();
        $quote = app(\App\Services\Commercial\BusinessDiscounts::class)
            ->quote($subscription, 2500, 'base_subscription', 0, CarbonImmutable::now('UTC'));

        self::assertSame(10000, $quote['discount_rate_bps']);
        self::assertSame(0, $quote['payable_minor']);
    }

    public function test_creating_a_promotion_without_a_code_generates_one_from_the_name(): void
    {
        $this->from(route('admin.promotions.index'))
            ->post(route('admin.promotions.store'), [
                'name' => 'Winter Launch Offer', 'percentage' => 25, 'reason' => 'Seasonal push.',
            ])->assertRedirect(route('admin.promotions.index'));

        self::assertSame('winter-launch-offer', DB::table('discount_programmes')->where('name', 'Winter Launch Offer')->value('code'));
    }

    public function test_a_promotion_is_assigned_from_the_catalogue_without_any_code(): void
    {
        $this->createPromo();
        $this->from(route('admin.promotions.index'))
            ->post(route('admin.promotions.assign'), [
                'programme_id' => $this->programmeId('winter25'), 'business_id' => 101, 'reason' => 'Goodwill gesture.',
            ])->assertRedirect(route('admin.promotions.index'));

        $this->assertDatabaseHas('business_discounts', [
            'business_id' => 101, 'programme_id' => $this->programmeId('winter25'),
            'status' => 'active', 'plan_restriction_waived' => true,
        ]);
        $this->get(route('admin.promotions.index'))->assertSee('Winter offer');
    }

    public function test_assigning_by_id_reports_the_programme_field_when_unavailable(): void
    {
        $this->createPromo(['code' => 'gone1', 'expires_on' => CarbonImmutable::now('Europe/London')->subDay()->toDateString()]);

        $this->post(route('admin.promotions.assign'), [
            'programme_id' => $this->programmeId('gone1'), 'business_id' => 101, 'reason' => 'Too late.',
        ])->assertSessionHasErrors('programme_id');

        $this->assertDatabaseMissing('business_discounts', ['business_id' => 101, 'programme_id' => $this->programmeId('gone1')]);
    }

    public function test_editing_a_promotion_versions_the_terms_without_changing_existing_awards(): void
    {
        $this->createPromo(['percentage' => 30]);
        $programmeId = $this->programmeId('winter25');
        $this->assign('winter25', 101);

        $this->from(route('admin.promotions.index'))
            ->post(route('admin.promotions.update', $programmeId), [
                'edit' => [$programmeId => [
                    'name' => 'Spring offer', 'percentage' => 50, 'months' => 3, 'plan_ids' => [], 'reason' => 'Budget increased.',
                ]],
            ])->assertRedirect(route('admin.promotions.index'));

        $latest = DB::table('discount_programme_versions')->where('programme_id', $programmeId)->latest('version')->first();
        self::assertSame(2, (int) $latest->version);
        self::assertSame(5000, (int) $latest->rate_bps);
        self::assertSame('Spring offer', DB::table('discount_programmes')->where('id', $programmeId)->value('name'));
        // The business that already redeemed keeps the rate it was granted.
        self::assertSame(3000, (int) DB::table('business_discounts')->where('business_id', 101)->value('rate_bps'));
        // A fresh assignment picks up the edited terms, including the new duration.
        $this->post(route('admin.promotions.assign'), [
            'programme_id' => $programmeId, 'business_id' => 102, 'reason' => 'Assigned after the edit.',
        ]);
        $row = DB::table('business_discounts')->where('business_id', 102)->first();
        self::assertSame(5000, (int) $row->rate_bps);
        self::assertNotSame($latest->id, (int) DB::table('business_discounts')->where('business_id', 101)->value('programme_version_id'));
        self::assertSame($latest->id, (int) $row->programme_version_id);
    }

    public function test_invalid_edit_terms_are_rejected_without_adding_a_version(): void
    {
        $this->createPromo();
        $programmeId = $this->programmeId('winter25');

        $this->from(route('admin.promotions.index'))
            ->post(route('admin.promotions.update', $programmeId), [
                'edit' => [$programmeId => ['name' => 'Winter offer', 'percentage' => 250, 'plan_ids' => [999]]],
            ])->assertRedirect(route('admin.promotions.index'))
            ->assertSessionHasErrors([
                "edit.$programmeId.percentage", "edit.$programmeId.reason", "edit.$programmeId.plan_ids.0",
            ]);

        self::assertSame(1, DB::table('discount_programme_versions')->where('programme_id', $programmeId)->count());
    }

    public function test_founding_fifty_is_not_editable_or_assignable_from_the_promotion_page(): void
    {
        // The entitlements migration seeds the founding_50 programme, so it is reused rather than
        // inserted: it must stay invisible to the promotion write paths.
        $programmeId = $this->programmeId('founding_50');
        self::assertGreaterThan(0, $programmeId);
        $originalName = DB::table('discount_programmes')->where('id', $programmeId)->value('name');

        $this->from(route('admin.promotions.index'))
            ->post(route('admin.promotions.update', $programmeId), [
                'edit' => [$programmeId => ['name' => 'Rewritten', 'percentage' => 90, 'reason' => 'Not allowed.']],
            ])->assertNotFound();
        $this->post(route('admin.promotions.assign'), [
            'programme_id' => $programmeId, 'business_id' => 101, 'reason' => 'Not allowed.',
        ])->assertSessionHasErrors('programme_id');

        self::assertSame($originalName, DB::table('discount_programmes')->where('id', $programmeId)->value('name'));
        self::assertDatabaseMissing('business_discounts', ['business_id' => 101, 'programme_id' => $programmeId]);
    }

    public function test_the_page_offers_an_edit_form_per_promotion_without_a_code_in_the_assign_list(): void
    {
        $this->createPromo(['name' => 'Editable offer']);

        $content = $this->get(route('admin.promotions.index'))->getContent();

        self::assertStringContainsString('name="programme_id"', $content);
        self::assertStringContainsString('name="edit['.$this->programmeId('winter25').'][percentage]"', $content);
        self::assertStringContainsString('Generated from the name', $content);
    }
}