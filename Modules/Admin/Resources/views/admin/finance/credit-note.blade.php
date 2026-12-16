@extends('admin::admin.finance.layout')

@section('finance_title', $title)

@section('finance_content')
@php
    /*
     * A credit note page has to answer three questions in order: what is being taken back, from which line of which
     * invoice, and who authorised it. Every amount here was rendered by the controller; the ceilings come from the
     * same service method the issue step will apply, so what is on screen cannot disagree with what gets refused.
     */
    $dt = fn ($value) => $value ? \Carbon\CarbonImmutable::parse($value)->setTimezone('Europe/London')->format('j M Y H:i') : '—';
    $can = fn (string $name) => auth()->user() && auth()->user()->can($name);
@endphp

<div class="fin-card">
    <div class="fin-head">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M8 12h8"/></svg>
        {{ $note->number ?: 'Draft credit note #' . $note->id }}
        <span style="margin-left: auto;" class="fin-actions">
            @include('admin::admin.finance.partials.state', ['state' => (string) $note->status])
            @include('admin::admin.finance.partials.state', ['state' => (string) $note->sync_status])
            @if ($note->needs_review)
                <span class="fin-pill fin-pill-red">needs review</span>
            @endif
        </span>
    </div>
    <div class="fin-body">
        <div class="fin-stats" style="grid-template-columns: repeat(4, 1fr);">
            <div class="fin-stat">
                <small>Credited total</small>
                <strong>{{ $amounts['total'] }}</strong>
                <span class="fin-note">Includes the VAT part below</span>
            </div>
            <div class="fin-stat">
                <small>Net of VAT</small>
                <strong>{{ $amounts['net'] }}</strong>
                <span class="fin-note">What the invoice line was worth</span>
            </div>
            <div class="fin-stat">
                <small>VAT reversed</small>
                <strong>{{ $amounts['tax'] }}</strong>
                <span class="fin-note">Posted against the VAT control account</span>
            </div>
            <div class="fin-stat">
                <small>Settled as</small>
                <strong style="font-size: 15px;">{{ str_replace('_', ' ', (string) ($note->settlement_method ?: 'not yet chosen')) }}</strong>
                <span class="fin-note">{{ $amounts['currency'] }} throughout</span>
            </div>
        </div>

        <table class="fin-table">
            <tr><th style="width: 26%;">Reason on the document</th><td>{{ str_replace('_', ' ', (string) $note->reason) ?: '—' }}</td></tr>
            <tr><th>Operator's note</th><td>{{ $note->note ?: 'none recorded' }}</td></tr>
            <tr>
                <th>Business</th>
                <td>{{ $business_name }} <span class="fin-note">(Business #{{ (int) $note->business_id }})</span></td>
            </tr>
            <tr>
                <th>Credit against</th>
                <td>
                    @if ($invoice)
                        @if ($can('Commercial Invoices'))
                            <a href="{{ route('admin.finance.invoices.show', $invoice['id']) }}">{{ $invoice['number'] }}</a>
                        @else
                            {{ $invoice['number'] }}
                        @endif
                        — issued at {{ $invoice['total'] }}, collected {{ $invoice['paid'] }}, outstanding {{ $invoice['remaining'] }}
                        @include('admin::admin.finance.partials.state', ['state' => $invoice['status']])
                    @else
                        <span class="fin-note">No invoice is linked, so this note credits nothing yet</span>
                    @endif
                </td>
            </tr>
            <tr><th>Raised</th><td class="fin-note">{{ $dt($note->created_at) }}</td></tr>
            <tr><th>Sent for approval by</th><td class="fin-note">{{ $note->requested_by ? 'admin #' . (int) $note->requested_by : '—' }}</td></tr>
            <tr><th>Approved</th><td class="fin-note">{{ $note->approved_at ? $dt($note->approved_at) . ' by admin #' . (int) $note->approved_by : 'not approved' }}</td></tr>
            <tr><th>Issued</th><td class="fin-note">{{ $note->issued_at ? $dt($note->issued_at) : 'not issued — no ledger entry yet' }}</td></tr>
            <tr><th>Voided</th><td class="fin-note">{{ $note->voided_at ? $dt($note->voided_at) : '—' }}</td></tr>
            @if ($note->stripe_credit_note_id)
                <tr><th>Stripe credit note</th><td class="fin-note">{{ $note->stripe_credit_note_id }}</td></tr>
            @endif
            <tr><th>Idempotency key</th><td class="fin-note">{{ $note->idempotency_key ?: '—' }}</td></tr>
        </table>

        @include('admin::admin.finance.partials.lifecycle', ['actions' => $actions])
    </div>
</div>

<div class="fin-card">
    <div class="fin-head">What this note credits, line by line</div>
    <div class="fin-body" style="overflow-x: auto;">
        <table class="fin-table">
            <thead>
                <tr>
                    <th>Invoice line</th>
                    <th class="fin-num">Quantity</th>
                    <th class="fin-num">Net</th>
                    <th>VAT rate</th>
                    <th>Classification</th>
                    <th class="fin-num">VAT</th>
                    <th class="fin-num">Credited</th>
                    <th>Line reason</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($lines as $line)
                    <tr>
                        <td>
                            <strong>{{ $line['description'] }}</strong>
                            <div class="fin-note">invoice item #{{ $line['invoice_item_id'] }}</div>
                        </td>
                        <td class="fin-num">{{ $line['quantity'] }}</td>
                        <td class="fin-num">{{ $line['net'] }}</td>
                        <td>{{ $line['rate'] }}</td>
                        <td class="fin-note">{{ $line['classification'] }}</td>
                        <td class="fin-num">{{ $line['tax'] }}</td>
                        <td class="fin-num fin-money">{{ $line['total'] }}</td>
                        <td class="fin-note">{{ str_replace('_', ' ', (string) $line['reason']) ?: '—' }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="8" class="fin-note">
                            This note carries no lines. A credit note is defined by the invoice lines it reduces, so
                            one with none can never be issued - the service refuses it rather than crediting a
                            figure with no source.
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
        <p class="fin-note" style="margin: 10px 0 0;">
            Each line's description is read from the invoice item, not typed onto the note: a credit note can never be
            shown describing something other than the charge it credits.
        </p>
    </div>
</div>

@if ($creditables !== [])
    <div class="fin-card">
        <div class="fin-head">
            How much each line can still bear
            <span class="fin-note" style="font-weight: 400; margin-left: auto;">the same ceiling the issue step enforces</span>
        </div>
        <div class="fin-body" style="overflow-x: auto;">
            <table class="fin-table">
                <thead>
                    <tr>
                        <th>Invoice line</th>
                        <th class="fin-num">Gross on the invoice</th>
                        <th class="fin-num">Still creditable</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($creditables as $item)
                        <tr>
                            <td>
                                {{ $item['description'] }}
                                <div class="fin-note">item #{{ $item['id'] }}</div>
                            </td>
                            <td class="fin-num">{{ $item['gross'] }}</td>
                            <td class="fin-num fin-money">{{ $item['creditable'] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            <p class="fin-note" style="margin: 10px 0 0;">
                Already-issued and in-flight notes are counted here, so a second correction cannot be talked past the
                invoice's own total by splitting it into two requests.
            </p>
        </div>
    </div>
@endif

<div class="fin-card">
    <div class="fin-head">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M19 5L5 19"/><circle cx="7.5" cy="7.5" r="2.5"/><circle cx="16.5" cy="16.5" r="2.5"/></svg>
        The VAT treatment on file
    </div>
    <div class="fin-body">
        @if ($tax['present'])
            <div class="row">
                <div class="col-md-6">
                    <table class="fin-table">
                        @foreach ($tax['facts'] as $fact)
                            <tr>
                                <th style="width: 44%;">{{ $fact['label'] }}</th>
                                <td>{{ $fact['value'] }}</td>
                            </tr>
                        @endforeach
                    </table>
                </div>
                <div class="col-md-6">
                    @if ($tax['buckets'] !== [])
                        <table class="fin-table">
                            <thead>
                                <tr>
                                    <th>Classification</th>
                                    <th>Rate</th>
                                    <th class="fin-num">Net reversed</th>
                                    <th class="fin-num">VAT reversed</th>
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
                    @else
                        <p class="fin-note" style="margin: 0;">
                            No VAT was reversed by this note: either the lines it credits carried none, or the tax
                            policy in force at the time classified them outside scope.
                        </p>
                    @endif
                </div>
            </div>
            <p class="fin-note" style="margin: 10px 0 0;">
                This is the snapshot taken when the note was priced, not the rate card as it stands today. It exists so
                the figure can be explained after the policy has moved on.
            </p>
        @else
            <p class="fin-note" style="margin: 0;">
                No tax snapshot is stored on this note, which means it was raised before the tax policy was recorded -
                the VAT figures above cannot be traced to a rate row.
            </p>
        @endif
    </div>
</div>

<div class="fin-card">
    <div class="fin-head">Where the credit actually went</div>
    <div class="fin-body">
        @if ($settlement_targets !== [])
            <table class="fin-table">
                @foreach ($settlement_targets as $method => $target)
                    <tr>
                        <th style="width: 34%;">{{ str_replace('_', ' ', $method) }}</th>
                        <td>{{ $target }}</td>
                    </tr>
                @endforeach
            </table>
        @else
            <p class="fin-note" style="margin: 0;">
                Nothing has been settled yet. The note says how it intends to settle ({{ str_replace('_', ' ', (string) ($note->settlement_method ?: 'nothing chosen')) }});
                the document it created appears here once it has been issued.
            </p>
        @endif

        @if ($can_refund)
            <form method="POST" action="{{ route('admin.finance.credit-notes.refund', $note->id) }}" style="margin-top: 12px;"
                  onsubmit="return confirm('Issue a refund for this credit note now? It asks the rail to send the money back and cannot be undone.');">
                @csrf
                <button type="submit" class="fin-btn fin-btn-solid">Refund this note now</button>
                <span class="fin-note">
                    Raises the refund this note authorises and issues it in one step, so the note is not left
                    approved but unsettled.
                </span>
            </form>
        @elseif ($note->settlement_method === 'refund' && $note->status === 'issued')
            <p class="fin-note" style="margin: 10px 0 0;">
                {{ $refund_blocked ?? 'A refund needs the Refunds permission and the documents approval to be open.' }}
            </p>
        @endif
    </div>
</div>

@include('admin::admin.finance.partials.trail', ['trail' => $trail])

@if ($note->supplier_snapshot || $note->customer_snapshot)
    <div class="fin-card">
        <div class="fin-head">What the document was issued as</div>
        <div class="fin-body">
            <div class="row">
                <div class="col-md-6">
                    <table class="fin-table">
                        <thead><tr><th>Supplier (us)</th><th>As stored</th></tr></thead>
                        @foreach ((array) $note->supplier_snapshot as $key => $value)
                            <tr>
                                <th>{{ str_replace('_', ' ', (string) $key) }}</th>
                                <td class="fin-note">{{ is_scalar($value) || $value === null ? (string) (is_bool($value) ? ($value ? 'yes' : 'no') : $value) : json_encode($value) }}</td>
                            </tr>
                        @endforeach
                    </table>
                </div>
                <div class="col-md-6">
                    <table class="fin-table">
                        <thead><tr><th>Customer (them)</th><th>As stored</th></tr></thead>
                        @forelse ((array) $note->customer_snapshot as $key => $value)
                            <tr>
                                <th>{{ str_replace('_', ' ', (string) $key) }}</th>
                                <td class="fin-note">{{ is_scalar($value) || $value === null ? (string) (is_bool($value) ? ($value ? 'yes' : 'no') : $value) : json_encode($value) }}</td>
                            </tr>
                        @empty
                            <tr><td class="fin-note">No customer snapshot was stored.</td></tr>
                        @endforelse
                    </table>
                </div>
            </div>
            <p class="fin-note" style="margin: 10px 0 0;">
                Both snapshots are frozen at issue so a legal document stays reproducible after the business or the
                supplier details have changed.
            </p>
        </div>
    </div>
@endif
@endsection
