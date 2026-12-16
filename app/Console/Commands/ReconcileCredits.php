<?php

namespace App\Console\Commands;

use App\Services\Commercial\PaymentReconciliationService;
use App\Services\Commercial\Phase7Gates;
use App\Services\Commercial\StripeBilling;
use Illuminate\Console\Command;
use Throwable;

/**
 * The daily credit check: what the Motonos ledger owes a business, against what Stripe will honour.
 *
 * Credit is the one balance with two owners. A credit note mirrored to Stripe moves a customer balance there, and a
 * ledger entry moves it here; a webhook lost in between leaves the platform promising money it has no way to pay, or
 * holding money it has already promised. This job compares the two and files a finding when they differ. It is the
 * credit lane of the same comparison `commercial:reconcile-payments` runs over, scoped so that a nightly job does not
 * read every invoice in the system, and it still writes nothing but findings - credit is granted or reversed only by a
 * person through BusinessCreditService.
 *
 * Usage: php artisan commercial:reconcile-credits [--business=] [--limit=100]
 */
class ReconcileCredits extends Command
{
    protected $signature = 'commercial:reconcile-credits {--business=} {--limit=100}';

    protected $description = 'Compare account credit held in the Motonos ledger with the Stripe customer balance';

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
            'dimensions' => ['credit'],
            'limit' => max(1, (int) $this->option('limit')),
            'business_limit' => max(1, (int) $this->option('limit')),
        ];
        if ($this->option('business')) {
            $filters['business_id'] = (int) $this->option('business');
        }

        try {
            $summary = $reconciliation->run($billing->client(), $filters);
        } catch (Throwable $exception) {
            report($exception);
            $this->error('credit reconciliation did not complete: ' . $exception->getMessage());

            return self::FAILURE;
        }

        // Only the credit dimension is reported: the other counts are zero here because those lanes were never run,
        // and printing them would read as "checked and agreed".
        $this->table(['dimension', 'disagreements'], [['credit', $summary['checked']['credit'] ?? 0]]);
        $this->line($summary['recorded'] . ' new finding(s), ' . $summary['open'] . ' open, '
            . $summary['unreachable'] . ' Stripe read(s) that could not be answered.');

        return self::SUCCESS;
    }
}
