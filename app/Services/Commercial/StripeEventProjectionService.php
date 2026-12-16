<?php

namespace App\Services\Commercial;

use App\Models\Commercial\BusinessInvoice;
use App\Models\Commercial\BusinessSubscription;
use App\Models\Commercial\NotificationLog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Stripe\StripeClient;
use Stripe\StripeObject;

/**
 * Projects Stripe's own state onto the Phase 7 document lanes, and nothing else.
 *
 * Two rules shape everything here. First, Stripe is authoritative only for what Stripe does: the settlement
 * facts (status, amount paid, amount remaining, number, host links, timestamps). The financial content of a
 * Motonos-computed document - net, discount, tax and total as issued - is frozen history and is never
 * overwritten by whichever payload arrived last; a disagreement between the two becomes an open reconciliation
 * finding plus needs_review, which is what the admin list filters on.
 *
 * Second, an event may arrive out of order or more than once. Every write is therefore guarded by a monotonic
 * watermark on stripe_updated_at and by an idempotency key, so a replayed invoice.paid cannot add a second
 * receipt and a late invoice.created cannot un-pay a document that invoice.paid already settled. Amounts are
 * always read from a freshly retrieved object, never from the event payload.
 *
 * No Stripe call is made from inside a database transaction by this class: it only writes local rows, so the
 * webhook transaction stays short even though the controller opens one.
 */
class StripeEventProjectionService
{
    /** Notification slots claimed once per document, so a replayed webhook cannot re-email. */
    private const NOTIFICATIONS = [
        'invoice.finalized' => 'invoice.finalized',
        'invoice.paid' => 'invoice.paid',
        'invoice.payment_failed' => 'invoice.payment_failed',
        'invoice.payment_action_required' => 'invoice.payment_action_required',
        'invoice.voided' => 'invoice.voided',
        'invoice.marked_uncollectible' => 'invoice.marked_uncollectible',
    ];

    public function __construct(
        private readonly Phase7Gates $gates,
        private readonly FinancialLedgerService $ledger,
        private readonly PaymentLedgerService $payments,
        private readonly DebitNoteService $debts,
    ) {
    }

    /**
     * @param object $invoice an object retrieved from Stripe by the caller, never the raw event payload
     * @return array{handled: bool, action: string, document_id: int|null, differences: array<string, array<string, int>>, payment_transaction_id: int|null, notification_queued: bool}
     */
    public function projectInvoice(object $invoice, ?BusinessSubscription $subscription, string $eventType): array
    {
        if (!$this->gates->open('invoice_ledger')) {
            // The legacy mirror upsert in the controller still runs; only the Phase 7 lanes need the gate,
            // because writing them means asserting a document state the platform has not approved yet.
            return $this->result(false, 'ledger_gate_closed');
        }

        $document = $this->resolve($invoice, $subscription);
        if ($document === null) {
            return $this->result(false, 'unmatched_business');
        }

        $watermark = $this->watermark($invoice);
        if ($document->stripe_updated_at && $watermark !== null && $watermark->lt($document->stripe_updated_at)) {
            return $this->result(true, 'stale_event_ignored', $document->id);
        }

        $differences = $this->apply($document, $invoice, $watermark);
        $this->recordAdoptedTax($document, $invoice, $eventType);
        $transactionId = $this->recordMovement($document, $invoice, $eventType);
        $this->recordCash($document, $invoice, $eventType, $transactionId);
        $this->settleDebts($document, $eventType);
        $queued = $this->queueNotification($document, $eventType);

        return $this->result(true, 'projected', $document->id, $differences, $transactionId, $queued);
    }

