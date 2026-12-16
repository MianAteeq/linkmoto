<?php

namespace App\Services\Commercial;

use App\Models\Commercial\BusinessSubscription;
use App\Models\Commercial\PlanPrice;
use App\Models\Commercial\TaxRate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/**
 * The only place an invoice total is computed. Everything else - the estimate on the business billing page,
 * the generation service, the admin detail screen, the PDF - reads the result of this class, so a figure can
 * never differ between the preview and the document.
 *
 * The order is fixed and documented (see docs/phase7-invoicing-vat.md section 7): resolve the period, price the
 * base plan and additional Trade Units from commercial_plan_prices as they stood at the period start, add
 * unbilled capacity charges and mid-period prorations, add accrued hub booking fees, apply the single eligible
 * discount per charge through BusinessDiscounts, then VAT on the discounted amount, then debit notes due on the
 * next invoice, then account credit as a payment line. Amounts already collected electronically appear only in
 * memo sections and are never re-added.
 *
 * $preview performs no writes at all: it is safe to call from a page render, which is why the business billing
 * screen can show an estimate of an invoice that does not exist yet.
 */
class InvoiceCalculationService
{
    public function __construct(
        private readonly FinancialSettings $settings,
        private readonly TaxCalculationService $tax,
        private readonly BusinessDiscounts $discounts,
        private readonly TradeUnitCapacityService $capacity,
        private readonly TradeUnitProration $proration,
        private readonly FinancialLedgerService $ledger,
        private readonly Phase7Gates $gates,
    ) {
    }

