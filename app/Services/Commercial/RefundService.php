<?php

namespace App\Services\Commercial;

use App\Models\Commercial\BusinessInvoice;
use App\Models\Commercial\CreditNote;
use App\Models\Commercial\PaymentSettlement;
use App\Models\Commercial\PaymentTransaction;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Stripe\StripeClient;
use Throwable;

/**
 * Money going back out.
 *
 * A refund is the one adjustment that moves cash rather than promises, so it is guarded twice: an approved
 * document has to authorise it, and the payment it reverses has to be big enough to carry it. The ceiling is
 * computed from the rows Motonos holds rather than from a Stripe field, because a refund that Stripe reports but
 * Motonos has never seen is the projection's problem (it raises a finding), not a licence to refund again.
 *
 * Connect money is kept apart from Motonos money throughout. A payment that was settled to a connected account
 * cannot be refunded by this platform's own ledger: reversing the transfer and the application fee moves another
 * account's money, which only the settlement gate can authorise. Those two legs are never applied to a payment
 * that has no settlement behind it, so a Hub fee refund cannot silently alter a subscription refund.
 */
class RefundService
{
    public function __construct(
        private readonly Phase7Gates $gates,
        private readonly FinancialSettings $settings,
        private readonly FinancialLedgerService $ledger,
        private readonly FinancialAdjustmentService $adjustments,
        private readonly PaymentLedgerService $payments,
        private readonly DocumentNumberService $numbers,
    ) {
    }

    /**
     * Draft a refund against a payment the platform holds. No Stripe call happens here: a request is only an
     * intention until somebody with the approval permission signs it off.
     *
     * @param array{credit_note_id?: int, reason?: string, description?: string, idempotency_key?: string, authorising_note?: CreditNote} $options
     */
    public function request(BusinessInvoice $document, PaymentTransaction $payment, int $amountMinor, AdjustmentActor $actor, array $options = []): PaymentTransaction
    {
        $this->gates->require('documents', 'requesting a refund on invoice ' . $document->id);

        if ($amountMinor <= 0) {
            throw new RuntimeException('A refund needs a positive amount.');
        }

        if ((string) $payment->transaction_type !== 'payment' || (string) $payment->status !== 'succeeded') {
            throw new RuntimeException('Transaction ' . $payment->id . ' is not a payment that succeeded, so there is nothing to refund.');
        }

        if ((int) $payment->invoice_id !== (int) $document->id || (int) $payment->business_id !== (int) $document->business_id) {
            throw new RuntimeException('Payment ' . $payment->id . ' does not belong to invoice ' . $document->id . '.');
        }

        if (strtoupper((string) $payment->currency) !== strtoupper((string) $document->currency)) {
            throw new RuntimeException('A refund has to be in the currency the payment was taken in.');
        }

        $refundable = $this->refundable($payment);
        if ($amountMinor > $refundable) {
            throw new RuntimeException(
                "Only {$refundable} minor units of payment " . $payment->id . ' are still refundable; ' . $amountMinor . ' was requested.'
            );
        }

        // Checked before the row exists: a refund of Connect money moves another account's balance, and the
        // approval that permits it is the settlement gate, not the document gate.
        if ($this->isConnect($payment)) {
            $this->gates->require('settlement_ledger', 'refunding a Connect payment on invoice ' . $document->id);
        }

        // A refund that only executes an already-issued credit note is not a fresh decision: the note is the document
        // a human signed, and asking for a second approval would invite the same reviewer to rubber-stamp their own
        // sign-off. Anything else starts as a draft and waits for somebody with the approval permission.
        $note = $options['authorising_note'] ?? null;
        if ($note instanceof CreditNote) {
            $this->assertNoteAuthorises($note, $document, $amountMinor);
        }

        $key = (string) ($options['idempotency_key'] ?? $this->requestKey($payment, $amountMinor, $options['credit_note_id'] ?? null));

        $existing = PaymentTransaction::query()->where('idempotency_key', $key)->first();
        if ($existing !== null) {
            return $existing;
        }

        return PaymentTransaction::create([
            'transaction_type' => 'refund',
            'business_id' => (int) $document->business_id,
            'invoice_id' => (int) $document->id,
            'credit_note_id' => isset($options['credit_note_id']) ? (int) $options['credit_note_id'] : null,
            'business_subscription_id' => $document->business_subscription_id ? (int) $document->business_subscription_id : null,
            'stripe_payment_intent_id' => $payment->stripe_payment_intent_id,
            'stripe_charge_id' => $payment->stripe_charge_id,
            'amount_minor' => $amountMinor,
            'currency' => strtoupper((string) $payment->currency),
            'status' => $note instanceof CreditNote ? 'approved' : 'draft',
            'idempotency_key' => $key,
            'metadata' => [
                'source_transaction_id' => (int) $payment->id,
                'reason' => $options['reason'] ?? null,
                'description' => $options['description'] ?? null,
                'connect' => $this->isConnect($payment),
                'requested_by' => $actor->isPerson() ? $actor->id : null,
                // Where the authority came from, so an auditor never has to guess which approval let the money go.
                'authorised_by_credit_note' => $note instanceof CreditNote ? (int) $note->id : null,
                'authorised_by' => $note instanceof CreditNote ? ($note->approved_by ?: null) : null,
            ],
        ]);
    }