    /**
     * Stripe-side state for a credit note that already exists locally. Creating credit notes is
     * CreditNoteService's job; this method only makes sure a note voided or refunded in the Stripe dashboard
     * is not left looking issued in Motonos.
     *
     * @return array{handled: bool, action: string}
     */
    public function projectCreditNote(StripeClient $stripe, object $note): array
    {
        if (!$this->gates->open('documents') || !Schema::hasTable('commercial_credit_notes')) {
            return ['handled' => false, 'action' => 'documents_gate_closed'];
        }

        $note = $stripe->creditNotes->retrieve($note->id);

        // A credit note raised in the Stripe dashboard has no Motonos approval trail, so it is reported rather
        // than adopted: nothing may create a credit on a business account without an approved document.
        $local = DB::table('commercial_credit_notes')->where('stripe_credit_note_id', $note->id)->first();
        if ($local === null) {
            $this->reportFinding('missing_local', 'credit_note', [
                'business_id' => (int) ($note->metadata->business_id ?? 0) ?: null,
                'stripe_reference' => $note->id,
                'remote' => (string) ($note->amount_total ?? 0),
                'severity' => 'warning',
                'detail' => 'Stripe reports credit note ' . $note->id . ' with no approved Motonos document behind it.',
            ]);

            return ['handled' => true, 'action' => 'reported_missing_local'];
        }

        $watermark = $this->watermark($note);
        $stored = $local->stripe_updated_at ? CarbonImmutable::parse($local->stripe_updated_at, 'UTC') : null;
        if ($stored !== null && $watermark !== null && $watermark->lt($stored)) {
            return ['handled' => true, 'action' => 'stale_event_ignored'];
        }

        $voided = $note->status === 'void' || $local->status === 'void';

        DB::table('commercial_credit_notes')->where('id', $local->id)->update([
            // A note voided on either side stays void: Stripe cannot un-void a document Motonos has voided.
            'status' => $voided ? 'void' : ($local->status === 'draft' ? 'draft' : 'issued'),
            'net_minor' => (int) ($note->amount_subtotal ?? $local->net_minor),
            'tax_minor' => (int) ($note->amount_tax ?? $local->tax_minor),
            'total_minor' => (int) ($note->amount_total ?? $local->total_minor),
            'stripe_updated_at' => $watermark,
            'voided_at' => $voided ? ($local->voided_at ?? now('UTC')) : $local->voided_at,
            'needs_review' => $voided ? true : (bool) $local->needs_review,
            'updated_at' => now('UTC'),
        ]);

        if ($voided) {
            $this->queueDocumentNotification('credit_note', (int) $local->id, (int) $local->business_id, 'credit_note.voided');
        }

        return ['handled' => true, 'action' => 'projected'];
    }

    /**
     * A refund is money that left, so it belongs in the transaction ledger whatever the document gates say
     * about issuing new documents. Keyed on the Stripe refund id, a replay adds nothing.
     *
     * @return array{handled: bool, action: string, payment_transaction_id: int|null}
     */
    public function projectRefund(StripeClient $stripe, object $refund): array
    {
        $refund = $stripe->refunds->retrieve($refund->id);
        $intent = is_object($refund->payment_intent ?? null) ? ($refund->payment_intent->id ?? null) : ($refund->payment_intent ?? null);

        // The invoice a refund belongs to is known through the payment it reversed: a refund of money Motonos
        // never recorded cannot be attached to a document, and must not be guessed at from the payload.
        $payment = $intent === null ? null : DB::table('commercial_payment_transactions')
            ->where('transaction_type', 'payment')->where('stripe_payment_intent_id', $intent)->first();
        $document = ($payment->invoice_id ?? null) ? BusinessInvoice::find($payment->invoice_id) : null;
        $businessId = (int) ($document->business_id ?? $payment->business_id ?? 0);

        if ($businessId <= 0) {
            // Never invent an owner for money that moved; report it for reconciliation instead.
            $this->reportFinding('missing_local', 'refund', [
                'stripe_reference' => $refund->id,
                'field' => 'amount_minor',
                'remote' => (string) ($refund->amount ?? 0),
                'severity' => 'warning',
                'detail' => 'Stripe refunded ' . $refund->id . ' against a payment Motonos does not hold.',
            ]);

            return ['handled' => true, 'action' => 'reported_missing_local'];
        }

        $watermark = $this->watermark($refund);
        // A refund that Motonos requested already has a row - the approved document that authorised the money going
        // back. This webhook confirms it, so the Stripe identity is added to that row rather than a second one being
        // raised: two rows for one refund would halve what the platform thinks is still refundable and print the
        // customer's history twice.
        $pending = $intent === null ? null : DB::table('commercial_payment_transactions')
            ->where('transaction_type', 'refund')
            ->whereNull('stripe_refund_id')
            ->where('stripe_payment_intent_id', $intent)
            ->where('amount_minor', (int) ($refund->amount ?? 0))
            ->orderByDesc('id')
            ->first();

        $id = $pending !== null
            ? $this->adoptRequestedRefund($pending, $refund, $watermark)
            : $this->insertTransaction([
                'transaction_type' => 'refund',
                'business_id' => $businessId,
                'invoice_id' => $document->id ?? ($payment->invoice_id ?? null),
                'stripe_payment_intent_id' => $intent,
                'stripe_charge_id' => $refund->charge ?? null,
                'stripe_refund_id' => $refund->id,
                'amount_minor' => (int) ($refund->amount ?? 0),
                'currency' => strtoupper((string) ($refund->currency ?? 'GBP')),
                'status' => (string) ($refund->status ?? 'succeeded'),
                'processed_at' => isset($refund->created) ? CarbonImmutable::createFromTimestampUTC($refund->created) : now('UTC'),
                'stripe_updated_at' => $watermark,
                'idempotency_key' => 'p7-refund-' . $refund->id,
                // Stripe's refund reason is context for the reviewer, not a column on the transaction: the reason an
                // amount was refunded lives on the credit note or adjustment that authorised it.
                'metadata' => [
                    'stripe_status' => $refund->status ?? null,
                    'reason' => $refund->reason ?? null,
                    'failure_reason' => $refund->failure_reason ?? null,
                ],
            ]);

        if ($id !== null && $document !== null) {
            // Money left the account, so the cash leg belongs in the ledger next to the transaction row - but only
            // once there is a row to point at, or the movement would describe a refund nobody can trace.
            $this->payments->recordRefund($document, (int) ($refund->amount ?? 0), (string) $refund->id, $id);
            $this->queueDocumentNotification('invoice', (int) $document->id, $businessId, 'refund.refunded');
        }

        return ['handled' => true, 'action' => 'projected', 'payment_transaction_id' => $id];
    }

