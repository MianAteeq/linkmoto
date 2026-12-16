<?php

namespace App\Console\Commands;

use App\Models\Commercial\BusinessSubscription;
use App\Services\Commercial\InvoiceGenerationService;
use App\Services\Commercial\Phase7Gates;
use App\Services\Commercial\StripeBilling;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Drafts the Motonos document behind a Stripe renewal invoice that already exists.
 *
 * This command deliberately never opens a Stripe invoice. Stripe (and the pre-Phase-7 collection path) raises the
 * recurring invoice for a cycle; if Phase 7 opened its own draft for a future period, the mirror of Stripe's real
 * renewal invoice would then collide with it, and the platform would have two recurring invoices per cycle. So the
 * command only completes documents for Stripe drafts it can already see in the mirror, which is also what makes it
 * safe to run hourly and to re-run after a failure.
 *
 * No document is finalized here: finalization is what makes a number legally presented and belongs to the
 * collection path once Stripe agrees with the amounts.
 *
 * Usage: php artisan commercial:prepare-upcoming-invoices [--business=1] [--limit=50]
 */
class PrepareUpcomingInvoices extends Command
{
    protected $signature = 'commercial:prepare-upcoming-invoices {--business=} {--limit=50}';

    protected $description = 'Draft the Phase 7 invoice document behind each mirrored Stripe renewal draft';

    public function handle(Phase7Gates $gates, StripeBilling $billing, InvoiceGenerationService $generation): int
    {
        if (! $gates->open('invoice_ledger')) {
            $this->line('invoice_ledger is closed (' . implode(', ', $gates->missing('invoice_ledger')) . '); nothing prepared.');

            return self::SUCCESS;
        }

        if (! $this->billingAvailable($billing)) {
            return self::SUCCESS;
        }

        $stripe = $billing->client();
        $rows = $this->pendingStripeDrafts();

        if ($rows->isEmpty()) {
            $this->line('No mirrored Stripe draft is waiting for a Phase 7 document.');

            return self::SUCCESS;
        }

        $prepared = $skipped = $failed = 0;
        foreach ($rows as $row) {
            $subscription = $row->business_subscription_id
                ? BusinessSubscription::find($row->business_subscription_id)
                : null;

            // Without a subscription and a Stripe customer there is nothing to bill, and guessing an owner for a
            // financial document is exactly what the audit exists to prevent.
            if ($subscription === null || ! $subscription->stripe_customer_id) {
                $skipped++;
                continue;
            }

            try {
                $invoice = $stripe->invoices->retrieve($row->stripe_invoice_id);
                if ($invoice->status !== 'draft') {
                    $skipped++;
                    continue;
                }

                $result = $generation->forInvoice($stripe, $subscription, $invoice);
                $prepared++;
                $this->line(sprintf(
                    'invoice %s (%s) synced as %s for subscription %d',
                    $result['document']->id,
                    $result['document']->number ?: 'unnumbered draft',
                    $result['document']->sync_status,
                    $subscription->id
                ));
            } catch (Throwable $exception) {
                $failed++;
                report($exception);
                $this->warn('invoice ' . $row->stripe_invoice_id . ' could not be prepared: ' . $exception->getMessage());
            }
        }

        $this->table(['prepared', 'skipped', 'failed'], [[$prepared, $skipped, $failed]]);

        return $failed > 0 && $prepared === 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Stripe drafts the mirror knows about that have not become a Phase 7 document yet. An invoice whose
     * calculation_reference is set has already been computed, so it is the sync command's problem, not this one.
     *
     * @return \Illuminate\Support\Collection<int, object>
     */
    private function pendingStripeDrafts()
    {
        return DB::table('commercial_subscription_invoices')
            ->where('status', 'draft')
            ->whereNotNull('stripe_invoice_id')
            ->whereNull('calculation_reference')
            ->when($this->option('business'), fn ($query, $business) => $query->where('business_id', (int) $business))
            ->orderBy('id')
            ->limit(max(1, (int) $this->option('limit')))
            ->get();
    }

    /** Stripe must be configured before any command may talk to it; a closed billing config is a no-op, not an error. */
    private function billingAvailable(StripeBilling $billing): bool
    {
        $mode = config('commercial_billing.mode');
        if (config('commercial_billing.enabled') && in_array($mode, ['test', 'live'], true)) {
            return true;
        }

        $this->line('Subscription billing is not enabled in ' . ($mode ?: 'unset') . ' mode; nothing prepared.');

        return false;
    }
}
