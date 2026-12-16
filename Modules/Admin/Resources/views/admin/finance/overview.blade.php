@extends('admin::admin.finance.layout')

@section('finance_title', $title)

@section('finance_content')
@php
    /*
     * Nothing here is computed. Every figure was derived in FinanceOverviewController from stored rows, and this
     * page only decides the order an operator reads them in: what is owed, what is waiting for a decision, what the
     * two systems disagree about, and which gates are actually open today.
     */
    $can = fn (string $name) => auth()->user() && auth()->user()->can($name);
    $openFindings = ($findingCounts['open'] ?? 0) + ($findingCounts['reviewing'] ?? 0);
    $pendingApprovals = array_sum(array_column($queue, 'pending'));
    $hasMissingGateApprovals = collect($gates)->contains(fn ($g) => !$g['open'] && $g['missing'] !== []);
    $cards = [
        [
            'label' => 'Outstanding',
            'value' => $money['outstanding'],
            'note' => 'Open invoices, unpaid balance',
            'href' => $can('Commercial Invoices') ? route('admin.finance.invoices.index', ['status' => 'open']) : null,
            'tone' => '',
        ],
        [
            'label' => 'Overdue',
            'value' => $money['overdue'],
            'note' => $money['overdue_count'] . ' document(s) past due',
            'href' => $can('Commercial Invoices') ? route('admin.finance.invoices.index', ['payment_state' => 'overdue']) : null,
            'tone' => $money['overdue_count'] > 0 ? 'fin-stat-alert' : '',
        ],
        [
            'label' => 'Draft value',
            'value' => $money['draft'],
            'note' => 'Not yet finalized, not yet owed',
            'href' => $can('Commercial Invoices') ? route('admin.finance.invoices.index', ['status' => 'draft']) : null,
            'tone' => '',
        ],
        [
            'label' => 'Collected',
            'value' => $money['collected'],
            'note' => 'Confirmed payments in ' . $money['period'],
            'href' => $can('Payments') ? route('admin.finance.payments.index') : null,
            'tone' => '',
        ],
        [
            'label' => 'Refunded',
            'value' => $money['refunded'],
            'note' => 'Refunds marked succeeded in ' . $money['period'],
            'href' => $can('Refunds') ? route('admin.finance.refunds.index') : null,
            'tone' => '',
        ],
        [
            'label' => 'VAT control account',
            'value' => $money['vat'],
            'note' => $money['tax_open'] ? 'Tax gate open, postings counted.' : 'Tax gate closed — shown for completeness, not as a liability.',
            'href' => $can('VAT Configuration') ? route('admin.finance.vat-reports') : null,
            'tone' => '',
        ],
        [
            'label' => 'Findings open',
            'value' => number_format($openFindings),
            'note' => number_format(array_sum($findingCounts)) . ' recorded in total',
            'href' => $can('Reconciliation') ? route('admin.finance.reconciliation') : null,
            'tone' => $openFindings > 0 ? 'fin-stat-warn' : '',
        ],
        [
            'label' => 'Waiting for approval',
            'value' => number_format($pendingApprovals),
            'note' => 'Credit notes, debit notes and refunds',
            'href' => ($can('Adjustment Request') || $can('Adjustment Approve')) ? route('admin.finance.adjustments') : null,
            'tone' => $pendingApprovals > 0 ? 'fin-stat-warn' : '',
        ],
    ];
@endphp

<div class="fin-stats">
    @foreach ($cards as $card)
        @if ($card['href'])
            <a class="fin-stat {{ $card['tone'] }}" href="{{ $card['href'] }}">
                <small>{{ $card['label'] }}</small>
                <strong>{{ $card['value'] }}</strong>
                <span class="fin-note">{{ $card['note'] }}</span>
            </a>
        @else
            <div class="fin-stat {{ $card['tone'] }}">
                <small>{{ $card['label'] }}</small>
                <strong>{{ $card['value'] }}</strong>
                <span class="fin-note">{{ $card['note'] }}</span>
            </div>
        @endif
    @endforeach