    /**
     * @param array{invoice_reference?: string, include_credits?: bool} $context
     */
    public function calculate(
        BusinessSubscription $subscription,
        CarbonImmutable $periodStart,
        CarbonImmutable $periodEnd,
        bool $preview = true,
        array $context = [],
    ): InvoiceCalculationResult {
        if ($periodEnd->lte($periodStart)) {
            throw new InvalidArgumentException('The invoice period must end after it starts.');
        }

        $businessId = (int) $subscription->business_id;
        $currency = strtoupper((string) ($subscription->currency ?: $this->settings->currency()));
        $pricingMode = $this->settings->pricingMode();
        // A cycle invoice is raised on the day the cycle starts, which is what the collection path does, so the
        // catalogue price, the discount entitlement and the VAT rate are all read as they stood at the period
        // start. Anchoring on the period end instead would let a rate change announced mid-period move the
        // VAT on an invoice for a period that was already priced.
        $issuedAt = $periodStart;

        $lines = [];
        $memo = [];
        $warnings = [];
        $sources = [];

        // 2-3. Base subscription price.
        $base = $this->basePrice($subscription, $periodStart, $currency);
        if ($base !== null) {
            $lines[] = $this->pricedLine($subscription, 'base_subscription', 1, (int) $base['amount_minor'], $issuedAt, $pricingMode, [
                'source_type' => 'plan_price',
                'source_id' => $base['price_id'],
                'price_id' => $base['price_id'],
                'currency' => $currency,
                'description' => 'Motonos ' . ($subscription->plan?->name ?? 'subscription') . ' - ' . $periodStart->toDateString() . ' to ' . $periodEnd->toDateString(),
                'calculation' => $base['calculation'],
                'service_period_start' => $periodStart,
                'service_period_end' => $periodEnd,
            ]);
            $sources['base_price'] = $base['calculation'];
        } else {
            $warnings[] = 'No base subscription price could be resolved for this subscription, so none was invented.';
            $sources['base_price'] = 'unresolved';
        }

        // 4-6. Additional Trade Units at the period start price.
        $renewal = $this->renewalCharge($subscription, $periodStart);
        $included = (int) ($subscription->included_trade_units ?? 1);
        $sources['trade_units'] = $renewal['active_units'] . ' active, ' . $included . ' included';
        if ($renewal['additional_trade_units'] > 0) {
            $unitPrice = $renewal['trade_unit_price_minor'];
            if ($unitPrice === null) {
                $warnings[] = $renewal['additional_trade_units'] . ' additional Trade Unit(s) are active but no '
                    . 'additional_trade_unit price is effective for this period; the charge is withheld rather than guessed.';
                $memo['unpriced_trade_units'] = [
                    'quantity' => $renewal['additional_trade_units'],
                    'net_minor' => 0,
                ];
            } else {
                $lines[] = $this->pricedLine($subscription, 'additional_trade_unit', $renewal['additional_trade_units'], (int) $unitPrice, $issuedAt, $pricingMode, [
                    'source_type' => 'plan_price',
                    'source_id' => $renewal['price_id'],
                    'price_id' => $renewal['price_id'],
                    'currency' => $currency,
                    'description' => $renewal['additional_trade_units'] . ' additional Trade Unit(s)',
                    'service_period_start' => $periodStart,
                    'service_period_end' => $periodEnd,
                    'calculation' => $renewal['additional_trade_units'] . ' additional Trade Units x '
                        . $this->money((int) $unitPrice, $currency) . ($renewal['price_id'] ? ', price #' . $renewal['price_id'] : ''),
                ]);
                $sources['additional_trade_units'] = $renewal['additional_trade_units'] . ' units at ' . $this->money((int) $unitPrice, $currency);
            }
        }

        // 7-8. Capacity charges and mid-period prorations, only once the proration gate has been approved.
        [$capacityLines, $capacityMemo] = $this->capacityCharges($subscription, $periodStart, $periodEnd, $currency);
        foreach ($capacityLines as $line) {
            $lines[] = $line;
        }
        $memo += $capacityMemo;

        // 9. Hub booking fees accrued for the period. Discount-ineligible by charge type.
        [$hubLines, $hubMemo] = $this->hubBookingFees($businessId, $periodStart, $periodEnd, $currency, $issuedAt, $context['invoice_reference'] ?? null);
        foreach ($hubLines as $line) {
            $lines[] = $line;
        }
        $memo += $hubMemo;

        // 15. Debit notes that the approved policy collects on the next invoice.
        foreach ($this->debitNotes($businessId, $context['collecting_invoice_id'] ?? null) as $note) {
            $lines[] = $this->snapshotLine($note['charge_type'], (int) $note['net_minor'], (int) $note['tax_minor'], (int) $note['tax_rate_bps'], (string) $note['tax_classification'], $currency, [
                'source_type' => 'debit_note',
                'source_id' => (int) $note['id'],
                'invoice_item_id' => $note['invoice_item_id'] === null ? null : (int) $note['invoice_item_id'],
                'currency' => $currency,
                'description' => $note['description'] ?: ('Debit note ' . ($note['number'] ?? $note['id'])),
                'calculation' => 'Debit note ' . ($note['number'] ?? $note['id']) . ' (' . $note['reason'] . ')',
            ]);
        }

        // 10-14. Totals: discounts were applied per line above, VAT is per line as well.
        $totals = $this->sum($lines);

        // 16-17. Account credit, derived from the ledger and applied as a payment line.
        $payments = [];
        $creditApplied = 0;
        if (($context['include_credits'] ?? true) && $totals['total_minor'] > 0) {
            $available = $this->availableCredit($businessId);
            $creditApplied = min($available, (int) $totals['total_minor']);
            if ($creditApplied > 0) {
                $payments[] = [
                    'type' => 'business_credit',
                    'amount_minor' => $creditApplied,
                    'currency' => $currency,
                    'description' => 'Account credit applied',
                    'calculation' => $available . ' pence available, ' . $this->money($creditApplied, $currency) . ' applied; credit is a payment, never a discount',
                ];
            }
            $sources['credit'] = ['available_minor' => $available, 'applied_minor' => $creditApplied];
        }
        $totals['credit_applied_minor'] = $creditApplied;
        $totals['amount_due_minor'] = (int) $totals['total_minor'] - $creditApplied;

        // 18. Memo-only sections.
        $memo += $this->settlementMemo($businessId, $periodStart, $periodEnd);

        return new InvoiceCalculationResult(
            businessId: $businessId,
            subscriptionId: (int) $subscription->id,
            currency: $currency,
            periodStart: $periodStart,
            periodEnd: $periodEnd,
            preview: $preview,
            lines: $lines,
            payments: $payments,
            memo: $memo,
            totals: $totals,
            taxSnapshot: $this->tax->summarise(array_map(fn (array $line) => $line['tax'], $lines)),
            sources: $sources + [
                'pricing_mode' => $pricingMode,
                'tax_gate' => $this->gates->open('tax_enabled') ? 'open' : 'closed',
                'proration_gate' => $this->gates->open('mid_period_prorate') ? 'open' : 'closed',
                'settlement_gate' => $this->gates->open('settlement_ledger') ? 'open' : 'closed',
                'calculation_timezone' => TradeUnitProration::TIMEZONE,
                'warnings' => $warnings,
            ],
        );
    }

