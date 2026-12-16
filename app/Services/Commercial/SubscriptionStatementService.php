<?php

namespace App\Services\Commercial;

use Carbon\CarbonImmutable;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A statement of account: what was owed, what moved, and what is owed now.
 *
 * Every figure comes from commercial_financial_ledger and from nowhere else. Invoice and document statuses are
 * deliberately not consulted - a status says how someone last labelled a row, the ledger says what was posted,
 * and only the reconciliation service is allowed to compare the two. Reading balances from the ledger is what
 * makes an opening balance defensible in a dispute: those entries cannot be edited or deleted by any code path,
 * so the sum either matches the movements or the mismatch is itself a finding.
 *
 * The statement is a view and writes nothing: no document row, no ledger entry, no allocated number. Consuming a
 * legal document number because somebody looked at their account would put gaps in the numbering of real
 * documents, which is exactly the evidence auditors read as deleted history.
 *
 * Two lanes are reported, and each balances on its own. 'owed' is the invoice receivable - what the business has
 * been charged and has not settled. 'credit' is account credit the business holds and may spend. They are not
 * merged: credit reduces what is owed only when it is actually applied to an invoice, and a single combined
 * figure would let a granted credit look like a payment that never happened.
 */
class SubscriptionStatementService
{
    public const DIRECTORY = 'phase7/statements';

    /** Statement lane => the ledger account that decides it. */
    public const LANES = ['owed' => 'receivable', 'credit' => 'customer_credit'];

    /**
     * Document table, the columns to read a customer-recognisable reference from in order of preference, and the
     * prefix for documents whose only identifier is a row id.
     *
     * A statement line that cannot be traced back to a document the customer holds is not evidence.
     */
    private const REFERENCES = [
        'invoice' => ['commercial_subscription_invoices', ['number', 'stripe_invoice_id'], ''],
        'payment' => ['commercial_payment_transactions', ['stripe_charge_id', 'stripe_payment_intent_id'], ''],
        'refund' => ['commercial_payment_transactions', ['stripe_refund_id', 'stripe_charge_id'], ''],
        'credit_note' => ['commercial_credit_notes', ['number', 'stripe_credit_note_id'], ''],
        'debit_note' => ['commercial_debit_notes', ['number'], ''],
        'business_credit' => ['commercial_business_credits', ['id'], 'CREDIT-'],
    ];

    public function __construct(
        private readonly Phase7Gates $gates,
        private readonly FinancialSettings $settings,
    ) {
    }

