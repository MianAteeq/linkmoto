<?php

namespace App\Services\Commercial;

/**
 * The single place Phase 7 feature gates are read. A gate is only considered open when the config flag is
 * on AND the approvals that gate depends on exist; anything else aborts 503 naming the missing approval so
 * an operator is told what to configure instead of getting a silently wrong financial document.
 *
 * Nothing in Phase 7 may finalize a document, issue a refund or make a live Stripe call while its gate is
 * closed, and live execution additionally requires mode === 'live' plus the pre-existing enabled flag.
 */
class Phase7Gates
{
    /** Each gate, the env flag that opens it and the FinancialSettings keys that must be approved first. */
    private const GATES = [
        'invoice_ledger' => ['COMMERCIAL_P7_LEDGER', ['supplier.legal_name', 'supplier.currency', 'numbering.invoice']],
        'tax_enabled' => ['COMMERCIAL_P7_TAX_ENABLED', ['tax_policy.pricing_mode', 'tax_policy.tax_configuration_approved']],
        'mid_period_prorate' => ['COMMERCIAL_P7_PRORATE', ['tax_policy.pricing_mode']],
        'settlement_ledger' => ['COMMERCIAL_P7_SETTLEMENTS', ['supplier.currency']],
        'documents' => ['COMMERCIAL_P7_DOCUMENTS', ['numbering.invoice', 'numbering.credit_note', 'numbering.debit_note', 'numbering.receipt']],
        'auto_collect' => ['COMMERCIAL_P7_AUTO_COLLECT', ['supplier.legal_name']],
    ];

    public function __construct(private readonly FinancialSettings $settings)
    {
    }

    public static function all(): array
    {
        return array_keys(self::GATES);
    }

    /** Raw config state, without consulting approvals. Used by reports and the audit command. */
    public function configured(string $gate): bool
    {
        return (bool) config('commercial_billing.phase7.' . $gate, false);
    }

    /** True when the gate is on and every approval it depends on has been provided. */
    public function open(string $gate): bool
    {
        return $this->configured($gate) && $this->missing($gate) === [];
    }

    /** @return array<int, string> the approvals still outstanding for this gate */
    public function missing(string $gate): array
    {
        if (! array_key_exists($gate, self::GATES)) {
            return ['unknown Phase 7 gate: ' . $gate];
        }

        $missing = [];
        foreach (self::GATES[$gate][1] as $key) {
            $value = $this->settings->get($key);
            if ($value === null || $value === '' || $value === false) {
                $missing[] = $key;
            }
        }

        return $missing;
    }

    /**
     * Everything still outstanding before a refused action can run, ready to be printed.
     *
     * A gate closes two ways and the two fixes live in different places: an env flag somebody has to flip, and a
     * setting approval somebody has to record in Admin > Finance. `missing()` answers only the second, so a refusal
     * built from it alone reads as "Missing approval: ." when the flag is what is actually off - which sends an
     * operator to the wrong screen while the real answer is one line of .env.
     *
     * @return array<int, string>
     */
    public function outstanding(string $gate): array
    {
        $missing = $this->missing($gate);

        if (! $this->configured($gate)) {
            array_unshift($missing, self::GATES[$gate][0] ?? ('COMMERCIAL_P7_' . strtoupper($gate)));
        }

        return $missing;
    }

    /**
     * Enforce the gate. $context is the document or operation being attempted so the message tells the
     * operator exactly which approval is outstanding.
     */
    public function require(string $gate, string $context = ''): void
    {
        if (! $this->configured($gate)) {
            $flag = self::GATES[$gate][0] ?? ('COMMERCIAL_P7_' . strtoupper($gate));
            abort(503, 'Phase 7 ' . $gate . ' is disabled' . ($context ? " for {$context}" : '')
                . '. Enable ' . $flag . ' only after the required approval is recorded in Admin > Finance > Billing & Tax Settings.');
        }

        $missing = $this->missing($gate);
        if ($missing) {
            abort(503, 'Phase 7 ' . $gate . ' cannot run' . ($context ? " for {$context}" : '')
                . '. Missing approval: ' . implode(', ', $missing) . '.');
        }
    }

    /** Guard for anything that must not happen outside live mode. */
    public function requireLive(string $context): void
    {
        if (config('commercial_billing.mode') !== 'live' || ! config('commercial_billing.enabled')) {
            abort(503, "Live financial execution of {$context} is blocked: it requires STRIPE_MODE=live and COMMERCIAL_BILLING_ENABLED=true.");
        }
    }
}