    /**
     * Attach Stripe's proof to the refund row the platform raised itself.
     *
     * Only the evidence is written. The lifecycle word stays with the document's own approval trail, because a
     * webhook that renamed a row mid-issue would leave the flow that a human signed off unable to close, and the
     * ledger legs a refund implies belong to that flow rather than to the notification.
     *
     * @param object $pending the local transaction row, read before this method was called
     * @return int the row it updated
     */
    private function adoptRequestedRefund(object $pending, object $refund, $watermark): int
    {
        $metadata = is_string($pending->metadata ?? null) ? (array) json_decode((string) $pending->metadata, true) : (array) ($pending->metadata ?? []);

        DB::table('commercial_payment_transactions')->where('id', $pending->id)->update([
            'stripe_refund_id' => $refund->id,
            'stripe_charge_id' => $refund->charge ?? $pending->stripe_charge_id,
            'processed_at' => $pending->processed_at ?? (isset($refund->created) ? CarbonImmutable::createFromTimestampUTC($refund->created) : now('UTC')),
            'stripe_updated_at' => $watermark,
            'failure_reason' => (string) ($refund->status ?? '') === 'failed'
                ? ($refund->failure_reason ?? 'Stripe reported the refund as failed.')
                : $pending->failure_reason,
            'metadata' => json_encode($metadata + [
                'stripe_status' => $refund->status ?? null,
                'reason' => $refund->reason ?? null,
                'failure_reason' => $refund->failure_reason ?? null,
                'claimed_by_webhook' => $refund->id,
            ], JSON_THROW_ON_ERROR),
            'updated_at' => now('UTC'),
        ]);

        return (int) $pending->id;
    }

    /**
     * A dispute is not a document type, so it is recorded where disagreements belong: as a finding an
     * accounting role has to close by hand.
     *
     * @return array{handled: bool, action: string}
     */
    public function projectDispute(object $dispute): array
    {
        $this->reportFinding('status', 'dispute', [
            'stripe_reference' => $dispute->id,
            'field' => 'status',
            'remote' => (string) ($dispute->status ?? 'warning_needed'),
            'severity' => 'critical',
            'detail' => 'Stripe dispute ' . $dispute->id . ' (' . ($dispute->reason ?? 'unspecified') . ') on charge '
                . ($dispute->charge ?? 'unknown') . ' for ' . number_format(((int) ($dispute->amount ?? 0)) / 100, 2)
                . ' - the charged amount is at risk until the dispute is resolved.',
        ]);

        return ['handled' => true, 'action' => 'reported_dispute'];
    }