    /**
     * The statement as numbers.
     *
     * @param array{from?: mixed, to?: mixed, invoice_id?: int|null, currency?: string|null, open_items_only?: bool} $filters
     * @return array<string, mixed>
     */
    public function build(int $businessId, array $filters = []): array
    {
        $this->gates->require('documents', 'the statement for business ' . $businessId);

        if (! Schema::hasTable('commercial_financial_ledger')) {
            throw new RuntimeException('The financial ledger has not been migrated yet, so no statement can be produced.');
        }

        $currency = strtoupper((string) ($filters['currency'] ?? $this->settings->currency())) ?: 'GBP';
        // A period typed as dates has to include the whole of its last day. Reading "to 14 December" as midnight
        // would drop every movement of the day the operator is asking about and show a settled account.
        $from = $this->moment($filters['from'] ?? null);
        $to = $this->moment($filters['to'] ?? null, true);

        if ($from !== null && $to !== null && $to->lt($from)) {
            throw new RuntimeException('A statement period cannot end before it starts.');
        }

        $invoiceId = isset($filters['invoice_id']) && $filters['invoice_id'] !== null ? (int) $filters['invoice_id'] : null;
        $entries = $this->entries($businessId, $invoiceId);
        $references = $this->references($entries);

        // Everything is partitioned per document group (one invoice, or the entries that belong to no invoice)
        // before any filter is applied, so that hiding a settled invoice drops its whole story - the charge that
        // raised it and the payment that cleared it - and can never drop money on one side of the balance only.
        $groups = [];
        $foreign = 0;

        foreach ($entries as $entry) {
            if (strtoupper((string) $entry->currency) !== $currency) {
                $foreign++;
                continue;
            }

            $lane = array_search((string) $entry->account, self::LANES, true);
            if ($lane === false) {
                continue;
            }

            $at = CarbonImmutable::parse((string) $entry->occurred_at);
            $phase = $from !== null && $at->lt($from) ? 'before' : ($to !== null && $at->gt($to) ? 'after' : 'within');
            $key = $entry->invoice_id === null ? 'general' : 'invoice:' . (int) $entry->invoice_id;

            $groups[$key] ??= [
                'owed' => ['before' => 0, 'within' => 0],
                'credit' => ['before' => 0, 'within' => 0],
                'entries' => [],
            ];

            if ($phase !== 'after') {
                $groups[$key][$lane][$phase] += (int) $entry->amount_minor * (int) $entry->sign;
            }

            $groups[$key]['entries'][] = ['lane' => $lane, 'phase' => $phase, 'at' => $at, 'entry' => $entry];
        }

        $opening = ['owed' => 0, 'credit' => 0];
        $closing = ['owed' => 0, 'credit' => 0];
        $folded = ['groups' => 0, 'owed' => 0, 'credit' => 0];
        $pending = [];

        foreach ($groups as $key => $group) {
            $end = [
                'owed' => $group['owed']['before'] + $group['owed']['within'],
                'credit' => $group['credit']['before'] + $group['credit']['within'],
            ];

            if (($filters['open_items_only'] ?? false) && $end['owed'] === 0 && $end['credit'] === 0) {
                $folded['groups']++;
                $folded['owed'] += $group['owed']['before'];
                $folded['credit'] += $group['credit']['before'];
                continue;
            }

            $opening['owed'] += $group['owed']['before'];
            $opening['credit'] += $group['credit']['before'];
            $closing['owed'] += $end['owed'];
            $closing['credit'] += $end['credit'];

            foreach ($group['entries'] as $item) {
                if ($item['phase'] === 'within') {
                    $pending[] = $item + ['key' => $key];
                }
            }
        }

        usort($pending, fn (array $a, array $b): int => [$a['at']->toDateTimeString(), (int) $a['entry']->id]
            <=> [$b['at']->toDateTimeString(), (int) $b['entry']->id]);

        $running = $opening;
        $totals = ['charged' => 0, 'settled' => 0, 'granted' => 0, 'spent' => 0];
        $rows = [];

        foreach ($pending as $item) {
            $entry = $item['entry'];
            $movement = (int) $entry->amount_minor * (int) $entry->sign;
            $running[$item['lane']] += $movement;

            if ($item['lane'] === 'owed') {
                if ($movement > 0) {
                    $totals['charged'] += $movement;
                } else {
                    $totals['settled'] -= $movement;
                }
            } elseif ($movement > 0) {
                $totals['granted'] += $movement;
            } else {
                $totals['spent'] -= $movement;
            }

            $rows[] = [
                'date' => $item['at']->toDateString(),
                'occurred_at' => $item['at']->toDateTimeString(),
                'lane' => $item['lane'],
                'account' => (string) $entry->account,
                'group' => $item['key'],
                'document_type' => (string) $entry->document_type,
                'document_id' => $entry->document_id === null ? null : (int) $entry->document_id,
                'invoice_id' => $entry->invoice_id === null ? null : (int) $entry->invoice_id,
                'reference' => $references[(string) $entry->document_type . ':' . (int) $entry->document_id]
                    ?? ($entry->document_id === null ? '' : '#' . (int) $entry->document_id),
                'description' => (string) ($entry->description ?: str_replace('_', ' ', (string) $entry->document_type)),
                'entry_group' => (string) $entry->entry_group,
                'movement' => $movement,
                'charge' => $item['lane'] === 'owed' && $movement > 0 ? $movement : 0,
                'payment' => $item['lane'] === 'owed' && $movement < 0 ? -$movement : 0,
                'balance_owed' => $running['owed'],
                'balance_credit' => $running['credit'],
            ];
        }

        // The identity a statement exists to prove: opening plus every shown movement equals closing. It is
        // recomputed from the rows rather than trusted from the grouping, so a mistake in the partitioning above
        // shows up as a statement that says so out loud instead of one that quietly balances.
        $fromRows = $opening;
        foreach ($rows as $row) {
            $fromRows[$row['lane']] += $row['movement'];
        }

        return [
            'business_id' => $businessId,
            'reference' => $this->reference($businessId, $from, $to, $invoiceId),
            'currency' => $currency,
            'from' => $from?->toDateString(),
            'to' => $to?->toDateString(),
            'generated_at' => CarbonImmutable::now()->toDateTimeString(),
            'customer' => $this->customer($businessId),
            'supplier' => $this->settings->supplierSnapshot(),
            'opening' => $opening,
            'closing' => $closing,
            'rows' => $rows,
            'totals' => $totals + ['foreign' => $foreign],
            'folded' => $folded,
            'ledger_check' => [
                'owed' => $this->sumTo($businessId, 'receivable', $currency, $invoiceId, $to),
                'credit' => $this->sumTo($businessId, 'customer_credit', $currency, $invoiceId, $to),
            ],
            'balanced' => $fromRows['owed'] === $closing['owed'] && $fromRows['credit'] === $closing['credit'],
        ];
    }

