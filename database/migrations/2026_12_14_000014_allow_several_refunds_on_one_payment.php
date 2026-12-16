<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 7 slice 5: one payment can be given back more than once.
 *
 * 000009 keyed a transaction on (transaction_type, stripe_charge_id) so a replayed webhook could not mint a second
 * receipt. That is correct for payments and wrong for refunds: Stripe allows several partial refunds against one
 * charge, and a second one would either be refused outright or - worse, because it is silent - dropped by
 * insertOrIgnore, leaving the platform reporting less money paid back than it actually returned.
 *
 * Adding stripe_refund_id keeps both guarantees. A refund always carries its own Stripe identity, so refunds stay
 * unique per object; a payment leaves that column null and nulls never collide in a unique index, so the payment
 * replay guard now rests on the deterministic idempotency_key, which every writer already supplies and which is
 * itself unique.
 */
return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasTable('commercial_payment_transactions')) {
            return;
        }

        Schema::table('commercial_payment_transactions', function (Blueprint $table) {
            $table->dropUnique('payment_txn_charge_unique');
            $table->unique(
                ['transaction_type', 'stripe_charge_id', 'stripe_refund_id'],
                'payment_txn_charge_refund_unique'
            );
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('commercial_payment_transactions')) {
            return;
        }

        Schema::table('commercial_payment_transactions', function (Blueprint $table) {
            $table->dropUnique('payment_txn_charge_refund_unique');
            $table->unique(['transaction_type', 'stripe_charge_id'], 'payment_txn_charge_unique');
        });
    }
};