    /**
     * Prove that a credit note really does authorise this cash movement before the refund skips its own approval.
     * The note has to be issued, have chosen refund as its settlement, belong to the same invoice and business, be
     * in the same currency, and cover at least this amount - anything less is a separate decision needing its own
     * signature.
     */
    private function assertNoteAuthorises(CreditNote $note, BusinessInvoice $document, int $amountMinor): void
    {
        if ((string) $note->status !== 'issued' || (string) $note->settlement_method !== 'refund') {
            throw new RuntimeException(
                'Credit note ' . $note->id . ' is ' . $note->status . " as a \"{$note->settlement_method}\" note and cannot authorise a refund on its own."
            );
        }

        if ((int) $note->invoice_id !== (int) $document->id || (int) $note->business_id !== (int) $document->business_id) {
            throw new RuntimeException('Credit note ' . $note->id . ' does not belong to invoice ' . $document->id . '.');
        }

        // The note settled itself as it was issued, so its authority has been used up. Without this, a second
        // operator - or a retried job with a different amount - could cite the same signature to send the money
        // out again, and the ledger would show two refunds authorised by one approval.
        if ($note->payment_transaction_id) {
            throw new RuntimeException(
                'Credit note ' . $note->id . ' was already settled by refund ' . (int) $note->payment_transaction_id
                . '; a settled note cannot authorise the same money twice. Raise a new note for a further correction.'
            );
        }

        if (strtoupper((string) $note->currency) !== strtoupper((string) $document->currency)) {
            throw new RuntimeException('Credit note ' . $note->id . ' is in a different currency to the payment being refunded.');
        }

        if ($amountMinor > (int) $note->total_minor) {
            throw new RuntimeException(
                'Credit note ' . $note->id . ' authorised ' . (int) $note->total_minor . ' minor units, not ' . $amountMinor . '.'
            );
        }
    }