    /** The rendered HTML, so the on-screen statement and the PDF are the same document. */
    public function html(int $businessId, array $filters = []): string
    {
        return view('vender::finance.statement', $this->data($businessId, $filters))->render();
    }

    /** @return array<string, mixed> build() with every amount rendered, because the template holds no arithmetic */
    public function data(int $businessId, array $filters = []): array
    {
        $statement = $this->build($businessId, $filters);
        $currency = $statement['currency'];

        $statement['rows'] = array_map(fn (array $row): array => $row + [
            'charge_text' => $row['charge'] > 0 ? $this->money($row['charge'], $currency) : '',
            'payment_text' => $row['payment'] > 0 ? $this->money($row['payment'], $currency) : '',
            'credit_text' => $row['lane'] === 'credit' ? $this->money($row['movement'], $currency) : '',
            'balance_text' => $this->money($row['balance_owed'], $currency),
        ], $statement['rows']);

        foreach (['opening', 'closing', 'ledger_check'] as $block) {
            $statement[$block . '_text'] = [
                'owed' => $this->money($statement[$block]['owed'], $currency),
                'credit' => $this->money($statement[$block]['credit'], $currency),
            ];
        }

        $statement['totals_text'] = array_map(fn (int $minor): string => $this->money($minor, $currency), array_intersect_key(
            $statement['totals'],
            array_flip(['charged', 'settled', 'granted', 'spent'])
        ));

        return $statement;
    }