    /**
     * Stripe's own customer balance versus the credit Motonos can prove from its ledger. The two are allowed
     * to differ only by what has not been applied yet, so any difference is a finding, never a silent
     * correction: Motonos credit is issued by approved documents, not by whatever the dashboard says.
     *
     * @return array{handled: bool, action: string}
     */
    public function projectCustomerBalance(StripeClient $stripe, object $customer): array
    {
        if (!$this->gates->open('invoice_ledger')) {
            return ['handled' => false, 'action' => 'ledger_gate_closed'];
        }

        $customer = $stripe->customers->retrieve($customer->id);
        $record = BusinessSubscription::where('stripe_customer_id', $customer->id)->latest('id')->first();
        if ($record === null) {
            return ['handled' => false, 'action' => 'unmatched_business'];
        }

        // A negative Stripe customer balance is money the platform owes the customer.
        $stripeCredit = max(0, -1 * (int) ($customer->balance ?? 0));
        $localCredit = max(0, $this->ledger->balance((int) $record->business_id, 'customer_credit'));

        if ($stripeCredit === $localCredit) {
            return ['handled' => true, 'action' => 'agrees'];
        }

        $this->reportFinding('credit', 'business_credit', [
            'business_id' => (int) $record->business_id,
            'stripe_reference' => $customer->id,
            'field' => 'balance_minor',
            'local' => (string) $localCredit,
            'remote' => (string) $stripeCredit,
            'severity' => 'warning',
            'detail' => 'Stripe customer balance and Motonos ledger credit balance disagree; neither side was adjusted by the webhook.',
        ]);

        return ['handled' => true, 'action' => 'reported_difference'];
    }

    /**
     * Keep debit notes in step with the document that collects them.
     *
     * A paid invoice has actually taken the money its debit line carried, so the notes it claimed are closed out;
     * a voided invoice never presented anything, so the notes it claimed go back to the collection lane instead of
     * being stranded inside a document nobody will ever pay. Both are read off the ledger rather than off the
     * Stripe status label, which is why a partially paid invoice collects nothing yet.
     */
    private function settleDebts(BusinessInvoice $document, string $eventType): void
    {
        if ($eventType === 'invoice.paid') {
            $this->debts->collect($document);

            return;
        }

        if ($eventType === 'invoice.voided') {
            $this->debts->release($document, AdjustmentActor::system('invoice voided'), 'Collection invoice was voided');
        }
    }

    /**
     * Post receivable and output VAT for Stripe-originated invoices (which have no calculation_reference),
     * so both /vender/billing/statement and /admin/finance/vat-reports reflect initial Stripe checkout invoices.
     */
    private function recordAdoptedTax(BusinessInvoice $document, object $invoice, string $eventType): void
    {
        if ($document->calculation_reference !== null
            || !in_array($eventType, ['invoice.finalized', 'invoice.paid'], true)) {
            return;
        }

        $occurredAt = $this->date($invoice->status_transitions->finalized_at ?? $invoice->created ?? null) ?? now('UTC');
        $currency = strtoupper((string) ($document->currency ?: 'GBP'));
        $group = 'invoice:' . $document->id . ':issued';
        $entries = [];

        $totalMinor = (int) ($invoice->total ?? $document->total_minor ?? 0);
        if ($totalMinor > 0 && $this->gates->open('invoice_ledger')) {
            $entries[] = [
                'business_id' => (int) $document->business_id,
                'business_subscription_id' => $document->business_subscription_id ? (int) $document->business_subscription_id : null,
                'invoice_id' => (int) $document->id,
                'document_type' => 'invoice',
                'document_id' => (int) $document->id,
                'account' => 'receivable',
                'sign' => 1,
                'amount_minor' => $totalMinor,
                'currency' => $currency,
                'occurred_at' => $occurredAt,
                'description' => 'Subscription invoice ' . ($document->number ?: $document->id) . ' issued',
                'idempotency_key' => 'p7-adopted-receivable-' . $document->id,
            ];
        }

        $taxMinor = (int) ($invoice->tax ?? $document->tax_minor ?? 0);
        if ($taxMinor > 0 && $this->gates->open('tax_enabled')) {
            $decision = app(TaxCalculationService::class)->classify('base_subscription', ['at' => $occurredAt]);
            $classification = ($decision['classification'] ?? 'outside_scope') === 'outside_scope'
                ? 'standard'
                : (string) $decision['classification'];
            $rateBps = (int) ($decision['rate_bps'] ?? 0) ?: 2000;

            $entries[] = [
                'business_id' => (int) $document->business_id,
                'business_subscription_id' => $document->business_subscription_id ? (int) $document->business_subscription_id : null,
                'invoice_id' => (int) $document->id,
                'document_type' => 'invoice',
                'document_id' => (int) $document->id,
                'account' => 'vat_control',
                'sign' => 1,
                'amount_minor' => $taxMinor,
                'currency' => $currency,
                'tax_classification' => $classification,
                'tax_rate_bps' => $rateBps,
                'occurred_at' => $occurredAt,
                'description' => 'Output VAT on invoice ' . ($document->number ?: $document->id),
                'idempotency_key' => 'p7-adopted-vat-' . $document->id,
            ];
        }

        if ($entries !== []) {
            $this->ledger->postGroup($group, $entries);
        }
    }

