<?php

namespace App\Services\Commercial;

use Carbon\CarbonImmutable;
use RuntimeException;

/**
 * The immutable answer to "what should this subscription be invoiced for this period?".
 *
 * It is a value object rather than an array so that a caller cannot quietly adjust a line after the fact: the
 * totals, the tax snapshot and the amount payable are computed once, inside InvoiceCalculationService, in the
 * documented order, and every figure carries the source it was derived from. Memo sections are kept apart from
 * payable lines on purpose: an already-settled hub fee or platform fee is reported, never re-added. Account credit
 * belongs in $payments rather than $lines, because settling a debt with credit is not a discount.
 */
final class InvoiceCalculationResult
{
    /**
     * @param array<int, array<string, mixed>> $lines the payable charge lines, in invoice order
     * @param array<int, array<string, mixed>> $payments amounts that settle the invoice (credit applied), not charges
     * @param array<string, mixed> $memo amounts already collected, shown but never added to the payable
     * @param array<string, int> $totals the derived totals
     * @param array<string, mixed> $taxSnapshot the per-classification VAT breakdown stored on the invoice
     * @param array<string, mixed> $sources where each figure came from, for the audit trail and the PDF
     */
    public function __construct(
        public readonly int $businessId,
        public readonly int $subscriptionId,
        public readonly string $currency,
        public readonly CarbonImmutable $periodStart,
        public readonly CarbonImmutable $periodEnd,
        public readonly bool $preview,
        public readonly array $lines = [],
        public readonly array $payments = [],
        public readonly array $memo = [],
        public readonly array $totals = [],
        public readonly array $taxSnapshot = [],
        public readonly array $sources = [],
    ) {
    }

    public function reference(): string
    {
        return 'calc-' . substr(sha1(json_encode([
            $this->subscriptionId, $this->periodStart->toIso8601String(), $this->periodEnd->toIso8601String(),
            $this->lines, $this->totals,
        ], JSON_THROW_ON_ERROR)), 0, 24);
    }

    public function subtotalMinor(): int
    {
        return (int) ($this->totals['subtotal_minor'] ?? 0);
    }

    public function discountMinor(): int
    {
        return (int) ($this->totals['discount_minor'] ?? 0);
    }

    public function netMinor(): int
    {
        return (int) ($this->totals['net_minor'] ?? 0);
    }

    public function taxMinor(): int
    {
        return (int) ($this->totals['tax_minor'] ?? 0);
    }

    public function totalMinor(): int
    {
        return (int) ($this->totals['total_minor'] ?? 0);
    }

    public function creditAppliedMinor(): int
    {
        return (int) ($this->totals['credit_applied_minor'] ?? 0);
    }

    /** @return array<int, array<string, mixed>> */
    public function payments(): array
    {
        return $this->payments;
    }

    public function amountDueMinor(): int
    {
        return (int) ($this->totals['amount_due_minor'] ?? 0);
    }

    /** A zero-value cycle finalizes without any collection attempt (section 11/293). */
    public function isZeroValue(): bool
    {
        return $this->totalMinor() === 0 || $this->amountDueMinor() === 0;
    }

    /** Lines whose tax treatment still needs an approval, so a finalize must be blocked. */
    public function pendingApprovals(): array
    {
        $outstanding = [];
        foreach ($this->lines as $line) {
            if (!empty($line['tax']['needs_approval'])) {
                $outstanding[] = $line['charge_type'] . ': ' . ($line['tax']['reason'] ?? 'tax approval required');
            }
        }

        return $outstanding;
    }

    /** @return array<int, string> every reason this calculation must not become a finalized document yet */
    public function blockers(): array
    {
        $blockers = $this->pendingApprovals();
        foreach ($this->sources['warnings'] ?? [] as $warning) {
            $blockers[] = (string) $warning;
        }

        try {
            $this->assertInternallyConsistent();
        } catch (RuntimeException $exception) {
            $blockers[] = $exception->getMessage();
        }

        return $blockers;
    }

    public function isFinalizable(): bool
    {
        return $this->blockers() === [];
    }

    /**
     * The arithmetic identity every document must satisfy. Called before anything is written, so a rounding
     * mistake fails loudly here instead of producing an invoice that does not add up.
     */
    public function assertInternallyConsistent(): void
    {
        $subtotal = $discount = $net = $tax = $gross = 0;
        foreach ($this->lines as $line) {
            $subtotal += (int) $line['original_amount'];
            $discount += (int) $line['discount_amount'];
            $net += (int) $line['net_amount'];
            $tax += (int) $line['tax_amount'];
            $gross += (int) $line['gross_amount'];
            // Under tax-exclusive pricing the listed amount is the net one, so the discount is measured against
            // net. Under inclusive pricing the listed amount already contains VAT, so the same percentage comes
            // off the gross the customer pays. Either way net + tax must still equal gross.
            $inclusive = (bool) ($line['tax']['inclusive'] ?? false);
            $reduced = (int) $line['original_amount'] - (int) $line['discount_amount'];
            if ($reduced !== ($inclusive ? (int) $line['gross_amount'] : (int) $line['net_amount'])) {
                throw new RuntimeException("Line {$line['charge_type']} does not reconcile after discount.");
            }
            if ((int) $line['net_amount'] + (int) $line['tax_amount'] !== (int) $line['gross_amount']) {
                throw new RuntimeException("Line {$line['charge_type']} does not reconcile after VAT.");
            }
        }

        foreach ([
            'subtotal_minor' => $subtotal,
            'discount_minor' => $discount,
            'net_minor' => $net,
            'tax_minor' => $tax,
            'total_minor' => $gross,
        ] as $key => $recomputed) {
            if ((int) ($this->totals[$key] ?? -1) !== $recomputed) {
                throw new RuntimeException("Invoice total {$key} ({$this->totals[$key]}) does not match its lines ({$recomputed}).");
            }
        }

        if (array_sum(array_map(fn (array $payment) => (int) $payment['amount_minor'], $this->payments)) !== $this->creditAppliedMinor()) {
            throw new RuntimeException('The credit applied does not equal the sum of the payment lines.');
        }

        if ($this->totalMinor() - $this->creditAppliedMinor() !== $this->amountDueMinor()) {
            throw new RuntimeException('The amount payable does not equal the total less credit applied.');
        }
    }

    /** @return array<string, mixed> the shape stored on the invoice and handed to the PDF and admin UI */
    public function toArray(): array
    {
        return [
            'business_id' => $this->businessId,
            'business_subscription_id' => $this->subscriptionId,
            'currency' => $this->currency,
            'period_start' => $this->periodStart,
            'period_end' => $this->periodEnd,
            'preview' => $this->preview,
            'reference' => $this->reference(),
            'lines' => $this->lines,
            'payments' => $this->payments,
            'memo' => $this->memo,
            'totals' => $this->totals,
            'tax_snapshot' => $this->taxSnapshot,
            'sources' => $this->sources,
        ];
    }
}
