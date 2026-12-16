<?php

namespace App\Services\Commercial;

use App\Models\Commercial\BusinessInvoice;
use App\Models\Commercial\BusinessSubscription;
use App\Models\Commercial\TaxRate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Stripe\StripeClient;
use UnexpectedValueException;

/**
 * Puts a computed invoice onto a Stripe draft invoice and then proves that Stripe agrees with it.
 *
 * The rule that drives every decision here is that Stripe must never be asked to invent or recompute a
 * commercial figure: the amount attached is the amount Motonos already decided, and the VAT is either carried
 * by a Stripe tax rate an accountant approved (so Stripe computes the same money from the net line) or it sits
 * inside the line amount and is only described on the Motonos document. Anything that cannot be represented is
 * reported as a difference, which sets sync_status = sync_failed, flags the document for review and blocks
 * finalization, rather than being quietly rounded away.
 *
 * Stripe raises a subscription's own recurring line, and the collection path that predates Phase 7 attaches its
 * own additional-unit and hub-fee items, so a computed charge that matches one of those is *adopted* - linked,
 * never raised a second time and never patched with an invented adjustment item, because an adjustment computed
 * from a tax assumption would silently double the VAT. Any real gap between what Stripe shows and what Motonos
 * decided is instead reported by verify(), which sets sync_status = sync_failed, flags the document for review
 * and blocks finalization until a human decides which side is wrong.
 */
class StripeInvoiceSyncService
{
    /** Charge types Stripe or the existing renewal path may already bill on a subscription invoice. */
    private const STRIPE_OWNED = ['base_subscription', 'subscription_proration'];

    /** Charges the pre-Phase-7 collection path attaches as invoice items of its own. */
    private const RENEWAL_ATTACHED = ['additional_trade_unit', 'hub_booking_fee'];

    /**
     * Attach every computed line that Stripe does not already carry, and return what the finished invoice must
     * therefore total. Idempotent: an attempt that is retried after a partial failure never doubles a charge.
     *
     * @return array{attached: int, adopted: int, skipped: int, linked: array<int, string>, line_ids: array<int, string>, expected: array<string, int>, tax_modes: array<string, int>, notes: array<int, string>}
     */
    public function attach(StripeClient $stripe, object $invoice, BusinessInvoice $document, InvoiceCalculationResult $calc, ?BusinessSubscription $subscription = null): array
    {
        if ($invoice->status !== 'draft') {
            throw new UnexpectedValueException('Only a Stripe draft invoice can receive Phase 7 lines.');
        }

        $existing = $this->lines($stripe, $invoice);
        $taxModes = $notes = $lineIds = [];
        $attached = $adoptedCount = $skipped = 0;
        $expected = ['subtotal_minor' => 0, 'tax_minor' => 0, 'total_minor' => 0];

        foreach ($calc->lines as $index => $line) {
            $reference = $this->reference($document, $index, $line);
            $mode = $this->taxMode($line);
            $taxModes[$mode] = ($taxModes[$mode] ?? 0) + 1;

            // Accumulate what Stripe must end up showing, whether or not this attempt has to write anything: a
            // retry still has to prove the same totals.
            if ($mode === 'stripe_tax_rate') {
                $expected['subtotal_minor'] += (int) $line['net_amount'];
                $expected['tax_minor'] += (int) $line['tax_amount'];
            } else {
                $expected['subtotal_minor'] += (int) $line['gross_amount'];
            }

            $adopted = $this->adoptedLineFor($existing['owned'], $line, $subscription);
            if ($adopted !== null) {
                // Stripe, or the renewal path that predates Phase 7, already bills this charge. It is never raised
                // a second time and no invented adjustment line is used to paper over a difference: verify()
                // compares what Motonos computed against what Stripe actually shows, and a gap blocks finalize.
                $lineIds[$index] = (string) $adopted->id;
                $adoptedCount++;
                $notes[] = 'Line ' . $line['charge_type'] . ' is carried by Stripe line ' . $adopted->id . '.';
                continue;
            }

            if (isset($existing['attached'][$reference])) {
                // A retry must not double the charge; the line the first attempt created is the one that counts.
                $skipped++;
                $lineIds[$index] = (string) $existing['attached'][$reference]->id;
                continue;
            }

            if ((int) $line['gross_amount'] === 0) {
                // Nothing to bill: an entirely free charge is shown on the Motonos document, not as a zero Stripe
                // line, which Stripe would reject as an item with no amount.
                $notes[] = 'Line ' . $line['charge_type'] . ' is zero valued and is shown on the Motonos document only.';
                continue;
            }

            $this->createItem($stripe, $invoice, $calc, $line, $mode, $reference, $this->quantity($line, $mode), $notes);
            $attached++;
        }

        $expected['total_minor'] = $expected['subtotal_minor'] + $expected['tax_minor'];

        if ($expected['total_minor'] < 0) {
            throw new UnexpectedValueException('A Phase 7 invoice may not present a negative total to Stripe; use a credit note.');
        }

        if (($taxModes['stripe_tax_rate'] ?? 0) > 0) {
            // An invoice-level tax rate applies to every line that has none of its own, so it may only be set when
            // no line carries VAT inside its amount - otherwise the zero-rated lines would be taxed twice and the
            // document would disagree with itself. Those invoices are taxed per line only.
            $this->applyStripeTaxRates($stripe, $invoice, $calc, isset($taxModes['embedded_tax']));
        }

        // Line ids are only known once Stripe has materialised the items, so they are read back rather than
        // assumed, and feed invoice_items.stripe_invoice_line_id.
        foreach ($this->lines($stripe, $invoice)['attached'] as $reference => $remote) {
            $index = $this->indexOf($reference);
            if ($index !== null && !isset($lineIds[$index])) {
                $lineIds[$index] = (string) $remote->id;
            }
        }

        return [
            'attached' => $attached,
            'adopted' => $adoptedCount,
            'skipped' => $skipped,
            'linked' => $this->linkedChargeTypes($calc, $lineIds),
            'line_ids' => $lineIds,
            'expected' => $expected,
            'tax_modes' => $taxModes,
            'notes' => array_values(array_unique($notes)),
        ];
    }