    /**
     * The billing period that contains $at for this subscription. Stripe's own period wins when it is known,
     * because the renewal date on the Stripe subscription is what will actually be charged; otherwise the
     * anniversary is derived from the billing anchor in Europe/London, clamping day-of-month so a 31 January
     * anchor bills on 28 (or 29) February rather than skipping the month.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public function billingPeriod(BusinessSubscription $subscription, ?CarbonImmutable $at = null): array
    {
        $at = ($at ?? CarbonImmutable::now('UTC'))->setTimezone(TradeUnitProration::TIMEZONE);

        $start = $subscription->current_period_start ? CarbonImmutable::parse($subscription->current_period_start, 'UTC') : null;
        $end = $subscription->current_period_end ? CarbonImmutable::parse($subscription->current_period_end, 'UTC') : null;
        if ($start && $end && $at->greaterThanOrEqualTo($start->setTimezone(TradeUnitProration::TIMEZONE)->startOfDay())
            && $at->lessThan($end->setTimezone(TradeUnitProration::TIMEZONE)->endOfDay())) {
            return [$start, $end];
        }

        $anchor = $this->anchor($subscription)?->setTimezone(TradeUnitProration::TIMEZONE);
        if (!$anchor) {
            return [$start ?? $at->startOfMonth(), $end ?? $at->addMonthNoOverflow()->startOfMonth()];
        }

        // Count whole anniversaries from the anchor instead of stepping month by month, so an anchor on the
        // 31st lands on 28/29 February and then returns to 31 March rather than drifting down to the 28th.
        $months = max(0, (int) $anchor->diffInMonths($at));
        while ($anchor->addMonthsNoOverflow($months + 1)->lessThanOrEqualTo($at)) {
            $months++;
        }
        while ($months > 0 && $anchor->addMonthsNoOverflow($months)->greaterThan($at)) {
            $months--;
        }

        $cursor = $anchor->addMonthsNoOverflow($months);

        // The end is counted from the anchor too: adding a month to a clamped 28 February would otherwise
        // hand back 28 March and lose the 31st for good.
        return [$cursor, $anchor->addMonthsNoOverflow($months + 1)];
    }

    /** @return array<string, int> */
    private function sum(array $lines): array
    {
        $totals = ['subtotal_minor' => 0, 'discount_minor' => 0, 'net_minor' => 0, 'tax_minor' => 0, 'total_minor' => 0];

        foreach ($lines as $line) {
            $totals['subtotal_minor'] += (int) $line['original_amount'];
            $totals['discount_minor'] += (int) $line['discount_amount'];
            $totals['net_minor'] += (int) $line['net_amount'];
            $totals['tax_minor'] += (int) $line['tax_amount'];
            $totals['total_minor'] += (int) $line['gross_amount'];
        }

        return $totals;
    }

    /**
     * One charge, priced in the catalogue, discounted through the single discount entry point and then taxed on
     * the discounted amount. The VAT figure therefore always comes from the same half-up rule the discount
     * engine uses, and can never be computed before the discount is taken off.
     *
     * @param array<string, mixed> $attributes
     * @return array<string, mixed>
     */
    private function pricedLine(BusinessSubscription $subscription, string $chargeType, int $quantity, int $unitMinor, CarbonImmutable $entitleAt, string $pricingMode, array $attributes): array
    {
        $original = $quantity * $unitMinor;
        $decision = $this->tax->classify($chargeType, ['at' => $entitleAt]);
        $rate = $decision['rate_id'] === null ? null : TaxRate::find($decision['rate_id']);

        // In tax-exclusive mode the discount engine can produce the VAT itself, and its figure is then used
        // verbatim so that preview, collection and document agree. Under inclusive pricing the engine's additive
        // VAT would be wrong, so only its discount is taken and the tax is extracted from the listed amount.
        $engineRateBps = $pricingMode === 'tax_exclusive' ? (int) $decision['rate_bps'] : 0;
        $quote = $this->discounts->quote($subscription, $original, $chargeType, $engineRateBps, $entitleAt);
        $net = (int) $quote['discounted_minor'];

        $taxSet = $this->tax->quote($net, $decision['classification'], $rate, $pricingMode, $decision['needs_approval'], $decision['reason']);
        if ($pricingMode === 'tax_exclusive' && (int) $quote['vat_minor'] !== $taxSet['tax_minor']) {
            // Unreachable while both sides use percentage(); asserted so a future change cannot split them.
            $taxSet['needs_approval'] = true;
            $taxSet['reason'] = 'The discount engine and the tax engine disagree on this line: '
                . $quote['vat_minor'] . ' pence versus ' . $taxSet['tax_minor'] . ' pence.';
        }

        // The net figure always comes out of the tax set: identical to the discounted amount under exclusive
        // pricing, and the VAT extracted from it under inclusive pricing, so net + tax = gross on every line.
        return $this->shape($chargeType, $quantity, $unitMinor, $original, (int) $quote['discount_rate_bps'], (int) $quote['discount_minor'], (int) $taxSet['net_minor'], $taxSet, $attributes, [
            'discount_programme_id' => $quote['programme_id'],
        ]);
    }

