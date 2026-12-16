@extends('admin::admin.finance.layout')

@section('finance_title', $title)

@section('finance_content')
@php
    /*
     * A sweep describes a disagreement; a person closes it. So this page quotes both sides exactly as recorded and
     * offers only the three closures the service accepts, each of which needs a note. Nothing here edits a document
     * to match Stripe, because Stripe is not automatically the side that is right.
     */
    $severityWords = ['critical' => 'money or tax is wrong', 'warning' => 'figures differ but nothing is owed yet', 'notice' => 'worth knowing, not a defect'];
    $closures = [
        'review' => ['Take over', 'Keeps the finding live and names you as the owner.'],
        'dismiss' => ['Dismiss', 'Closes it as understood. The disagreement stays recorded and the note says why it was dropped.'],
        'correct' => ['Mark corrected', 'Closes it only if the comparison no longer reproduces. The service re-reads Stripe before it accepts this.'],
    ];
    $filterQuery = array_filter([
        'status' => (string) $filters['status'],
        'type' => (string) $filters['type'],
        'severity' => (string) $filters['severity'],
        'business_id' => (string) $filters['business_id'],
        'limit' => (string) $filters['limit'],
    ], fn ($value) => $value !== '' && $value !== '100');
@endphp

@if (! $ledger)
    <div class="alert alert-warning" role="alert">
        The ledger gate is closed, so a sweep cannot record findings and no finding can be marked corrected.
        @if ($missing !== [])
            Missing approval: {{ implode(', ', $missing) }}.
        @endif
        Findings already on file are still listed below, and review and dismiss remain available — closing something
        as understood does not need a fresh comparison.
    </div>
@endif

@if (! $live)
    <div class="alert alert-warning" role="alert">
        No Stripe key is configured in this environment, so the two sides cannot be compared. Sweeping would fail and
        "Mark corrected" would be refused; the findings below are whatever an earlier environment recorded.
    </div>
@endif

<div class="fin-stats" style="grid-template-columns: repeat(5, 1fr);">
    @foreach ($statuses as $stage)
        <div class="fin-stat">
            <small>{{ str_replace('_', ' ', $stage) }}</small>
            <strong>{{ number_format($counts[$stage] ?? 0) }}</strong>
            <span class="fin-note">
                @include('admin::admin.finance.partials.state', ['state' => $stage])
            </span>
        </div>
    @endforeach
    <div class="fin-stat">
        <small>All findings</small>
        <strong>{{ number_format($total) }}</strong>
        <span class="fin-note">Every comparison that has ever disagreed</span>
    </div>
</div>

<div class="fin-card">
    <div class="fin-head">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3.5 12a8.5 8.5 0 1 0 2.8-6.3"/><path d="M3 4.5V9h4.5"/><path d="M12 8v4l2.5 1.5"/></svg>
        Sweep now
    </div>
    <div class="fin-body">
        <form method="POST" action="{{ route('admin.finance.reconciliation.run') }}" class="fin-filter">
            @csrf
            <div>
                <label for="run-business">Business id</label>
                <input type="number" id="run-business" name="business_id" min="1" step="1" placeholder="any">
            </div>
            <div>
                <label for="run-invoice">Invoice id</label>
                <input type="number" id="run-invoice" name="invoice_id" min="1" step="1" placeholder="any">
            </div>
            <div>
                <label for="run-dimensions">Comparisons to run</label>
                <select id="run-dimensions" name="dimensions[]" multiple size="4" style="min-width: 190px;">
                    @foreach ($dimensions as $dimension)
                        <option value="{{ $dimension }}">{{ $dimension }}</option>
                    @endforeach
                </select>
            </div>
            <div class="fin-actions">
                <button type="submit" class="fin-btn fin-btn-solid">Run sweep</button>
            </div>
        </form>
        <p class="fin-note" style="margin: 0;">
            Leave both id fields and the comparison list empty to sweep everything, exactly as the hourly job does.
            Holding Control (or Command) selects several comparisons. A sweep records findings and never repairs a
            document, so it is safe to run after a fix to prove the fix worked — which is the only reason the button
            exists beside the schedule.
        </p>
    </div>
</div>