    /**
     * Post the cash leg for a payment Stripe says succeeded.
     *
     * The transaction row records that money arrived; the ledger entry is what makes the invoice stop looking owed.
     * Both come from the same object, so they cannot disagree about the amount, and both are keyed on the charge,
     * so the collection job and this webhook settle the same payment once rather than twice.
     */
    private function recordCash(BusinessInvoice $document, object $invoice, string $eventType, ?int $transactionId): void
    {
        if ($eventType !== 'invoice.paid') {
            return;
        }

        $reference = (string) ($this->chargeId($invoice) ?: $this->paymentIntent($invoice) ?: $invoice->id);
        $this->payments->recordCollection(
            $document,
            (int) ($invoice->amount_paid ?? $invoice->total ?? 0),
            $reference,
            $transactionId,
            $this->date($invoice->status_transitions->paid_at ?? null)
        );
    }

    /**
     * The Stripe object's own newest moment. Stripe does not expose an updated timestamp on every object, so
     * the watermark is the latest of the timestamps it does report; an event whose watermark is older than the
     * stored one cannot describe a state the platform has not already seen.
     */
    private function watermark(object $object): ?CarbonImmutable
    {
        $stamps = [];
        foreach (['created', 'updated'] as $field) {
            if (is_int($object->{$field} ?? null)) {
                $stamps[] = $object->{$field};
            }
        }
        // A Stripe model is not iterable and keeps its fields behind an accessor, so the nested transition
        // timestamps have to be read out of the object rather than looped over. Iterating it directly would
        // silently yield nothing and leave the watermark on `created`, which never moves for an invoice - and
        // an out-of-order guard that only ever compares equal timestamps guards nothing.
        foreach ($this->integers($object->status_transitions ?? null) as $value) {
            $stamps[] = $value;
        }
        if ($stamps === []) {
            return null;
        }

        return CarbonImmutable::createFromTimestampUTC(max($stamps));
    }

    /**
     * Every integer reachable inside a Stripe value, whether it arrived as an array, a plain object or a model.
     *
     * @return list<int>
     */
    private function integers(mixed $value): array
    {
        if (is_int($value)) {
            return [$value];
        }
        if ($value instanceof StripeObject) {
            $value = $value->toArray();
        } elseif (is_object($value)) {
            $value = get_object_vars($value);
        }
        if (!is_array($value)) {
            return [];
        }

        $found = [];
        foreach ($value as $item) {
            foreach ($this->integers($item) as $number) {
                $found[] = $number;
            }
        }

        return $found;
    }

    /** The Phase 7 document for this Stripe invoice, adopting the mirror row the controller just wrote. */
    private function resolve(object $invoice, ?BusinessSubscription $subscription): ?BusinessInvoice
    {
        $document = BusinessInvoice::where('stripe_invoice_id', $invoice->id)->first();
        if ($document !== null) {
            return $document;
        }

        $businessId = (int) ($invoice->metadata->business_id ?? 0) ?: (int) ($subscription?->business_id ?? 0);
        if ($businessId <= 0 && !empty($invoice->subscription)) {
            $businessId = (int) (BusinessSubscription::where('stripe_subscription_id', $invoice->subscription)->value('business_id') ?? 0);
        }
        if ($businessId <= 0) {
            return null;
        }

        $date = fn ($timestamp) => is_int($timestamp) ? CarbonImmutable::createFromTimestampUTC($timestamp) : null;
        $transitions = $invoice->status_transitions ?? null;

        return BusinessInvoice::create([
            'stripe_invoice_id' => (string) $invoice->id,
            'business_subscription_id' => (int) ($subscription?->id ?? BusinessSubscription::where('stripe_subscription_id', $invoice->subscription ?? '')->value('id') ?? 0),
            'business_id' => $businessId,
            // Stripe raised and numbered this one, so no Motonos number is minted for it.
            'number' => $invoice->number ?? null,
            'number_source' => ($invoice->number ?? null) ? 'stripe' : 'motono',
            'invoice_kind' => 'subscription',
            'currency' => strtoupper((string) ($invoice->currency ?? 'GBP')),
            'subtotal_minor' => (int) ($invoice->subtotal ?? 0),
            'tax_minor' => (int) ($invoice->tax ?? 0),
            'total_minor' => (int) ($invoice->total ?? 0),
            'paid_minor' => (int) ($invoice->amount_paid ?? 0),
            'remaining_minor' => (int) ($invoice->amount_remaining ?? 0),
            'status' => (string) ($invoice->status ?? 'draft'),
            'period_start' => $date($invoice->period_start ?? null),
            'period_end' => $date($invoice->period_end ?? null),
            'due_date' => $date($invoice->due_date ?? null),
            'issued_at' => $date($invoice->created ?? null) ?? now('UTC'),
            'finalized_at' => $date($transitions->finalized_at ?? null),
            'paid_at' => $date($transitions->paid_at ?? null),
            'invoice_pdf' => $invoice->invoice_pdf ?? null,
            'hosted_invoice_url' => $invoice->hosted_invoice_url ?? null,
            'sync_status' => 'synced',
            'payment_state' => 'payment_pending',
            'needs_review' => false,
        ]);
    }

