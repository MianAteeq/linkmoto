<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('founding50_qualifications', function (Blueprint $table) {
            $table->unsignedInteger('business_id')->primary();
            $table->foreign('business_id', 'founding50_qualification_business_fk')->references('id')->on('users')->restrictOnDelete();
            $table->foreignId('programme_version_id');
            $table->foreign('programme_version_id', 'founding50_qualification_version_fk')->references('id')
                ->on('discount_programme_versions')->restrictOnDelete();
            $table->dateTime('completed_at', 6);
            $table->json('evidence');
            $table->index(['completed_at', 'business_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('founding50_qualifications');
    }
};
