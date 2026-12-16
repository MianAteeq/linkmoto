<?php

namespace App\Services\Commercial;

use App\Models\Commercial\TaxRate;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use InvalidArgumentException;

/**
 * The VAT engine. One place decides how a charge is classified, which rate applies on a given date and how
 * the amount is split into net and tax, so every document in Phase 7 reports tax the same way.
 *
 * Two rules matter more than the arithmetic:
 *  - rounding is delegated to DiscountCalculationService::percentage(), so a discount and the VAT computed on
 *    the discounted amount can never be rounded differently (VAT is always after discount);
 *  - nothing is invented. While the tax gate is closed, or the classification of a charge type has not been
 *    approved, or no rate is effective on the billing date, the result is outside_scope at 0 bps carrying a
 *    needs_approval flag and the reason. A caller may display that, but must not finalize on it.
 */
class TaxCalculationService
{
    public const CLASSIFICATIONS = ['standard', 'reduced', 'zero', 'exempt', 'outside_scope', 'reverse_charge'];

    public const PRICING_MODES = ['tax_exclusive', 'tax_inclusive'];

    /**
     * Classifications that never carry output tax regardless of what a rate row says. reverse_charge is
     * reported at zero here because the customer accounts for the VAT, not Motonos.
     */
    public const ZERO_RATE_CLASSIFICATIONS = ['zero', 'exempt', 'outside_scope', 'reverse_charge'];

    /**
     * Charge types that are never re-taxed on a subscription invoice: they were already settled electronically
     * or are payment movements rather than supplies. They appear in memo sections only.
     */
    public const MEMO_CHARGE_TYPES = ['settlement_gross', 'platform_fee', 'payment_processing_fee', 'credit_application', 'payment', 'refund'];

    /**
     * The classification each charge type is treated as, until an approved policy says otherwise. Read from
     * commercial_financial_settings (tax_policy.charge_classifications) so the mapping is data, not code.
     */
    private const SETTING_KEY = 'tax_policy.charge_classifications';

    public function __construct(
        private readonly DiscountCalculationService $rounding,
        private readonly Phase7Gates $gates,
        private readonly FinancialSettings $settings,
    ) {
    }

    /**
     * Decide how a charge is taxed for this invoice line.
     *
     * @param array{at?: DateTimeInterface|string, jurisdiction?: string, settled?: bool, vat_registered?: bool} $context
     * @return array{classification: string, rate_bps: int, inclusive: bool, rate_id: int|null, jurisdiction: string, policy_version: string|null, source: string, needs_approval: bool, reason: string|null}
     */
    public function classify(string $chargeType, array $context = []): array
    {
        $at = $this->moment($context['at'] ?? null);
        $jurisdiction = strtoupper((string) ($context['jurisdiction'] ?? $this->settings->get('tax_policy.jurisdiction', 'GB')));

        if (!empty($context['settled']) || in_array($chargeType, self::MEMO_CHARGE_TYPES, true)) {
            return $this->none($jurisdiction, 'already_settled', true,
                'Settlement-collected amounts are reported as memo until the accounting treatment of their fees is approved.');
        }

        if (!$this->gates->open('tax_enabled')) {
            return $this->none($jurisdiction, 'tax_gate_closed', true, $this->taxGateMessage());
        }

        if (($context['vat_registered'] ?? $this->settings->vatRegistered()) === false) {
            return $this->none($jurisdiction, 'supplier_not_vat_registered', false, null);
        }

        $classification = $this->classificationFor($chargeType);
        if ($classification === null) {
            return $this->none($jurisdiction, 'unmapped_charge_type', true,
                "No approved VAT classification is configured for the charge type '{$chargeType}'.");
        }

        if (in_array($classification, ['outside_scope'], true)) {
            return $this->none($jurisdiction, 'approved_outside_scope', false, null, $classification);
        }

        $rate = $this->effectiveRate($classification, $at, $jurisdiction);
        if (!$rate) {
            return $this->none($jurisdiction, 'no_effective_rate', true,
                "No active {$classification} VAT rate is effective on {$at->toDateString()} in {$jurisdiction}.");
        }

        return [
            'classification' => $classification,
            'rate_bps' => (int) $rate->rate_bps,
            'inclusive' => (bool) $rate->inclusive,
            'rate_id' => (int) $rate->id,
            'jurisdiction' => $jurisdiction,
            'policy_version' => $rate->policy_version,
            'source' => 'approved_tax_rate',
            'needs_approval' => false,
            'reason' => null,
        ];
    }

