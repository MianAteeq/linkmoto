<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// users.application_status was commented out of the original migrations at some
// point, so a fresh migrate produced a users table without the column while the
// code still reads and writes $user->application_status across the registration
// and commercial flows (middleware, Stripe billing, Founding 50, admin views).
// This restores the column with the historical default; the hasColumn guard
// keeps it idempotent on databases that already carry the column.
return new class extends Migration
{
    public function up()
    {
        if (!Schema::hasColumn('users', 'application_status')) {
            Schema::table('users', function (Blueprint $table) {
                $table->string('application_status')->default('PENDING');
            });
        }
    }

    public function down()
    {
        if (Schema::hasColumn('users', 'application_status')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('application_status');
            });
        }
    }
};
