<?php

namespace App\Services\Commercial;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * The only writer of commercial_financial_ledger.
 *
 * Rules this class enforces, because the rest of Phase 7 depends on them:
 *  - every entry needs an idempotency key, so a replayed webhook or a retried job posts once;
 *  - amounts are unsigned minor units carried with an explicit sign, so a sign convention cannot be
 *    reinterpreted per document type;
 *  - a group of entries is written atomically and may not push an invoice's receivable below zero, which is
 *    what stops a double refund or an over-applied credit from silently creating a negative payable;
 *  - there is no update, delete or void method. Corrections are opposing entries.
 */
class FinancialLedgerService
{
    public const ACCOUNTS = [
        'receivable',
        'subscription_revenue',
        'hub_booking_fee_revenue',
        'platform_fee_revenue',
        'vat_control',
        'customer_credit',
        'cash',
        'settlement',
        'write_off',
    ];

    public const DOCUMENT_TYPES = [
        'invoice', 'invoice_item', 'credit_note', 'debit_note', 'payment', 'refund',
        'business_credit', 'settlement', 'adjustment', 'opening_balance',
    ];

    /**
     * Which revenue account a charge type earns, and which one a reversal has to take it back from. Kept here so
     * an invoice, a credit note and a debit note cannot earn or reverse into different accounts: an unmapped
     * charge type is refused rather than guessed at.
     */
    public const REVENUE_ACCOUNTS = [
        'base_subscription' => 'subscription_revenue',
        'additional_trade_unit' => 'subscription_revenue',
        'subscription_proration' => 'subscription_revenue',
        'recurring_add_on' => 'subscription_revenue',
        'hub_booking_fee' => 'hub_booking_fee_revenue',
        'platform_fee' => 'platform_fee_revenue',
        'adjustment' => 'subscription_revenue',
    ];

    public static function revenueAccountFor(string $chargeType): string
    {
        $account = self::REVENUE_ACCOUNTS[$chargeType] ?? null;

        if ($account === null) {
            throw new InvalidArgumentException("Charge type {$chargeType} has no approved revenue account.");
        }

        return $account;
    }

    public function __construct(private readonly Phase7Gates $gates)
    {
    }

    /**
     * Post one entry.
     *
     * @param array<string, mixed> $entry
     * @return array{id: int, created: bool}
     */
    public function post(array $entry): array
    {
        return $this->postGroup((string) ($entry['entry_group'] ?? Str::uuid()->toString()), [$entry]);
    }

    /**
     * Post a balanced set of entries as one atomic movement.
     *
     * @param array<int, array<string, mixed>> $entries
     * @return array<int, array{id: int, created: bool}>
     */
    public function postGroup(string $group, array $entries): array
    {
        if ($group === '') {
            throw new InvalidArgumentException('A ledger entry group is required.');
        }

        if (! Schema::hasTable('commercial_financial_ledger')) {
            throw new RuntimeException('The financial ledger has not been migrated yet.');
        }

        $this->gates->require('invoice_ledger', "ledger entry group {$group}");

        $rows = [];
        foreach (array_values($entries) as $index => $entry) {
            $rows[] = $this->normalise($group, $index, $entry);
        }

        if (! $rows) {
            throw new InvalidArgumentException('A ledger group needs at least one entry.');
        }

        $posted = [];

        DB::transaction(function () use ($rows, $group, &$posted) {
            foreach ($rows as $row) {
                if ($row['account'] === 'receivable') {
                    $this->assertPayableStaysNonNegative($row);
                }

                // insertOrIgnore keeps a replayed group from doubling the movement; the row is then read back
                // so the caller always gets the id of the entry that actually exists.
                $inserted = DB::table('commercial_financial_ledger')->insertOrIgnore($row);

                $stored = DB::table('commercial_financial_ledger')->where('idempotency_key', $row['idempotency_key'])->first();
                if (! $stored) {
                    throw new RuntimeException("Ledger entry {$row['idempotency_key']} could not be written.");
                }

                $posted[] = ['id' => (int) $stored->id, 'created' => $inserted > 0];
            }
        });

        return $posted;
    }