    /** The active rate of a classification on a date, newest effective window first. */
    public function effectiveRate(string $classification, CarbonImmutable $at, ?string $jurisdiction = null): ?TaxRate
    {
        if (!\Illuminate\Support\Facades\Schema::hasTable('commercial_tax_rates')) {
            return null;
        }

        $query = TaxRate::query()->effective($at)->where('classification', $classification);

        if ($jurisdiction !== null) {
            $query->where('jurisdiction', strtoupper($jurisdiction));
        }

        // latest('effective_from') then first(): with versioned rows the newest window must win, and the
        // ordering has to happen before the selection rather than after it.
        return $query->latest('effective_from')->latest('id')->first();
    }

    /**
     * Split a listed amount into net and tax.
     *
     * $pricingMode decides the reading of $listedMinor: tax_exclusive means it is the net figure and VAT is
     * added on top; tax_inclusive means it is the gross figure and VAT is extracted from it. The rate's own
     * `inclusive` column is used when no mode is passed, so a rate can override the supplier default.
     *
     * @return array{classification: string, rate_bps: int, inclusive: bool, pricing_mode: string, listed_minor: int, net_minor: int, tax_minor: int, gross_minor: int, rate_id: int|null, policy_version: string|null, needs_approval: bool, reason: string|null}
     */
    public function quote(int $listedMinor, string $classification, ?TaxRate $rate = null, ?string $pricingMode = null, bool $needsApproval = false, ?string $reason = null): array
    {
        if ($listedMinor < 0) {
            throw new InvalidArgumentException('A taxable amount cannot be negative; post a credit note instead.');
        }

        if (!in_array($classification, self::CLASSIFICATIONS, true)) {
            throw new InvalidArgumentException("Unknown VAT classification [{$classification}].");
        }

        $mode = $pricingMode ?? ($rate && $rate->inclusive ? 'tax_inclusive' : $this->settings->pricingMode());
        if (!in_array($mode, self::PRICING_MODES, true)) {
            throw new InvalidArgumentException("Unknown pricing mode [{$mode}].");
        }

        $rateBps = $rate ? (int) $rate->rate_bps : 0;
        if ($rateBps < 0 || $rateBps > 10000) {
            throw new InvalidArgumentException('A VAT rate must be between 0 and 10000 basis points.');
        }

        if (in_array($classification, self::ZERO_RATE_CLASSIFICATIONS, true)) {
            $rateBps = 0;
        }

        if ($mode === 'tax_inclusive' && $rateBps > 0) {
            $gross = $listedMinor;
            // net = gross * 10000 / (10000 + bps), same half-up rule as percentage(); tax is the remainder so
            // net + tax = gross exactly and no penny is ever lost or created by rounding.
            $net = $this->divideHalfUp($listedMinor * 10000, 10000 + $rateBps);
            $tax = $gross - $net;
        } else {
            $net = $listedMinor;
            $tax = $this->rounding->percentage($listedMinor, $rateBps);
            $gross = $net + $tax;
        }

        return [
            'classification' => $classification,
            'rate_bps' => $rateBps,
            'inclusive' => $mode === 'tax_inclusive',
            'pricing_mode' => $mode,
            'listed_minor' => $listedMinor,
            'net_minor' => $net,
            'tax_minor' => $tax,
            'gross_minor' => $gross,
            'rate_id' => $rate?->id,
            'policy_version' => $rate?->policy_version,
            'needs_approval' => $needsApproval,
            'reason' => $reason,
        ];
    }

    /**
     * classify() and quote() in one call, which is what an invoice line needs.
     *
     * @param array<string, mixed> $context
     * @return array<string, mixed> the quote array, extended with the classification metadata
     */
    public function quoteForCharge(string $chargeType, int $amountMinor, array $context = [], ?string $pricingMode = null): array
    {
        $decision = $this->classify($chargeType, $context);
        $rate = $decision['rate_id'] === null ? null : TaxRate::find($decision['rate_id']);

        $quote = $this->quote($amountMinor, $decision['classification'], $rate, $pricingMode ?? ($rate && $rate->inclusive ? 'tax_inclusive' : null), $decision['needs_approval'], $decision['reason']);

        return $quote + [
            'jurisdiction' => $decision['jurisdiction'],
            'tax_source' => $decision['source'],
        ];
    }

