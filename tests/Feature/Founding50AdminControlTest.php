<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Services\Commercial\Founding50AllocationService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class Founding50AdminControlTest extends TestCase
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

        $first = require database_path('migrations/2026_12_11_000001_create_commercial_discount_entitlements.php');
        $second = require database_path('migrations/2026_12_11_000002_create_founding50_qualification_queue.php');
        $first->up();
        $second->up();
        $third = require database_path('migrations/2026_12_11_000003_add_plan_waiver_to_business_discounts.php');
        $third->up();
        DB::table('admins')->insert(['id' => 1, 'name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'secret']);
        DB::table('users')->insert([['id' => 101], ['id' => 102]]);
        $this->actingAs(Admin::find(1), 'admin');
    }

    private function programme(): \stdClass
    {
        return DB::table('discount_programmes')->where('code', 'founding_50')->first();
    }

    private function setStatus(string $status): void
    {
        DB::table('discount_programmes')->where('code', 'founding_50')->update(['status' => $status]);
    }

    private function settingsPayload(array $overrides = []): array
    {
        return array_merge([
            'beta_start' => '2026-12-01',
            'beta_end' => '2027-01-31',
            'activation' => '2027-02-01',
            'rate_percent' => '25',
            'max_members' => '60',
            'retention_days' => '45',
            'reason' => 'Commercial review.',
        ], $overrides);
    }

    private function queueQualification(int $businessId, string $completedAt): void
    {
        DB::table('founding50_qualifications')->insert([
            'business_id' => $businessId, 'programme_version_id' => 1,
            'completed_at' => $completedAt, 'evidence' => '{}',
        ]);
    }

    public function test_settings_are_editable_while_accepting_and_snapshot_a_new_version(): void
    {
        $this->setStatus('accepting');

        $this->put(route('admin.founding50.update'), $this->settingsPayload())
            ->assertRedirect(route('admin.founding50.show'));

        $policy = DB::table('discount_programme_versions')->where('programme_id', $this->programme()->id)
            ->orderByDesc('version')->first();
        self::assertSame(2, (int) $policy->version);
        self::assertSame(2500, (int) $policy->rate_bps);
        self::assertSame(60, (int) $policy->maximum_original_awards);
        self::assertSame(45, (int) $policy->retention_days);
        self::assertSame('accepting', $this->programme()->status);
    }

    public function test_settings_are_editable_while_paused_without_resuming(): void
    {
        $this->setStatus('paused');

        $this->put(route('admin.founding50.update'), $this->settingsPayload())->assertRedirect();

        self::assertSame('paused', $this->programme()->status);
    }

    public function test_stop_pauses_new_awards_but_keeps_awarded_memberships(): void
    {
        $this->setStatus('accepting');
        $this->queueQualification(101, '2026-12-05 10:00:00');
        $allocation = app(Founding50AllocationService::class);
        self::assertSame(1, $allocation->allocate());

        $this->post(route('admin.founding50.stop'), ['confirm_stop' => '1', 'reason' => 'Budget pause.'])
            ->assertRedirect(route('admin.founding50.show'));
        self::assertSame('paused', $this->programme()->status);

        $this->queueQualification(102, '2026-12-06 10:00:00');
        self::assertSame(0, $allocation->allocate());
        $membership = DB::table('business_discounts')->where('business_id', 101)->first();
        self::assertSame(3000, (int) $membership->rate_bps);
        self::assertSame('awarded_pending_post_beta', $membership->status);
        $policy = DB::table('discount_programme_versions')->where('programme_id', $this->programme()->id)
            ->orderByDesc('version')->first();
        self::assertStringContainsString('Programme stopped', $policy->reason);
    }

    public function test_resume_reopens_awards(): void
    {
        $this->setStatus('paused');

        $this->post(route('admin.founding50.resume'), ['confirm_resume' => '1', 'reason' => 'Reopen.'])
            ->assertRedirect(route('admin.founding50.show'));
        self::assertSame('accepting', $this->programme()->status);

        $this->queueQualification(101, '2026-12-05 10:00:00');
        self::assertSame(1, app(Founding50AllocationService::class)->allocate());
    }

    public function test_stop_is_rejected_unless_accepting(): void
    {
        $this->setStatus('draft');

        $this->post(route('admin.founding50.stop'), ['confirm_stop' => '1', 'reason' => 'x'])->assertStatus(409);

        self::assertSame('draft', $this->programme()->status);
    }

    public function test_resume_is_rejected_unless_paused(): void
    {
        $this->setStatus('accepting');

        $this->post(route('admin.founding50.resume'), ['confirm_resume' => '1', 'reason' => 'x'])->assertStatus(409);

        self::assertSame('accepting', $this->programme()->status);
    }

    public function test_stop_requires_confirmation_and_reason(): void
    {
        $this->setStatus('accepting');

        $this->post(route('admin.founding50.stop'), [])->assertSessionHasErrors(['confirm_stop', 'reason']);

        self::assertSame('accepting', $this->programme()->status);
    }

    public function test_invalid_rate_is_rejected_without_a_new_version(): void
    {
        $this->setStatus('accepting');

        $this->put(route('admin.founding50.update'), $this->settingsPayload(['rate_percent' => '120']))
            ->assertSessionHasErrors('rate_percent');

        self::assertSame(1, (int) DB::table('discount_programme_versions')
            ->where('programme_id', $this->programme()->id)->count());
    }
}