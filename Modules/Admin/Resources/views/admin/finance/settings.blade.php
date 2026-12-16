@extends('admin::admin.finance.layout')

@section('finance_title', $title)

@section('finance_content')
@php
    /*
     * Every field on this page is an approval, not a preference: the gates decide whether money documents can be
     * produced at all. So the controls are shown next to what they unlock, the currently effective value is printed
     * under each input, and nothing is destructive — a saved group is merged by the service, and a rate is retired by
     * closing its window rather than deleting the row an issued invoice still points at.
     */
    $headings = [
        'supplier.legal_name' => 'Legal name',
        'supplier.trading_name' => 'Trading name',
        'supplier.registered_address' => 'Registered address',
        'supplier.company_number' => 'Company number',
        'supplier.vat_number' => 'VAT number',
        'supplier.currency' => 'Accounting currency',
        'numbering.invoice' => 'Invoice pattern',
        'numbering.credit_note' => 'Credit note pattern',
        'numbering.debit_note' => 'Debit note pattern',
        'numbering.receipt' => 'Receipt pattern',
        'numbering.statement' => 'Statement pattern',
        'tax_policy.pricing_mode' => 'Pricing mode',
        'tax_policy.hub_booking_fee_vat_bps' => 'Hub booking fee VAT (basis points)',
        'tax_policy.tax_configuration_approved' => 'Tax configuration signed off',
        'stripe_integration.tax_mode' => 'How Stripe is told about VAT',
    ];
    // Mirrors the validation limits in the controller: a field must not accept what the save step would reject.
    $limits = ['supplier.legal_name' => 160, 'supplier.trading_name' => 160, 'supplier.registered_address' => 600, 'supplier.company_number' => 40, 'supplier.vat_number' => 40, 'supplier.currency' => 3,
        'numbering.invoice' => 40, 'numbering.credit_note' => 40, 'numbering.debit_note' => 40, 'numbering.receipt' => 40, 'numbering.statement' => 40];
    $selects = ['supplier.currency' => $currencies, 'tax_policy.pricing_mode' => $pricingModes, 'stripe_integration.tax_mode' => $taxModes];
    $areas = ['supplier.registered_address'];
    $boxes = ['tax_policy.tax_configuration_approved'];
    $numbers = ['tax_policy.hub_booking_fee_vat_bps'];
    $hints = [
        'supplier.legal_name' => 'Printed as the supplier on invoices, receipts, statements and credit notes.',
        'supplier.vat_number' => 'Recording one marks the business as VAT registered.',
        'supplier.currency' => 'GBP only.',
        'tax_policy.pricing_mode' => 'Whether stored prices include VAT.',
        'tax_policy.hub_booking_fee_vat_bps' => '2000 = 20%.',
        'tax_policy.tax_configuration_approved' => 'Required sign-off before VAT calculation is active.',
        'stripe_integration.tax_mode' => 'manual keeps Motonos as the VAT authority.',
        'numbering.invoice' => 'Must contain a recognised pattern token.',
    ];
    $groupTitles = [
        'supplier' => 'Who the supplier is',
        'numbering' => 'How documents are numbered',
        'tax_policy' => 'Tax policy',
        'stripe_integration' => 'Stripe integration',
    ];
@endphp