    /**
     * @param array<string, mixed> $entry
     * @return array<string, mixed>
     */
    private function normalise(string $group, int $index, array $entry): array
    {
        foreach (['business_id', 'document_type', 'account', 'amount_minor'] as $required) {
            if (! array_key_exists($required, $entry) || $entry[$required] === null || $entry[$required] === '') {
                throw new InvalidArgumentException("Ledger entry is missing '{$required}'.");
            }
        }

        $amount = (int) $entry['amount_minor'];
        if ($amount < 0) {
            throw new InvalidArgumentException('Ledger amounts are unsigned minor units; use sign to give them a direction.');
        }

        if (! in_array((string) $entry['account'], self::ACCOUNTS, true)) {
            throw new InvalidArgumentException("Unknown ledger account '{$entry['account']}'.");
        }

        if (! in_array((string) $entry['document_type'], self::DOCUMENT_TYPES, true)) {
            throw new InvalidArgumentException("Unknown ledger document type '{$entry['document_type']}'.");
        }

        $sign = (int) ($entry['sign'] ?? 1);
        if (! in_array($sign, [1, -1], true)) {
            throw new InvalidArgumentException('Ledger sign must be +1 or -1.');
        }

        $currency = strtoupper((string) ($entry['currency'] ?? 'GBP'));

        return [
            'idempotency_key' => (string) ($entry['idempotency_key'] ?? "{$group}:{$index}"),
            'entry_group' => $group,
            'business_id' => (int) $entry['business_id'],
            'business_subscription_id' => isset($entry['business_subscription_id']) ? (int) $entry['business_subscription_id'] : null,
            'invoice_id' => isset($entry['invoice_id']) ? (int) $entry['invoice_id'] : null,
            'document_type' => (string) $entry['document_type'],
            'document_id' => isset($entry['document_id']) ? (int) $entry['document_id'] : null,
            'account' => (string) $entry['account'],
            'charge_type' => isset($entry['charge_type']) ? (string) $entry['charge_type'] : null,
            'sign' => $sign,
            'amount_minor' => $amount,
            'currency' => $currency === '' ? 'GBP' : $currency,
            'tax_rate_bps' => isset($entry['tax_rate_bps']) ? (int) $entry['tax_rate_bps'] : null,
            'tax_classification' => isset($entry['tax_classification']) ? (string) $entry['tax_classification'] : null,
            'service_period_start' => $this->timestamp($entry['service_period_start'] ?? null),
            'service_period_end' => $this->timestamp($entry['service_period_end'] ?? null),
            'occurred_at' => $this->timestamp($entry['occurred_at'] ?? now()) ?? now(),
            'description' => isset($entry['description']) ? (string) $entry['description'] : null,
            'metadata' => isset($entry['metadata']) && $entry['metadata'] !== null
                ? json_encode($entry['metadata'], JSON_THROW_ON_ERROR)
                : null,
            'created_by' => isset($entry['created_by']) ? (int) $entry['created_by'] : null,
            'created_at' => now(),
        ];
    }

    /**
     * A document's receivable may be reduced to zero but never below it. This is the ceiling that stops
     * credits, refunds and write-offs from being applied twice.
     */
    private function assertPayableStaysNonNegative(array $row): void
    {
        if (! array_key_exists('invoice_id', $row) || $row['invoice_id'] === null) {
            return;
        }

        $outstanding = (int) DB::table('commercial_financial_ledger')
            ->where('invoice_id', $row['invoice_id'])
            ->where('account', 'receivable')
            ->selectRaw('COALESCE(SUM(amount_minor * sign), 0) as net')
            ->value('net');

        $movement = (int) $row['amount_minor'] * (int) $row['sign'];

        if ($outstanding + $movement < 0) {
            throw new RuntimeException(
                "Ledger entry {$row['idempotency_key']} would make invoice {$row['invoice_id']} owe a negative amount "
                . "(outstanding {$outstanding}, movement {$movement}). Reduce the credited amount or post a correction entry instead."
            );
        }
    }

    /** Net signed balance for a business, optionally filtered. Used by statements and credit availability. */
    public function balance(int $businessId, ?string $account = null, $from = null, $to = null): int
    {
        $query = DB::table('commercial_financial_ledger')->where('business_id', $businessId);

        if ($account !== null) {
            $query->where('account', $account);
        }

        if ($from !== null) {
            $query->where('occurred_at', '>=', $this->timestamp($from));
        }

        if ($to !== null) {
            $query->where('occurred_at', '<=', $this->timestamp($to));
        }

        return (int) $query->selectRaw('COALESCE(SUM(amount_minor * sign), 0) as net')->value('net');
    }

