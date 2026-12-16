<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 7 pre-flight inventory. Reads the existing financial data produced by phases 1-6 and
 * reports what the new invoicing/VAT/adjustment layer will have to reconcile, without writing a
 * single row. Historical balances are only ever *proposed* here; creating documents from them
 * needs an explicit approval in Admin > Finance (see linkmoto/docs/phase7-invoicing-vat.md).
 *
 * Usage: php artisan commercial:audit-phase7-readiness [--sections=all]
 */
class AuditPhase7Readiness extends Command
{
    protected $signature = 'commercial:audit-phase7-readiness';

    protected $description = 'Report the existing commercial financial data and Phase 7 readiness without writing anything';

    /** Tables the Phase 7 migrations are expected to create. */
    private const NEW_TABLES = [
        'commercial_financial_settings',
        'commercial_invoice_items',
        'commercial_tax_rates',
        'commercial_financial_ledger',
        'commercial_document_sequences',
        'commercial_credit_notes',
        'commercial_credit_note_lines',
        'commercial_debit_notes',
        'commercial_payment_transactions',
        'commercial_business_credits',
        'commercial_credit_applications',
        'commercial_payment_settlements',
        'commercial_reconciliation_findings',
        'commercial_notification_log',
    ];

    /** Columns migration 000002 is expected to add to the invoice mirror. */
    private const INVOICE_COLUMNS = [
        'business_id', 'number_source', 'invoice_kind', 'issued_at', 'net_minor', 'discount_minor',
        'credit_applied_minor', 'supplier_snapshot', 'customer_snapshot', 'tax_snapshot',
        'sync_status', 'payment_state', 'finalized_at', 'document_path', 'calculation_reference', 'idempotency_key',
    ];

    /** @var array<string, string> */
    private array $report = [];

    public function handle(): int
    {
        $this->line('<options=bold>Motonos Phase 7 readiness audit (read only)</>');
        $this->line('database: ' . DB::connection()->getDatabaseName() . ' (' . DB::getDriverName() . ')');

        $this->section('Feature gates', $this->gates());
        $this->section('Schema', $this->schema());
        $this->section('Subscription invoices', $this->invoices());
        $this->section('Subscriptions and billing anchors', $this->subscriptions());
        $this->section('Hub booking fees', $this->hubFees());
        $this->section('Capacity and proration ledger (gap B)', $this->capacity());
        $this->section('Connect settlement ledger (gap A)', $this->settlements());
        $this->section('Discount entitlements in force', $this->discounts());
        $this->section('VAT configuration (gap C)', $this->vat());
        $this->section('Code duplication (gap D)', $this->duplicates());
        $this->section('Proposed historical opening balances (needs approval)', $this->openingBalances());

        $path = $this->writeReport();
        $this->line($path ? "\nReport written to <info>{$path}</info>" : "\n<comment>Report file could not be written.</comment>");

        return self::SUCCESS;
    }

