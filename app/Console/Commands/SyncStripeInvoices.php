<?php

namespace App\Console\Commands;

use App\Models\Commercial\BusinessInvoice;
use App\Services\Commercial\InvoiceGenerationService;
use App\Services\Commercial\Phase7Gates;
use App\Services\Commercial\StripeBilling;
use App\Services\Commercial\StripeEventProjectionService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Throwable;

/**
 * Reconciles the Phase 7 invoice documents against Stripe on a timer, so a dropped webhook cannot leave a document
 * stuck in `pending_sync` forever.
 *
 * Two lanes are refreshed, and they are deliberately different operations:
 *  - documents whose Stripe lines were never proved are re-synced through the generation service, which is
 *    idempotent and ends by recording `synced` or `sync_failed` on the row;
 *  - documents already in sync only have Stripe's settlement facts projected onto them (paid, remaining, due date,
 *    links), which is also how an invoice that went overdue without an event is noticed.
 *
 * A Stripe invoice that has vanished is reported as a `missing_stripe` finding rather than deleted: a financial
 * document is never removed because one side of the pair is currently unreadable. Nothing here finalizes, charges
 * or refunds anything.
 *
 * Usage: php artisan commercial:sync-stripe-invoices [--limit=50]
 */
class SyncStripeInvoices extends Command
{
    protected $signature = 'commercial:sync-stripe-invoices {--limit=50}';

    protected $description = 'Re-run the Stripe reconciliation for Phase 7 invoice documents that are out of sync';

    public function handle(Phase7Gates $gates, StripeBilling $billing, InvoiceGenerationService $generation, StripeEventProjectionService $projection): int
    {
        if (! $gates->open('invoice_ledger')) {
            $this->line('invoice_ledger is closed; nothing reconciled.');

            return self::SUCCESS;
        }

        $mode = config('commercial_billing.mode');
        if (! config('commercial_billing.enabled') || ! in_array($mode, ['test', 'live'], true)) {
            $this->line('Subscription billing is not enabled in ' . ($mode ?: 'unset') . ' mode; nothing reconciled.');

            return self::SUCCESS;
        }

        $stripe = $billing->client();
        $limit = max(1, (int) $this->option('limit'));
        $counts = ['resynced' => 0, 'agreed' => 0, 'review' => 0, 'missing' => 0, 'failed' => 0];

        foreach (BusinessInvoice::query()->whereNull('finalized_at')->whereIn('sync_status', ['pending_sync', 'sync_failed'])
            ->whereNotNull('stripe_invoice_id')->whereNotNull('idempotency_key')->orderBy('id')->limit($limit)->get() as $document) {
            $subscription = $document->subscription;
            if ($subscription === null) {
                $counts['review']++;
                continue;
            }

            try {
                $invoice = $stripe->invoices->retrieve((string) $document->stripe_invoice_id);
                $result = $generation->forSubscription($subscription, $stripe, $invoice);
                $counts[$result['document']->sync_status === 'synced' ? 'resynced' : 'review']++;
            } catch (Throwable $exception) {
                if ($this->isMissingRemotely($exception)) {
                    $counts['missing']++;
                    $this->reportMissing($document, $projection);
                    continue;
                }

                $counts['failed']++;
                report($exception);
                $this->warn('invoice ' . $document->id . ' could not be re-synced: ' . $exception->getMessage());
            }
        }

        // Open documents need no re-sync, only Stripe's current settlement facts: this is what turns a
        // payment_failed or an overdue due date that arrived without a webhook into a visible lane change.
        foreach (BusinessInvoice::query()->where('status', 'open')->where('sync_status', 'synced')
            ->whereNotNull('stripe_invoice_id')
            ->where(fn ($query) => $query->whereNull('stripe_updated_at')->orWhere('stripe_updated_at', '<', CarbonImmutable::now('UTC')->subMinutes(15)))
            ->orderBy('id')->limit($limit)->get() as $document) {
            try {
                $invoice = $stripe->invoices->retrieve((string) $document->stripe_invoice_id);
                $result = $projection->projectInvoice($invoice, $document->subscription, 'invoice.updated');
                $counts[$result['handled'] ? ($result['differences'] ? 'review' : 'agreed') : 'agreed']++;
            } catch (Throwable $exception) {
                // Only a definitive "no such invoice" from Stripe is a reconciliation problem. A timeout or a
                // transient API error must not be reported as a missing document, or the findings list fills up
                // with noise and the real gaps stop being visible.
                if (! $this->isMissingRemotely($exception)) {
                    $counts['failed']++;
                    report($exception);
                    $this->warn('invoice ' . $document->id . ' could not be read from Stripe: ' . $exception->getMessage());
                    continue;
                }

                $counts['missing']++;
                $this->reportMissing($document, $projection);
            }
        }

        $this->table(array_keys($counts), [array_values($counts)]);

        return $counts['failed'] > 0 && $counts['resynced'] === 0 ? self::FAILURE : self::SUCCESS;
    }

    /** Stripe answered "that object does not exist", as opposed to "I could not be reached right now". */
    private function isMissingRemotely(Throwable $exception): bool
    {
        return $exception instanceof \Stripe\Exception\ApiErrorException && $exception->getHttpStatus() === 404;
    }

    /** A document with no Stripe counterpart is reported, never deleted: history stays auditable either way. */
    private function reportMissing(BusinessInvoice $document, StripeEventProjectionService $projection): void
    {
        $projection->reportFinding('missing_stripe', 'invoice', [
            'document_id' => (int) $document->id,
            'business_id' => (int) $document->business_id,
            'stripe_reference' => (string) $document->stripe_invoice_id,
            'severity' => 'warning',
            'detail' => 'Stripe reports no invoice ' . $document->stripe_invoice_id . ' for a document Motonos still holds.',
        ]);
    }
}
