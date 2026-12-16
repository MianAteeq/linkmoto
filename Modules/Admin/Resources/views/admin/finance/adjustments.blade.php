@extends('admin::admin.finance.layout')

@section('finance_title', $title)

@section('finance_content')
@php
    /*
     * The approval queue. It exists because separating the person who raises a money document from the person who
     * signs it off is only real if there is somewhere a second person looks. Nothing here writes on its own
     * authority: every button posts the same lifecycle service call the document's own page makes, so the queue is
     * not a side door around the permission or the no-self-approval rule.
     *
     * Only the edges the state machine actually allows from the two queueable stages are offered. `void` is absent
     * on purpose: a document that has never taken effect has nothing to void, so that decision belongs on the
     * document's own page once it has been issued.
     */
    $stages = ['draft' => 'Drafts waiting to be sent', 'pending_approval' => 'Waiting for a decision'];
    $decisions = [
        'submit' => ['Send for approval', false, 'optional'],
        'approve' => ['Approve', true, 'required'],
        'reject' => ['Reject', false, 'required'],
        'cancel' => ['Cancel', false, 'required'],
    ];
@endphp

<div class="fin-stats" style="grid-template-columns: repeat(4, 1fr);">
    @foreach ($types as $kind)
        <div class="fin-stat">
            <small>{{ $labels[$kind] }}</small>
            <strong>{{ number_format(($counts[$kind]['pending_approval'] ?? 0) + ($counts[$kind]['draft'] ?? 0)) }}</strong>
            <span class="fin-note">
                {{ $counts[$kind]['draft'] ?? 0 }} draft · {{ $counts[$kind]['pending_approval'] ?? 0 }} queued
            </span>
        </div>
    @endforeach
</div>

<div class="fin-card">
    <div class="fin-head">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg>
        Queue
        <span style="margin-left: auto;" class="fin-actions">
            @foreach ($stages as $stage => $heading)
                <a class="fin-btn {{ $status === $stage ? 'fin-btn-solid' : '' }}"
                   href="{{ route('admin.finance.adjustments', array_filter(['status' => $stage, 'type' => $type])) }}">{{ $heading }}</a>
            @endforeach
            @if ($type !== '')
                <a class="fin-btn" href="{{ route('admin.finance.adjustments', ['status' => $status]) }}">All types</a>
            @endif
        </span>
    </div>
    <div class="fin-body" style="overflow-x: auto;">
        <table class="fin-table">
            <thead>
                <tr>
                    <th>Document</th>
                    <th>Type</th>
                    <th>Business</th>
                    <th class="fin-num">Amount</th>
                    <th>Stage</th>
                    <th>Raised</th>
                    <th>Raised by</th>
                    <th>Decision</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($items as $item)
                    <tr>
                        <td>
                            <a href="{{ route($item['route'], $item['id']) }}"><strong>#{{ $item['id'] }}</strong></a>
                        </td>
                        <td class="fin-note">{{ $item['label'] }}</td>
                        <td>
                            {{ $item['business'] }}
                            <div class="fin-note">Business #{{ $item['business_id'] }}</div>
                        </td>
                        <td class="fin-num fin-money">{{ $item['amount'] }}</td>
                        <td>@include('admin::admin.finance.partials.state', ['state' => $item['status']])</td>
                        <td class="fin-note">{{ $item['raised'] }}</td>
                        <td class="fin-note">{{ $item['raised_by'] ? 'admin #' . $item['raised_by'] : 'a job or an unnamed source' }}</td>
                        <td>
                            @if ($item['raised_by'] && $item['raised_by'] === $me && $status === 'pending_approval')
                                <span class="fin-note">You raised this one, so you may not approve it. Another holder
                                    of the approval permission has to decide.</span>
                            @elseif (! $documents)
                                <span class="fin-note">No decision can be recorded while the Phase 7 documents approval
                                    is closed.</span>
                            @else
                                <div class="fin-actions">
                                    @foreach ($decisions as $action => $detail)
                                        @continue($action === 'submit' && $status !== 'draft')
                                        @continue(in_array($action, ['approve', 'reject'], true) && ($status !== 'pending_approval' || ! $approvable))
                                        <form method="POST" action="{{ route('admin.finance.adjustments.decide') }}" class="fin-actions" style="gap: 4px;"
                                              @if ($action === 'approve')
                                                  onsubmit="return confirm('{{ $detail[0] }}? This changes what the business is owed and cannot be undone.');"
                                              @endif>
                                            @csrf
                                            <input type="hidden" name="type" value="{{ $item['type'] }}">
                                            <input type="hidden" name="id" value="{{ $item['id'] }}">
                                            <input type="hidden" name="action" value="{{ $action }}">
                                            <input type="text" name="reason" maxlength="2000" @required($detail[2] === 'required')
                                                   style="border: 1px solid #d9d9d9; border-radius: 7px; padding: 4px 8px; font-size: 12px; min-width: 150px;"
                                                   placeholder="{{ $detail[2] === 'required' ? 'Reason (kept in the trail)' : 'Optional note' }}">
                                            <button type="submit" class="fin-btn {{ $detail[1] ? 'fin-btn-solid' : '' }}">{{ $detail[0] }}</button>
                                        </form>
                                    @endforeach
                                </div>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="8" class="fin-note">
                            Nothing waits in this queue. An empty approval queue is the normal state, and it is worth
                            noting which documents were checked to reach it: {{ implode(', ', $labels) }}.
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
        <p class="fin-note" style="margin: 10px 0 0;">
            {{ number_format($total) }} queueable document(s) in total. Approving here does not move money: a credit
            note still has to be issued on its own page, which is where the ledger entry and the Stripe mirror happen.
        </p>
    </div>
</div>
@endsection
