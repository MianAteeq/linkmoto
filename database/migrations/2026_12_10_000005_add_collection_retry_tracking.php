<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // Retry / failure tracking for the deferred collection schedule. The invoice is created and
        // finalized without being charged; the scheduler collects it once `due_date` arrives and
        // backs off between attempts until `payment_attempts` reaches the configured maximum.
        if (!Schema::hasColumn('commercial_scheduled_collections', 'due_date')) {
            Schema::table('commercial_scheduled_collections', function (Blueprint $table) {
                $table->timestamp('due_date')->nullable()->after('collect_at');
                $table->timestamp('next_attempt_at')->nullable()->after('first_attempt_at');
                $table->timestamp('last_attempt_at')->nullable()->after('next_attempt_at');
                $table->unsignedTinyInteger('payment_attempts')->default(0)->after('last_attempt_at');
                $table->string('failure_reason')->nullable()->after('payment_attempts');
                $table->index(['status', 'next_attempt_at'], 'scheduled_collection_retry_index');
            });
        }

        // Surface the due date on the invoice projection used by Billing history.
        if (!Schema::hasColumn('commercial_subscription_invoices', 'due_date')) {
            Schema::table('commercial_subscription_invoices', function (Blueprint $table) {
                $table->timestamp('due_date')->nullable()->after('period_end');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('commercial_scheduled_collections', 'due_date')) {
            Schema::table('commercial_scheduled_collections', function (Blueprint $table) {
                $table->dropIndex('scheduled_collection_retry_index');
                $table->dropColumn(['due_date', 'next_attempt_at', 'last_attempt_at', 'payment_attempts', 'failure_reason']);
            });
        }
        if (Schema::hasColumn('commercial_subscription_invoices', 'due_date')) {
            Schema::table('commercial_subscription_invoices', function (Blueprint $table) {
                $table->dropColumn('due_date');
            });
        }
    }
};
