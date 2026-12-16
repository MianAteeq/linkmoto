<?php

namespace Modules\Admin\Http\Controllers\Admin\Finance;

use App\Models\Commercial\TaxRate;
use App\Services\Commercial\DocumentNumberService;
use App\Services\Commercial\FinancialSettings;
use App\Services\Commercial\Phase7Gates;
use App\Services\Commercial\TaxCalculationService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * The financial configuration surface: who the supplier is, how documents are numbered, which tax policy applies,
 * and which VAT rates exist.
 *
 * Two properties make this page different from an ordinary settings form. Every value here is an *approval*: a gate
 * stays closed until the setting it depends on has been filled in, so the page shows the gates next to the fields
 * that open them rather than leaving someone to discover the dependency in a 503. And nothing is destructive: a
 * saved group keeps its previous values (the service merges and stamps who changed what), a tax rate is never
 * edited in place, and retiring a rate closes its window instead of deleting the row that a finalized invoice still
 * points at.
 *
 * The plan's permission list carries one configuration permission (`VAT Configuration`), so it gates this whole
 * page including supplier identity. Splitting identity from tax policy would need a new permission, not a new
 * check, and that is a decision rather than an implementation detail.
 */
class FinanceSettingsController extends FinanceController
{
    /** Which fields each group accepts. Anything else is refused rather than silently stored. */
    private const FIELDS = [
        'supplier' => ['legal_name', 'trading_name', 'registered_address', 'company_number', 'vat_number', 'currency'],
        'numbering' => ['invoice', 'credit_note', 'debit_note', 'receipt', 'statement'],
        'tax_policy' => ['pricing_mode', 'hub_booking_fee_vat_bps', 'tax_configuration_approved'],
        'stripe_integration' => ['tax_mode'],
    ];

    /** The only tokens DocumentNumberService renders; a pattern with anything else would print literally. */
    private const PATTERN_TOKENS = ['{Y}', '{YY}', '{M}', '{D}', '{SEQ}', '{SEQ:1}', '{SEQ:2}', '{SEQ:3}', '{SEQ:4}', '{SEQ:5}', '{SEQ:6}', '{SEQ:7}', '{SEQ:8}'];

    public function index(FinancialSettings $settings, Phase7Gates $gates, DocumentNumberService $numbers)
    {
        $this->authorizeFinance('VAT Configuration');

        $stored = [];
        $resolved = $settings->resolved();

        foreach (FinancialSettings::GROUPS as $group) {
            $stored[$group] = $settings->group($group);
        }

        return view('admin::admin.finance.settings', [
            'title' => 'Financial settings',
            'groups' => FinancialSettings::GROUPS,
            'fields' => self::FIELDS,
            'stored' => $stored,
            'resolved' => $resolved,
            'approved' => $this->approvalState(),
            'gates' => $this->gateState($gates),
            'unlocks' => $this->unlocks($gates),
            'previews' => $this->previews($numbers),
            'pricingModes' => TaxCalculationService::PRICING_MODES,
            'taxModes' => ['manual', 'stripe_tax', 'none'],
            'rates' => $this->rateCards(),
            'classifications' => TaxCalculationService::CLASSIFICATIONS,
            // GB is the only jurisdiction with an approved treatment; whether Northern Ireland rates separately is an
            // outstanding decision, so the suggested list is one entry rather than a choice that pretends it is made.
            'jurisdictions' => ['GB'],
            'snapshot' => $settings->supplierSnapshot(),
            // GBP only, per the outstanding currency decision; a second currency would need rate and rounding policy.
            'currencies' => ['GBP'],
            'tokens' => self::PATTERN_TOKENS,
        ]);
    }

    /**
     * Save one group. Values are merged by the service, which also records who wrote them - so an unanswered
     * checkbox cannot wipe a stored value, and the only way to change something is to say it explicitly.
     */
    public function save(Request $request, string $group, FinancialSettings $settings)
    {
        $this->authorizeFinance('VAT Configuration');

        abort_unless(in_array($group, FinancialSettings::GROUPS, true), 404);

        try {
            $values = $this->validated($request, $group);

            if ($values === []) {
                return back()->withInput()->with('error', "Nothing in the \"{$group}\" group was filled in, so nothing was saved.");
            }

            $settings->put($group, $values, (int) (auth('admin')->user()->id ?? 0), (string) $request->input('note', ''));
        } catch (\Illuminate\Validation\ValidationException $exception) {
            // A failed field rule belongs in the form, not in a flash banner beside it.
            throw $exception;
        } catch (Throwable $exception) {
            return back()->withInput()->with('error', $exception->getMessage());
        }

        return redirect()->route('admin.finance.settings')
            ->with('success', 'Saved the "' . str_replace('_', ' ', $group) . '" settings. Gates that depend on them update immediately.');
    }