    /**
     * Re-retrieve the Stripe invoice and compare it against what Motonos computed. The payload of a webhook is
     * never trusted for amounts, so this always reads the object back from Stripe.
     *
     * @param array<string, int> $expected
     * @return array{status: string, differences: array<int, string>, remote: array<string, int>}
     */
    public function verify(StripeClient $stripe, string $invoiceId, InvoiceCalculationResult $calc, array $expected): array
    {
        $remote = $stripe->invoices->retrieve($invoiceId);

        $reportedTax = array_sum(array_map(
            fn ($amount) => (int) ($amount->amount ?? 0),
            (array) ($remote->total_tax_amounts ?? [])
        ));

        $actual = [
            'subtotal_minor' => (int) ($remote->total_excluding_tax ?? $remote->subtotal ?? 0),
            // Stripe has exposed VAT both as a single field and as per-rate amounts. Whichever one carries money is
            // the one compared, so a change in representation cannot silently read as a difference.
            'tax_minor' => $reportedTax > 0 ? $reportedTax : (int) ($remote->tax ?? 0),
            'total_minor' => (int) ($remote->total ?? 0),
        ];

        $differences = [];
        foreach ($actual as $field => $value) {
            if ($value !== (int) ($expected[$field] ?? -1)) {
                $differences[] = sprintf(
                    'Stripe reports %s pence for %s, the Motonos document says %s pence.',
                    $value,
                    str_replace('_minor', '', $field),
                    $expected[$field] ?? 'nothing'
                );
            }
        }
        // The arithmetic of the computed document is checked again here: a line that was attached from a
        // calculation that does not add up must never reach a customer.
        foreach ($calc->blockers() as $blocker) {
            $differences[] = $blocker;
        }

        return [
            'status' => $differences ? 'sync_failed' : 'synced',
            'differences' => $differences,
            'expected' => $expected,
            'remote' => $actual,
            'stripe_number' => $remote->number ?? null,
            'stripe_status' => $remote->status,
            'stripe_url' => $remote->hosted_invoice_url ?? null,
            'stripe_pdf' => $remote->invoice_pdf ?? null,
            'due_at' => $remote->due_date ?? null,
            'period_start' => $remote->period_start ?? null,
            'period_end' => $remote->period_end ?? null,
            'paid_minor' => (int) ($remote->amount_paid ?? 0),
            'remaining_minor' => (int) ($remote->amount_remaining ?? 0),
        ];
    }

    /**
     * Persist the outcome of a verification on the document. A failed sync is what stops finalization, so the
     * state has to live on the row rather than only in the caller.
     *
     * @param array{status: string, differences: array<int, string>, expected?: array<string, int>} $verification
     */
    public function record(BusinessInvoice $document, array $verification): void
    {
        $document->forceFill([
            'sync_status' => $verification['status'],
            'needs_review' => $verification['status'] !== 'synced',
            'sync_notes' => array_values($verification['differences'] ?? []),
            // Recorded so a later webhook knows what Stripe was supposed to show. Without it, a document whose
            // VAT is embedded in the line amounts looks like a money disagreement to any reconciliation that
            // compares it against the accounting columns.
            'stripe_view' => $this->expectedView($verification['expected'] ?? []),
            'updated_at' => now(),
        ])->save();
    }

