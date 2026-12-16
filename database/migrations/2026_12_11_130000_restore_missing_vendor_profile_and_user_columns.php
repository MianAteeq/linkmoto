<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// The vendor_profiles table was originally created outside the migration set,
// and several later column additions were commented out of their migrations
// (e.g. 2024_05_01_102249_add_is_vat_to_vendor_profiles). A fresh migrate
// therefore produced a schema missing columns the code still reads/writes:
//   - company_jurisdiction  (SettingController::vendorProfileBusinessInfo)
//   - trading_activity, business_info (BusinessController trading-activity step)
//   - vat_info, business_info statuses (bootstrap/helpers.php verification gates)
//   - is_sub, is_privacy_policy (SettingController subscription/privacy steps)
//   - is_vat, is_main_account, is_finish (commented-out migration above)
//   - agreement_status (Admin ApplicationController accept/decline writes 1/3)
// On users, MainContactController / Admin RegistrationController write
// user_verified and proof_id, which likewise never had a live migration.
// Each column is guarded with hasColumn so this is idempotent on databases
// that already carry them.
return new class extends Migration
{
    public function up()
    {
        $vendorProfileColumns = [
            'company_jurisdiction' => fn (Blueprint $t) => $t->string('company_jurisdiction')->nullable(),
            'trading_activity' => fn (Blueprint $t) => $t->string('trading_activity')->nullable(),
            'business_info' => fn (Blueprint $t) => $t->string('business_info')->nullable(),
            'vat_info' => fn (Blueprint $t) => $t->string('vat_info')->nullable(),
            'is_vat' => fn (Blueprint $t) => $t->integer('is_vat')->default(0),
            'is_main_account' => fn (Blueprint $t) => $t->integer('is_main_account')->default(0),
            'is_finish' => fn (Blueprint $t) => $t->integer('is_finish')->default(0),
            'is_sub' => fn (Blueprint $t) => $t->integer('is_sub')->default(0),
            'is_privacy_policy' => fn (Blueprint $t) => $t->integer('is_privacy_policy')->default(0),
            'agreement_status' => fn (Blueprint $t) => $t->integer('agreement_status')->default(0),
        ];

        $missing = array_filter(
            $vendorProfileColumns,
            fn ($column) => !Schema::hasColumn('vendor_profiles', $column),
            ARRAY_FILTER_USE_KEY
        );

        if (!empty($missing)) {
            Schema::table('vendor_profiles', function (Blueprint $table) use ($missing) {
                foreach ($missing as $define) {
                    $define($table);
                }
            });
        }

        $userColumns = [
            'user_verified' => fn (Blueprint $t) => $t->string('user_verified')->nullable(),
            'proof_id' => fn (Blueprint $t) => $t->string('proof_id')->nullable(),
        ];

        $missingUsers = array_filter(
            $userColumns,
            fn ($column) => !Schema::hasColumn('users', $column),
            ARRAY_FILTER_USE_KEY
        );

        if (!empty($missingUsers)) {
            Schema::table('users', function (Blueprint $table) use ($missingUsers) {
                foreach ($missingUsers as $define) {
                    $define($table);
                }
            });
        }
    }

    public function down()
    {
        $vendorProfileColumns = [
            'company_jurisdiction', 'trading_activity', 'business_info', 'vat_info',
            'is_vat', 'is_main_account', 'is_finish', 'is_sub', 'is_privacy_policy',
            'agreement_status',
        ];

        $present = array_values(array_filter(
            $vendorProfileColumns,
            fn ($column) => Schema::hasColumn('vendor_profiles', $column)
        ));

        if (!empty($present)) {
            Schema::table('vendor_profiles', function (Blueprint $table) use ($present) {
                $table->dropColumn($present);
            });
        }

        $userColumns = ['user_verified', 'proof_id'];

        $presentUsers = array_values(array_filter(
            $userColumns,
            fn ($column) => Schema::hasColumn('users', $column)
        ));

        if (!empty($presentUsers)) {
            Schema::table('users', function (Blueprint $table) use ($presentUsers) {
                $table->dropColumn($presentUsers);
            });
        }
    }
};