<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('booking_transactions')) {
            Schema::table('booking_transactions', function (Blueprint $table) {
                if (!Schema::hasColumn('booking_transactions', 'payment_link_url')) {
                    $table->text('payment_link_url')->nullable()->after('payment_ref');
                }
                if (!Schema::hasColumn('booking_transactions', 'stripe_session_id')) {
                    $table->string('stripe_session_id', 255)->nullable()->after('payment_link_url');
                }
                if (!Schema::hasColumn('booking_transactions', 'payment_link_status')) {
                    $table->string('payment_link_status', 50)->nullable()->after('stripe_session_id');
                }
            });
        }

        if (Schema::hasTable('deposits')) {
            Schema::table('deposits', function (Blueprint $table) {
                if (!Schema::hasColumn('deposits', 'payment_link_url')) {
                    $table->text('payment_link_url')->nullable()->after('note');
                }
                if (!Schema::hasColumn('deposits', 'stripe_session_id')) {
                    $table->string('stripe_session_id', 255)->nullable()->after('payment_link_url');
                }
                if (!Schema::hasColumn('deposits', 'payment_link_status')) {
                    $table->string('payment_link_status', 50)->nullable()->after('stripe_session_id');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('booking_transactions')) {
            Schema::table('booking_transactions', function (Blueprint $table) {
                $cols = array_values(array_filter([
                    Schema::hasColumn('booking_transactions', 'payment_link_url') ? 'payment_link_url' : null,
                    Schema::hasColumn('booking_transactions', 'stripe_session_id') ? 'stripe_session_id' : null,
                    Schema::hasColumn('booking_transactions', 'payment_link_status') ? 'payment_link_status' : null,
                ]));
                if (!empty($cols)) {
                    $table->dropColumn($cols);
                }
            });
        }

        if (Schema::hasTable('deposits')) {
            Schema::table('deposits', function (Blueprint $table) {
                $cols = array_values(array_filter([
                    Schema::hasColumn('deposits', 'payment_link_url') ? 'payment_link_url' : null,
                    Schema::hasColumn('deposits', 'stripe_session_id') ? 'stripe_session_id' : null,
                    Schema::hasColumn('deposits', 'payment_link_status') ? 'payment_link_status' : null,
                ]));
                if (!empty($cols)) {
                    $table->dropColumn($cols);
                }
            });
        }
    }
};