    /**
     * @param array<string, int> $expected
     * @return array<string, int>
     */
    private function expectedView(array $expected): array
    {
        return [
            'subtotal_minor' => (int) ($expected['subtotal_minor'] ?? 0),
            'tax_minor' => (int) ($expected['tax_minor'] ?? 0),
            'total_minor' => (int) ($expected['total_minor'] ?? 0),
        ];
    }

    /**
     * The Stripe lines of the draft, split into the ones Motonos attached (keyed by their idempotency reference)
     * and the ones that already bill a charge (keyed by the charge type, or by booking for hub fees, so a retry
     * and the pre-Phase-7 renewal path converge on one line per charge instead of two).
     *
     * @return array{attached: array<string, object>, owned: array<string, object>}
     */
    private function lines(StripeClient $stripe, object $invoice): array
    {
        $attached = $owned = [];
        foreach ($stripe->invoices->allLines($invoice->id, ['limit' => 100])->autoPagingIterator() as $line) {
            $reference = (string) ($line->metadata->motonos_p7_line ?? '');
            if ($reference !== '') {
                $attached[$reference] = $line;
                continue;
            }
            $renewal = (string) ($line->metadata->motonos_renewal_charge ?? '');
            if ($renewal === 'motonos-renewal-units-' . $invoice->id) {
                $owned['additional_trade_unit'] = $line;
                continue;
            }
            if ($renewal === 'motonos-renewal-hub-' . $invoice->id) {
                $owned['hub_booking_fee:' . (int) ($line->metadata->motonos_hub_booking_id ?? 0)] = $line;
                continue;
            }
            if ($line->type === 'subscription') {
                $owned[$line->proration ? 'subscription_proration' : 'base_subscription'] = $line;
            }
        }

        return ['attached' => $attached, 'owned' => $owned];
    }

    /** The Motonos line index an idempotency reference belongs to, or null for a line this document did not raise. */
    private function indexOf(string $reference): ?int
    {
        return preg_match('/^motonos-p7-(\d+)-/', $reference, $matches) === 1 ? (int) $matches[1] : null;
    }

    /**
     * The Stripe line that already bills this computed charge, if there is one: either the subscription's own
     * recurring line, or a line the existing renewal path attached for the same booking or unit charge.
     *
     * @param array<string, object> $owned
     */
    private function adoptedLineFor(array $owned, array $line, ?BusinessSubscription $subscription): ?object
    {
        $chargeType = (string) $line['charge_type'];
        $key = $chargeType === 'hub_booking_fee'
            ? 'hub_booking_fee:' . $this->bookingOf((int) ($line['source_id'] ?? 0))
            : $chargeType;
        $remote = $owned[$key] ?? null;

        if ($remote === null || !in_array($chargeType, array_merge(self::STRIPE_OWNED, self::RENEWAL_ATTACHED), true)) {
            return null;
        }

        // A Stripe-generated base line is only the subscription's own if it was raised by the price the
        // subscription is on; a mismatch means Stripe is billing something else and must not be adopted.
        // A renewal line is already scoped to this invoice by the reference in its own metadata.
        return $chargeType !== 'base_subscription'
            || (string) ($remote->price?->id ?? '') === (string) $subscription?->stripe_price_id
            || $remote->subscription === $subscription?->stripe_subscription_id
                ? $remote
                : null;
    }

    /** The fee ledger rows are per booking, which is what the existing renewal line records in its metadata. */
    private function bookingOf(int $feeId): int
    {
        if ($feeId <= 0 || !Schema::hasTable('hub_booking_fees')) {
            return 0;
        }

        return (int) (DB::table('hub_booking_fees')->where('id', $feeId)->value('booking_id') ?? 0);
    }

    /** How much VAT Stripe itself is expected to produce for this line. */
    private function taxMode(array $line): string
    {
        return (int) $line['tax_amount'] > 0 && $this->stripeTaxRateId($line) !== null
            ? 'stripe_tax_rate'
            : 'embedded_tax';
    }

    private function stripeTaxRateId(array $line): ?string
    {
        $rateId = $line['tax']['rate_id'] ?? null;
        if ($rateId === null) {
            return null;
        }
        $id = TaxRate::query()->whereKey($rateId)->value('stripe_tax_rate_id');

        return $id ? (string) $id : null;
    }