    /**
     * Copy the settlement facts and flag any disagreement with the issued amounts.
     *
     * @return array<string, array<string, int>>
     */
    private function apply(BusinessInvoice $document, object $invoice, ?CarbonImmutable $watermark): array
    {
        $transitions = $invoice->status_transitions ?? null;
        $update = [
            'status' => (string) ($invoice->status ?? $document->status),
            'paid_minor' => (int) ($invoice->amount_paid ?? $document->paid_minor),
            'remaining_minor' => (int) ($invoice->amount_remaining ?? $document->remaining_minor),
            'due_date' => $this->date($invoice->due_date ?? null) ?? $document->due_date,
            'finalized_at' => $this->date($transitions->finalized_at ?? null) ?? $document->finalized_at,
            'paid_at' => $this->date($transitions->paid_at ?? null) ?? $document->paid_at,
            'invoice_pdf' => $invoice->invoice_pdf ?? $document->invoice_pdf,
            'hosted_invoice_url' => $invoice->hosted_invoice_url ?? $document->hosted_invoice_url,
            'payment_state' => $this->paymentState($document, $invoice),
            'stripe_updated_at' => $watermark ?? $document->stripe_updated_at,
            'updated_at' => now('UTC'),
        ];

        if (!$document->number && ($invoice->number ?? null)) {
            $update['number'] = $invoice->number;
            $update['number_source'] = 'stripe';
        }

        // Stripe is the only source of truth for an invoice it raised itself; a document Motonos computed keeps
        // the amounts it issued, because overwriting them would rewrite the figures the PDF and the ledger are
        // built on and make the finalization agreement check meaningless. The comparison is against the view Stripe
        // was expected to show: where VAT is carried inside a line amount, Stripe's subtotal legitimately includes
        // it and its tax legitimately reads zero, and that is a difference of representation, not of money.
        $differences = [];
        if ($document->calculation_reference === null) {
            $update['subtotal_minor'] = (int) ($invoice->subtotal ?? $document->subtotal_minor);
            $update['tax_minor'] = (int) ($invoice->tax ?? $document->tax_minor);
            $update['total_minor'] = (int) ($invoice->total ?? $document->total_minor);
        } else {
            $expected = (array) ($document->stripe_view ?: []);
            foreach (['subtotal_minor' => 'subtotal', 'tax_minor' => 'tax', 'total_minor' => 'total'] as $column => $field) {
                if ($invoice->{$field} === null) {
                    continue;
                }
                $issued = array_key_exists($column, $expected)
                    ? (int) $expected[$column]
                    : (int) $document->{$column};
                $remote = (int) $invoice->{$field};
                if ($remote !== $issued) {
                    $differences[$column] = ['motono_minor' => $issued, 'stripe_minor' => $remote];
                }
            }
        }

        if ($differences !== []) {
            $update['needs_review'] = true;
            foreach ($differences as $column => $pair) {
                $this->reportFinding('amount', 'invoice', [
                    'document_id' => (int) $document->id,
                    'business_id' => (int) $document->business_id,
                    'stripe_reference' => (string) $document->stripe_invoice_id,
                    'field' => $column,
                    'local' => (string) $pair['motono_minor'],
                    'remote' => (string) $pair['stripe_minor'],
                    'severity' => 'warning',
                    'detail' => 'Stripe reports a different ' . $column . ' than the frozen amounts on invoice '
                        . ($document->number ?: $document->stripe_invoice_id) . '.',
                ]);
            }
        }

        $document->forceFill($update)->save();

        return $differences;
    }