    /**
     * A line whose amounts were already fixed by another document (hub fee ledger, capacity charge, debit note).
     * The stored figures are copied, never recomputed: repricing a fee at invoice time would move history.
     *
     * @param array<string, mixed> $attributes
     * @return array<string, mixed>
     */
    private function snapshotLine(string $chargeType, int $netMinor, int $taxMinor, int $rateBps, string $classification, string $currency, array $attributes, array $extra = []): array
    {
        $taxSet = [
            'classification' => in_array($classification, TaxCalculationService::CLASSIFICATIONS, true) ? $classification : 'outside_scope',
            'rate_bps' => $rateBps,
            'inclusive' => false,
            'pricing_mode' => 'tax_exclusive',
            'listed_minor' => $netMinor,
            'net_minor' => $netMinor,
            'tax_minor' => $taxMinor,
            'gross_minor' => $netMinor + $taxMinor,
            'rate_id' => null,
            'policy_version' => $extra['policy_version'] ?? null,
            // An amount of VAT with no approved classification behind it is the one case that must stop a finalize.
            'needs_approval' => !empty($extra['needs_approval']),
            'reason' => $extra['reason'] ?? null,
        ];

        return $this->shape($chargeType, 1, $netMinor, $netMinor, 0, 0, $netMinor, $taxSet, $attributes, [
            'tax_source' => 'source_document_snapshot',
        ]);
    }

    /**
     * @param array<string, mixed> $taxSet
     * @param array<string, mixed> $attributes
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private function shape(string $chargeType, int $quantity, int $unitMinor, int $original, int $discountBps, int $discountMinor, int $net, array $taxSet, array $attributes, array $extra = []): array
    {
        return array_merge([
            'charge_type' => $chargeType,
            'quantity' => $quantity,
            'unit_amount' => $unitMinor,
            'original_amount' => $original,
            'discount_rate_bps' => $discountBps,
            'discount_amount' => $discountMinor,
            'net_amount' => $net,
            'tax_rate_bps' => (int) $taxSet['rate_bps'],
            'tax_classification' => (string) $taxSet['classification'],
            'tax_amount' => (int) $taxSet['tax_minor'],
            'gross_amount' => (int) $taxSet['gross_minor'],
            'tax' => $taxSet,
            'metadata' => [],
        ], $attributes, $extra);
    }

    /** @return array{amount_minor: int, price_id: int|null, phase: string, calculation: string}|null */
    private function basePrice(BusinessSubscription $subscription, CarbonImmutable $at, string $currency): ?array
    {
        $anchored = $subscription->price_id ? PlanPrice::find($subscription->price_id) : null;

        $query = PlanPrice::query()
            ->where('plan_id', $subscription->plan_id)
            ->where('price_type', 'base')
            ->where('currency', $currency)
            ->where('status', 'active')
            ->where('effective_from', '<=', $at)
            ->where(fn ($window) => $window->whereNull('effective_until')->orWhere('effective_until', '>', $at));
        if ($anchored) {
            $query->where('phase', $anchored->phase)->where('billing_interval', $anchored->billing_interval);
        }
        $price = $query->latest('effective_from')->first();

        if ($price) {
            return [
                'amount_minor' => (int) $price->amount_minor,
                'price_id' => (int) $price->id,
                'phase' => (string) $price->phase,
                'calculation' => 'Base ' . $price->phase . ' price #' . $price->id . ' of '
                    . $this->money((int) $price->amount_minor, $currency) . ' effective ' . CarbonImmutable::parse($price->effective_from)->toDateString(),
            ];
        }

        // Existing subscriptions keep the amount Stripe was created with; the catalogue row may have been
        // retired, and the snapshot is the honest record of what that subscription is charged.
        if ($subscription->base_price_snapshot !== null && Schema::hasColumn('business_subscriptions', 'base_price_snapshot')) {
            return [
                'amount_minor' => (int) $subscription->base_price_snapshot,
                'price_id' => $subscription->price_id ? (int) $subscription->price_id : null,
                'phase' => (string) ($anchored->phase ?? 'unknown'),
                'calculation' => 'Subscription base amount snapshot of '
                    . $this->money((int) $subscription->base_price_snapshot, $currency) . ' (no effective catalogue row for this period)',
            ];
        }

        return null;
    }

