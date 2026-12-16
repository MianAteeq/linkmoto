<?php

namespace Modules\Admin\Http\Controllers\Admin\Finance;

use App\Services\Commercial\AdjustmentActor;
use App\Services\Commercial\FinancialAdjustmentService;
use App\Services\Commercial\FinancialSettings;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Shared behaviour for the Finance section.
 *
 * Two things are deliberately centralised here. Money is rendered the same way on every finance page (the same
 * convention the PDF and the statement service already use: minor units, a currency prefix, never a float), and
 * the actor handed to the adjustment services is built from the permissions the admin actually holds right now,
 * so revoking a permission takes effect on the next click rather than the next deploy.
 *
 * Nothing in this base class computes a financial figure. Every amount shown by a finance page was stored by a
 * service; these helpers only decide how it is printed.
 */
abstract class FinanceController
{
    /** Every permission the Finance section gates on, mirroring the `Business Finance Permissions` seeder group. */
    public const PERMISSIONS = [
        'Finance Overview', 'Commercial Invoices', 'Payments', 'Statements', 'Credit Notes', 'Debit Notes',
        'Refunds', 'Adjustment Request', 'Adjustment Approve', 'VAT Configuration', 'Reconciliation',
        'Financial Reports',
    ];

    /**
     * @param array<int, string> $permissions the subset worth resolving for this action
     */
    protected function actor(array $permissions = self::PERMISSIONS): AdjustmentActor
    {
        return AdjustmentActor::admin(auth('admin')->user(), $permissions);
    }

    /**
     * The second check on a permission the route middleware already applied. Cheap, and it keeps a finance page
     * honest if it is ever moved out of the group or reached through an alias route: no page renders for someone
     * who cannot see it, whatever the routing table says at the time.
     */
    protected function authorizeFinance(string $permission): void
    {
        abort_unless($this->actor([$permission])->may($permission), 403);
    }

    protected function settings(): FinancialSettings
    {
        return app(FinancialSettings::class);
    }

