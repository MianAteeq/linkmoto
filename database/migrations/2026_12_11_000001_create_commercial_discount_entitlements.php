<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;
use App\Services\Commercial\Founding50EligibilityService;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('discount_programmes', function (Blueprint $table) {
            $table->id();
            $table->string('code', 64)->unique();
            $table->string('name');
            $table->string('status', 32)->default('draft');
            $table->unsignedInteger('original_awards')->default(0);
            $table->timestamps();
        });
        Schema::create('discount_programme_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('programme_id')->constrained('discount_programmes')->restrictOnDelete();
            $table->unsignedInteger('version');
            $table->unsignedSmallInteger('rate_bps');
            $table->unsignedSmallInteger('retention_days')->nullable();
            $table->unsignedInteger('maximum_original_awards')->nullable();
            $table->dateTime('qualification_starts_at')->nullable();
            $table->dateTime('qualification_ends_at')->nullable();
            $table->dateTime('discount_effective_at')->nullable();
            $table->json('eligible_charge_types');
            $table->json('policy')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->text('reason');
            $table->timestamp('created_at');
            $table->unique(['programme_id', 'version'], 'discount_programme_version_unique');
        });
        Schema::create('business_discounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('programme_id')->constrained('discount_programmes')->restrictOnDelete();
            $table->unsignedBigInteger('programme_version_id');
            $table->foreign('programme_version_id', 'business_discount_version_fk')->references('id')
                ->on('discount_programme_versions')->restrictOnDelete();
            $table->unsignedInteger('business_id');
            $table->foreign('business_id', 'business_discount_business_fk')->references('id')->on('users')->restrictOnDelete();
            $table->unsignedInteger('membership_number')->nullable();
            $table->unsignedSmallInteger('rate_bps');
            $table->string('status', 48);
            $table->dateTime('qualified_at')->nullable();
            $table->dateTime('effective_from')->nullable();
            $table->dateTime('effective_until')->nullable();
            $table->dateTime('effective_cancelled_at')->nullable();
            $table->dateTime('retention_expires_at')->nullable();
            $table->dateTime('forfeited_at')->nullable();
            $table->json('qualification_evidence')->nullable();
            $table->timestamps();
            $table->unique(['programme_id', 'business_id'], 'business_discount_programme_unique');
            $table->unique(['programme_id', 'membership_number'], 'business_discount_membership_unique');
            $table->index(['status', 'retention_expires_at'], 'business_discount_retention_index');
        });
        Schema::create('discount_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_discount_id')->constrained('business_discounts')->restrictOnDelete();
            $table->string('operation_reference', 160)->unique();
            $table->string('event_type', 48);
            $table->string('previous_status', 48)->nullable();
            $table->string('new_status', 48)->nullable();
            $table->unsignedBigInteger('performed_by')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('created_at');
        });

        $programme = DB::table('discount_programmes')->insertGetId([
            'code' => Founding50EligibilityService::CODE,
            'name' => 'Founding 50',
            'status' => 'draft',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        DB::table('discount_programme_versions')->insert([
            'programme_id' => $programme,
            'version' => 1,
            'rate_bps' => Founding50EligibilityService::RATE_BPS,
            'retention_days' => Founding50EligibilityService::RETENTION_DAYS,
            'maximum_original_awards' => Founding50EligibilityService::MAX_MEMBERS,
            'eligible_charge_types' => json_encode(['base_subscription', 'additional_trade_unit', 'recurring_add_on'], JSON_THROW_ON_ERROR),
            'reason' => 'Initial draft commercial policy. Qualification dates and allocation priority await approval.',
            'created_at' => now('UTC'),
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('discount_events');
        Schema::dropIfExists('business_discounts');
        Schema::dropIfExists('discount_programme_versions');
        Schema::dropIfExists('discount_programmes');
    }
};