    /** @return array<string, mixed> */
    private function gates(): array
    {
        $out = ['mode' => (string) config('commercial_billing.mode'), 'enabled' => $this->yesNo((bool) config('commercial_billing.enabled'))];

        foreach ((array) config('commercial_billing.phase7', []) as $gate => $value) {
            $out[$gate] = $this->yesNo((bool) $value);
        }

        if ($out['mode'] !== 'test') {
            $out['notice'] = 'mode is not test: live Stripe paths require enabled=true as well';
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private function schema(): array
    {
        $missing = [];
        foreach (self::NEW_TABLES as $table) {
            if (!Schema::hasTable($table)) {
                $missing[] = $table;
            }
        }

        $columns = [];
        if (Schema::hasTable('commercial_subscription_invoices')) {
            foreach (self::INVOICE_COLUMNS as $column) {
                if (!Schema::hasColumn('commercial_subscription_invoices', $column)) {
                    $columns[] = $column;
                }
            }
        }

        return [
            'phase7_tables_missing' => $missing ? implode(', ', $missing) : 'none',
            'invoice_columns_missing' => Schema::hasTable('commercial_subscription_invoices')
                ? ($columns ? implode(', ', $columns) : 'none')
                : 'commercial_subscription_invoices is absent',
        ];
    }

    /** @return array<string, mixed> */
    private function invoices(): array
    {
        if (!Schema::hasTable('commercial_subscription_invoices')) {
            return ['table' => 'commercial_subscription_invoices is absent'];
        }

        $base = DB::table('commercial_subscription_invoices');
        $out = [
            'local_invoice_rows' => (clone $base)->count(),
            'missing_stripe_invoice_id' => (clone $base)->where(fn ($q) => $q->whereNull('stripe_invoice_id')->orWhere('stripe_invoice_id', ''))->count(),
            'missing_number' => (clone $base)->where(fn ($q) => $q->whereNull('number')->orWhere('number', ''))->count(),
            'missing_pdf' => (clone $base)->where(fn ($q) => $q->whereNull('invoice_pdf')->orWhere('invoice_pdf', ''))->count(),
            'zero_total' => (clone $base)->where('total_minor', 0)->count(),
        ];

        $out['status_breakdown'] = $this->breakdown('commercial_subscription_invoices', 'status');

        if (Schema::hasColumn('commercial_subscription_invoices', 'subtotal_minor')) {
            $out['totals_do_not_add_up'] = (clone $base)->whereRaw('subtotal_minor + tax_minor <> total_minor')->count();
        }

        if (Schema::hasColumn('commercial_subscription_invoices', 'business_subscription_id')) {
            $out['orphaned_subscription_rows'] = (clone $base)
                ->leftJoin('business_subscriptions as s', 's.id', '=', 'commercial_subscription_invoices.business_subscription_id')
                ->whereNull('s.id')->count();

            $duplicate = (clone $base)
                ->selectRaw('business_subscription_id, period_start, period_end, count(*) as aggregates')
                ->whereNotNull('period_start')->whereNotNull('period_end')
                ->groupBy('business_subscription_id', 'period_start', 'period_end')
                ->havingRaw('count(*) > 1')->get();
            $out['duplicate_periods'] = $duplicate->count();
            foreach ($duplicate as $row) {
                $out['duplicate_period_detail'][] = "subscription {$row->business_subscription_id} {$row->period_start} .. {$row->period_end} ({$row->aggregates} rows)";
            }
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private function subscriptions(): array
    {
        if (!Schema::hasTable('business_subscriptions')) {
            return ['table' => 'business_subscriptions is absent'];
        }

        $base = DB::table('business_subscriptions')->where('product_area', 'motonos');
        $out = [
            'motonos_subscriptions' => (clone $base)->count(),
            'active_or_trialing' => (clone $base)->whereIn('access_status', ['active', 'trialing'])->count(),
        ];

        foreach (['stripe_customer_id', 'stripe_subscription_id', 'billing_anchor_at', 'current_period_end', 'base_price_snapshot'] as $column) {
            if (!Schema::hasColumn('business_subscriptions', $column)) {
                $out["missing_{$column}"] = 'column absent';
                continue;
            }
            $out["missing_{$column}"] = (clone $base)->whereIn('access_status', ['active', 'trialing'])
                ->where(fn ($q) => $q->whereNull($column)->orWhere($column, ''))->count();
        }

        if (Schema::hasColumn('business_subscriptions', 'payment_status')) {
            $out['payment_status_breakdown'] = $this->breakdown('business_subscriptions', 'payment_status');
        }

        if (Schema::hasColumn('business_subscriptions', 'cancel_at_period_end')) {
            $out['cancel_at_period_end'] = (clone $base)->where('cancel_at_period_end', true)->count();
        }

        if (Schema::hasColumn('business_subscriptions', 'free_until')) {
            $out['inside_free_period'] = (clone $base)->whereDate('free_until', '>', now())->count();
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private function hubFees(): array
    {
        if (!Schema::hasTable('hub_booking_fees')) {
            return ['table' => 'hub_booking_fees is absent'];
        }

        $base = DB::table('hub_booking_fees');
        $out = [
            'fees' => (clone $base)->count(),
            'collection_status_breakdown' => $this->breakdown('hub_booking_fees', 'collection_status'),
            'accrued_but_unreserved' => (clone $base)->where('collection_status', 'accrued')->where(fn ($q) => $q->whereNull('reservation_reference')->orWhere('reservation_reference', ''))->count(),
            'reserved_not_collected' => (clone $base)->whereNotNull('reservation_reference')->where('reservation_reference', '<>', '')->where('collection_status', 'reserved')->count(),
            'eligible_uncollected_minor' => (int) (clone $base)->where('eligibility_status', 'eligible')->whereIn('collection_status', ['uncollected', 'accrued'])->sum('net_minor'),
        ];

        if (Schema::hasColumn('hub_booking_fees', 'vat_rate_bps')) {
            $out['missing_vat_rate'] = (clone $base)->where(fn ($q) => $q->whereNull('vat_rate_bps')->orWhere('vat_rate_bps', 0))->count();
        }

        $out['without_active_subscription'] = (clone $base)
            ->leftJoin('business_subscriptions as s', function ($join) {
                $join->on('s.id', '=', 'hub_booking_fees.origin_subscription_id')
                    ->whereIn('s.access_status', ['active', 'trialing']);
            })->where('s.id', null)
            ->where('hub_booking_fees.collection_status', '!=', 'collected')->count();

        return $out;
    }

    /** @return array<string, mixed> */
    private function capacity(): array
    {
        $out = [];
        foreach (['commercial_billing_periods', 'commercial_capacity_events', 'commercial_capacity_charges'] as $table) {
            $out[$table] = Schema::hasTable($table) ? DB::table($table)->count() : 'table absent';
        }

        if (Schema::hasTable('commercial_capacity_events')) {
            $out['events_with_chargeable_units'] = DB::table('commercial_capacity_events')->where('chargeable_units', '>', 0)->count();
        }

        if (Schema::hasTable('commercial_capacity_charges')) {
            $out['charge_status_breakdown'] = $this->breakdown('commercial_capacity_charges', 'status');
            $out['charges_linked_to_stripe'] = DB::table('commercial_capacity_charges')->whereNotNull('stripe_invoice_id')->count();
        }

        $out['finding'] = 'billing periods are never inserted and capacity charges are never written, so '
            . 'activations beyond the included Trade Units currently abort 409 instead of prorating. '
            . 'mid_period_prorate stays off until that write side is completed and reviewed.';

        return $out;
    }

    /** @return array<string, mixed> */
    private function settlements(): array
    {
        $out = [];
        $out['commercial_payment_settlements'] = Schema::hasTable('commercial_payment_settlements')
            ? DB::table('commercial_payment_settlements')->count() : 'table absent';
        $out['commercial_payment_transactions'] = Schema::hasTable('commercial_payment_transactions')
            ? DB::table('commercial_payment_transactions')->count() : 'table absent';

        if (Schema::hasTable('business_stripe_accounts')) {
            $out['connect_accounts'] = DB::table('business_stripe_accounts')->count();
            if (Schema::hasColumn('business_stripe_accounts', 'onboarding_status')) {
                $out['onboarding_status_breakdown'] = $this->breakdown('business_stripe_accounts', 'onboarding_status');
            }
        }

        $out['finding'] = 'no application_fee_amount or transfer_data is sent anywhere today and the only customer '
            . 'payment path is the hardcoded legacy amount in Modules/ClientHub InvoiceController::paymentIntent, '
            . 'so platform fees can only be recorded once settlement_ledger has a source of truth to read from.';

        return $out;
    }

    /** @return array<string, mixed> */
    private function discounts(): array
    {
        if (!Schema::hasTable('business_discounts')) {
            return ['table' => 'business_discounts is absent'];
        }

        $base = DB::table('business_discounts');
        $out = [
            'entitlements' => (clone $base)->count(),
            'status_breakdown' => $this->breakdown('business_discounts', 'status'),
            'missing_programme_version' => (clone $base)->whereNull('programme_version_id')->count(),
        ];

        if (Schema::hasTable('discount_programme_versions')) {
            $out['programme_versions'] = DB::table('discount_programme_versions')->count();
        }

        if (Schema::hasColumn('business_discounts', 'rate_bps')) {
            $rates = (clone $base)->selectRaw('rate_bps, count(*) as aggregates')->groupBy('rate_bps')->orderBy('rate_bps')
                ->get()->map(fn ($row) => "{$row->rate_bps} bps x {$row->aggregates}")->all();
            $out['rates_in_force'] = $rates ? implode(', ', $rates) : 'none';
        }

        $out['note'] = 'the snapshot on each row is what Phase 7 must reuse; re-pricing history from the current '
            . 'programme version is forbidden.';

        return $out;
    }

    /** @return array<string, mixed> */
    private function vat(): array
    {
        $out = [];
        $bps = config('commercial_billing.hub_booking_fee_vat_bps');
        $out['hub_booking_fee_vat_bps'] = $bps === null ? 'unset (hub fee requests abort 503)' : (string) $bps;
        $out['commercial_tax_rates'] = Schema::hasTable('commercial_tax_rates') ? DB::table('commercial_tax_rates')->count() : 'table absent';

        if (Schema::hasTable('vat_rates')) {
            $out['legacy_vat_rates_rows'] = DB::table('vat_rates')->count();
            $out['legacy_vat_rates_note'] = 'vat_rates serves the vendor/customer invoices only and must not be reused for subscriptions.';
        }

        $out['finding'] = 'there is no per-line tax snapshot, no classification and no effective dating yet; '
            . 'tax_enabled stays off until a rate per classification is approved in Billing & Tax Settings.';

        return $out;
    }

    /** @return array<string, mixed> */
    private function duplicates(): array
    {
        $found = [];
        foreach (['StripeBilling.php', 'Founding50EligibilityService.php', 'SettingController.php'] as $file) {
            if (is_file(base_path($file))) {
                $found[] = $file;
            }
        }

        return [
            'root_level_copies' => $found ? implode(', ', $found) : 'none',
            'handling' => 'all Phase 7 work goes into app/Services/Commercial; the copies are reported, never edited.',
        ];
    }

    /** @return array<string, mixed> */
    private function openingBalances(): array
    {
        if (!Schema::hasTable('commercial_subscription_invoices') || !Schema::hasColumn('commercial_subscription_invoices', 'remaining_minor')) {
            return ['table' => 'no invoice mirror to derive balances from'];
        }

        $rows = DB::table('commercial_subscription_invoices')
            ->selectRaw('business_subscription_id, count(*) as invoices, sum(remaining_minor) as outstanding_minor, max(currency) as currency')
            ->where('remaining_minor', '>', 0)
            ->groupBy('business_subscription_id')->orderByDesc('outstanding_minor')->limit(25)->get();

        $out = [
            'subscriptions_with_outstanding' => $rows->count(),
            'outstanding_minor_total_sample' => (int) $rows->sum('outstanding_minor'),
        ];

        foreach ($rows as $row) {
            $out['candidate_' . $row->business_subscription_id] = "{$row->invoices} invoice(s), outstanding {$row->outstanding_minor} {$row->currency}";
        }

        $out['finding'] = 'these are proposals only. No document, credit or ledger entry is created from them '
            . 'until each candidate is reviewed and approved.';

        return $out;
    }

    /** @return array<string, int> */
    private function breakdown(string $table, string $column): array
    {
        if (!Schema::hasTable($table) || !Schema::hasColumn($table, $column)) {
            return ['column absent' => 0];
        }

        return DB::table($table)->selectRaw("{$column} as name, count(*) as aggregates")
            ->groupBy($column)->orderByDesc('aggregates')->pluck('aggregates', 'name')->all();
    }

    /** @param array<string, mixed> $rows */
    private function section(string $title, array $rows): void
    {
        $this->line("\n<fg=#f26622;options=bold>{$title}</>");

        $lines = [];
        foreach ($rows as $key => $value) {
            if (is_array($value)) {
                $parts = [];
                foreach ($value as $label => $count) {
                    $parts[] = ($label === '' || $label === null ? 'blank' : $label) . '=' . $count;
                }
                $title2 = ucwords(str_replace('_', ' ', (string) $key));
                $this->line('  ' . $title2 . ': ' . ($parts ? implode(', ', $parts) : 'none'));
                $lines[] = "- **{$title2}**: " . ($parts ? implode(', ', $parts) : 'none');
                continue;
            }

            $label = ucwords(str_replace('_', ' ', (string) $key));
            if (in_array($key, ['finding', 'note', 'notice', 'handling'], true)) {
                $this->line('  <comment>' . $value . '</comment>');
                $lines[] = "- " . $value;
                continue;
            }

            $this->line('  ' . $label . ': ' . $value);
            $lines[] = "- **{$label}**: {$value}";
        }

        $this->report[$title] = implode("\n", $lines);
    }

    private function yesNo(bool $value): string
    {
        return $value ? 'on' : 'off';
    }

    private function writeReport(): ?string
    {
        $directory = base_path('.tmp');
        if (!is_dir($directory) && !@mkdir($directory, 0775, true)) {
            return null;
        }

        $markdown = ["# Phase 7 existing-data audit", '', 'Generated: ' . now()->toIso8601String(),
            'Database: ' . DB::connection()->getDatabaseName(), ''];
        foreach ($this->report as $title => $body) {
            $markdown[] = '## ' . $title;
            $markdown[] = $body !== '' ? $body : '- nothing to report';
            $markdown[] = '';
        }

        $path = $directory . DIRECTORY_SEPARATOR . 'phase7-audit.md';

        return file_put_contents($path, implode("\n", $markdown) . "\n") !== false ? '.tmp/phase7-audit.md' : null;
    }
}
