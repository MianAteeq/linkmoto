<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Commercial\Founding50AllocationService;
use App\Services\Commercial\PromotionalDiscountService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class CommercialDiscountEntitlementsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Schema::create('users', fn (Blueprint $table) => $table->increments('id'));
        Schema::create('business_subscriptions', function (Blueprint $table) {
            $table->id();
            $table->integer('business_id');
            $table->string('product_area');
            $table->string('access_status');
            $table->dateTime('starts_at');
            $table->dateTime('ends_at')->nullable();
        });
        $first = require database_path('migrations/2026_12_11_000001_create_commercial_discount_entitlements.php');
        $second = require database_path('migrations/2026_12_11_000002_create_founding50_qualification_queue.php');
        $first->up();
        $second->up();
        $third = require database_path('migrations/2026_12_11_000003_add_plan_waiver_to_business_discounts.php');
        $third->up();
        DB::table('users')->insert([['id' => 101], ['id' => 102], ['id' => 103]]);
    }

    public function test_last_place_uses_completion_order_and_business_id_and_is_never_recycled(): void
    {
        $programme = DB::table('discount_programmes')->where('code', 'founding_50')->first();
        $policy = DB::table('discount_programme_versions')->where('programme_id', $programme->id)->first();
        DB::table('discount_programmes')->where('id', $programme->id)->update(['status' => 'accepting', 'original_awards' => 49]);
        DB::table('discount_programme_versions')->where('id', $policy->id)->update(['discount_effective_at' => '2027-02-01 00:00:00']);
        foreach ([102 => '2027-01-01 00:00:00', 103 => '2027-01-02 00:00:00', 101 => '2027-01-01 00:00:00'] as $id => $time) {
            DB::table('founding50_qualifications')->insert([
                'business_id' => $id, 'programme_version_id' => $policy->id, 'completed_at' => $time, 'evidence' => '{}',
            ]);
        }

        $allocation = app(Founding50AllocationService::class);
        self::assertSame(1, $allocation->allocate());
        $this->assertDatabaseHas('business_discounts', ['business_id' => 101, 'membership_number' => 50]);
        DB::table('business_discounts')->update(['status' => 'permanently_forfeited']);
        self::assertSame(0, $allocation->allocate());
        $this->assertDatabaseCount('business_discounts', 1);
        $this->assertDatabaseCount('discount_events', 1);
    }

    public function test_single_use_promotion_is_idempotent_and_does_not_reopen_after_revocation(): void
    {
        $service = app(PromotionalDiscountService::class);
        $service->create([
            'code' => 'one-off', 'name' => 'One-off test', 'percentage' => 100, 'expires_on' => null,
            'max_redemptions' => 1, 'months' => 6, 'plan_ids' => [], 'business_id' => null, 'reason' => 'Test',
        ], 1);
        $owner = (new User())->forceFill(['id' => 101, 'vender_id' => 0, 'application_status' => 'ACCEPTED']);
        $other = (new User())->forceFill(['id' => 102, 'vender_id' => 0, 'application_status' => 'ACCEPTED']);

        $service->redeem($owner, 'ONE-OFF');
        $service->redeem($owner, 'one-off');
        $this->assertDatabaseHas('discount_programmes', ['code' => 'one-off', 'original_awards' => 1]);
        $service->revoke(DB::table('business_discounts')->value('id'), 1, 'Test revocation');
        $this->assertDatabaseCount('discount_events', 2);

        $this->expectException(ValidationException::class);
        $service->redeem($other, 'one-off');
    }
}