    /**
     * Take the money back. The Stripe call happens after the row has been claimed as `processing` and before the
     * ledger is written, so a crash between the two leaves a visible, retryable refund rather than a silent one.
     *
     * @return array{refund: PaymentTransaction, stripe_refund_id: string|null, ledger: int, amount_minor: int}
     */
    public function issue(PaymentTransaction $refund, ?StripeClient $stripe = null): array
    {
        $this->gates->require('documents', 'refunding transaction ' . $refund->id);
        $this->gates->require('invoice_ledger', 'refunding transaction ' . $refund->id);

        if ((string) $refund->transaction_type !== 'refund') {
            throw new RuntimeException('Transaction ' . $refund->id . ' is not a refund.');
        }

        if ((string) $refund->status === 'succeeded') {
            return $this->outcome($refund, $refund->stripe_refund_id, 0);
        }

        $document = $refund->invoice;
        if ($document === null) {
            throw new RuntimeException('Refund ' . $refund->id . ' has no invoice, so its money cannot be attributed.');
        }

        $this->assertStageOpen($refund);

        $source = $this->sourcePayment($refund);
        if ($source === null) {
            throw new RuntimeException('Refund ' . $refund->id . ' no longer has the payment it reverses.');
        }

        // Re-checked at issue time: another refund may have landed while this one waited for approval, and the
        // ceiling is the one rule a refund must never be able to break. This row is excluded from its own ceiling,
        // because a queued refund has already promised the money: counting it here would refuse the last part of a
        // payment every single time, since that part is exactly what the remaining capacity holds.
        $amount = (int) $refund->amount_minor;
        $remaining = $this->refundable($source, $refund);
        if ($amount > $remaining) {
            throw new RuntimeException(
                'Refund ' . $refund->id . ' can no longer be issued: payment ' . $source->id . ' has '
                . $remaining . ' minor units left refundable.'
            );
        }

        $this->adjustments->begin('refund', (int) $refund->id);

        $remote = null;
        $connect = $this->isConnect($refund);

        if ($stripe !== null) {
            $params = ['metadata' => ['motono_refund_id' => (string) $refund->id, 'business_id' => (string) $refund->business_id]];

            if ($connect) {
                // Only a Connect refund touches the fee and the transfer, and only when the settlement gate has
                // been approved: reversing a transfer takes money out of a provider's balance, not ours.
                $params['refund_application_fee'] = true;
                $params['reverse_transfer'] = true;
            }

            // Refunding the charge is what Stripe's own ceiling applies to, so the charge is preferred and the
            // intent is only the fallback for a payment that never produced one.
            $remote = $refund->stripe_charge_id
                ? $stripe->refunds->create(['charge' => $refund->stripe_charge_id, 'amount' => $amount] + $params,
                    ['idempotency_key' => 'motonos-p7-refund-' . $refund->id])
                : $stripe->refunds->create(['payment_intent' => $refund->stripe_payment_intent_id, 'amount' => $amount] + $params,
                    ['idempotency_key' => 'motonos-p7-refund-' . $refund->id]);
        }

        try {
            $posted = DB::transaction(function () use ($refund, $document, $remote, $amount, $connect) {
                $update = [
                    'stripe_refund_id' => $remote->id ?? $refund->stripe_refund_id,
                    'processed_at' => $remote && isset($remote->created)
                        ? CarbonImmutable::createFromTimestampUTC((int) $remote->created)
                        : now(),
                    'stripe_updated_at' => now(),
                    'updated_at' => now(),
                ];

                if ($refund->number === null && $this->settings->get('numbering.refund') !== null) {
                    $update['number'] = $this->numbers->next('refund');
                }

                $posted = $this->postReversal($refund, $document, $amount, $connect, $remote->id ?? null);
                // Re-read before merging: claiming the refund for processing appended an audit entry to this very
                // column, and writing the copy this method loaded earlier would erase the trail of its own move.
                $update['metadata'] = array_merge((array) $refund->refresh()->metadata, ['ledger_group' => $this->group($refund)]);

                PaymentTransaction::query()->where('id', $refund->id)->update($update);

                return $posted;
            });
        } catch (Throwable $error) {
            // The refund reached Stripe but the local record could not be written. That is the one failure that
            // must not be retried blindly, so it stays failed with the reason on the row for a human to resolve.
            $this->adjustments->fail('refund', (int) $refund->id, 'Stripe accepted the refund but the ledger write failed: ' . $error->getMessage());

            throw $error;
        }

        $this->adjustments->complete('refund', (int) $refund->id, 'succeeded');

        return $this->outcome($refund->refresh(), $remote->id ?? $refund->stripe_refund_id, $posted);
    }

    /**
     * Refund what an issued credit note says is owed back. Used by CreditNoteService so the note owns its own
     * settlement link rather than this class writing to another document's row.
     *
     * @return PaymentTransaction the refund, already issued
     */
    public function forCreditNote(CreditNote $note, ?StripeClient $stripe = null): PaymentTransaction
    {
        $document = $note->invoice;
        if ($document === null) {
            throw new RuntimeException('Credit note ' . $note->id . ' has no invoice to refund against.');
        }

        $source = $this->payableFor($document, (int) $note->total_minor);
        $refund = $this->request($document, $source, (int) $note->total_minor, AdjustmentActor::system('credit note'), [
            'credit_note_id' => (int) $note->id,
            'authorising_note' => $note,
            'reason' => 'credit_note',
            'description' => 'Refund of credit note ' . ($note->number ?: $note->id),
        ]);

        return $this->issue($refund, $stripe)['refund'];
    }