    /**
     * @return array{active_units: int, additional_trade_units: int, trade_unit_price_minor: int|null, price_id: int|null}
     */
    private function renewalCharge(BusinessSubscription $subscription, CarbonImmutable $at): array
    {
        // Delegated so the preview and the collection path can never disagree about what counts as active.
        $charge = Schema::hasTable('trading_units')
            ? $this->capacity->renewalCharge($subscription, $at)
            : ['additional_trade_units' => 0, 'trade_unit_price_minor' => null];

        $price = $charge['additional_trade_units'] > 0 ? $this->additionalPrice($subscription, $at) : null;

        return [
            'active_units' => $charge['additional_trade_units'] + (int) ($subscription->included_trade_units ?? 1),
            'additional_trade_units' => (int) $charge['additional_trade_units'],
            'trade_unit_price_minor' => $charge['trade_unit_price_minor'] === null ? null : (int) $charge['trade_unit_price_minor'],
            'price_id' => $price?->id,
        ];
    }

    /** The catalogue row behind the unit price, kept so the line can name its source. */
    private function additionalPrice(BusinessSubscription $subscription, CarbonImmutable $at): ?PlanPrice
    {
        $basePrice = $subscription->price_id ? PlanPrice::find($subscription->price_id) : null;
        if (!$basePrice || !$subscription->currency) {
            return null;
        }

        return PlanPrice::query()->where('plan_id', $subscription->plan_id)
            ->where('phase', $basePrice->phase)->where('price_type', 'additional_trade_unit')
            ->where('currency', $subscription->currency)->where('billing_interval', $basePrice->billing_interval)
            ->where('status', 'active')->where('effective_from', '<=', $at)
            ->where(fn ($window) => $window->whereNull('effective_until')->orWhere('effective_until', '>', $at))
            ->latest('effective_from')->first();
    }

