@extends('admin::admin.finance.layout')

@section('finance_title', $title)

@section('finance_content')
@php
    /*
     * The debit note register. A debit note is a charge that was missed and is now raised as its own document rather
     * than being quietly re-billed, so the two columns that matter most here are the collection lane (how the money
     * will actually be taken) and whether it has been collected yet.
     */
    $pager = $notes ?? null;
@endphp

<div class="fin-card">
    <div class="fin-head">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="M20 20l-3.5-3.5"/></svg>
        Find
    </div>
    <div class="fin-body">
        <form method="GET" action="{{ route('admin.finance.debit-notes.index') }}" class="fin-filter">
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
                <label for="reason">Reason</label>
                <select id="reason" name="reason">
                    <option value="">Any reason</option>
                    @foreach ($reasons as $reason)
                        <option value="{{ $reason }}" @selected($filters['reason'] === $reason)>{{ str_replace('_', ' ', $reason) }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="collection">Collected via</label>
                <select id="collection" name="collection">
                    <option value="">Any lane</option>
                    @foreach ($collections as $collection)
                        <option value="{{ $collection }}" @selected($filters['collection'] === $collection)>{{ str_replace('_', ' ', $collection) }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="business_id">Business id</label>
                <input type="number" id="business_id" name="business_id" min="1" value="{{ $filters['business_id'] }}">
            </div>
            <div class="fin-actions">
                <button type="submit" class="fin-btn fin-btn-solid">Apply</button>
                <a class="fin-btn" href="{{ route('admin.finance.debit-notes.index') }}">Clear</a>
            </div>
        </form>
    </div>
</div>

<div class="fin-card">
    <div class="fin-head">
        Debit notes
        @if ($pager)
            <span class="fin-note" style="font-weight: 400; margin-left: auto;">{{ number_format($pager->total()) }} on file</span>
        @endif
    </div>
    <div class="fin-body" style="overflow-x: auto;">
        @if ($pager === null)
            <p class="fin-note" style="margin: 0;">
                The debit note table has not been created on this installation yet, so there is nothing to list.
            </p>
        @else
            <table class="fin-table">
                <thead>
                    <tr>
                        <th>Number</th>
                        <th>Business</th>
                        <th>Reason</th>
                        <th>Revenue account</th>
                        <th>Collected via</th>
                        <th>Stage</th>
                        <th class="fin-num">Charged</th>
                        <th>Issued</th>
                        <th>Collected</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($rows as $row)
                        <tr>
                            <td>
                                <a href="{{ route('admin.finance.debit-notes.show', $row['id']) }}"><strong>{{ $row['number'] }}</strong></a>
                                @if ($row['needs_review'])
                                    <div><span class="fin-pill fin-pill-red">needs review</span></div>
                                @endif
                            </td>
                            <td>
                                {{ $row['business'] }}
                                <div class="fin-note">Business #{{ $row['business_id'] }}</div>
                            </td>
                            <td>{{ str_replace('_', ' ', $row['reason']) ?: '—' }}</td>
                            <td class="fin-note">{{ str_replace('_', ' ', $row['charge_type']) }}</td>
                            <td>
                                @include('admin::admin.finance.partials.state', [
                                    'state' => $row['collection_method'] === 'next_invoice' ? 'active' : 'notice',
                                    'label' => str_replace('_', ' ', $row['collection_method']),
                                ])
                            </td>
                            <td>@include('admin::admin.finance.partials.state', ['state' => $row['status']])</td>
                            <td class="fin-num fin-money">{{ $row['total'] }}</td>
                            <td class="fin-note">{{ $row['issued'] }}</td>
                            <td class="fin-note">{{ $row['collected'] }}</td>
                            <td>
                                <a class="fin-btn" href="{{ route('admin.finance.debit-notes.show', $row['id']) }}">Open</a>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="10" class="fin-note">
                                No debit notes match this filter. Nothing is raised automatically: a missed charge
                                becomes a debit note because a person said so, with a reason.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
            @include('admin::admin.finance.partials.pager', ['pager' => $pager, 'label' => 'debit notes'])
        @endif
    </div>
</div>

@if ($documents)
    <div class="fin-card">
        <div class="fin-head">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 8v8M8 12h8"/></svg>
            Raise a debit note with no invoice to sit on
        </div>
        <div class="fin-body">
            <form method="POST" action="{{ route('admin.finance.debit-notes.store') }}">
                @csrf
                <div class="row">
                    <div class="col-md-6">
                        <div class="form-group">
                            <label for="d_reason">Reason</label>
                            <select class="form-control" id="d_reason" name="reason" required>
                                @foreach ($reasons as $reason)
                                    <option value="{{ $reason }}" @selected(old('reason') === $reason)>{{ str_replace('_', ' ', $reason) }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="form-group">
                            <label for="d_collection">Collect it via</label>
                            <select class="form-control" id="d_collection" name="collection_method" required>
                                @foreach ($collections as $collection)
                                    <option value="{{ $collection }}" @selected(old('collection_method') === $collection)>{{ str_replace('_', ' ', $collection) }}</option>
                                @endforeach
                            </select>
                            <small class="form-text text-muted">
                                "standalone" can be drafted, but the platform has no approved adjustment-invoice
                                document yet, so a note in that lane cannot be issued.
                            </small>
                        </div>
                        <div class="form-group">
                            <label for="d_charge">Revenue account</label>
                            <select class="form-control" id="d_charge" name="charge_type" required>
                                @foreach ($charge_types as $type)
                                    <option value="{{ $type }}" @selected(old('charge_type') === $type)>{{ str_replace('_', ' ', $type) }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="form-group">
                            <label for="d_business">Business id</label>
                            <input type="number" class="form-control" id="d_business" name="business_id" min="1" required value="{{ old('business_id') }}">
                        </div>
                        <div class="form-group">
                            <label for="d_amount">Amount ({{ $currency }})</label>
                            <input type="text" class="form-control" id="d_amount" name="amount" maxlength="20" required
                                   placeholder="0.00" value="{{ old('amount') }}">
                            <small class="form-text text-muted">Whole pence, up to two decimals. Anything finer is refused, not rounded.</small>
                        </div>
                        <div class="form-group">
                            <label for="d_description">What is being charged, and why</label>
                            <textarea class="form-control" id="d_description" name="description" rows="3" maxlength="2000" required>{{ old('description') }}</textarea>
                        </div>
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" id="d_queue" name="queue" value="1" @checked(old('queue') === '1')>
                            <label class="form-check-label" for="d_queue">Send it for approval straight away</label>
                        </div>
                        <button type="submit" class="btn btn-dark mt-2">Draft debit note</button>
                    </div>
                </div>
            </form>
            <p class="fin-note" style="margin: 10px 0 0;">
                Drafting writes a document and nothing else: no ledger entry, no number consumed, no charge made. The
                note only starts billing when somebody with the approval permission signs it off and it is issued.
            </p>
        </div>
    </div>
@else
    <p class="fin-note">
        A debit note cannot be drafted because the Phase 7 documents approval is closed
        @if ($missing !== []) (missing: {{ implode(', ', $missing) }}) @endif. The service refuses the request rather
        than storing a document this platform is not permitted to issue.
    </p>
@endif
@endsection