<style>
    .fin-form-control { width: 100%; max-width: 420px; border: 1px solid #d9d9d9; border-radius: 7px; padding: 6px 10px; font-size: 13px; background: #fff; color: #111; }
    .fin-form-control:focus { outline: 2px solid #f26622; outline-offset: 1px; border-color: #111; }
</style>

{{-- Phase 7 gates hidden from client-facing settings view
<div class="fin-card">
    <div class="fin-head">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3l7 3v5c0 4-3 7.5-7 9-4-1.5-7-5-7-9V6z"/><path d="M9 12l2 2 4-4"/></svg>
        Phase 7 gates
    </div>
    <div class="fin-body" style="overflow-x: auto;">
        <table class="fin-table">
            <thead>
                <tr>
                    <th>Gate</th>
                    <th>Flag set</th>
                    <th>Open</th>
                    <th>Still waiting on</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($gates as $gate => $state)
                    <tr>
                        <td><strong>{{ str_replace('_', ' ', $gate) }}</strong></td>
                        <td>@include('admin::admin.finance.partials.state', ['state' => $state['configured'] ? 'true' : 'cancelled', 'label' => $state['configured'] ? 'flag on' : 'flag off'])</td>
                        <td>@include('admin::admin.finance.partials.state', ['state' => $state['open'] ? 'active' : 'pending', 'label' => $state['open'] ? 'open' : 'closed'])</td>
                        <td class="fin-note">
                            @if ($state['missing'] !== [])
                                {{ implode(', ', $state['missing']) }}
                            @else
                                —
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>
--}}

@foreach ($groups as $group)
    @continue(in_array($group, ['numbering', 'stripe_integration'], true))
    @php
        // `??` rather than a chained fallback so a stored false (an unticked approval) still reads as false.
        $values = $stored[$group] ?? [];
    @endphp
    <div class="fin-card">
        <div class="fin-head">
            {{ $groupTitles[$group] ?? ucfirst(str_replace('_', ' ', $group)) }}
            <span style="margin-left: auto;" class="fin-actions">
                @if (($approved[$group]['requires_approval'] ?? false) && $approved[$group]['approved_at'] !== '—')
                    <span class="fin-pill fin-pill-green">approved {{ $approved[$group]['approved_at'] }}</span>
                @else
                    <span class="fin-pill fin-pill-amber">not signed off</span>
                @endif
            </span>
        </div>
        <div class="fin-body">
            <form method="POST" action="{{ route('admin.finance.settings.save', $group) }}">
                @csrf
                <table class="fin-table">
                    @foreach ($fields[$group] as $field)
                        @php
                            $key = $group . '.' . $field;
                            $defaults = [
                                'supplier.legal_name' => 'Archizapp Ltd trading as Motonos',
                                'supplier.trading_name' => 'Motonos',
                                'tax_policy.hub_booking_fee_vat_bps' => 2000,
                            ];
                            $storedVal = $values[$field] ?? null;
                            $current = ($storedVal !== null && $storedVal !== '') ? $storedVal : ($resolved[$key] ?? ($defaults[$key] ?? ''));
                            $id = $group . '-' . $field;
                        @endphp
                        <tr>
                            <th style="width: 26%;">
                                <label for="{{ $id }}">{{ $headings[$key] ?? str_replace('_', ' ', $field) }}</label>
                            </th>
                            <td>
                                @if (isset($selects[$key]))
                                    <select id="{{ $id }}" name="{{ $field }}" class="fin-form-control">
                                        <option value="">Leave unchanged</option>
                                        @foreach ($selects[$key] as $option)
                                            <option value="{{ $option }}" @selected(is_string($current) && strcasecmp($current, (string) $option) === 0)>{{ $option }}</option>
                                        @endforeach
                                    </select>
                                @elseif (in_array($key, $boxes, true))
                                    <label for="{{ $id }}" class="fin-note" style="font-weight: 400;">
                                        <input type="checkbox" id="{{ $id }}" name="{{ $field }}" value="1" @checked((bool) $current)>
                                        Recorded as approved
                                    </label>
                                @elseif (in_array($key, $areas, true))
                                    <textarea id="{{ $id }}" name="{{ $field }}" class="fin-form-control" rows="3" maxlength="{{ $limits[$key] ?? 600 }}" placeholder="Leave unchanged">{{ $current === '' ? '' : (string) $current }}</textarea>
                                @elseif (in_array($key, $numbers, true))
                                    <input type="number" id="{{ $id }}" name="{{ $field }}" class="fin-form-control" min="0" max="10000" step="1"
                                           value="{{ $current === '' ? '' : (int) $current }}" placeholder="Leave unchanged">
                                @else
                                    <input type="text" id="{{ $id }}" name="{{ $field }}" class="fin-form-control" maxlength="{{ $limits[$key] ?? 160 }}"
                                           value="{{ $current === '' ? '' : (string) $current }}" placeholder="Leave unchanged">
                                @endif
                                <div class="fin-note" style="margin-top: 4px;">
                                    Current:
                                    <strong>{{ is_bool($resolved[$key] ?? null) ? ($resolved[$key] ? 'Yes' : 'No') : (string) ($resolved[$key] ?? 'Not set') }}</strong>
                                    @if (isset($hints[$key]))
                                        · {{ $hints[$key] }}
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @endforeach
                    @if ($group === 'numbering')
                        <tr>
                            <th>Next number preview</th>
                            <td class="fin-note">
                                @if ($previews === [])
                                    Preview unavailable.
                                @else
                                    @foreach ($previews as $kind => $preview)
                                        <div>{{ ucfirst(str_replace('_', ' ', $kind)) }} → <strong>{{ $preview }}</strong></div>
                                    @endforeach
                                @endif
                            </td>
                        </tr>
                    @endif
                </table>
                <div class="fin-actions" style="margin-top: 10px;">
                    <button type="submit" class="fin-btn fin-btn-solid">Save {{ str_replace('_', ' ', $group) }}</button>
                </div>
                @if ($group === 'numbering' || ($approved[$group]['updated_at'] ?? '—') !== '—')
                    <p class="fin-note" style="margin: 8px 0 0;">
                        @if ($group === 'numbering')
                            Accepted tokens: {{ implode(', ', $tokens) }}.
                        @endif
                        @if (($approved[$group]['updated_at'] ?? '—') !== '—')
                            Last updated {{ $approved[$group]['updated_at'] }} (Admin #{{ $approved[$group]['updated_by'] }}).
                        @endif
                    </p>
                @endif
            </form>

            <form method="POST" action="{{ route('admin.finance.settings.approve', $group) }}" style="margin-top: 10px;"
                  onsubmit="return confirm('Mark the {{ str_replace('_', ' ', $group) }} settings as reviewed and approved?');">
                @csrf
                <div class="fin-actions">
                    <button type="submit" class="fin-btn">Sign off as approved</button>
                    @if (($approved[$group]['approved_at'] ?? '—') !== '—')
                        <span class="fin-note">Approved {{ $approved[$group]['approved_at'] }} (Admin #{{ $approved[$group]['approved_by'] }})</span>
                    @endif
                </div>
            </form>
        </div>
    </div>
@endforeach

<div class="fin-card">
    <div class="fin-head">
        VAT rate cards
        <span class="fin-note" style="font-weight: 400; margin-left: auto;">{{ count($rates) }} rate(s) on file</span>
    </div>
    <div class="fin-body">
        <form method="POST" action="{{ route('admin.finance.tax-rates.store') }}" class="fin-filter">
            @csrf
            <div>
                <label for="rate-name">Name</label>
                <input type="text" id="rate-name" name="name" maxlength="80" required placeholder="UK standard 20%">
            </div>
            <div>
                <label for="rate-jurisdiction">Jurisdiction</label>
                <select id="rate-jurisdiction" name="jurisdiction" required>
                    @foreach ($jurisdictions as $code)
                        <option value="{{ $code }}">{{ $code }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="rate-classification">Treatment</label>
                <select id="rate-classification" name="classification" required>
                    @foreach ($classifications as $classification)
                        <option value="{{ $classification }}">{{ $classification }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="rate-bps">Rate (basis points)</label>
                <input type="number" id="rate-bps" name="rate_bps" min="0" max="10000" step="1" required placeholder="2000">
            </div>
            <div>
                <label for="rate-from">Effective from</label>
                <input type="date" id="rate-from" name="effective_from" required>
            </div>
            <div>
                <label for="rate-until">Effective until</label>
                <input type="date" id="rate-until" name="effective_until">
            </div>
            <div>
                <label for="rate-policy">Policy version</label>
                <input type="text" id="rate-policy" name="policy_version" maxlength="40" placeholder="optional">
            </div>
            <div>
                <label for="rate-note">Why this rate exists</label>
                <input type="text" id="rate-note" name="note" maxlength="2000" placeholder="a citation is worth recording">
            </div>
            <div>
                <label for="rate-inclusive">Basis</label>
                <label for="rate-inclusive" class="fin-note" style="font-weight: 400;">
                    <input type="checkbox" id="rate-inclusive" name="inclusive" value="1"> VAT is already in the listed price
                </label>
            </div>
            <div class="fin-actions">
                <button type="submit" class="fin-btn fin-btn-solid">Draft rate</button>
            </div>
        </form>

        <div style="overflow-x: auto; margin-top: 12px;">
            <table class="fin-table">
                <thead>
                    <tr>
                        <th>Rate</th>
                        <th>Treatment</th>
                        <th>Jurisdiction</th>
                        <th>Status</th>
                        <th>Window</th>
                        <th>Stripe / policy</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($rates as $rate)
                        <tr>
                            <td>
                                <strong>{{ $rate['name'] }}</strong>
                                <div class="fin-note">#{{ $rate['id'] }} · {{ $rate['rate'] }} ·
                                    {{ $rate['inclusive'] ? 'inclusive' : 'additive' }}</div>
                                @if ($rate['note'] !== '')
                                    <div class="fin-note">{{ $rate['note'] }}</div>
                                @endif
                            </td>
                            <td>{{ $rate['classification'] }}</td>
                            <td class="fin-note">{{ $rate['jurisdiction'] }}</td>
                            <td>
                                @include('admin::admin.finance.partials.state', ['state' => $rate['status']])
                                <div class="fin-note">{{ $rate['approved'] !== '—' ? 'activated ' . $rate['approved'] : 'never activated' }}</div>
                            </td>
                            <td class="fin-note">{{ $rate['from'] }} → {{ $rate['until'] }}</td>
                            <td class="fin-note">{{ $rate['stripe'] }}<div>{{ $rate['policy'] }}</div></td>
                            <td>
                                <div class="fin-actions">
                                    @if ($rate['status'] !== 'active')
                                        <form method="POST" action="{{ route('admin.finance.tax-rates.activate', $rate['id']) }}"
                                              onsubmit="return confirm('Activate {{ $rate['name'] }}? New pricing will use it from {{ $rate['from'] }}.');">
                                            @csrf
                                            <button type="submit" class="fin-btn fin-btn-solid">Activate</button>
                                        </form>
                                    @endif
                                    @if ($rate['status'] !== 'retired')
                                        <form method="POST" action="{{ route('admin.finance.tax-rates.retire', $rate['id']) }}" class="fin-actions" style="gap: 4px;">
                                            @csrf
                                            <input type="date" name="effective_until" required style="border: 1px solid #d9d9d9; border-radius: 7px; padding: 4px 8px; font-size: 12px;">
                                            <button type="submit" class="fin-btn">Retire from</button>
                                        </form>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="fin-note">No tax rates configured yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>

{{-- Supplier snapshot hidden from client-facing settings view
<div class="fin-card">
    <div class="fin-head">Supplier snapshot on documents</div>
    <div class="fin-body">
        <table class="fin-table">
            @foreach ($snapshot as $label => $value)
                <tr>
                    <th style="width: 26%;">{{ ucfirst(str_replace('_', ' ', (string) $label)) }}</th>
                    <td class="fin-note">
                        {{ is_bool($value) ? ($value ? 'Yes' : 'No') : (string) ($value === null || $value === '' ? '—' : $value) }}
                    </td>
                </tr>
            @endforeach
        </table>
    </div>
</div>
--}}
@endsection
