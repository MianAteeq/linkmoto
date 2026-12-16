<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('commercial_scheduled_collections')) {
            // Recover a MySQL table left by the previous overlong foreign-key name.
            \Illuminate\Support\Facades\DB::statement('ALTER TABLE commercial_scheduled_collections
                ADD CONSTRAINT scheduled_collection_subscription_fk FOREIGN KEY (business_subscription_id) REFERENCES business_subscriptions(id) ON DELETE RESTRICT,
                ADD UNIQUE INDEX scheduled_collection_invoice_unique (stripe_invoice_id),
                ADD INDEX scheduled_collection_due_index (status, collect_at)');
            return;
        }

        Schema::create('commercial_scheduled_collections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_subscription_id');
            $table->foreign('business_subscription_id', 'scheduled_collection_subscription_fk')->references('id')->on('business_subscriptions')->restrictOnDelete();
            $table->string('stripe_invoice_id')->unique('scheduled_collection_invoice_unique');
            $table->dateTime('collect_at')->nullable();
            $table->timestamp('consented_at')->nullable();
            $table->unsignedBigInteger('authorized_by')->nullable();
            $table->string('status');
            $table->timestamp('first_attempt_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'collect_at'], 'scheduled_collection_due_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('commercial_scheduled_collections');
    }
};