    /**
     * Record that a group has been reviewed and approved. This is what the gates look for, and it is separate from
     * saving because typing a value and signing it off are different acts.
     */
    public function approve(string $group, FinancialSettings $settings)
    {
        $this->authorizeFinance('VAT Configuration');

        abort_unless(in_array($group, FinancialSettings::GROUPS, true), 404);

        if ($settings->group($group) === []) {
            return back()->with('error', "The \"{$group}\" group has no values to approve yet.");
        }

        try {
            $settings->approve($group, (int) (auth('admin')->user()->id ?? 0));
        } catch (Throwable $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return redirect()->route('admin.finance.settings')
            ->with('success', 'Marked the "' . str_replace('_', ' ', $group) . '" settings as approved.');
    }

    /**
     * Draft a new VAT rate. It starts inactive on purpose: an approved-but-not-yet-effective rate is a decision that
     * has been recorded, and activating it is a second, deliberate act.
     */
    public function storeRate(Request $request)
    {
        $this->authorizeFinance('VAT Configuration');
        abort_unless($this->ready('commercial_tax_rates'), 503, 'The tax rate table has not been migrated yet.');

        $data = $this->validateRate($request);

        try {
            TaxRate::create([
                'name' => $data['name'],
                'jurisdiction' => strtoupper($data['jurisdiction']),
                'classification' => $data['classification'],
                'rate_bps' => (int) $data['rate_bps'],
                'inclusive' => (bool) ($data['inclusive'] ?? false),
                'effective_from' => $data['effective_from'],
                'effective_until' => $data['effective_until'] ?: null,
                'status' => 'draft',
                'policy_version' => $data['policy_version'] ?: null,
                'note' => $data['note'] ?: null,
            ]);
        } catch (Throwable $exception) {
            return back()->withInput()->with('error', 'The rate could not be drafted: ' . $exception->getMessage());
        }

        return redirect()->route('admin.finance.settings')
            ->with('success', 'Drafted ' . $data['name'] . ' at ' . $this->rate((int) $data['rate_bps']) . '. It affects nothing until it is activated.');
    }

    /**
     * Make a drafted or scheduled rate the one the calculator will find. Overlapping rates for the same
     * classification are warned about rather than refused, because `TaxCalculationService::effectiveRate()` already
     * resolves a tie by taking the newest window - refusing here would block a legitimate succession, while staying
     * silent would let two rates quietly disagree.
     */
    public function activateRate(int $rate)
    {
        $this->authorizeFinance('VAT Configuration');
        abort_unless($this->ready('commercial_tax_rates'), 503, 'The tax rate table has not been migrated yet.');

        $model = TaxRate::query()->findOrFail($rate);

        if ($model->status === 'retired') {
            return back()->with('error', 'Rate ' . $model->id . ' is retired. Retiring is permanent; draft a replacement instead, so the documents priced under it keep their rate.');
        }

        $model->status = 'active';
        $model->approved_by = (int) (auth('admin')->user()->id ?? 0);
        $model->approved_at = now();
        $model->save();

        $overlap = TaxRate::query()
            ->where('id', '!=', $model->id)
            ->where('classification', $model->classification)
            ->where('jurisdiction', $model->jurisdiction)
            ->where('status', 'active')
            ->whereDate('effective_from', '<=', $model->effective_from)
            ->where(fn ($q) => $q->whereNull('effective_until')->orWhereDate('effective_until', '>=', $model->effective_from))
            ->count();

        return redirect()->route('admin.finance.settings')->with(
            $overlap > 0 ? 'error' : 'success',
            $overlap > 0
                ? 'Rate ' . $model->id . ' is active, but ' . $overlap . ' other active rate(s) for ' . $model->classification . ' cover ' . $this->date($model->effective_from) . '. The calculator takes the newest window, but a filing should not depend on that - close the older rate\'s window.'
                : 'Activated rate ' . $model->id . ' (' . $this->rate((int) $model->rate_bps) . ' from ' . $this->date($model->effective_from) . ').'
        );
    }

    /**
     * Close a rate's window. The row stays: an invoice line stores the rate it was priced at, and the rate row is
     * what makes that figure addressable later.
     */
    public function retireRate(Request $request, int $rate)
    {
        $this->authorizeFinance('VAT Configuration');
        abort_unless($this->ready('commercial_tax_rates'), 503, 'The tax rate table has not been migrated yet.');

        $data = $request->validate([
            'effective_until' => ['required', 'date_format:Y-m-d'],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);

        $model = TaxRate::query()->findOrFail($rate);

        if (CarbonImmutable::parse($data['effective_until'])->lt($model->effective_from)) {
            return back()->with('error', 'A rate cannot stop being effective before it started.');
        }

        $model->effective_until = $data['effective_until'];
        $model->status = 'retired';
        $model->save();

        return back()->with('success', 'Rate ' . $model->id . ' now ends ' . $this->date($model->effective_until) . '. Documents already priced under it are unchanged.');
    }

    /**
     * @return array<string, mixed> only the whitelisted fields for this group, cleaned
     */
    private function validated(Request $request, string $group): array
    {
        $allowed = self::FIELDS[$group] ?? [];

        if ($group === 'supplier') {
            $data = $request->validate([
                'legal_name' => ['nullable', 'string', 'max:160'],
                'trading_name' => ['nullable', 'string', 'max:160'],
                'registered_address' => ['nullable', 'string', 'max:600'],
                'company_number' => ['nullable', 'string', 'max:40'],
                'vat_number' => ['nullable', 'string', 'max:40'],
                'currency' => ['nullable', 'string', 'size:3'],
            ]);
        } elseif ($group === 'numbering') {
            $data = $request->validate([
                'invoice' => ['nullable', 'string', 'max:40'],
                'credit_note' => ['nullable', 'string', 'max:40'],
                'debit_note' => ['nullable', 'string', 'max:40'],
                'receipt' => ['nullable', 'string', 'max:40'],
                'statement' => ['nullable', 'string', 'max:40'],
            ]);
        } elseif ($group === 'tax_policy') {
            $data = $request->validate([
                'pricing_mode' => ['nullable', 'in:' . implode(',', TaxCalculationService::PRICING_MODES)],
                'hub_booking_fee_vat_bps' => ['nullable', 'integer', 'min:0', 'max:10000'],
                'tax_configuration_approved' => ['nullable', 'in:1'],
            ]);
        } else {
            $data = $request->validate([
                'tax_mode' => ['nullable', 'in:manual,stripe_tax,none'],
            ]);
        }

        $values = [];

        foreach ($allowed as $field) {
            if (! array_key_exists($field, $data)) {
                continue;
            }

            $value = $data[$field];

            if ($field === 'currency' && is_string($value)) {
                $value = strtoupper($value);
            }

            if ($field === 'tax_configuration_approved') {
                // A checkbox that was ticked means approved; the gate treats a missing key as not approved.
                $value = $value === '1' ? true : null;
            }

            if (is_string($value)) {
                $value = trim($value);
            }

            if ($value === null || $value === '' || $value === false) {
                continue;
            }

            if ($group === 'numbering' && ! $this->looksLikePattern($value)) {
                throw new \InvalidArgumentException(
                    'The numbering pattern "' . $value . '" has no recognised token. Use combinations of ' . implode(', ', ['{Y}', '{YY}', '{M}', '{D}', '{SEQ}', '{SEQ:6}']) . ', for example INV-{Y}-{SEQ:6}.'
                );
            }

            $values[$field] = $value;
        }

        return $values;
    }

    /** A pattern must contain at least one token, or every document of that kind would share one number. */
    private function looksLikePattern($value): bool
    {
        if (! is_string($value) || preg_match('/\{[A-Z]+(?::\d+)?\}/', $value) !== 1) {
            return false;
        }

        // Reject unknown tokens loudly rather than storing a pattern that prints "{MNU}" on a legal document.
        return preg_match('/\{(?![A-Z]+(?::\d+)?\})/', $value) === 0
            && preg_match_all('/\{([A-Z]+)(?::\d+)?\}/', $value, $found) >= 1
            && array_diff($found[1], ['Y', 'YY', 'M', 'D', 'SEQ']) === [];
    }

    /**
     * @return array<string, array<int, string>> which groups carry an approval stamp, for the settings screen
     */
    private function approvalState(): array
    {
        if (! Schema::hasTable('commercial_financial_settings')) {
            return [];
        }

        $state = [];

        foreach (FinancialSettings::GROUPS as $group) {
            $row = DB::table('commercial_financial_settings')->where('key', $group)->first();
            $state[$group] = [
                'requires_approval' => (bool) ($row->requires_approval ?? false),
                'approved_at' => $this->dateTime($row->approved_at ?? null),
                'approved_by' => (int) ($row->approved_by ?? 0),
                'updated_at' => $this->dateTime($row->updated_at ?? null),
                'updated_by' => (int) ($row->updated_by ?? 0),
            ];
        }

        return $state;
    }

    /**
     * The gates and exactly what each is still waiting for, so the missing approval is a form field rather than a
     * mystery. `configured` and `open` are shown apart: a flag that is on but unapproved is a different problem from
     * a flag that is off.
     *
     * @return array<string, array<string, mixed>>
     */
    private function gateState(Phase7Gates $gates): array
    {
        $state = [];

        foreach (Phase7Gates::all() as $gate) {
            $state[$gate] = [
                'configured' => $gates->configured($gate),
                'open' => $gates->open($gate),
                'missing' => $gates->missing($gate),
            ];
        }

        return $state;
    }

    /**
     * What each numbering pattern would print next, without consuming a number.
     *
     * @return array<string, string>
     */
    private function previews(DocumentNumberService $numbers): array
    {
        if (! $this->ready('commercial_document_sequences')) {
            return [];
        }

        $previews = [];

        try {
            foreach (array_keys(self::FIELDS['numbering']) as $kind) {
                $previews[$kind] = $numbers->preview($kind);
            }
        } catch (Throwable $exception) {
            // A preview is a convenience; a broken one must never stop the settings page from loading.
            return $previews;
        }

        return $previews;
    }

    /**
     * Which gates each group is still the reason for. Read out of `Phase7Gates::missing()` rather than copied into a
     * table here, so the page can never claim a field opens something the gate service disagrees with, and so a gate
     * that has already been satisfied stops being advertised.
     *
     * @return array<string, array<int, array<string, string>>> group => list of gates waiting on a named key
     */
    private function unlocks(Phase7Gates $gates): array
    {
        $waiting = [];

        foreach (Phase7Gates::all() as $gate) {
            foreach ($gates->missing($gate) as $key) {
                $group = explode('.', (string) $key)[0];
                $waiting[$group][] = ['gate' => str_replace('_', ' ', $gate), 'key' => $key];
            }
        }

        return $waiting;
    }

    /** @return array<int, array<string, mixed>> */
    private function rateCards(): array
    {
        if (! $this->ready('commercial_tax_rates')) {
            return [];
        }

        return TaxRate::query()->orderByDesc('effective_from')->orderBy('id')->limit(100)->get()
            ->map(fn (TaxRate $rate) => [
                'id' => (int) $rate->id,
                'name' => (string) $rate->name,
                'jurisdiction' => (string) $rate->jurisdiction,
                'classification' => $this->label((string) $rate->classification),
                'rate' => $this->rate((int) $rate->rate_bps),
                'inclusive' => (bool) $rate->inclusive,
                'status' => (string) $rate->status,
                'from' => $this->date($rate->effective_from),
                'until' => $this->date($rate->effective_until),
                'stripe' => (string) ($rate->stripe_tax_rate_id ?: '—'),
                'policy' => (string) ($rate->policy_version ?: '—'),
                'approved' => $this->dateTime($rate->approved_at),
                'note' => (string) ($rate->note ?: ''),
            ])
            ->all();
    }

    /** @return array<string, mixed> the fields a rate card needs, validated against the calculator's vocabulary */
    private function validateRate(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'jurisdiction' => ['required', 'string', 'size:2'],
            'classification' => ['required', 'in:' . implode(',', TaxCalculationService::CLASSIFICATIONS)],
            'rate_bps' => ['required', 'integer', 'min:0', 'max:10000'],
            'inclusive' => ['nullable', 'boolean'],
            'effective_from' => ['required', 'date_format:Y-m-d'],
            'effective_until' => ['nullable', 'date_format:Y-m-d'],
            'policy_version' => ['nullable', 'string', 'max:40'],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);
    }
}
