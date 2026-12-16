<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Prints the financial disagreements Phase 7 currently knows about, and writes nothing.
 *
 * This is the daily report an accounting role reads, so it is deliberately read-only: a discrepancy is closed
 * through the admin reconciliation workflow, where an actor and a resolution note are recorded, and never by a
 * scheduled job editing money. The report combines the findings the webhooks and the sync command raised with the
 * checks that can be made from the database alone - totals that do not add up, lines that do not sum to their
 * document, finalized documents with no ledger movement behind them - because a comparison nobody runs is a
 * comparison that finds nothing.
 *
 * Usage: php artisan commercial:report-financial-discrepancies [--min-severity=critical] [--limit=25]
 */
class ReportFinancialDiscrepancies extends Command
{
    /** Ordered worst first, so --min-severity acts as a threshold rather than a filter list. */
    private const SEVERITIES = ['critical', 'warning', 'notice'];

    protected $signature = 'commercial:report-financial-discrepancies {--min-severity=notice} {--limit=25}';

    protected $description = 'Report open Phase 7 reconciliation findings and internally inconsistent financial rows without writing';

    public function handle(): int
    {
        if (! Schema::hasTable('commercial_reconciliation_findings')) {
            $this->line('The Phase 7 reconciliation tables are not migrated yet; run the phase 7 migrations first.');

            return self::FAILURE;
        }

        $this->line('<options=bold>Phase 7 financial discrepancy report</> ' . now('UTC')->toDateString());
        $this->section('Open findings', $this->findings());
        $this->section('Invoice arithmetic', $this->arithmetic());
        $this->section('Lines against documents', $this->lineSums());
        $this->section('Settlement against ledger', $this->movements());

        $worst = $this->worst();
        $this->line($worst === null
            ? "\n<info>No discrepancy at or above " . $this->threshold() . '.</info>'
            : "\n<comment>Highest open severity: {$worst}.</comment>");

        return self::SUCCESS;
    }

    /** @return array<string, mixed> */
    private function findings(): array
    {
        $base = $this->openFindings();
        $out = ['open_findings' => (clone $base)->count(), 'threshold' => $this->threshold()];

        $breakdown = [];
        foreach ((clone $base)->selectRaw('type, severity, count(*) as total')->groupBy('type', 'severity')->orderBy('severity')->get() as $row) {
            $breakdown[] = $row->type . '/' . $row->severity . ': ' . $row->total;
        }
        $out['by_type'] = $breakdown ?: ['none'];

        $oldest = (clone $base)->orderBy('id')->limit($this->limit())->get(
            ['id', 'type', 'document_type', 'document_id', 'stripe_reference', 'severity', 'detail', 'created_at']
        );
        $out['oldest_open'] = $oldest->map(fn ($row) => sprintf(
            '#%d %s %s:%s (%s) %s',
            $row->id,
            $row->severity,
            $row->type,
            $row->document_type,
            $row->document_id ?: $row->stripe_reference ?: '-',
            \Illuminate\Support\Str::limit((string) $row->detail, 90)
        ))->all() ?: ['none'];

        return $out;
    }

    /** @return array<string, mixed> */
    private function arithmetic(): array
    {
        if (! Schema::hasTable('commercial_subscription_invoices')) {
            return ['invoices' => 'commercial_subscription_invoices is absent'];
        }

        $invoices = DB::table('commercial_subscription_invoices');

        return [
            'phase7_documents' => (clone $invoices)->whereNotNull('calculation_reference')->count(),
            'totals_do_not_add_up' => (clone $invoices)->whereRaw('subtotal_minor + tax_minor <> total_minor')->count(),
            'paid_plus_remaining_wrong' => (clone $invoices)->whereRaw('paid_minor + remaining_minor <> total_minor')->count(),
            'needs_review' => (clone $invoices)->where('needs_review', true)->count(),
            'sync_failed' => (clone $invoices)->where('sync_status', 'sync_failed')->count(),
            'finalized_without_number' => (clone $invoices)->whereNotNull('finalized_at')
                ->where(fn ($query) => $query->whereNull('number')->orWhere('number', ''))->count(),
        ];
    }

