<?php

namespace App\Services\Commercial;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The supplier's own approved financial identity: legal details, currency, pricing mode, document numbering
 * patterns and which tax integration is authoritative. Stored as keyed rows so a value is versionable and
 * auditable, but every key falls back to the value the pre-Phase-7 code already used, so an installation that
 * has not saved anything yet keeps behaving exactly as before.
 */
class FinancialSettings
{
    public const GROUPS = ['supplier', 'numbering', 'tax_policy', 'stripe_integration'];

    /** Defaults per kind keep numbering working before an admin saves anything. */
    private const NUMBER_PATTERNS = [
        'invoice' => 'INV-{Y}-{SEQ:6}',
        'credit_note' => 'CN-{Y}-{SEQ:6}',
        'debit_note' => 'DN-{Y}-{SEQ:6}',
        'receipt' => 'REC-{Y}-{SEQ:6}',
        'statement' => 'ST-{Y}-{SEQ:6}',
    ];

    /**
     * Key => [fallback source]. 'config:' reads config('commercial_billing.*'), 'app:' reads an application
     * default. A null fallback means the key genuinely has no safe default and must be approved.
     */
    private const FALLBACKS = [
        'supplier.legal_name' => 'config:merchant_name',
        'supplier.trading_name' => 'config:merchant_name',
        'supplier.registered_address' => 'config:invoice_issuer.registered_office',
        'supplier.company_number' => 'config:invoice_issuer.company_number',
        'supplier.vat_number' => 'config:invoice_issuer.vat_number',
        'supplier.currency' => 'app:GBP',
        'tax_policy.pricing_mode' => 'app:tax_exclusive',
        'tax_policy.hub_booking_fee_vat_bps' => 'config:hub_booking_fee_vat_bps',
        'stripe_integration.tax_mode' => 'app:manual',
    ];

    /** @return mixed */
    public function get(string $key, $default = null)
    {
        [$group, $property] = $this->split($key);

        $stored = $this->group($group);
        if (array_key_exists($property, $stored) && $stored[$property] !== null && $stored[$property] !== '') {
            return $stored[$property];
        }

        $fallback = self::FALLBACKS[$key] ?? null;
        if ($fallback !== null) {
            [$kind, $value] = explode(':', $fallback, 2);

            return $kind === 'config' ? config('commercial_billing.' . $value, $default) : ($value === '' ? $default : $value);
        }

        if (str_starts_with($key, 'numbering.')) {
            return self::NUMBER_PATTERNS[substr($key, 10)] ?? $default;
        }

        return $default;
    }

    /** @return array<string, mixed> stored values only, without defaults applied */
    public function group(string $group): array
    {
        if (! Schema::hasTable('commercial_financial_settings')) {
            return [];
        }

        $row = DB::table('commercial_financial_settings')->where('key', $group)->first();
        if (! $row) {
            return [];
        }

        $decoded = json_decode((string) $row->value, true);

        return is_array($decoded) ? $decoded : [];
    }

    /** @return array<string, mixed> every key with defaults applied, for the settings screen */
    public function resolved(): array
    {
        $out = [];
        foreach (self::GROUPS as $group) {
            $stored = $this->group($group);
            foreach ($stored as $property => $value) {
                $out["{$group}.{$property}"] = $value;
            }
        }

        foreach (array_keys(self::FALLBACKS) as $key) {
            $out[$key] ??= $this->get($key);
        }

        foreach (self::NUMBER_PATTERNS as $kind => $pattern) {
            $out["numbering.{$kind}"] = $this->get('numbering.' . $kind);
        }

        $out['supplier.vat_registered'] = $this->vatRegistered();

        return $out;
    }

    /** @param array<string, mixed> $values */
    public function put(string $group, array $values, ?int $actor = null, ?string $note = null): void
    {
        if (! in_array($group, self::GROUPS, true)) {
            throw new \InvalidArgumentException("Unknown financial settings group [{$group}].");
        }

        $merged = array_merge($this->group($group), array_filter(
            $values,
            fn ($value) => $value !== null && $value !== '',
            ARRAY_FILTER_USE_BOTH
        ));

        $payload = [
            'value' => json_encode($merged, JSON_THROW_ON_ERROR),
            'updated_by' => $actor,
            'note' => $note,
            'updated_at' => now(),
        ];

        $exists = Schema::hasTable('commercial_financial_settings')
            && DB::table('commercial_financial_settings')->where('key', $group)->exists();

        if ($exists) {
            DB::table('commercial_financial_settings')->where('key', $group)->update($payload);

            return;
        }

        DB::table('commercial_financial_settings')->insert(array_merge($payload, [
            'key' => $group,
            'group' => $group,
            'created_at' => now(),
        ]));
    }

    /** Records that a policy set has been approved, which is what opens its gate. */
    public function approve(string $group, int $actor): void
    {
        DB::table('commercial_financial_settings')->where('key', $group)->update([
            'requires_approval' => true,
            'approved_at' => now(),
            'approved_by' => $actor,
            'updated_at' => now(),
        ]);
    }

    public function numberPattern(string $kind): string
    {
        return (string) $this->get('numbering.' . $kind, self::NUMBER_PATTERNS[$kind] ?? '{Y}-{SEQ:6}');
    }

    public function currency(): string
    {
        return strtoupper((string) $this->get('supplier.currency', 'GBP'));
    }

    public function pricingMode(): string
    {
        return (string) $this->get('tax_policy.pricing_mode', 'tax_exclusive');
    }

    public function taxMode(): string
    {
        return (string) $this->get('stripe_integration.tax_mode', 'manual');
    }

    public function vatRegistered(): bool
    {
        $registered = $this->get('supplier.vat_registered');
        if ($registered !== null) {
            return (bool) $registered;
        }

        return $this->get('supplier.vat_number') !== null;
    }

    /** @return array<string, mixed> the immutable block copied onto every document */
    public function supplierSnapshot(): array
    {
        return [
            'legal_name' => $this->get('supplier.legal_name'),
            'trading_name' => $this->get('supplier.trading_name'),
            'registered_address' => $this->get('supplier.registered_address'),
            'company_number' => $this->get('supplier.company_number'),
            'vat_number' => $this->get('supplier.vat_number'),
            'vat_registered' => $this->vatRegistered(),
            'currency' => $this->currency(),
            'website' => config('commercial_billing.invoice_issuer.website'),
            'email' => config('commercial_billing.invoice_issuer.email'),
        ];
    }

    /** @return array{0: string, 1: string} */
    private function split(string $key): array
    {
        if (! str_contains($key, '.')) {
            return [$key, $key];
        }

        [$group, $property] = explode('.', $key, 2);

        return [$group, $property];
    }
}