    /**
     * @return array{0: array<int, array<string, mixed>>, 1: array<string, mixed>}
     */
    private function capacityCharges(BusinessSubscription $subscription, CarbonImmutable $periodStart, CarbonImmutable $periodEnd, string $currency): array
    {
        if (!Schema::hasTable('commercial_capacity_charges')) {
            return [[], []];
        }

        $rows = DB::table('commercial_capacity_charges as c')
            ->join('commercial_capacity_events as e', 'e.id', '=', 'c.capacity_event_id')
            ->join('commercial_billing_periods as p', 'p.id', '=', 'e.billing_period_id')
            ->where('p.business_subscription_id', $subscription->id)
            ->whereNull('c.stripe_invoice_id')
            ->whereNotIn('c.status', ['void', 'cancelled'])
            ->where('e.effective_at', '>=', $periodStart)
            ->where('e.effective_at', '<', $periodEnd)
            ->orderBy('c.id')
            ->get(['c.*', 'e.effective_at', 'e.unit_price_minor', 'e.remaining_days', 'e.total_days', 'e.chargeable_units', 'e.new_active']);

        if (!$this->gates->open('mid_period_prorate')) {
            // Gap B: the write side of the capacity ledger is not complete, so unbilled rows are reported rather
            // than silently dropped or invented. Nothing is added to the invoice while the gate is closed.
            return [[], ['capacity_charges_awaiting_approval' => [
                'count' => $rows->count(),
                'net_minor' => (int) $rows->sum('amount_minor'),
                'note' => 'Unbilled capacity charges are withheld: COMMERCIAL_P7_PRORATE and its approvals are not in place.',
            ]]];
        }

        $lines = [];
        foreach ($rows as $row) {
            $decision = $this->tax->classify('subscription_proration', ['at' => $row->effective_at]);
            // The charge row is the record of what was agreed when the capacity changed; its stored VAT is
            // copied rather than recomputed. A row with no VAT figure at all cannot be classified honestly.
            $untaxed = $row->tax_minor === null;
            $lines[] = $this->snapshotLine('subscription_proration', (int) $row->amount_minor, $untaxed ? 0 : (int) $row->tax_minor, $untaxed ? 0 : (int) $decision['rate_bps'], $decision['classification'], $currency, [
                'source_type' => 'capacity_charge',
                'source_id' => (int) $row->id,
                'currency' => $currency,
                'description' => 'Mid-period Trade Unit capacity change',
                'calculation' => ($row->chargeable_units ?? 0) . ' chargeable unit(s) prorated over '
                    . ($row->remaining_days ?? 0) . '/' . ($row->total_days ?? 0) . ' days at '
                    . $this->money((int) $row->unit_price_minor, $currency),
            ], [
                'needs_approval' => $untaxed || $decision['needs_approval'],
                'reason' => $untaxed
                    ? 'The capacity charge has no stored VAT figure, so its tax treatment cannot be derived from history.'
                    : $decision['reason'],
                'policy_version' => $decision['policy_version'],
            ]);
        }

        return [$lines, []];
    }

    /**
     * @return array{0: array<int, array<string, mixed>>, 1: array<string, mixed>}
     */
    private function hubBookingFees(int $businessId, CarbonImmutable $periodStart, CarbonImmutable $periodEnd, string $currency, CarbonImmutable $issuedAt, ?string $invoiceReference): array
    {
        if (!Schema::hasTable('hub_booking_fees')) {
            return [[], []];
        }

        $due = DB::table('hub_booking_fees')->where('business_id', $businessId)
            ->where('eligibility_status', 'eligible')
            ->where(function ($query) use ($periodStart, $periodEnd, $invoiceReference) {
                $query->where(fn ($open) => $open->whereIn('collection_status', ['uncollected', 'accrued'])
                    ->where('checked_in_at', '>=', $periodStart->utc())
                    ->where('checked_in_at', '<', $periodEnd->utc()));
                if ($invoiceReference !== null) {
                    // A retry must see the fees its earlier attempt already reserved, not lose them.
                    $query->orWhere(fn ($held) => $held->where('collection_status', 'reserved_for_monthly_invoice')
                        ->where('reservation_reference', $invoiceReference));
                }
            })
            ->orderBy('id')->get();

        $lines = [];
        foreach ($due as $fee) {
            $net = (int) $fee->net_minor;
            $vat = (int) $fee->vat_minor;
            $bps = (int) $fee->vat_rate_bps;
            $classification = $this->tax->classify('hub_booking_fee', ['at' => $issuedAt]);
            $needsApproval = $vat > 0 && $classification['needs_approval'];

            $lines[] = $this->snapshotLine('hub_booking_fee', $net, $vat, $bps, $needsApproval ? 'outside_scope' : $classification['classification'], $currency, [
                'source_type' => 'hub_booking_fee',
                'source_id' => (int) $fee->id,
                'trade_unit_id' => (int) $fee->trade_unit_id,
                'currency' => $currency,
                'service_period_start' => $fee->period_start ? CarbonImmutable::parse($fee->period_start, 'UTC') : $periodStart,
                'service_period_end' => $fee->period_end ? CarbonImmutable::parse($fee->period_end, 'UTC') : $periodEnd,
                'description' => 'Hub booking fee (booking ' . $fee->booking_id . ')',
                'calculation' => 'Hub booking fee checked in '
                    . CarbonImmutable::parse($fee->checked_in_at, 'UTC')->toDateString() . ' of '
                    . $this->money($net, $currency) . ' plus ' . $this->money($vat, $currency) . ' VAT recorded on the fee ledger',
            ], [
                'needs_approval' => $needsApproval,
                'reason' => $needsApproval ? $classification['reason'] : null,
                'policy_version' => $classification['policy_version'] ?? null,
            ]);
        }

        $settled = DB::table('hub_booking_fees')->where('business_id', $businessId)
            ->where('collection_status', 'collected')
            ->where('collection_method', 'stripe_connect')
            ->where('checked_in_at', '>=', $periodStart->utc())
            ->where('checked_in_at', '<', $periodEnd->utc())
            ->get(['net_minor', 'vat_minor']);

        return [$lines, ['hub_fees_already_collected' => [
            'count' => $settled->count(),
            'net_minor' => (int) $settled->sum('net_minor'),
            'tax_minor' => (int) $settled->sum('vat_minor'),
            'gross_minor' => (int) $settled->sum(fn (object $fee) => (int) $fee->net_minor + (int) $fee->vat_minor),
            'note' => 'Collected electronically at booking time; shown for reconciliation and never re-invoiced.',
        ]]];
    }