    /**
     * Run one lifecycle move on an adjustment document and turn the outcome into a flash message. Credit notes,
     * debit notes and refunds share a state machine, so they share these words too: the controller never learns a
     * per-document vocabulary for what is the same decision.
     *
     * Every refusal - a closed gate, a missing permission, a self-approval, an illegal edge - arrives here as an
     * exception carrying the reason, and is shown to the operator unchanged. Swallowing it into "something went
     * wrong" would leave someone guessing which approval they are short of.
     */
    protected function lifecycle(
        FinancialAdjustmentService $adjustments,
        string $type,
        int $id,
        string $action,
        AdjustmentActor $actor,
        ?string $note = null
    ): RedirectResponse {
        try {
            $stage = match ($action) {
                'submit' => $adjustments->submit($type, $id, $actor, $note),
                'approve' => $adjustments->approve($type, $id, $actor, $note),
                'reject' => $adjustments->reject($type, $id, $actor, (string) $note),
                'cancel' => $adjustments->cancel($type, $id, $actor, (string) $note),
                'void' => $adjustments->void($type, $id, $actor, (string) $note),
                default => throw new \InvalidArgumentException("Unknown lifecycle action '{$action}'."),
            };
        } catch (Throwable $exception) {
            // Refused on the page rather than as an error screen: the service message already names the exact
            // approval or permission that is missing, which is what an operator needs to act on next.
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', ucfirst(str_replace('_', ' ', $type)) . " #{$id} is now \"{$stage}\".");
    }

    /**
     * The lifecycle buttons a document page may offer.
     *
     * Which stages come next is the state machine's answer, never the page's; what each one is called, and what it
     * costs to click it, lives here. `issue` is listed apart from the machine's own words because it is the act that
     * moves money - the machine reaches its terminal through the service rather than through a lifecycle call, so an
     * approved document offers "Issue" while the edge it will actually take is the one into `processing`.
     *
     * A button the actor may not use is still shown, but disabled and carrying the reason, so a missing permission or
     * a closed gate reads as a named obstacle instead of as a control that silently vanished. The service enforces
     * all of it again on the way in; the page never relies on that for the explanation.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function lifecycleActions(string $type, int $id, string $status, string $prefix, AdjustmentActor $actor, bool $documents, FinancialAdjustmentService $adjustments): array
    {
        // target stage => [route suffix, label, reason policy, permission needed]
        $words = [
            'pending_approval' => ['submit', 'Send for approval', 'optional', FinancialAdjustmentService::REQUEST],
            'approved' => ['approve', 'Approve', 'required', FinancialAdjustmentService::APPROVE],
            'rejected' => ['reject', 'Reject', 'required', FinancialAdjustmentService::APPROVE],
            'cancelled' => ['cancel', 'Cancel', 'required', FinancialAdjustmentService::REQUEST],
            'void' => ['void', 'Void', 'required', FinancialAdjustmentService::APPROVE],
        ];
        $reachable = FinancialAdjustmentService::stagesFrom($type, $status);
        $raisedBy = $adjustments->raisedBy($type, $id);
        $actions = [];

        if ($status === 'processing' || in_array('processing', $reachable, true)) {
            $actions[] = $this->action($prefix, $id, 'issue', $status === 'approved' ? 'Issue' : 'Retry issue', 'none', FinancialAdjustmentService::APPROVE, $actor, $documents, $raisedBy);
        }

        foreach ($reachable as $stage) {
            if (! isset($words[$stage])) {
                continue;
            }
            $actions[] = $this->action($prefix, $id, $words[$stage][0], $words[$stage][1], $words[$stage][2], $words[$stage][3], $actor, $documents, $raisedBy);
        }

        return $actions;
    }

    /**
     * One described button. `blocked` is null when it may be clicked and the sentence to print beside it when not,
     * so the absence of an action is explained rather than left as an empty space.
     *
     * @return array<string, mixed>
     */
    private function action(string $prefix, int $id, string $suffix, string $label, string $reason, string $permission, AdjustmentActor $actor, bool $documents, ?int $raisedBy): array
    {
        $name = "admin.finance.{$prefix}.{$suffix}";
        $blocked = null;

        // A document row can only reach a stage its own type is allowed to enter, so a missing endpoint here would
        // mean corrupt data rather than a decision to make. Saying so beats a 500 from the URL generator.
        if (! Route::has($name)) {
            $blocked = 'This document type has no "' . strtolower($label) . '" step, so the row sits in a stage it should not be in. Check the ledger before signing anything off.';
        } elseif (! $actor->may($permission)) {
            $blocked = "Needs the '{$permission}' permission.";
        } elseif (! $documents) {
            $blocked = 'Needs the Phase 7 documents approval.';
        } elseif ($suffix === 'approve' && $raisedBy !== null && $raisedBy === $actor->id) {
            $blocked = 'You raised this document, so another approver must sign it off.';
        }

        return [
            'route' => Route::has($name) ? route($name, $id) : null,
            'label' => $label,
            'reason' => $reason,
            'solid' => in_array($suffix, ['issue', 'approve'], true),
            'confirm' => in_array($suffix, ['issue', 'void'], true)
                ? $label . '? This changes what the business is owed and cannot be undone.'
                : null,
            'blocked' => $blocked,
        ];
    }

    /**
     * The trail a document carries on itself, newest last. Append-only, so this is also the only history an
     * operator can see after the fact - which is why the timeline is rendered rather than a current-status badge.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function trail(FinancialAdjustmentService $adjustments, string $type, int $id): array
    {
        try {
            return array_map(fn (array $entry) => $entry + [
                'at' => $this->dateTime($entry['at'] ?? null),
                'actor' => ($entry['actor'] ?? 'system') . ' #' . (int) ($entry['actor_id'] ?? 0),
            ], $adjustments->history($type, $id));
        } catch (Throwable $exception) {
            return [];
        }
    }

    protected function currency(): string
    {
        return $this->settings()->currency();
    }

    /** Minor units as printed money. Same rule as InvoicePdfService: the sign leads, the currency follows. */
    protected function money(?int $minor, ?string $currency = null): string
    {
        $currency = strtoupper((string) ($currency ?: 'GBP'));
        $minor = (int) $minor;

        return ($minor < 0 ? '-' : '') . ($currency === 'GBP' ? '£' : $currency . ' ')
            . number_format(abs($minor) / 100, 2);
    }

    /**
     * Read a typed money amount back into minor units. This is a parsing rule, not a calculation: the figure an
     * operator enters is the figure the document will carry.
     *
     * Anything with more than two decimals is refused rather than rounded. £10.005 is not £10.01 for these
     * purposes - it is a sign the amount was derived somewhere nobody approved, and the platform must not quietly
     * choose which of the two answers the operator meant.
     */
    protected function minor(?string $amount): ?int
    {
        $clean = str_replace([',', ' ', "\xc2\xa3"], '', trim((string) $amount));

        if ($clean === '' || ! preg_match('/^-?\d{1,12}(\.\d{1,2})?$/', $clean)) {
            return null;
        }

        return (int) round((float) $clean * 100);
    }

    /** Basis points as a rate label. Zero is spelled out, because "0%" on a VAT invoice reads like an error. */
    protected function rate(?int $bps): string
    {
        $bps = (int) $bps;

        return $bps <= 0 ? 'No VAT' : rtrim(rtrim(number_format($bps / 100, 2), '0'), '.') . '%';
    }

    protected function date($value): string
    {
        return $value ? CarbonImmutable::parse($value)->toDateString() : '—';
    }

    protected function dateTime($value): string
    {
        return $value ? CarbonImmutable::parse($value)->setTimezone('Europe/London')->format('j M Y H:i') : '—';
    }

    protected function label(?string $value): string
    {
        return $value === null || $value === '' ? '—' : str_replace('_', ' ', $value);
    }

    /**
     * Company names for a set of business ids, in one query. Read-only and tolerant of a missing profile: an
     * invoice must still list even if the business behind it has since been deleted.
     *
     * @param iterable<int, int|null> $businessIds
     * @return array<int, string>
     */
    protected function businessNames(iterable $businessIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', (array) $businessIds))));

        if ($ids === [] || ! Schema::hasTable('vendor_profiles')) {
            return [];
        }

        return array_map('strval', DB::table('vendor_profiles')
            ->whereIn('vender_id', $ids)
            ->pluck('company_name', 'vender_id')
            ->all());
    }

    /**
     * A stored tax snapshot as display rows.
     *
     * Two shapes reach here: a credit note stores the period summary (`total_*_minor` plus a bucket per
     * classification) and a debit note stores the single quote it was priced from (`listed/net/tax/gross`). The
     * difference is naming, not arithmetic, so this reads whichever keys exist and hands the page label/value pairs
     * that are already strings. A snapshot is provenance - which rate, from which row, under which policy - and is
     * the answer to "why is the VAT this figure?" three months after the rate card has moved.
     *
     * @return array{present: bool, facts: array<int, array<string, string>>, buckets: array<int, array<string, string>>}
     */
    protected function taxSnapshot(array $snapshot, string $currency): array
    {
        if ($snapshot === []) {
            return ['present' => false, 'facts' => [], 'buckets' => []];
        }

        $facts = [];
        $words = [
            'mode' => 'Pricing mode',
            'pricing_mode' => 'Pricing mode',
            'tax_mode' => 'Tax mode',
            'charge_type' => 'Charge type',
            'classification' => 'Classification',
            'jurisdiction' => 'Jurisdiction',
            'source' => 'Rate source',
            'policy_version' => 'Policy version',
        ];

        foreach ($words as $key => $heading) {
            if (isset($snapshot[$key]) && is_scalar($snapshot[$key]) && (string) $snapshot[$key] !== '') {
                $facts[] = ['label' => $heading, 'value' => $this->label((string) $snapshot[$key])];
            }
        }

        if (array_key_exists('vat_registered', $snapshot)) {
            $facts[] = ['label' => 'Supplier VAT registered', 'value' => $snapshot['vat_registered'] ? 'yes' : 'no'];
        }
        if (!empty($snapshot['reversal'])) {
            $facts[] = ['label' => 'Direction', 'value' => 'reversal of VAT already charged'];
        }
        if (array_key_exists('inclusive', $snapshot)) {
            $facts[] = ['label' => 'Rate basis', 'value' => $snapshot['inclusive']
                ? 'VAT included in the listed price'
                : 'VAT added on top of the listed price'];
        }
        if (isset($snapshot['rate_bps'])) {
            $facts[] = ['label' => 'Rate', 'value' => $this->rate((int) $snapshot['rate_bps'])];
        }
        if (!empty($snapshot['rate_id'])) {
            $facts[] = ['label' => 'Rate row', 'value' => '#' . (int) $snapshot['rate_id']];
        }
        if (array_key_exists('needs_approval', $snapshot)) {
            $facts[] = ['label' => 'Awaiting a decision', 'value' => $snapshot['needs_approval'] ? 'yes' : 'no'];
        }
        if (!empty($snapshot['reason'])) {
            $facts[] = ['label' => 'Reason recorded', 'value' => (string) $snapshot['reason']];
        }

        $amounts = [
            'Net of VAT' => $snapshot['total_net_minor'] ?? $snapshot['net_minor'] ?? null,
            'VAT' => $snapshot['total_tax_minor'] ?? $snapshot['tax_minor'] ?? null,
            'Gross' => $snapshot['total_gross_minor'] ?? $snapshot['gross_minor'] ?? $snapshot['listed_minor'] ?? null,
        ];
        foreach ($amounts as $heading => $minor) {
            if ($minor !== null) {
                $facts[] = ['label' => $heading, 'value' => $this->money((int) $minor, $currency)];
            }
        }

        $buckets = [];
        foreach ((array) ($snapshot['by_classification'] ?? []) as $bucket) {
            if (! is_array($bucket)) {
                continue;
            }
            $buckets[] = [
                'classification' => $this->label((string) ($bucket['classification'] ?? '')),
                'rate' => $this->rate((int) ($bucket['rate_bps'] ?? 0)),
                'net' => $this->money((int) ($bucket['net_minor'] ?? 0), $currency),
                'tax' => $this->money((int) ($bucket['tax_minor'] ?? 0), $currency),
            ];
        }

        return ['present' => true, 'facts' => $facts, 'buckets' => $buckets];
    }

    /**
     * The four facts a linked invoice needs on another document's page, already rendered. Every detail page points
     * back at an invoice, and none of them should be the place that decides how £ figures are printed.
     *
     * @return array<string, mixed>|null
     */
    protected function invoiceSummary(?int $invoiceId, string $currency): ?array
    {
        if ($invoiceId === null || ! $this->ready('commercial_subscription_invoices')) {
            return null;
        }

        $row = DB::table('commercial_subscription_invoices')->where('id', $invoiceId)
            ->first(['id', 'number', 'status', 'total_minor', 'paid_minor', 'remaining_minor', 'currency']);

        if ($row === null) {
            return null;
        }

        $local = strtoupper((string) $row->currency) ?: $currency;

        return [
            'id' => (int) $row->id,
            'number' => (string) ($row->number ?: 'DRAFT-' . $row->id),
            'status' => (string) $row->status,
            'total' => $this->money((int) $row->total_minor, $local),
            'paid' => $this->money((int) $row->paid_minor, $local),
            'remaining' => $this->money((int) $row->remaining_minor, $local),
        ];
    }

    /**
     * Whether the finance tables this page needs are present. A page renders an explanatory panel rather than a
     * 500 when Phase 7 migrations have not been run on this installation yet.
     */
    protected function ready(string ...$tables): bool
    {
        foreach ($tables as $table) {
            if (! Schema::hasTable($table)) {
                return false;
            }
        }

        return true;
    }

    /**
     * A Stripe client only when billing is actually configured. Every Stripe-backed action is optional: the
     * document state lives in Motonos, so the page still works (and says so) when no key is set.
     */
    protected function stripe(): ?\Stripe\StripeClient
    {
        if (! config('commercial_billing.enabled') || ! in_array(config('commercial_billing.mode'), ['test', 'live'], true)) {
            return null;
        }

        try {
            return app(\App\Services\Commercial\StripeBilling::class)->client();
        } catch (\Throwable $exception) {
            // abort_unless() inside client() raises an HttpException; an unconfigured key is not a page failure.
            return null;
        }
    }

    /**
     * The signed sum of one ledger account over an optional window. Statements, the overview and the VAT working
     * paper all need this, and all of them must read it the same way: `amount_minor * sign`, never a label.
     */
    protected function ledgerSum(string $account, ?CarbonImmutable $from = null, ?CarbonImmutable $to = null, array $filters = []): int
    {
        if (! $this->ready('commercial_financial_ledger')) {
            return 0;
        }

        $query = DB::table('commercial_financial_ledger')->where('account', $account);

        if ($from !== null) {
            $query->where('occurred_at', '>=', $from->toDateTimeString());
        }

        if ($to !== null) {
            $query->where('occurred_at', '<=', $to->toDateTimeString());
        }

        foreach ($filters as $column => $value) {
            $query->where($column, $value);
        }

        return (int) $query->selectRaw('COALESCE(SUM(amount_minor * sign), 0) as net')->value('net');
    }

    /**
     * Turn a request's period argument (`2026-12`) into a bounded window. An unparsable value returns null so the
     * caller can show a message instead of silently reporting a whole history as one month.
     *
     * @return array{from: CarbonImmutable, to: CarbonImmutable, label: string}|null
     */
    protected function period(?string $period): ?array
    {
        $period = trim((string) $period);
        if (! preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', $period, $matches)) {
            return null;
        }

        $start = CarbonImmutable::create((int) $matches[1], (int) $matches[2], 1, 0, 0, 0, 'Europe/London');

        return ['from' => $start, 'to' => $start->endOfMonth(), 'label' => $start->format('F Y')];
    }

    /**
     * The months the ledger has movements in, newest first. Used as the period picker on the VAT page so an
     * operator is never offered a period that cannot possibly contain anything.
     *
     * @return array<int, string>
     */
    protected function ledgerPeriods(): array
    {
        if (! $this->ready('commercial_financial_ledger')) {
            return [];
        }

        // SUBSTR rather than a date function: `occurred_at` is stored as 'YYYY-MM-DD HH:MM:SS' text on both sqlite
        // and MySQL, so the same expression works in tests and on the developer database. strftime() would only
        // exist on one of them.
        return DB::table('commercial_financial_ledger')
            ->selectRaw('SUBSTR(occurred_at, 1, 7) as period, count(*) as total')
            ->groupBy('period')
            ->orderByDesc('period')
            ->limit(36)
            ->pluck('period')
            ->map(fn ($value) => (string) $value)
            ->all();
    }
}