</div>

@if (!$money['tax_open'])
    <div class="alert alert-warning" role="status">
        The tax gate is closed, so the VAT figure above is the balance of a control account that nothing has been
        posted to by design. No VAT is charged, recorded or reported until an approved rate configuration opens it.
    </div>
@endif

{{-- Phase 7 gates section hidden from overview; available under Billing and tax settings.
<div class="fin-card">
    <div class="fin-head">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3v18"/><path d="M5 7h14"/><path d="M7 7l-3 6h6zM17 7l-3 6h6"/></svg>
        Phase 7 gates
        @if ($hasMissingGateApprovals && $can('VAT Configuration'))
            <a class="fin-btn" style="margin-left: auto;" href="{{ route('admin.finance.settings') }}">Configure settings</a>
        @endif
    </div>
    <div class="fin-body" style="overflow-x: auto;">
        <table class="fin-table">
            <thead>
                <tr>
                    <th>Gate</th>
                    <th>Flag</th>
                    <th>Effective</th>
                    <th>Still required</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($gates as $gate)
                    <tr>
                        <td><strong>{{ ucwords(str_replace('_', ' ', $gate['gate'])) }}</strong></td>
                        <td>
                            @include('admin::admin.finance.partials.state', ['state' => $gate['configured'] ? 'configured' : 'off', 'label' => $gate['configured'] ? 'flag on' : 'flag off'])
                        </td>
                        <td>
                            @include('admin::admin.finance.partials.state', ['state' => $gate['open'] ? 'active' : 'pending', 'label' => $gate['open'] ? 'open' : 'closed'])
                        </td>
                        <td class="fin-note">
                            {{ $gate['missing'] === [] ? '—' : implode(', ', $gate['missing']) }}
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="fin-note">No Phase 7 gates are registered.</td></tr>
                @endforelse
            </tbody>
        </table>
        <p class="fin-note" style="margin: 10px 0 0;">
            A flag being on is not the same as a gate being open: a gate also needs the settings its action depends
            on. That is why the last column names the missing approval instead of leaving it to surface as an error.
        </p>
    </div>
</div>
--}}

<div class="fin-card">
    <div class="fin-head">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg>
        Approval queue
        @if ($can('Adjustment Request') || $can('Adjustment Approve'))
            <a class="fin-btn" style="margin-left: auto;" href="{{ route('admin.finance.adjustments') }}">Open queue</a>
        @endif
    </div>
    <div class="fin-body" style="overflow-x: auto;">
        @php
            $stageGroups = [
                'pending_approval' => ['pending_approval'],
                'in_progress' => ['draft', 'approved', 'processing', 'collecting'],
                'completed' => ['applied', 'issued', 'collected', 'succeeded'],
                'attention' => ['failed', 'rejected', 'cancelled', 'void'],
            ];
            $sumStages = fn (array $stages, array $keys) => array_sum(array_map(fn ($k) => (int) ($stages[$k] ?? 0), $keys));
        @endphp
        <table class="fin-table">
            <thead>
                <tr>
                    <th>Document</th>
                    <th class="fin-num">Pending approval</th>
                    <th class="fin-num">In progress</th>
                    <th class="fin-num">Completed</th>
                    <th class="fin-num">Failed / Closed</th>
                    <th>Breakdown</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($queue as $row)
                    @php
                        $stages = $row['stages'] ?? [];
                        $pendingCount = $sumStages($stages, $stageGroups['pending_approval']);
                        $inProgressCount = $sumStages($stages, $stageGroups['in_progress']);
                        $completedCount = $sumStages($stages, $stageGroups['completed']);
                        $attentionCount = $sumStages($stages, $stageGroups['attention']);
                        $nonZero = collect($stages)->filter(fn ($count) => $count > 0)
                            ->map(fn ($count, $stage) => str_replace('_', ' ', $stage) . ': ' . number_format($count))
                            ->values()->all();
                    @endphp
                    <tr>
                        <td><strong>{{ str_replace('_', ' ', ucfirst($row['type'])) }}</strong></td>
                        <td class="fin-num">
                            @if ($pendingCount > 0)
                                @include('admin::admin.finance.partials.state', ['state' => 'pending_approval', 'label' => number_format($pendingCount)])
                            @else
                                —
                            @endif
                        </td>
                        <td class="fin-num">{{ $inProgressCount > 0 ? number_format($inProgressCount) : '—' }}</td>
                        <td class="fin-num">{{ $completedCount > 0 ? number_format($completedCount) : '—' }}</td>
                        <td class="fin-num">{{ $attentionCount > 0 ? number_format($attentionCount) : '—' }}</td>
                        <td class="fin-note">{{ $nonZero !== [] ? implode(' · ', $nonZero) : 'None yet' }}</td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="fin-note">No adjustment documents exist yet.</td></tr>
                @endforelse
            </tbody>
        </table>
        <p class="fin-note" style="margin: 10px 0 0;">
            Counts cover every stage a document type can reach. Creation and approval are separate permissions, so a
            queue entry is a request rather than a decision until someone else signs it off.
        </p>
    </div>
