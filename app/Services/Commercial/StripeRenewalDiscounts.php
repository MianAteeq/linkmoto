<?php

namespace App\Services\Commercial;

use App\Models\Commercial\BusinessSubscription;
use Carbon\CarbonImmutable;
use Stripe\Exception\InvalidRequestException;
use Stripe\Invoice;
use Stripe\StripeClient;
use UnexpectedValueException;

class StripeRenewalDiscounts
{
    public function __construct(private BusinessDiscounts $discounts)
    {
    }

    public function apply(StripeClient $stripe, Invoice $invoice, BusinessSubscription $subscription): void
    {
        if (!config('commercial_billing.test_invoice_discounts') || config('commercial_billing.mode') !== 'test') {
            return;
        }
        if ($invoice->livemode || $invoice->status !== 'draft' || $invoice->subscription !== $subscription->stripe_subscription_id
            || $invoice->customer !== $subscription->stripe_customer_id) {
            throw new UnexpectedValueException('Discount requires a verified Stripe test draft invoice.');
        }

        $issued = CarbonImmutable::createFromTimestampUTC($invoice->created);
        foreach ($stripe->invoices->allLines($invoice->id, ['limit' => 100])->autoPagingIterator() as $line) {
            $type = match (true) {
                $line->type === 'subscription' && !$line->proration
                    && $line->subscription_item === $subscription->stripe_subscription_item_id
                    && $line->price?->id === $subscription->stripe_price_id => 'base_subscription',
                ($line->metadata->motonos_renewal_charge ?? null) === 'motonos-renewal-units-' . $invoice->id
                    && $line->type === 'invoiceitem' => 'additional_trade_unit',
                default => null,
            };
            if ($type === null || (int) $line->amount <= 0) {
                continue;
            }
            $reference = 'motonos-line-discount-' . $line->id;
            if (($line->metadata->motonos_discount_reference ?? null) === $reference) {
                $this->verifyDiscount($line, (int) $line->metadata->motonos_discount_minor);
                continue;
            }
            $quote = $this->discounts->quote($subscription, (int) ($line->amount_excluding_tax ?? $line->amount), $type, 0, $issued);
            if (!$quote['discount_minor']) {
                continue;
            }
            if ($invoice->discounts || $line->discounts || $line->discount_amounts || !$line->discountable) {
                throw new UnexpectedValueException('An existing or incompatible Stripe discount requires review.');
            }
            $coupon = $this->coupon($stripe, $quote['discount_rate_bps']);
            $updated = $stripe->request('post', '/v1/invoices/' . urlencode($invoice->id) . '/lines/' . urlencode($line->id), [
                'discounts' => [['coupon' => $coupon]],
                'metadata' => [
                    'motonos_discount_reference' => $reference,
                    'motonos_discount_programme_id' => (string) $quote['programme_id'],
                    'motonos_discount_original_minor' => (string) $quote['original_minor'],
                    'motonos_discount_rate_bps' => (string) $quote['discount_rate_bps'],
                    'motonos_discount_minor' => (string) $quote['discount_minor'],
                ],
            ], ['idempotency_key' => $reference]);
            $this->verifyDiscount($updated, $quote['discount_minor']);
        }
    }

    public function coupon(StripeClient $stripe, int $rate): string
    {
        $id = 'motonos_test_line_bps_' . $rate;
        try {
            $coupon = $stripe->coupons->retrieve($id);
        } catch (InvalidRequestException $exception) {
            if ($exception->getStripeCode() !== 'resource_missing') {
                throw $exception;
            }
            $coupon = $stripe->coupons->create(['id' => $id, 'duration' => 'once', 'percent_off' => $rate / 100],
                ['idempotency_key' => $id]);
        }

        if ($coupon->livemode || !$coupon->valid || $coupon->duration !== 'once'
            || (int) round($coupon->percent_off * 100) !== $rate) {
            throw new UnexpectedValueException('Stripe returned an incompatible discount coupon.');
        }

        return $id;
    }

    private function verifyDiscount($line, int $expected): void
    {
        if ((int) collect($line->discount_amounts ?? [])->sum('amount') !== $expected) {
            throw new UnexpectedValueException('Stripe line discount does not match the Motonos calculation.');
        }
    }
}