<div class="fin-card">
    <div class="fin-head">
        Findings
        <span class="fin-note" style="font-weight: 400; margin-left: auto;">{{ count($rows) }} shown of {{ number_format($total) }} recorded</span>
    </div>
    <div class="fin-body">
        <form method="GET" action="{{ route('admin.finance.reconciliation') }}" class="fin-filter">
            <div>
                <label for="status">Stage</label>
                <select id="status" name="status">
                    <option value="">Any stage</option>
                    @foreach ($statuses as $stage)
                        <option value="{{ $stage }}" @selected($filters['status'] === $stage)>{{ str_replace('_', ' ', $stage) }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="type">Comparison</label>
                <select id="type" name="type">
                    <option value="">Any comparison</option>
                    @foreach ($types as $type)
                        <option value="{{ $type }}" @selected($filters['type'] === $type)>{{ str_replace('_', ' ', $type) }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="severity">Severity</label>
                <select id="severity" name="severity">
                    <option value="">Any severity</option>
                    @foreach ($severities as $level)
                        <option value="{{ $level }}" @selected($filters['severity'] === $level)>{{ $level }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="business_id">Business id</label>
                <input type="number" id="business_id" name="business_id" min="1" step="1" value="{{ $filters['business_id'] }}" placeholder="any">
            </div>
            <div>
                <label for="limit">Rows</label>
                <input type="number" id="limit" name="limit" min="1" max="500" step="1" value="{{ $filters['limit'] }}">
            </div>
            <div class="fin-actions">
                <button type="submit" class="fin-btn fin-btn-solid">Apply</button>
                <a class="fin-btn" href="{{ route('admin.finance.reconciliation') }}">Clear</a>
            </div>
        </form>
        <p class="fin-note" style="margin: 0;">
            Clearing the stage filter shows closed findings as well. A finding is never deleted: dismissed and
            corrected rows stay so the decision remains addressable
            {{ count($filterQuery) > 0 ? 'alongside the filters above' : 'on this page' }}.
        </p>
    </div>
</div>

<div class="fin-card">
    <div class="fin-body" style="overflow-x: auto;">
        <table class="fin-table">
            <thead>
                <tr>
                    <th>Finding</th>
                    <th>Severity</th>
                    <th>Stage</th>
                    <th>Business</th>
                    <th>Document</th>
                    <th>Field</th>
                    <th class="fin-num">Motonos</th>
                    <th class="fin-num">Stripe</th>
                    <th>Found</th>
                    <th>Decision</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($rows as $row)
                    <tr>
                        <td>
                            <strong>#{{ $row['id'] }} · {{ str_replace('_', ' ', $row['type']) }}</strong>
                            <div class="fin-note">{{ $row['dimension'] }}</div>
                            @if ($row['detail'] !== '')
                                <div class="fin-note">{{ $row['detail'] }}</div>
                            @endif
                        </td>
                        <td>
                            @include('admin::admin.finance.partials.state', ['state' => $row['severity']])
                            <div class="fin-note">{{ $severityWords[$row['severity']] ?? 'severity as recorded by the comparison' }}</div>
                        </td>
                        <td>@include('admin::admin.finance.partials.state', ['state' => $row['status']])</td>
                        <td>{{ $row['business'] }}</td>
                        <td>
                            {{ $row['document'] }}
                            <div class="fin-note">{{ $row['reference'] === '' ? '—' : $row['reference'] }}</div>
                        </td>
                        <td class="fin-note">{{ $row['field'] }}</td>
                        <td class="fin-num fin-money">{{ $row['local'] }}</td>
                        <td class="fin-num fin-money">{{ $row['stripe'] }}</td>
                        <td class="fin-note">{{ $row['found'] }}</td>
                        <td>
                            @if (! $row['closable'])
                                <span class="fin-note">
                                    Closed {{ $row['resolved'] }}.
                                    @if ($row['noted'] !== '')
                                        Reason: {{ $row['noted'] }}
                                    @endif
                                </span>
                            @else
                                <div class="fin-actions" style="align-items: flex-start;">
                                    @foreach ($closures as $action => $closure)
                                        @php $held = $action === 'correct' && (! $ledger || ! $live); @endphp
                                        @if ($held)
                                            <span class="fin-note">
                                                <strong>{{ $closure[0] }}</strong> is not available:
                                                {{ $live ? 'the ledger gate is closed, so the comparison cannot be re-run.' : 'no Stripe key is configured, so the comparison cannot be re-run. Dismiss it with the reason instead.' }}
                                            </span>
                                        @else
                                            <form method="POST" action="{{ route('admin.finance.reconciliation.decide', $row['id']) }}" class="fin-actions" style="gap: 4px;"
                                                  title="{{ $closure[1] }}"
                                                  @if ($action !== 'review')
                                                      onsubmit="return confirm('{{ $closure[0] }} finding #{{ $row['id'] }}?');"
                                                  @endif>
                                                @csrf
                                                <input type="hidden" name="action" value="{{ $action }}">
                                                <input type="text" name="note" maxlength="2000" required
                                                       style="border: 1px solid #d9d9d9; border-radius: 7px; padding: 4px 8px; font-size: 12px; min-width: 160px;"
                                                       placeholder="Note (kept on the finding)">
                                                <button type="submit" class="fin-btn {{ $action === 'correct' ? 'fin-btn-solid' : '' }}">{{ $closure[0] }}</button>
                                            </form>
                                        @endif
                                    @endforeach
                                </div>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="10" class="fin-note">
                            No findings match. An empty list means the comparisons that ran agreed, and the
                            {{ count($dimensions) }} comparisons available are: {{ implode(', ', $dimensions) }}.
                            @if ($total > 0)
                                {{ number_format($total) }} finding(s) exist outside these filters.
                            @endif
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
        <p class="fin-note" style="margin: 10px 0 0;">
            Both columns are printed exactly as stored — money as the amount plus the raw minor units in brackets,
            anything else verbatim, including JSON — so the number on the page is the number the comparison saw
            rather than a rendering of it.
        </p>
    </div>
</div>
@endsection