    /** The best payment to refund: the newest one that can still carry the amount. */
    public function payableFor(BusinessInvoice $document, int $amountMinor): PaymentTransaction
    {
        $candidates = PaymentTransaction::query()
            ->payments()
            ->forBusiness((int) $document->business_id)
            ->where('invoice_id', (int) $document->id)
            ->where('status', 'succeeded')
            ->orderByDesc('id')
            ->get();

        foreach ($candidates as $payment) {
            if ($this->refundable($payment) >= $amountMinor) {
                return $payment;
            }
        }

        throw new RuntimeException(
            'Invoice ' . $document->id . ' has no single payment with ' . $amountMinor . ' minor units still refundable; '
            . count($candidates) . ' succeeded payment(s) exist but their remaining capacity is smaller.'
        );
    }

    /**
     * How much of a payment has not been given back yet, counted from Motonos' own refund rows.
     *
     * A draft counts against the ceiling, so promising money is as binding as paying it. The one row that may not
     * be counted is the refund currently being issued, which is passed as `$except` by issue().
     */
    public function refundable(PaymentTransaction $payment, ?PaymentTransaction $except = null): int
    {
        if ((string) $payment->transaction_type !== 'payment' || (string) $payment->status !== 'succeeded') {
            return 0;
        }

        if (!Schema::hasTable('commercial_payment_transactions')) {
            return 0;
        }

        $query = PaymentTransaction::query()
            ->refunds()
            ->where('business_id', (int) $payment->business_id)
            ->whereNotIn('status', ['failed', 'cancelled', 'rejected']);

        if ($except !== null) {
            $query->where('id', '!=', (int) $except->id);
        }

        // Stripe caps refunds against the charge, so that is the identity used here; the intent is the fallback for
        // a payment recorded before a charge existed.
        if ($payment->stripe_charge_id) {
            $query->where('stripe_charge_id', $payment->stripe_charge_id);
        } elseif ($payment->stripe_payment_intent_id) {
            $query->where('stripe_payment_intent_id', $payment->stripe_payment_intent_id);
        } else {
            $query->where('metadata->source_transaction_id', (string) $payment->id);
        }

        return max(0, (int) $payment->amount_minor - (int) $query->sum('amount_minor'));
    }

    /**
     * The legs of the reversal.
     *
     * The cash leg goes through PaymentLedgerService rather than being written here, because the invoice.paid
     * webhook knows about the same Stripe refund and would otherwise post a second payment going out: both paths
     * key the group on the refund id, so the movement is recorded once whoever saw it first.
     *
     * A refund that settles a credit note stops there - the note has already unwound the revenue and the VAT, and
     * reversing them again would understate what the platform earned. A standalone refund has no note behind it,
     * so it takes the charge back itself, split by the invoice's own stored rate rather than by today's.
     *
     * @return int the number of ledger rows written
     */
    private function postReversal(PaymentTransaction $refund, BusinessInvoice $document, int $amount, bool $connect, ?string $stripeRefundId): int
    {
        $group = $this->group($refund);
        $label = 'Refund ' . ($refund->number ?: $refund->id);
        $moved = $this->payments->recordRefund($document, $amount, $stripeRefundId ?: 'refund-' . (int) $refund->id, (int) $refund->id) ? 1 : 0;

        if ($refund->credit_note_id) {
            if ($connect) {
                $this->gates->require('settlement_ledger', 'posting the fee leg of refund ' . $refund->id);
            }

            return $moved;
        }

        $base = [
            'business_id' => (int) $refund->business_id,
            'business_subscription_id' => $refund->business_subscription_id ? (int) $refund->business_subscription_id : null,
            'invoice_id' => (int) $document->id,
            'document_type' => 'refund',
            'document_id' => (int) $refund->id,
            'currency' => strtoupper((string) $refund->currency),
        ];

        $tax = $this->taxPortion($document, $amount);
        $net = $amount - $tax;
        $entries = [
            $base + [
                'idempotency_key' => $group . ':revenue',
                'account' => FinancialLedgerService::revenueAccountFor($this->dominantChargeType($document)),
                'sign' => -1,
                'amount_minor' => $net,
                'charge_type' => 'adjustment',
                'description' => 'Charge returned by ' . $label,
            ],
        ];

        if ($tax > 0) {
            $snapshot = (array) $document->tax_snapshot;
            $row = $snapshot['by_classification'][0] ?? [];

            $entries[] = $base + [
                'idempotency_key' => $group . ':vat',
                'account' => 'vat_control',
                'sign' => -1,
                'amount_minor' => $tax,
                'tax_classification' => (string) ($row['classification'] ?? 'outside_scope'),
                'tax_rate_bps' => (int) ($row['rate_bps'] ?? 0),
                'description' => 'Output VAT returned by ' . $label,
            ];
        }

        // A Connect refund also gives back money the platform had taken as its fee, and that leg belongs to the
        // settlement record rather than this ledger group; the settlement gate is what makes it real.
        if ($connect) {
            $this->gates->require('settlement_ledger', 'posting the fee leg of refund ' . $refund->id);
        }

        $this->ledger->postGroup($group, $entries);

        return $moved + count($entries);
    }

