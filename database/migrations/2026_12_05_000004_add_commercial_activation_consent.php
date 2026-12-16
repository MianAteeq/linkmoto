<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('commercial_billing_agreements', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('business_id');
            $table->foreign('business_id', 'billing_agreement_business_fk')->references('id')->on('users')->restrictOnDelete();
            $table->json('terms');
            $table->timestamp('accepted_at');
            $table->index(['business_id', 'id']);
        });
        Schema::table('vendor_profiles', function (Blueprint $table) {
            $table->string('commercial_payment_method_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('vendor_profiles', fn (Blueprint $table) => $table->dropColumn('commercial_payment_method_id'));
        Schema::dropIfExists('commercial_billing_agreements');
    }
};
