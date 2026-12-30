<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('trading_unit_hub_profiles')) {
            Schema::table('trading_unit_hub_profiles', function (Blueprint $table) {
                if (!Schema::hasColumn('trading_unit_hub_profiles', 'google_review_url')) {
                    $table->string('google_review_url')->nullable()->after('trust_pilot');
                }
                if (!Schema::hasColumn('trading_unit_hub_profiles', 'google_rating')) {
                    $table->decimal('google_rating', 3, 1)->nullable()->after('google_review_url');
                }
                if (!Schema::hasColumn('trading_unit_hub_profiles', 'google_review_count')) {
                    $table->unsignedInteger('google_review_count')->nullable()->after('google_rating');
                }
                if (!Schema::hasColumn('trading_unit_hub_profiles', 'trustpilot_rating')) {
                    $table->decimal('trustpilot_rating', 3, 1)->nullable()->after('google_review_count');
                }
                if (!Schema::hasColumn('trading_unit_hub_profiles', 'trustpilot_review_count')) {
                    $table->unsignedInteger('trustpilot_review_count')->nullable()->after('trustpilot_rating');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('trading_unit_hub_profiles')) {
            Schema::table('trading_unit_hub_profiles', function (Blueprint $table) {
                $cols = array_filter([
                    'google_review_url',
                    'google_rating',
                    'google_review_count',
                    'trustpilot_rating',
                    'trustpilot_review_count',
                ], fn ($col) => Schema::hasColumn('trading_unit_hub_profiles', $col));

                if (!empty($cols)) {
                    $table->dropColumn($cols);
                }
            });
        }
    }
};