    /** @return array<int, object> every entry of a business in chronological order */
    public function entries(int $businessId, $from = null, $to = null): array
    {
        $query = DB::table('commercial_financial_ledger')
            ->where('business_id', $businessId)
            ->orderBy('occurred_at')
            ->orderBy('id');

        if ($from !== null) {
            $query->where('occurred_at', '>=', $this->timestamp($from));
        }

        if ($to !== null) {
            $query->where('occurred_at', '<=', $this->timestamp($to));
        }

        return $query->get()->all();
    }

    /**
     * The control-account position, per tax classification and rate, for a window. Read-only and aggregated here so
     * the VAT working paper and the admin page cannot drift into computing tax their own way.
     *
     * `charged` and `reversed` are reported separately rather than netted away: a return has to show output tax and
     * the corrections that reduced it, and a single signed figure would hide which of the two moved.
     *
     * @return array<int, array{classification: string, rate_bps: int, charged: int, reversed: int, net: int, entries: int}>
     */
    public function controlAccountPositions(string $account = 'vat_control', $from = null, $to = null, array $filters = []): array
    {
        if (! Schema::hasTable('commercial_financial_ledger')) {
            return [];
        }

        $rows = $this->positionQuery($account, $from, $to, $filters)
            ->selectRaw("COALESCE(tax_classification, 'unclassified') as classification")
            ->selectRaw('COALESCE(tax_rate_bps, 0) as rate_bps')
            ->selectRaw('COALESCE(SUM(CASE WHEN sign = 1 THEN amount_minor ELSE 0 END), 0) as charged')
            ->selectRaw('COALESCE(SUM(CASE WHEN sign = -1 THEN amount_minor ELSE 0 END), 0) as reversed')
            ->selectRaw('COALESCE(SUM(amount_minor * sign), 0) as net')
            ->selectRaw('count(*) as entries')
            // Grouped by the expression rather than the alias, which is what ONLY_FULL_GROUP_BY MySQL insists on.
            ->groupByRaw("COALESCE(tax_classification, 'unclassified')")
            ->groupByRaw('COALESCE(tax_rate_bps, 0)')
            ->get();

        $positions = array_map(fn (object $row) => [
            'classification' => (string) $row->classification,
            'rate_bps' => (int) $row->rate_bps,
            'charged' => (int) $row->charged,
            'reversed' => (int) $row->reversed,
            'net' => (int) $row->net,
            'entries' => (int) $row->entries,
        ], $rows->all());

        // Highest rate first, then classification: the figure an accountant checks first is the standard-rated one,
        // and the order must not depend on which row a different database engine happened to read first.
        usort($positions, function (array $a, array $b) {
            return $b['rate_bps'] <=> $a['rate_bps'] ?: strcmp($a['classification'], $b['classification']);
        });

        return $positions;
    }

    /** Total movements in one account over a window, split the same way as the positions above. */
    public function controlAccountTotal(string $account = 'vat_control', $from = null, $to = null, array $filters = []): array
    {
        $row = $this->positionQuery($account, $from, $to, $filters)
            ->selectRaw('COALESCE(SUM(CASE WHEN sign = 1 THEN amount_minor ELSE 0 END), 0) as charged')
            ->selectRaw('COALESCE(SUM(CASE WHEN sign = -1 THEN amount_minor ELSE 0 END), 0) as reversed')
            ->selectRaw('COALESCE(SUM(amount_minor * sign), 0) as net')
            ->selectRaw('count(*) as entries')
            ->first();

        return $row === null
            ? ['charged' => 0, 'reversed' => 0, 'net' => 0, 'entries' => 0]
            : [
                'charged' => (int) $row->charged,
                'reversed' => (int) $row->reversed,
                'net' => (int) $row->net,
                'entries' => (int) $row->entries,
            ];
    }

    private function positionQuery(string $account, $from, $to, array $filters): \Illuminate\Database\Query\Builder
    {
        $query = DB::table('commercial_financial_ledger')->where('account', $account);

        if ($from !== null) {
            $query->where('occurred_at', '>=', $this->timestamp($from));
        }

        if ($to !== null) {
            $query->where('occurred_at', '<=', $this->timestamp($to));
        }

        foreach ($filters as $column => $value) {
            $query->where($column, $value);
        }

        return $query;
    }

    private function timestamp($value)
    {
        if ($value === null || $value === '') {
            return null;
        }

        return $value instanceof \DateTimeInterface ? $value : \Illuminate\Support\Carbon::parse($value);
    }
}
