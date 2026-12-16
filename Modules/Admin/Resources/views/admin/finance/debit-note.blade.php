@extends('admin::admin.finance.layout')

@section('finance_title', $title)

@section('finance_content')
@php
    /*
     * A debit note is a claim, not a charge. Issuing it puts the amount into a collection lane; the money is only
     * recognised by the invoice that presents it, which is why this page shows the lane and the collecting document
     * rather than pretending the note itself was paid.
     */
    $dt = fn ($value) => $value ? \Carbon\CarbonImmutable::parse($value)->setTimezone('Europe/London')->format('j M Y H:i') : '—';
    $can = fn (string $name) => auth()->user() && auth()->user()->can($name);
@endphp

<div class="fin-card">
    <div class="fin-head">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 8v8M8 12h8"/></svg>
        {{ $note->number ?: 'Draft debit note #' . $note->id }}
        <span style="margin-left: auto;" class="fin-actions">
            @include('admin::admin.finance.partials.state', ['state' => (string) $note->status])
            @if ($note->needs_review)
                <span class="fin-pill fin-pill-red">needs review</span>
            @endif
        </span>
    </div>
    <div class="fin-body">
        <div class="fin-stats" style="grid-template-columns: repeat(4, 1fr);">
            <div class="fin-stat">
                <small>Charged</small>
                <strong>{{ $amounts['total'] }}</strong>
                <span class="fin-note">Gross, including the VAT below</span>
            </div>
            <div class="fin-stat">
                <small>Net of VAT</small>
                <strong>{{ $amounts['net'] }}</strong>
                <span class="fin-note">Stored on the note, not recomputed here</span>
            </div>
            <div class="fin-stat">
                <small>VAT</small>
                <strong>{{ $amounts['tax'] }}</strong>
                <span class="fin-note">From the rate quoted at drafting</span>
            </div>
            <div class="fin-stat">
                <small>Collection lane</small>
                <strong style="font-size: 15px;">{{ str_replace('_', ' ', (string) $note->collection_method) }}</strong>
                <span class="fin-note">{{ $amounts['currency'] }} throughout</span>
            </div>
        </div>

        <table class="fin-table">
            <tr><th style="width: 26%;">Reason on the document</th><td>{{ str_replace('_', ' ', (string) $note->reason) ?: '—' }}</td></tr>
            <tr><th>Revenue account</th><td>{{ str_replace('_', ' ', (string) $note->charge_type) }}</td></tr>
            <tr><th>What is being charged</th><td>{{ $note->description ?: 'no description recorded' }}</td></tr>
            <tr>
                <th>Business</th>
                <td>{{ $business_name }} <span class="fin-note">(Business #{{ (int) $note->business_id }})</span></td>
            </tr>
            <tr><th>Raised</th><td class="fin-note">{{ $dt($note->created_at) }}</td></tr>
            <tr><th>Sent for approval by</th><td class="fin-note">{{ $note->requested_by ? 'admin #' . (int) $note->requested_by : '—' }}</td></tr>
            <tr><th>Approved</th><td class="fin-note">{{ $note->approved_at ? $dt($note->approved_at) . ' by admin #' . (int) $note->approved_by : 'not approved' }}</td></tr>
            <tr><th>Issued</th><td class="fin-note">{{ $note->issued_at ? $dt($note->issued_at) : 'not issued — nothing is being collected yet' }}</td></tr>
            <tr><th>Collected</th><td class="fin-note">{{ $note->collected_at ? $dt($note->collected_at) : 'not collected' }}</td></tr>
            <tr><th>Voided</th><td class="fin-note">{{ $note->voided_at ? $dt($note->voided_at) : '—' }}</td></tr>
            @if ($note->stripe_invoice_item_id)
                <tr><th>Stripe invoice item</th><td class="fin-note">{{ $note->stripe_invoice_item_id }}</td></tr>
            @endif
            <tr><th>Idempotency key</th><td class="fin-note">{{ $note->idempotency_key ?: '—' }}</td></tr>
        </table>

        @include('admin::admin.finance.partials.lifecycle', [
            'actions' => $actions,
            'extraNote' => $issue_refusal,
        ])
    </div>
</div>

<div class="fin-card">
    <div class="fin-head">The documents this charge is tied to</div>
    <div class="fin-body" style="overflow-x: auto;">
        <table class="fin-table">
            <thead>
                <tr>
                    <th>Role</th>
                    <th>Document</th>
                    <th>Stage</th>
                    <th class="fin-num">Total</th>
                </tr>
            </thead>
            <tbody>
                <tr>
                    <th>Where the charge was missed</th>
                    <td>
                        @if ($original)
                            @if ($can('Commercial Invoices'))
                                <a href="{{ route('admin.finance.invoices.show', $original['id']) }}">{{ $original['number'] }}</a>
                            @else
                                {{ $original['number'] }}
                            @endif
                            @if ($note->invoice_item_id)
                                <div class="fin-note">line item #{{ (int) $note->invoice_item_id }}</div>
                            @endif
                        @else
                            <span class="fin-note">No original invoice - this charge was raised against the business</span>
                        @endif
                    </td>
                    <td>@if ($original) @include('admin::admin.finance.partials.state', ['state' => $original['status']]) @else <span class="fin-note">—</span> @endif</td>
                    <td class="fin-num">{{ $original['total'] ?? '—' }}</td>
                </tr>
                <tr>
                    <th>Collecting it now</th>
                    <td>
                        @if ($collection)
                            @if ($can('Commercial Invoices'))
                                <a href="{{ route('admin.finance.invoices.show', $collection['id']) }}">{{ $collection['number'] }}</a>
                            @else
                                {{ $collection['number'] }}
                            @endif
                        @else
                            <span class="fin-note">
                                {{ $note->collection_method === 'next_invoice'
                                    ? 'Waiting for the next consolidated invoice to pick it up'
                                    : 'Standalone collection is not an approved document type yet (open decision 5)' }}
                            </span>
                        @endif
                    </td>
                    <td>@if ($collection) @include('admin::admin.finance.partials.state', ['state' => $collection['status']]) @else <span class="fin-note">—</span> @endif</td>
                    <td class="fin-num">{{ $collection['total'] ?? '—' }}</td>
                </tr>
            </tbody>
        </table>
        <p class="fin-note" style="margin: 10px 0 0;">
            Issuing this note posts nothing to the ledger on purpose. The revenue is recognised by the invoice that
            presents the charge, so a note that also posted it would count the same money twice.
        </p>
    </div>
</div>

<div class="fin-card">
    <div class="fin-head">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M19 5L5 19"/><circle cx="7.5" cy="7.5" r="2.5"/><circle cx="16.5" cy="16.5" r="2.5"/></svg>
        How this amount was taxed
    </div>
    <div class="fin-body">
        @if ($tax['present'])
            <div class="row">
                <div class="col-md-7">
                    <table class="fin-table">
                        @foreach ($tax['facts'] as $fact)
                            <tr>
                                <th style="width: 44%;">{{ $fact['label'] }}</th>
                                <td>{{ $fact['value'] }}</td>
                            </tr>
                        @endforeach
                    </table>
                </div>
                <div class="col-md-5">
                    @if ($tax['buckets'] !== [])
                        <table class="fin-table">
                            <thead>
                                <tr>
                                    <th>Classification</th>
                                    <th>Rate</th>
                                    <th class="fin-num">Net</th>
                                    <th class="fin-num">VAT</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($tax['buckets'] as $bucket)
                                    <tr>
                                        <td>{{ $bucket['classification'] }}</td>
                                        <td>{{ $bucket['rate'] }}</td>
                                        <td class="fin-num">{{ $bucket['net'] }}</td>
                                        <td class="fin-num fin-money">{{ $bucket['tax'] }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    @endif
                    @if ($note->needs_review)
                        <div class="alert alert-warning" role="alert" style="margin-top: 10px;">
                            This note cannot be issued while it needs review: the VAT treatment was not settled by an
                            approved rate at the time it was priced. Approve a rate, then cancel and re-raise the note
                            so the correction carries its own approval.
                        </div>
                    @endif
                </div>
            </div>
            <p class="fin-note" style="margin: 10px 0 0;">
                At issue the stored figures are re-quoted through the pricing engine. If the rate card moved while the
                note sat in the queue, issuing is refused and the note has to be replaced rather than silently repriced.
            </p>
        @else
            <p class="fin-note" style="margin: 0;">
                No tax snapshot is stored on this note, so its VAT cannot be traced back to a rate row.
            </p>
        @endif
    </div>
</div>

@include('admin::admin.finance.partials.trail', ['trail' => $trail])
@endsection