    /** @return array<string, mixed> */
    private function lineSums(): array
    {
        if (! Schema::hasTable('commercial_invoice_items')) {
            return ['items' => 'commercial_invoice_items is absent'];
        }

        $mismatch = DB::table('commercial_invoice_items')
            ->join('commercial_subscription_invoices', 'commercial_subscription_invoices.id', '=', 'commercial_invoice_items.invoice_id')
            ->selectRaw('commercial_invoice_items.invoice_id as invoice_id, commercial_subscription_invoices.number as number,
                sum(commercial_invoice_items.net_amount) as net, sum(commercial_invoice_items.tax_amount) as tax,
                sum(commercial_invoice_items.gross_amount) as gross,
                commercial_subscription_invoices.net_minor as doc_net, commercial_subscription_invoices.tax_minor as doc_tax,
                commercial_subscription_invoices.total_minor as doc_total')
            ->groupBy('commercial_invoice_items.invoice_id', 'commercial_subscription_invoices.number',
                'commercial_subscription_invoices.net_minor', 'commercial_subscription_invoices.tax_minor',
                'commercial_subscription_invoices.total_minor')
            ->havingRaw('sum(commercial_invoice_items.net_amount) <> commercial_subscription_invoices.net_minor
                or sum(commercial_invoice_items.tax_amount) <> commercial_subscription_invoices.tax_minor
                or sum(commercial_invoice_items.gross_amount) <> commercial_subscription_invoices.total_minor')
            ->limit($this->limit())->get();

        return [
            // A computed document without stored lines has nothing printed behind it, which only matters once it
            // has been issued; a draft awaiting its first sync is expected.
            'issued_without_lines' => DB::table('commercial_subscription_invoices')
                ->whereNotNull('finalized_at')
                ->where('total_minor', '>', 0)
                ->whereNotIn('id', DB::table('commercial_invoice_items')->select('invoice_id'))->count(),
            'lines_disagree_with_document' => $mismatch->count(),
            'detail' => $mismatch->map(fn ($row) => sprintf(
                'invoice %s: lines %d/%d/%d vs document %d/%d/%d',
                $row->number ?: $row->invoice_id,
                (int) $row->net, (int) $row->tax, (int) $row->gross,
                (int) $row->doc_net, (int) $row->doc_tax, (int) $row->doc_total
            ))->all() ?: ['none'],
        ];
    }

    /** @return array<string, mixed> */
    private function movements(): array
    {
        $out = ['ledger' => Schema::hasTable('commercial_financial_ledger') ? 'present' : 'absent'];

        if (Schema::hasTable('commercial_financial_ledger')) {
            $out['finalized_without_ledger_movement'] = DB::table('commercial_subscription_invoices')
                ->whereNotNull('finalized_at')->where('total_minor', '>', 0)
                ->whereNotIn('id', DB::table('commercial_financial_ledger')->where('document_type', 'invoice')->select('document_id'))
                ->count();

            $out['draft_with_ledger_movement'] = DB::table('commercial_financial_ledger')
                ->where('document_type', 'invoice')
                ->whereIn('document_id', DB::table('commercial_subscription_invoices')->where('status', 'draft')->select('id'))
                ->count();
        }

        if (Schema::hasTable('commercial_payment_transactions')) {
            // A row that claims money moved without any Stripe object to prove it is the one thing a receipt must
            // never be built from.
            $out['transactions_without_proof'] = DB::table('commercial_payment_transactions')
                ->where(fn ($query) => $query->whereNull('stripe_charge_id')->whereNull('stripe_refund_id')->whereNull('stripe_payment_intent_id'))
                ->count();

            // Refunding more than was ever paid on a document is the classic double refund, and it is catchable
            // from local rows alone because every payment and refund is keyed to the same invoice.
            $out['refunded_beyond_payment'] = ! Schema::hasTable('commercial_subscription_invoices') ? [] : DB::table('commercial_payment_transactions')
                ->join('commercial_subscription_invoices', 'commercial_subscription_invoices.id', '=', 'commercial_payment_transactions.invoice_id')
                ->selectRaw('commercial_payment_transactions.invoice_id as invoice_id,
                    sum(commercial_payment_transactions.amount_minor) as refunded,
                    max(commercial_subscription_invoices.paid_minor) as paid')
                ->where('commercial_payment_transactions.transaction_type', 'refund')
                ->where('commercial_payment_transactions.status', 'succeeded')
                ->groupBy('commercial_payment_transactions.invoice_id')
                ->havingRaw('sum(commercial_payment_transactions.amount_minor) > max(commercial_subscription_invoices.paid_minor)')
                ->get()
                ->map(fn ($row) => 'invoice ' . $row->invoice_id . ' refunded ' . (int) $row->refunded . ' over a paid ' . (int) $row->paid)
                ->all();
        }

        return $out;
    }

    /** Findings that are still open and at least as serious as the requested threshold. */
    private function openFindings(): \Illuminate\Database\Query\Builder
    {
        $rank = array_search($this->threshold(), self::SEVERITIES, true);

        return DB::table('commercial_reconciliation_findings')
            ->where('status', 'open')
            // SEVERITIES is ordered worst first, so the threshold and everything ahead of it qualifies.
            ->whereIn('severity', array_slice(self::SEVERITIES, 0, $rank + 1));
    }

    /** The severities at or above the requested threshold, worst first. */
    private function threshold(): string
    {
        $requested = (string) $this->option('min-severity');

        return in_array($requested, self::SEVERITIES, true) ? $requested : 'notice';
    }

    /** Highest severity still open, or null when nothing is outstanding. */
    private function worst(): ?string
    {
        $open = $this->openFindings()->pluck('severity')->unique();
        foreach (self::SEVERITIES as $severity) {
            if ($open->contains($severity)) {
                return $severity;
            }
        }

        return null;
    }

    private function limit(): int
    {
        return max(1, (int) $this->option('limit'));
    }

    /** @param array<string, mixed> $rows */
    private function section(string $title, array $rows): void
    {
        $this->line("\n<options=bold>{$title}</>");
        foreach ($rows as $key => $value) {
            $value = is_array($value) ? (count($value) === 1 && $value[0] === 'none' ? 'none' : PHP_EOL . '  - ' . implode(PHP_EOL . '  - ', $value)) : $value;
            $this->line('  ' . str_replace('_', ' ', $key) . ': ' . $value);
        }
    }
}