    /**
     * The payment lane, from Stripe's own numbers only. A settled document keeps whatever lane value it had:
     * the four states describe money still owed, and status already says paid, void or uncollectible, so
     * rewriting the lane would invent a fifth state the approved specification does not have.
     */
    private function paymentState(BusinessInvoice $document, object $invoice): string
    {
        $remaining = (int) ($invoice->amount_remaining ?? 0);
        if ($remaining <= 0 || in_array($invoice->status ?? '', ['paid', 'void', 'uncollectible'], true)) {
            return (string) ($document->payment_state ?: 'payment_pending');
        }

        $paid = (int) ($invoice->amount_paid ?? 0);
        $attempted = (bool) ($invoice->attempted ?? false);
        $overdue = $document->due_date !== null && $document->due_date->lessThanOrEqualTo(CarbonImmutable::now('UTC'));

        // An attempt that failed is more actionable than "still due", and a partial payment is more
        // actionable than either; overdue only describes a document nobody has failed to collect yet.
        return match (true) {
            $attempted && $paid === 0 => 'payment_failed',
            $paid > 0 => 'partially_paid',
            $overdue => 'overdue',
            default => 'payment_pending',
        };
    }

    /**
     * Money that actually moved, proved by a Stripe object id. Only a settled payment earns a row: an open
     * invoice has an obligation, not a transaction, and a receipt printed from it would claim money that never
     * arrived. Failures are recorded against the same key so an admin can see the attempt history.
     *
     * @return int|null the transaction row id
     */
    private function recordMovement(BusinessInvoice $document, object $invoice, string $eventType): ?int
    {
        $intent = $this->paymentIntent($invoice);

        if ($eventType === 'invoice.paid') {
            $charge = $this->chargeId($invoice);

            return $this->insertTransaction([
                'transaction_type' => 'payment',
                'business_id' => (int) $document->business_id,
                'invoice_id' => (int) $document->id,
                'business_subscription_id' => $document->business_subscription_id ?: null,
                'stripe_payment_intent_id' => $intent,
                'stripe_charge_id' => $charge,
                'amount_minor' => (int) ($invoice->amount_paid ?? $invoice->total ?? 0),
                'currency' => strtoupper((string) ($invoice->currency ?? $document->currency)),
                'status' => 'succeeded',
                'payment_method_type' => $this->paymentMethodType($invoice),
                'processed_at' => $this->date($invoice->status_transitions->paid_at ?? null) ?? now('UTC'),
                'idempotency_key' => 'p7-payment-' . ($charge ?: $intent ?: $invoice->id),
                'metadata' => ['stripe_invoice_id' => $invoice->id, 'billing_reason' => $invoice->billing_reason ?? null],
            ]);
        }

        if ($eventType === 'invoice.payment_failed') {
            return $this->insertTransaction([
                'transaction_type' => 'payment',
                'business_id' => (int) $document->business_id,
                'invoice_id' => (int) $document->id,
                'stripe_payment_intent_id' => $intent,
                'amount_minor' => (int) ($invoice->total ?? 0),
                'currency' => strtoupper((string) ($invoice->currency ?? $document->currency)),
                'status' => 'failed',
                'failure_reason' => $invoice->last_finalization_error->message ?? 'Stripe reported a failed payment attempt.',
                // Each distinct failure deserves its own row, so the key carries the attempt count rather than
                // the object id, which is the same on every retry.
                'idempotency_key' => 'p7-payment-failed-' . $invoice->id . '-' . (int) ($invoice->attempt_count ?? 1),
                'processed_at' => now('UTC'),
                'metadata' => ['stripe_invoice_id' => $invoice->id, 'attempt_count' => (int) ($invoice->attempt_count ?? 1)],
            ]);
        }

        return null;
    }

    /** @param array<string, mixed> $attributes */
    private function insertTransaction(array $attributes): ?int
    {
        if (!Schema::hasTable('commercial_payment_transactions')) {
            return null;
        }

        $attributes['created_at'] = now('UTC');
        $attributes['updated_at'] = now('UTC');
        // This is a query-builder write, not an Eloquent one, so the json column is encoded by hand.
        if (isset($attributes['metadata']) && !is_string($attributes['metadata'])) {
            $attributes['metadata'] = json_encode($attributes['metadata'], JSON_THROW_ON_ERROR);
        }

        // A duplicate key means the row already exists: the replay is proven, not re-applied.
        if (!DB::table('commercial_payment_transactions')->insertOrIgnore($attributes)) {
            return (int) DB::table('commercial_payment_transactions')
                ->where('idempotency_key', $attributes['idempotency_key'])->value('id');
        }

        return (int) DB::getPdo()->lastInsertId();
    }