    /** A downloadable PDF of exactly what the on-screen statement shows. */
    public function pdf(int $businessId, array $filters = []): Response
    {
        $statement = $this->data($businessId, $filters);
        $filename = $this->filename($statement['reference'], 'pdf');

        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('vender::finance.statement', $statement)->setPaper('a4');
        $pdf->render();
        $canvas = $pdf->getDomPDF()->getCanvas();
        $canvas->page_text(265, 816, 'Page {PAGE_NUM} of {PAGE_COUNT}',
            $pdf->getDomPDF()->getFontMetrics()->getFont('Helvetica'), 9, [0, 0, 0]);

        $output = $pdf->output();

        return new Response($output, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="' . $filename . '"',
            'Content-Length' => strlen($output),
            'X-Statement-Reference' => $statement['reference'],
        ]);
    }

    /**
     * The movements as CSV, written line by line rather than built into one string, because a business with
     * several years of history streams fine and a fully-buffered export does not.
     */
    public function csv(int $businessId, array $filters = []): StreamedResponse
    {
        $statement = $this->build($businessId, $filters);
        $filename = $this->filename($statement['reference'], 'csv');

        return response()->streamDownload(function () use ($statement): void {
            $handle = fopen('php://output', 'w');
            // Byte order mark: the file carries £ signs, and a spreadsheet that guesses the encoding mangles them.
            fwrite($handle, "\xEF\xBB\xBF");

            fputcsv($handle, ['Motonos statement of account', $statement['reference']]);
            fputcsv($handle, [
                'Business', $statement['business_id'],
                'Customer', $statement['customer']['name'] ?? '',
                'Currency', $statement['currency'],
                'Period', ($statement['from'] ?? 'beginning') . ' to ' . ($statement['to'] ?? 'today'),
            ]);
            fwrite($handle, "\n");
            fputcsv($handle, ['Date', 'Reference', 'Document', 'Description', 'Charge', 'Payment', 'Credit movement', 'Balance owed', 'Balance credit', 'Ledger group']);
            fputcsv($handle, ['', '', '', 'Opening balance', '', '', '', $this->decimal($statement['opening']['owed']), $this->decimal($statement['opening']['credit']), '']);

            foreach ($statement['rows'] as $row) {
                fputcsv($handle, [
                    $row['date'],
                    $row['reference'],
                    str_replace('_', ' ', $row['document_type']),
                    $row['description'],
                    $row['charge'] > 0 ? $this->decimal($row['charge']) : '',
                    $row['payment'] > 0 ? $this->decimal($row['payment']) : '',
                    $row['lane'] === 'credit' ? $this->decimal($row['movement']) : '',
                    $this->decimal($row['balance_owed']),
                    $this->decimal($row['balance_credit']),
                    $row['entry_group'],
                ]);
            }

            fwrite($handle, "\n");
            fputcsv($handle, ['', '', '', 'Charged in the period', $this->decimal($statement['totals']['charged']),
                $this->decimal($statement['totals']['settled']), $this->decimal($statement['totals']['granted']),
                $this->decimal($statement['totals']['spent']), '', '']);
            fputcsv($handle, ['', '', '', 'Closing balance', '', '', '',
                $this->decimal($statement['closing']['owed']), $this->decimal($statement['closing']['credit']), '']);
            fputcsv($handle, ['', '', '', 'Balanced', $statement['balanced'] ? 'yes' : 'no', '', '', '', '', '']);

            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'X-Statement-Reference' => $statement['reference'],
        ]);
    }

    /**
     * Every statement-relevant entry the business has, oldest first, across the whole history. The window is
     * applied in PHP rather than in SQL so that the opening balance and the movements cannot disagree about which
     * side of a boundary an entry falls on.
     *
     * @return array<int, object>
     */
    private function entries(int $businessId, ?int $invoiceId): array
    {
        return DB::table('commercial_financial_ledger')
            ->where('business_id', $businessId)
            ->whereIn('account', array_values(self::LANES))
            ->when($invoiceId !== null, fn ($query) => $query->where('invoice_id', $invoiceId))
            ->orderBy('occurred_at')
            ->orderBy('id')
            ->get()
            ->all();
    }

    /** @param array<int, object> $entries @return array<string, string> document key => printed reference */
    private function references(array $entries): array
    {
        $wanted = [];
        foreach ($entries as $entry) {
            if ($entry->document_id !== null && isset(self::REFERENCES[(string) $entry->document_type])) {
                $wanted[(string) $entry->document_type][] = (int) $entry->document_id;
            }
        }

        $out = [];
        foreach ($wanted as $type => $ids) {
            [$table, $columns, $prefix] = self::REFERENCES[$type] + [2 => ''];
            if (! Schema::hasTable($table)) {
                continue;
            }

            foreach (DB::table($table)->whereIn('id', array_unique($ids))->get() as $row) {
                $reference = null;
                foreach ($columns as $column) {
                    if (! empty($row->$column)) {
                        $reference = (string) $row->$column;
                        break;
                    }
                }

                $out[$type . ':' . (int) $row->id] = $prefix . ($reference ?? ('#' . (int) $row->id));
            }
        }

        return $out;
    }

    /** A single account total straight from the ledger, as an independent witness of the closing balance. */
    private function sumTo(int $businessId, string $account, string $currency, ?int $invoiceId, ?CarbonImmutable $to): int
    {
        $query = DB::table('commercial_financial_ledger')
            ->where('business_id', $businessId)
            ->where('account', $account)
            ->where('currency', $currency)
            ->when($invoiceId !== null, fn ($q) => $q->where('invoice_id', $invoiceId))
            ->when($to !== null, fn ($q) => $q->where('occurred_at', '<=', $to->toDateTimeString()));

        return (int) $query->selectRaw('COALESCE(SUM(amount_minor * sign), 0) as net')->value('net');
    }

    /** @return array<string, mixed> */
    private function customer(int $businessId): array
    {
        if (! Schema::hasTable('users')) {
            return ['id' => $businessId, 'name' => '', 'email' => ''];
        }

        $row = DB::table('users')->where('id', $businessId)->first(['id', 'name', 'email']);

        return ['id' => $businessId, 'name' => (string) ($row->name ?? ''), 'email' => (string) ($row->email ?? '')];
    }

    /**
     * The reference printed on the statement. It is derived from what the statement covers, not allocated from a
     * counter: the same business and the same period always produce the same paper, and viewing it cannot burn a
     * number that a real document will need later.
     */
    private function reference(int $businessId, ?CarbonImmutable $from, ?CarbonImmutable $to, ?int $invoiceId): string
    {
        $pattern = $this->settings->numberPattern('statement');
        $prefix = trim((string) preg_replace('/\{[A-Z]+(?::\d+)?\}/', '', $pattern), '-_/ ') ?: 'ST';

        return $prefix . '-' . $businessId
            . '-' . ($from ?? CarbonImmutable::parse('1970-01-01'))->format('Ymd')
            . '-' . ($to ?? CarbonImmutable::now())->format('Ymd')
            . ($invoiceId !== null ? '-INV' . $invoiceId : '');
    }

    private function filename(string $reference, string $extension): string
    {
        return preg_replace('/[^A-Za-z0-9_-]/', '-', $reference) . '.' . $extension;
    }

    private function money(int $minor, string $currency): string
    {
        $sign = $minor < 0 ? '-' : '';

        return $sign . ($currency === 'GBP' ? '£' : $currency . ' ') . number_format(abs($minor) / 100, 2);
    }

    private function decimal(int $minor): string
    {
        return number_format($minor / 100, 2, '.', '');
    }

    private function moment($value, bool $endOfDay = false): ?CarbonImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }

        $bareDate = is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($value));
        $moment = $value instanceof \DateTimeInterface
            ? CarbonImmutable::instance($value)
            : CarbonImmutable::parse($value);

        return $endOfDay && $bareDate ? $moment->endOfDay() : $moment;
    }
}