</div>

<div class="fin-card">
    <div class="fin-head">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6"/></svg>
        Most recent documents
        @if ($can('Commercial Invoices'))
            <a class="fin-btn" style="margin-left: auto;" href="{{ route('admin.finance.invoices.index') }}">Invoice register</a>
        @endif
    </div>
    <div class="fin-body" style="overflow-x: auto;">
        <table class="fin-table">
            <thead>
                <tr>
                    <th>Number</th>
                    <th>Business</th>
                    <th>Document</th>
                    <th>Payment</th>
                    <th class="fin-num">Total</th>
                    <th class="fin-num">Outstanding</th>
                    <th>Issued</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($recent as $row)
                    <tr>
                        <td>
                            @if ($can('Commercial Invoices'))
                                <a href="{{ route('admin.finance.invoices.show', $row['id']) }}">{{ $row['number'] }}</a>
                            @else
                                {{ $row['number'] }}
                            @endif
                        </td>
                        <td>{{ $row['business_name'] }}</td>
                        <td>@include('admin::admin.finance.partials.state', ['state' => $row['status']])</td>
                        <td>@include('admin::admin.finance.partials.state', ['state' => $row['payment_state']])</td>
                        <td class="fin-num fin-money">{{ $row['total'] }}</td>
                        <td class="fin-num">{{ $row['due'] }}</td>
                        <td>{{ $row['issued'] }}</td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="fin-note">No invoices have been generated yet.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>

<div class="fin-card">
    <div class="fin-head">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3v18"/><path d="M5 7h14"/><path d="M7 7l-3 6h6zM17 7l-3 6h6"/></svg>
        Open reconciliation findings
        @if ($can('Reconciliation'))
            <a class="fin-btn" style="margin-left: auto;" href="{{ route('admin.finance.reconciliation') }}">Reconciliation</a>
        @endif
    </div>
    <div class="fin-body" style="overflow-x: auto;">
        <table class="fin-table">
            <thead>
                <tr>
                    <th>Type</th>
                    <th>Severity</th>
                    <th>Status</th>
                    <th>Document</th>
                    <th>What differs</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($findings as $finding)
                    <tr>
                        <td><strong>{{ str_replace('_', ' ', (string) $finding->type) }}</strong></td>
                        <td>@include('admin::admin.finance.partials.state', ['state' => (string) $finding->severity])</td>
                        <td>@include('admin::admin.finance.partials.state', ['state' => (string) $finding->status])</td>
                        <td>{{ str_replace('_', ' ', (string) $finding->document_type) }} #{{ (int) $finding->document_id }}</td>
                        <td class="fin-note">{{ (string) ($finding->detail ?: '—') }}</td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="fin-note">No unresolved findings. A sweep has to run before agreement can be claimed.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
@endsection
