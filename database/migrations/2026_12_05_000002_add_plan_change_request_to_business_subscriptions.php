<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('business_subscriptions', function (Blueprint $table) {
            $table->foreignId('requested_plan_id')->nullable();
            $table->foreign('requested_plan_id', 'business_sub_requested_plan_fk')
                ->references('id')->on('commercial_subscription_plans')->restrictOnDelete();
            $table->timestamp('plan_change_requested_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('business_subscriptions', function (Blueprint $table) {
            $table->dropForeign('business_sub_requested_plan_fk');
            $table->dropColumn(['requested_plan_id', 'plan_change_requested_at']);
        });
    }
};