    /** Claim the notification slot for this document and event; false means it was already claimed. */
    private function queueNotification(BusinessInvoice $document, string $eventType): bool
    {
        $event = self::NOTIFICATIONS[$eventType] ?? null;

        return $event !== null && $this->queueDocumentNotification('invoice', (int) $document->id, (int) $document->business_id, $event);
    }

    private function queueDocumentNotification(string $documentType, int $documentId, int $businessId, string $event): bool
    {
        if (!Schema::hasTable('commercial_notification_log')) {
            return false;
        }

        return NotificationLog::query()->insertOrIgnore([
            'event' => $event,
            'document_type' => $documentType,
            'document_id' => $documentId,
            'business_id' => $businessId,
            'channel' => 'email',
            'status' => 'queued',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]) > 0;
    }

    /**
     * Record a disagreement for an accounting role to close. Findings are the only permitted way to say "these
     * two systems differ" - the documents themselves are never silently adjusted, and an identical open finding
     * is not reported twice by an event that fires repeatedly.
     *
     * @param array{document_id?: int|null, business_id?: int|null, stripe_reference?: string|null, field?: string|null, local?: string|null, remote?: string|null, severity?: string, detail?: string} $facts
     */
    public function reportFinding(string $type, string $documentType, array $facts = []): void
    {
        if (!Schema::hasTable('commercial_reconciliation_findings')) {
            return;
        }

        $open = DB::table('commercial_reconciliation_findings')
            ->where('type', $type)->where('document_type', $documentType)->where('status', 'open');
        foreach (['document_id' => $facts['document_id'] ?? null, 'business_id' => $facts['business_id'] ?? null,
            'stripe_reference' => $facts['stripe_reference'] ?? null, 'field' => $facts['field'] ?? null] as $column => $value) {
            // NULL has to be matched explicitly: where($column, null) compares against NULL and never matches,
            // which would let the same unlocated finding be written on every replay.
            if ($value === null) {
                $open->whereNull($column);
            } else {
                $open->where($column, $value);
            }
        }
        if ($open->exists()) {
            return;
        }

        DB::table('commercial_reconciliation_findings')->insert([
            'type' => $type,
            'business_id' => $facts['business_id'] ?? null,
            'document_type' => $documentType,
            'document_id' => $facts['document_id'] ?? null,
            'stripe_reference' => $facts['stripe_reference'] ?? null,
            'field' => $facts['field'] ?? null,
            'local_value' => $facts['local'] ?? null,
            'stripe_value' => $facts['remote'] ?? null,
            'severity' => $facts['severity'] ?? 'notice',
            'status' => 'open',
            'detail' => $facts['detail'] ?? null,
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
    }

    /** @return string|null the PaymentIntent that settled (or tried to settle) this invoice */
    private function paymentIntent(object $invoice): ?string
    {
        $intent = $invoice->payment_intent ?? null;

        return is_object($intent) ? ($intent->id ?? null) : (is_string($intent) ? $intent : null);
    }

    private function chargeId(object $invoice): ?string
    {
        $charge = $invoice->charges->data[0] ?? ($invoice->payment_intent->charges->data[0] ?? null);

        return is_object($charge) ? ($charge->id ?? null) : (is_string($charge) ? $charge : null);
    }

    private function paymentMethodType(object $invoice): ?string
    {
        $type = $invoice->payment_intent->payment_method_types[0] ?? null;

        return is_string($type) ? $type : null;
    }

    private function date(?int $timestamp): ?CarbonImmutable
    {
        return is_int($timestamp) ? CarbonImmutable::createFromTimestampUTC($timestamp) : null;
    }

    /**
     * @param array<string, array<string, int>> $differences
     * @return array{handled: bool, action: string, document_id: int|null, differences: array<string, array<string, int>>, payment_transaction_id: int|null, notification_queued: bool}
     */
    private function result(bool $handled, string $action, ?int $documentId = null, array $differences = [], ?int $transactionId = null, bool $queued = false): array
    {
        return [
            'handled' => $handled,
            'action' => $action,
            'document_id' => $documentId,
            'differences' => $differences,
            'payment_transaction_id' => $transactionId,
            'notification_queued' => $queued,
        ];
    }
}
