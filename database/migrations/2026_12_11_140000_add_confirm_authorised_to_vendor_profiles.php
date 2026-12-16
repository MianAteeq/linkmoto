<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// vendor_profiles.confirm_authorised is written by
// SettingController::vendorProfileMainAccount (the "I confirm this person is a
// director, owner, or partner" checkbox on the main-contact wizard step) but
// never existed in the rebuilt schema. The resulting QueryException is caught
// by the controller's try/catch and returned as an unrendered error bag, so
// the step silently refused to advance. Guarded restore, same pattern as the
// other post-rebuild column repairs.
return new class extends Migration
{
    public function up()
    {
        if (!Schema::hasColumn('vendor_profiles', 'confirm_authorised')) {
            Schema::table('vendor_profiles', function (Blueprint $table) {
                $table->integer('confirm_authorised')->default(0);
            });
        }
    }

    public function down()
    {
        if (Schema::hasColumn('vendor_profiles', 'confirm_authorised')) {
            Schema::table('vendor_profiles', function (Blueprint $table) {
                $table->dropColumn('confirm_authorised');
            });
        }
    }
};