    /**
     * The per-classification breakdown stored on the invoice as tax_snapshot, so a later rate change cannot
     * move what an issued document says it charged.
     *
     * @param iterable<array<string, mixed>> $quotes
     * @return array{mode: string, total_net_minor: int, total_tax_minor: int, total_gross_minor: int, lines: int, needs_approval: bool, by_classification: array<string, array{rate_bps: int, net_minor: int, tax_minor: int, gross_minor: int, lines: int}>}
     */
    public function summarise(iterable $quotes): array
    {
        $byClassification = [];
        $net = $tax = $gross = $lines = 0;
        $needsApproval = false;
        $mode = null;

        foreach ($quotes as $quote) {
            $classification = (string) ($quote['classification'] ?? 'outside_scope');
            $rateBps = (int) ($quote['rate_bps'] ?? 0);
            // Rates can change between lines, so a classification is bucketed per rate rather than merged.
            $key = "{$classification}:{$rateBps}";
            $byClassification[$key] ??= [
                'classification' => $classification,
                'rate_bps' => $rateBps,
                'net_minor' => 0,
                'tax_minor' => 0,
                'gross_minor' => 0,
                'lines' => 0,
            ];
            $byClassification[$key]['net_minor'] += (int) ($quote['net_minor'] ?? 0);
            $byClassification[$key]['tax_minor'] += (int) ($quote['tax_minor'] ?? 0);
            $byClassification[$key]['gross_minor'] += (int) ($quote['gross_minor'] ?? 0);
            $byClassification[$key]['lines']++;

            $net += (int) ($quote['net_minor'] ?? 0);
            $tax += (int) ($quote['tax_minor'] ?? 0);
            $gross += (int) ($quote['gross_minor'] ?? 0);
            $lines++;
            $needsApproval = $needsApproval || !empty($quote['needs_approval']);
            $mode ??= $quote['pricing_mode'] ?? null;
        }

        return [
            'mode' => $mode ?? $this->settings->pricingMode(),
            'lines' => $lines,
            'total_net_minor' => $net,
            'total_tax_minor' => $tax,
            'total_gross_minor' => $gross,
            'needs_approval' => $needsApproval,
            'by_classification' => array_values($byClassification),
        ];
    }

    /** @return array<string, mixed> an explicit no-tax decision, always with its reason recorded */
    private function none(string $jurisdiction, string $source, bool $needsApproval, ?string $reason, string $classification = 'outside_scope'): array
    {
        return [
            'classification' => $classification,
            'rate_bps' => 0,
            'inclusive' => false,
            'rate_id' => null,
            'jurisdiction' => $jurisdiction,
            'policy_version' => null,
            'source' => $source,
            'needs_approval' => $needsApproval,
            'reason' => $reason,
        ];
    }

    /** @return array<string, string>|null the approved charge-type => classification mapping */
    private function classificationFor(string $chargeType): ?string
    {
        $map = $this->settings->get(self::SETTING_KEY);
        if (is_string($map)) {
            $map = json_decode($map, true);
        }
        if (!is_array($map)) {
            return null;
        }

        $classification = $map[$chargeType] ?? null;

        return is_string($classification) && in_array($classification, self::CLASSIFICATIONS, true) ? $classification : null;
    }

    private function taxGateMessage(): string
    {
        if (!$this->gates->configured('tax_enabled')) {
            return 'VAT is not applied: COMMERCIAL_P7_TAX_ENABLED is off.';
        }

        $missing = $this->gates->missing('tax_enabled');

        return $missing
            ? 'VAT is not applied: the tax gate requires approval of ' . implode(', ', $missing) . '.'
            : 'VAT is not applied.';
    }

    /** The same round-half-up rule as percentage(), generalised to any divisor. */
    private function divideHalfUp(int $numerator, int $denominator): int
    {
        if ($denominator <= 0) {
            throw new InvalidArgumentException('A tax divisor must be positive.');
        }

        return intdiv($numerator, $denominator) + (2 * ($numerator % $denominator) >= $denominator ? 1 : 0);
    }

    private function moment(DateTimeInterface|string|null $value): CarbonImmutable
    {
        if ($value === null) {
            return CarbonImmutable::now('UTC');
        }

        return $value instanceof DateTimeInterface ? CarbonImmutable::instance($value) : CarbonImmutable::parse($value, 'UTC');
    }
}