    /** The VAT part of a refund, in the proportion the invoice itself was taxed at. */
    private function taxPortion(BusinessInvoice $document, int $amount): int
    {
        $total = (int) $document->total_minor;
        $tax = (int) $document->tax_minor;

        if ($total <= 0 || $tax <= 0) {
            return 0;
        }

        return min($amount, DiscountCalculationService::share($amount, $tax, $total));
    }

    /** Which revenue account the invoice mostly earned, so a refund reverses the right one. */
    private function dominantChargeType(BusinessInvoice $document): string
    {
        if (!Schema::hasTable('commercial_invoice_items')) {
            return 'adjustment';
        }

        $type = DB::table('commercial_invoice_items')
            ->where('invoice_id', (int) $document->id)
            ->selectRaw('charge_type, SUM(net_amount) as earned')
            ->groupBy('charge_type')
            ->orderByDesc('earned')
            ->value('charge_type');

        return $type ? (string) $type : 'adjustment';
    }

    private function sourcePayment(PaymentTransaction $refund): ?PaymentTransaction
    {
        $query = PaymentTransaction::query()->payments()->where('business_id', (int) $refund->business_id);

        if ($refund->stripe_charge_id) {
            $query->where('stripe_charge_id', $refund->stripe_charge_id);
        } elseif ($refund->stripe_payment_intent_id) {
            $query->where('stripe_payment_intent_id', $refund->stripe_payment_intent_id);
        } else {
            $query->where('id', (int) ($refund->metadata['source_transaction_id'] ?? 0));
        }

        return $query->orderByDesc('id')->first();
    }

    /** A refund may only be issued from an approved (or already claimed and interrupted) stage. */
    private function assertStageOpen(PaymentTransaction $refund): void
    {
        $status = (string) $refund->status;

        if ($status === 'processing') {
            return;
        }

        $this->adjustments->assertStageIs('refund', (int) $refund->id, ['approved']);
    }

    /** @return array{refund: PaymentTransaction, stripe_refund_id: string|null, ledger: int, amount_minor: int} */
    private function outcome(PaymentTransaction $refund, ?string $stripeRefundId, int $ledger): array
    {
        return [
            'refund' => $refund,
            'stripe_refund_id' => $stripeRefundId,
            'ledger' => $ledger,
            'amount_minor' => (int) $refund->amount_minor,
        ];
    }

    /** The ledger group this refund owns; one movement per refund, whatever the retry count. */
    private function group(PaymentTransaction $refund): string
    {
        return 'refund:' . (int) $refund->id . ':issued';
    }

    /**
     * The dedupe identity of a request: one payment, one amount and one authorising document can only be asked for
     * once, so a double-click or a retried job cannot queue the same money to leave twice.
     */
    private function requestKey(PaymentTransaction $payment, int $amountMinor, ?int $creditNoteId): string
    {
        return 'p7-refund-' . (int) $payment->id . '-' . $amountMinor . '-' . ($creditNoteId ?? 'direct');
    }

    /** Was this payment settled out to a connected account rather than taken by Motonos itself? */
    private function isConnect(PaymentTransaction $payment): bool
    {
        if ($payment->stripe_transfer_id || $payment->stripe_application_fee_id) {
            return true;
        }

        if ((string) $payment->stripe_payment_intent_id === '' || !Schema::hasTable('commercial_payment_settlements')) {
            return false;
        }

        return PaymentSettlement::query()->where('stripe_payment_intent_id', $payment->stripe_payment_intent_id)->exists();
    }
}
