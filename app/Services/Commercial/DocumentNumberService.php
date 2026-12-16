<?php

namespace App\Services\Commercial;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use App\Models\Commercial\DocumentSequence;

/**
 * Transactional document number allocation.
 *
 * The counter row is created once per prefix per period and advanced with a row lock inside the caller's
 * transaction, so two concurrent webhooks cannot receive the same number and a rolled-back document does not
 * leave a number marked as used. Numbers are never reused or decremented when a document is voided: the gap
 * is the evidence that the document existed.
 *
 * When Stripe supplies the legal number, the caller stores it with number_source = stripe and does NOT mint a
 * Motonos number for that invoice; next() is only for documents Motonos numbers itself.
 */
class DocumentNumberService
{
    public function __construct(private readonly FinancialSettings $settings)
    {
    }

    /**
     * Allocate the next number of a kind. Must be called inside the transaction that writes the document.
     *
     * @param string $kind invoice|credit_note|debit_note|receipt|statement
     */
    public function next(string $kind, ?CarbonImmutable $at = null): string
    {
        $at = $at ?? CarbonImmutable::now();
        $pattern = $this->settings->numberPattern($kind);
        [$prefix, $period] = $this->identify($kind, $pattern, $at);

        $sequence = DB::transaction(function () use ($prefix, $period) {
            // insertOrIgnore is race-safe on both MySQL and sqlite: the unique (prefix, period) key decides
            // the winner and the loser simply falls through to the locked read.
            DB::table('commercial_document_sequences')->insertOrIgnore([
                'prefix' => $prefix,
                'period' => $period,
                'last_value' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $current = (int) DocumentSequence::query()
                ->where('prefix', $prefix)
                ->where('period', $period)
                ->lockForUpdate()
                ->value('last_value');

            $next = $current + 1;

            DocumentSequence::query()
                ->where('prefix', $prefix)
                ->where('period', $period)
                ->update(['last_value' => $next, 'updated_at' => now()]);

            return $next;
        });

        return $this->format($pattern, $at, $sequence);
    }

    /** The number the next allocation would produce, without touching the counter. For previews only. */
    public function preview(string $kind, ?CarbonImmutable $at = null): string
    {
        $at = $at ?? CarbonImmutable::now();
        $pattern = $this->settings->numberPattern($kind);
        [$prefix, $period] = $this->identify($kind, $pattern, $at);

        $current = (int) DocumentSequence::query()
            ->where('prefix', $prefix)
            ->where('period', $period)
            ->value('last_value');

        return $this->format($pattern, $at, $current + 1);
    }

    /**
     * Record that a document carries a number issued elsewhere (Stripe), so no Motonos number is consumed.
     * Returns the number unchanged; it exists so calling code reads as an explicit decision.
     */
    public function external(string $number, string $source = 'stripe'): array
    {
        return ['number' => $number, 'number_source' => $source];
    }

    /**
     * Adopt a number that was allocated before a transaction rolled back, keeping the counter monotonic.
     * Used when a document is created with an externally supplied sequential number.
     */
    public function floor(string $kind, string $number, ?CarbonImmutable $at = null): void
    {
        $at = $at ?? CarbonImmutable::now();
        $pattern = $this->settings->numberPattern($kind);
        [$prefix, $period] = $this->identify($kind, $pattern, $at);

        $sequence = $this->sequenceOf($number, $prefix);
        if ($sequence <= 0) {
            return;
        }

        DB::table('commercial_document_sequences')->insertOrIgnore([
            'prefix' => $prefix,
            'period' => $period,
            'last_value' => $sequence,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('commercial_document_sequences')
            ->where('prefix', $prefix)
            ->where('period', $period)
            ->where('last_value', '<', $sequence)
            ->update(['last_value' => $sequence, 'updated_at' => now()]);
    }

    /** @return array{0: string, 1: string} the counter prefix and the period it is scoped to */
    private function identify(string $kind, string $pattern, CarbonImmutable $at): array
    {
        $literal = trim(preg_replace('/\{[A-Z]+(?::\d+)?\}/', '', $pattern), '-_/ ');
        $prefix = $literal !== '' ? $literal : strtoupper(substr($kind, 0, 3));

        $period = str_contains($pattern, '{M}') ? $at->format('Y-m') : $at->format('Y');

        return [$prefix, $period];
    }

    private function format(string $pattern, CarbonImmutable $at, int $sequence): string
    {
        return preg_replace_callback('/\{([A-Z]+)(?::(\d+))?\}/', function (array $match) use ($at, $sequence) {
            return match (strtoupper($match[1])) {
                'Y' => $at->format('Y'),
                'YY' => $at->format('y'),
                'M' => $at->format('m'),
                'D' => $at->format('d'),
                'SEQ' => str_pad((string) $sequence, max(1, (int) ($match[2] ?? 6)), '0', STR_PAD_LEFT),
                default => $match[0],
            };
        }, $pattern);
    }

    private function tail(string $number, string $prefix): string
    {
        $position = strrpos($number, $prefix);

        return $position === false ? $number : substr($number, $position + strlen($prefix));
    }

    /**
     * The sequential part of an already-issued number. Patterns interleave fixed digits (the year) with the
     * counter, so the counter is the last numeric group rather than every digit in the string.
     */
    private function sequenceOf(string $number, string $prefix): int
    {
        if (preg_match_all('/\d+/', $this->tail($number, $prefix), $matches) && $matches[0]) {
            return (int) end($matches[0]);
        }

        return 0;
    }
}