    /**
     * The debit notes this computation must carry.
     *
     * A note already claimed by another document is invisible here, which is what stops one correction being
     * billed on two invoices. A note claimed by *this* document still belongs in its totals: the claim happens
     * when the draft is produced, and recomputing the same period before finalization has to arrive at the same
     * figures rather than silently dropping a line the customer has already been shown.
     *
     * @return array<int, array<string, mixed>>
     */
    private function debitNotes(int $businessId, ?int $collectingInvoiceId = null): array
    {
        if (!Schema::hasTable('commercial_debit_notes')) {
            return [];
        }

        return DB::table('commercial_debit_notes')
            ->where('business_id', $businessId)
            ->where('collection_method', 'next_invoice')
            ->whereIn('status', ['issued', 'collecting'])
            ->where(function ($query) use ($collectingInvoiceId) {
                $query->whereNull('collection_invoice_id');

                if ($collectingInvoiceId) {
                    $query->orWhere('collection_invoice_id', $collectingInvoiceId);
                }
            })
            ->orderBy('id')
            ->get()
            ->map(fn (object $note) => (array) $note)
            ->all();
    }

    /**
     * Spendable credit, always derived by summing ledger movements rather than reading a balance column that
     * somebody could edit. Credit expiry (decision 7) is deliberately not applied: expires_at exists but no
     * approved policy uses it yet.
     */
    private function availableCredit(int $businessId): int
    {
        if (!Schema::hasTable('commercial_financial_ledger')) {
            return 0;
        }

        return max(0, $this->ledger->balance($businessId, 'customer_credit'));
    }

    /** @return array<string, mixed> */
    private function settlementMemo(int $businessId, CarbonImmutable $periodStart, CarbonImmutable $periodEnd): array
    {
        if (!Schema::hasTable('commercial_payment_settlements')) {
            return [];
        }

        $rows = DB::table('commercial_payment_settlements')
            ->where('business_id', $businessId)
            ->whereBetween('settled_at', [$periodStart->utc(), $periodEnd->utc()])
            ->get();

        if ($rows->isEmpty()) {
            return ['settlements' => ['count' => 0, 'gross_minor' => 0, 'note' => 'No Hub settlements recorded for this period (gap A: the Connect feed is not live).']];
        }

        return ['settlements' => [
            'count' => $rows->count(),
            'gross_minor' => (int) $rows->sum('gross_minor'),
            'platform_fee_minor' => (int) $rows->sum('platform_fee_minor'),
            'booking_fee_minor' => (int) $rows->sum('booking_fee_minor'),
            'stripe_processing_fee_minor' => (int) $rows->sum('stripe_processing_fee_minor'),
            'vat_minor' => (int) $rows->sum('vat_minor'),
            'settlement_minor' => (int) $rows->sum('settlement_minor'),
            'note' => 'Memo only: customer payment volume is reported separately from Motonos revenue.',
        ]];
    }

    private function money(int $minor, string $currency): string
    {
        return ($currency === 'GBP' ? '£' : $currency . ' ') . number_format($minor / 100, 2);
    }

    /** @return CarbonImmutable|null the date the subscription's billing cycle is pinned to */
    private function anchor(BusinessSubscription $subscription): ?CarbonImmutable
    {
        foreach (['billing_anchor_at', 'starts_at'] as $column) {
            $value = $subscription->{$column} ?? null;
            if ($value) {
                return CarbonImmutable::parse($value, 'UTC');
            }
        }

        return null;
    }
}
