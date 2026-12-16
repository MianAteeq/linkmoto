<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasColumn('business_discounts', 'plan_restriction_waived')) {
            Schema::table('business_discounts', function (Blueprint $table) {
                $table->boolean('plan_restriction_waived')->default(false)->after('status');
            });
        }
        // Admin assignments are explicit grants: redeem() bypasses the plan allow-list for them,
        // so pricing must honour that bypass too. Backfill rows the audit trail records as assigned.
        DB::table('business_discounts')->whereIn('id', DB::table('discount_events')
            ->where('event_type', 'assigned')->select('business_discount_id'))
            ->update(['plan_restriction_waived' => true]);
    }

    public function down(): void
    {
        if (Schema::hasColumn('business_discounts', 'plan_restriction_waived')) {
            Schema::table('business_discounts', function (Blueprint $table) {
                $table->dropColumn('plan_restriction_waived');
            });
        }
    }
};