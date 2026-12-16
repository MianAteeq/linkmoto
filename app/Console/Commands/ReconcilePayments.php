<?php

namespace App\Console\Commands;

use App\Services\Commercial\PaymentReconciliationService;
use App\Services\Commercial\Phase7Gates;
use App\Services\Commercial\StripeBilling;
use Illuminate\Console\Command;
use Throwable;

/**
 * Compares every Phase 7 financial document against Stripe and records what disagrees.
 *
 * The sweep is the only job that may say "these two systems differ", and it says it by inserting a finding. It never
 * edits an invoice, a payment or a ledger row: a scheduled job that overwrote a legal document with whatever Stripe
 * returned would destroy the evidence an accountant needs in order to say afterwards which side was wrong. So this
 * command can run hourly with no approval and no risk, while closing a finding still requires a person holding the
 * Reconciliation permission.
 *
 * A Stripe that cannot be reached is counted as unreachable work rather than reported as a disagreement, so an outage
 * shows up as a line in the log instead of a hundred false money findings.
 *
 * Usage: php artisan commercial:reconcile-payments [--business=] [--limit=200] [--dry-run]
 */
class ReconcilePayments extends Command
{
    protected $signature = 'commercial:reconcile-payments {--business=} {--limit=200} {--dry-run}';

    protected $description = 'Compare Motonos financial documents with Stripe and record each disagreement as a finding';

    public function handle(Phase7Gates $gates, StripeBilling $billing, PaymentReconciliationService $reconciliation): int
    {
        if (! $gates->open('invoice_ledger')) {
            $this->line('invoice_ledger is not open; nothing reconciled.');

            return self::SUCCESS;
        }

        $mode = config('commercial_billing.mode');
        if (! config('commercial_billing.enabled') || ! in_array($mode, ['test', 'live'], true)) {
            $this->line('Subscription billing is not enabled in ' . ($mode ?: 'unset') . ' mode; nothing reconciled.');

            return self::SUCCESS;
        }

        $filters = [
            'limit' => max(1, (int) $this->option('limit')),
        ];
        if ($this->option('business')) {
            $filters['business_id'] = (int) $this->option('business');
        }

        try {
            if ($this->option('dry-run')) {
                // A preview writes nothing at all, which is the point of offering it: an operator can see what the
                // sweep would say about a business before letting it file findings.
                $gaps = $reconciliation->discrepancies($billing->client(), $filters);
                $counts = array_fill_keys(PaymentReconciliationService::DIMENSIONS, 0);
                foreach ($gaps as $gap) {
                    $counts[$gap['dimension']] = ($counts[$gap['dimension']] ?? 0) + 1;
                }

                $this->table(['dimension', 'disagreements'], $this->rows($counts));
                $this->line('dry run: ' . count($gaps) . ' disagreement(s) described, nothing recorded.');

                return self::SUCCESS;
            }

            $summary = $reconciliation->run($billing->client(), $filters);
        } catch (Throwable $exception) {
            report($exception);
            $this->error('reconciliation did not complete: ' . $exception->getMessage());

            return self::FAILURE;
        }

        $this->table(['dimension', 'disagreements'], $this->rows($summary['checked']));
        $this->line($summary['disagreements'] . ' disagreement(s), ' . $summary['recorded'] . ' new finding(s), '
            . $summary['open'] . ' open, ' . $summary['unreachable'] . ' Stripe read(s) that could not be answered.');

        return self::SUCCESS;
    }

    /** @param array<string, int> $counts @return array<int, array<int, mixed>> */
    private function rows(array $counts): array
    {
        return array_map(fn (string $dimension, int $total) => [$dimension, $total], array_keys($counts), array_values($counts));
    }
}