    /**
     * @param array<string, mixed> $line
     * @param array{unit_amount: int, quantity: int} $sizes
     * @param array<int, string> $notes
     */
    private function createItem(StripeClient $stripe, object $invoice, InvoiceCalculationResult $calc, array $line, string $mode, string $reference, array $sizes, array &$notes): void
    {
        $payload = [
            'customer' => $invoice->customer,
            'invoice' => $invoice->id,
            'currency' => strtolower($calc->currency),
            'description' => $this->describe($line, $calc->currency, $mode),
            'unit_amount' => (int) $sizes['unit_amount'],
            'quantity' => (int) $sizes['quantity'],
            'metadata' => [
                'motonos_p7_line' => $reference,
                'motonos_p7_charge_type' => (string) $line['charge_type'],
                'motonos_p7_net_minor' => (string) (int) $line['net_amount'],
                'motonos_p7_discount_minor' => (string) (int) $line['discount_amount'],
                'motonos_p7_tax_minor' => (string) (int) $line['tax_amount'],
                'motonos_p7_tax_rate_bps' => (string) (int) $line['tax_rate_bps'],
            ],
        ];

        if ($mode === 'stripe_tax_rate') {
            $payload['default_tax_rates'] = [$this->stripeTaxRateId($line)];
        } elseif ((int) $line['tax_amount'] > 0) {
            $notes[] = 'Line ' . $line['charge_type'] . ' carries ' . $line['tax_amount']
                . 'p VAT inside its Stripe amount because no stripe_tax_rate_id is configured for that rate.';
        }

        $stripe->invoiceItems->create($payload, ['idempotency_key' => $reference]);
    }

    /**
     * The unit amount and quantity to attach. Stripe multiplies them exactly, so an amount that does not divide
     * across the quantity is attached as a single unit rather than being rounded per unit.
     *
     * @return array{unit_amount: int, quantity: int}
     */
    private function quantity(array $line, string $mode): array
    {
        $target = $mode === 'stripe_tax_rate' ? (int) $line['net_amount'] : (int) $line['gross_amount'];
        $quantity = max(1, (int) $line['quantity']);

        if ($quantity <= 1 || $target % $quantity !== 0) {
            return ['unit_amount' => $target, 'quantity' => 1];
        }

        return ['unit_amount' => intdiv($target, $quantity), 'quantity' => $quantity];
    }

    /** Applies the approved Stripe tax rates to the invoice so the recurring line Stripe raised is taxed too. */
    private function applyStripeTaxRates(StripeClient $stripe, object $invoice, InvoiceCalculationResult $calc, bool $mixed): void
    {
        if ($mixed) {
            return;
        }

        $rates = [];
        foreach ($calc->lines as $line) {
            if ($this->taxMode($line) === 'stripe_tax_rate') {
                $rates[$this->stripeTaxRateId($line)] = true;
            }
        }
        if (!$rates) {
            return;
        }

        $stripe->invoices->update($invoice->id, [
            'default_tax_rates' => array_keys($rates),
            'automatic_tax' => ['enabled' => false],
        ], ['idempotency_key' => 'motonos-p7-tax-' . $invoice->id]);
    }

    /** Which computed charge type ended up on which Stripe line, for invoice_items.stripe_invoice_line_id. */
    private function linkedChargeTypes(InvoiceCalculationResult $calc, array $lineIds): array
    {
        $linked = [];
        foreach ($calc->lines as $index => $line) {
            if (isset($lineIds[$index])) {
                $linked[$index] = $lineIds[$index];
            }
        }

        return $linked;
    }

    /** Per-document, per-line idempotency reference: the same charge can never be attached twice. */
    private function reference(BusinessInvoice $document, int $index, array $line): string
    {
        return Str::limit(
            'motonos-p7-' . $index . '-' . $document->id . '-' . ($line['source_type'] ?? 'item')
                . '-' . ($line['source_id'] ?? 'x') . '-' . $line['charge_type'],
            190,
            ''
        );
    }

    private function describe(array $line, string $currency, string $taxMode): string
    {
        $description = (string) ($line['description'] ?? Str::headline((string) $line['charge_type']));
        $facts = [];
        if (($line['calculation'] ?? null) !== null) {
            $facts[] = $line['calculation'];
        }
        if ((int) $line['discount_amount'] > 0) {
            $facts[] = 'less ' . $this->money((int) $line['discount_amount'], $currency) . ' discount';
        }
        if ((int) $line['tax_amount'] > 0) {
            $facts[] = $taxMode === 'stripe_tax_rate'
                ? 'plus VAT at ' . rtrim(rtrim(number_format((int) $line['tax_rate_bps'] / 100, 2), '0'), '.') . '%'
                : 'including ' . $this->money((int) $line['tax_amount'], $currency) . ' VAT';
        }

        return $facts ? $description . ' (' . implode('; ', $facts) . ')' : $description;
    }

    private function money(int $minor, string $currency): string
    {
        return ($currency === 'GBP' ? '£' : $currency . ' ') . number_format($minor / 100, 2);
    }
}
