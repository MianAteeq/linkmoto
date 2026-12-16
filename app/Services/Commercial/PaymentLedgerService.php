<?php

namespace App\Services\Commercial;

use App\Models\Commercial\BusinessInvoice;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The cash legs of an invoice: money that arrived and money that went back out.
 *
 * These movements are kept apart from document issuance on purpose. Finalizing an invoice records what the
 * customer owes; this class records what actually moved, and it is the reason a statement can show an invoice as
 * settled rather than outstanding forever. Both are keyed on the Stripe object that proves the movement, so the
 * invoice.paid webhook and the collection job - which both know about the same payment - write one entry rather
 * than two.
 *
 * Only amounts the ledger itself raised are settled here. A mirrored Stripe invoice that Motonos never issued has
 * no receivable to clear, and inventing one would make the statement balance a figure no document ever claimed.
 */
class PaymentLedgerService
{
    public function __construct(
        private readonly Phase7Gates $gates,
        private readonly FinancialLedgerService $ledger,
    ) {
    }

    /**
     * @param string $reference the Stripe charge, or the payment row when no charge exists yet
     * @return bool whether a movement was written (false when the ledger has nothing to settle)
     */
    public function recordCollection(BusinessInvoice $document, int $amountMinor, string $reference, ?int $transactionId = null, $occurredAt = null): bool
    {
        if ($amountMinor <= 0 || $reference === '' || !$this->gates->open('invoice_ledger')) {
            return false;
        }

        $outstanding = $this->receivable((int) $document->id);
        if ($outstanding <= 0) {
            return false;
        }

        $movement = min($amountMinor, $outstanding);
        $group = 'invoice:' . $document->id . ':collected:' . $reference;

        $this->ledger->postGroup($group, [
            $this->entry($document, 'cash', $movement, 1, $group, 'Payment collected for invoice ' . ($document->number ?: $document->id), 'payment', $transactionId, $occurredAt),
            $this->entry($document, 'receivable', $movement, -1, $group, 'Invoice ' . ($document->number ?: $document->id) . ' settled by payment', 'payment', $transactionId, $occurredAt),
        ]);

        return true;
    }

    /**
     * A refund gives money back, and that is the only leg recorded here.
     *
     * What the refund means for the charge - revenue returned, VAT unwound, the receivable re-presented - is a
     * decision belonging to the approved document that authorised it, so CreditNoteService and RefundService post
     * those legs. Recording only cash keeps this safe for the case where Stripe refunded money Motonos never
     * approved a document for: the movement is a fact and must appear, but nothing may be reversed on a document
     * nobody signed off.
     */
    public function recordRefund(BusinessInvoice $document, int $amountMinor, string $reference, ?int $transactionId = null, $occurredAt = null): bool
    {
        if ($amountMinor <= 0 || $reference === '' || !$this->gates->open('invoice_ledger')) {
            return false;
        }

        $group = 'invoice:' . $document->id . ':refunded:' . $reference;

        $this->ledger->postGroup($group, [
            $this->entry($document, 'cash', $amountMinor, -1, $group, 'Refund paid for invoice ' . ($document->number ?: $document->id), 'refund', $transactionId, $occurredAt),
        ]);

        return true;
    }

    /** What the ledger currently says is owed on this invoice, or null when the table is not there yet. */
    public function receivable(int $invoiceId): int
    {
        if (!Schema::hasTable('commercial_financial_ledger')) {
            return 0;
        }

        return (int) DB::table('commercial_financial_ledger')
            ->where('invoice_id', $invoiceId)
            ->where('account', 'receivable')
            ->selectRaw('COALESCE(SUM(amount_minor * sign), 0) as net')
            ->value('net');
    }

    /** @return array<string, mixed> */
    private function entry(BusinessInvoice $document, string $account, int $amount, int $sign, string $group, string $description, string $documentType, ?int $documentId, $occurredAt): array
    {
        return [
            'idempotency_key' => $group . ':' . $account,
            'entry_group' => $group,
            'business_id' => (int) $document->business_id,
            'business_subscription_id' => $document->business_subscription_id ? (int) $document->business_subscription_id : null,
            'invoice_id' => (int) $document->id,
            'document_type' => $documentType,
            'document_id' => $documentId,
            'account' => $account,
            'sign' => $sign,
            'amount_minor' => abs($amount),
            'currency' => strtoupper((string) $document->currency),
            'service_period_start' => $document->period_start,
            'service_period_end' => $document->period_end,
            'occurred_at' => $occurredAt ?? now(),
            'description' => $description,
        ];
    }
}
