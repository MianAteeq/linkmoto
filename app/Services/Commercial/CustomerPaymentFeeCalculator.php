<?php

namespace App\Services\Commercial;

use InvalidArgumentException;

class CustomerPaymentFeeCalculator
{
    public const PLATFORM_RATE_BPS = 25;
    public const HUB_BOOKING_FEE_MINOR = 100;

    public function calculate(int $grossMinor, bool $reserveHubBookingFee, int $vatRateBps): array
    {
        if ($grossMinor < 1 || $grossMinor > 99999999 || $vatRateBps < 0 || $vatRateBps > 10000) {
            throw new InvalidArgumentException('Invalid payment amount or VAT rate.');
        }
        $platformFee = $this->rate($grossMinor, self::PLATFORM_RATE_BPS);
        $booking = $reserveHubBookingFee ? $this->bookingFee($vatRateBps) : ['net_minor' => 0, 'vat_minor' => 0];
        $bookingFee = $booking['net_minor'];
        $platformVat = $this->rate($platformFee, $vatRateBps);
        $bookingVat = $booking['vat_minor'];
        $applicationFee = $platformFee + $platformVat + $bookingFee + $bookingVat;

        if ($applicationFee >= $grossMinor) {
            throw new InvalidArgumentException('The payment cannot support the full commercial fee.');
        }

        return [
            'gross_minor' => $grossMinor,
            'platform_rate_bps' => self::PLATFORM_RATE_BPS,
            'vat_rate_bps' => $vatRateBps,
            'platform_fee_minor' => $platformFee,
            'platform_vat_minor' => $platformVat,
            'booking_fee_minor' => $bookingFee,
            'booking_vat_minor' => $bookingVat,
            'application_fee_minor' => $applicationFee,
        ];
    }

    public function bookingFee(int $vatRateBps): array
    {
        if ($vatRateBps < 0 || $vatRateBps > 10000) {
            throw new InvalidArgumentException('Invalid booking fee VAT rate.');
        }

        return [
            'net_minor' => self::HUB_BOOKING_FEE_MINOR,
            'vat_minor' => $this->rate(self::HUB_BOOKING_FEE_MINOR, $vatRateBps),
        ];
    }

    private function rate(int $amount, int $basisPoints): int
    {
        return intdiv($amount * $basisPoints + 5000, 10000);
    }
}
