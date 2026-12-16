@extends('admin::admin.finance.layout')

@section('finance_title', $title)

@section('finance_content')
@php
    /*
     * Fourteen sections, in the order a VAT auditor works through a document: what it is, who issued it, who it was
     * issued to, what period it covers, what it charges line by line, how the money was computed, how the tax falls
     * out, what has already been collected, what is still payable, what the other system says, what changed it after
     * issue, what the two systems disagree about, what the ledger posted, and what the sync log recorded.
     *
     * Collected and payable are separate sections on purpose. A settled amount and an owed amount must never be
     * printed in the same column, and every number here arrives already formatted from the controller or the PDF
     * service - the page renders, it does not derive.
     */
    $can = fn (string $name) => auth()->user() && auth()->user()->can($name);
    $snapshots = [
        'Supplier' => $printed['supplier'],
        'Customer' => $printed['customer'],
    ];
    $facts = [
        'Document number' => $identity['number'],
        'Numbered by' => $identity['numbered_by'],
        'Kind' => $identity['kind'],
        'Currency' => $identity['currency'],
        'Created' => $identity['created'],
        'Issued' => $identity['issued'],
        'Finalized' => $identity['finalized'],
        'Due' => $identity['due'],
        'Paid at' => $identity['paid_at'],
        'Last Stripe update' => $identity['stripe_updated'],
        'Calculation reference' => (string) ($document->calculation_reference ?: '—'),
        'Filed PDF' => $document->document_path ? 'stored locally' : 'not stored',
    ];
@endphp

<div class="fin-card">
    <div class="fin-head">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6"/></svg>
        1. This document
        <span style="margin-left: auto;" class="fin-actions">
            @include('admin::admin.finance.partials.state', ['state' => $identity['status']])
            @include('admin::admin.finance.partials.state', ['state' => $identity['payment_state']])
            @include('admin::admin.finance.partials.state', ['state' => $identity['sync_status']])
            @if ($identity['needs_review'])
                <span class="fin-pill fin-pill-red">needs review</span>
            @endif
        </span>
    </div>
    <div class="fin-body">
        <div class="row">
            <div class="col-md-7">
                <table class="fin-table">
                    @foreach ($facts as $label => $value)
                        <tr><th style="width: 42%;">{{ $label }}</th><td>{{ $value }}</td></tr>
                    @endforeach
                </table>
            </div>
            <div class="col-md-5">
                <div class="fin-actions" style="margin-bottom: 12px;">
                    @if ($actions['pdf'])
                        <a class="fin-btn" href="{{ route('admin.finance.invoices.pdf', $document->id) }}">View PDF</a>
                        <a class="fin-btn" href="{{ route('admin.finance.invoices.pdf', ['invoice' => $document->id, 'download' => 1]) }}">Download PDF</a>
                    @endif
                    @if ($actions['sync'])
                        <form method="POST" action="{{ route('admin.finance.invoices.sync', $document->id) }}">
                            @csrf
                            <button type="submit" class="fin-btn">Re-compare with Stripe</button>
                        </form>
                    @endif
                    @if ($actions['finalize'])
                        <form method="POST" action="{{ route('admin.finance.invoices.finalize', $document->id) }}">
                            @csrf
                            <input type="hidden" name="confirm" value="1">
                            <button type="submit" class="fin-btn fin-btn-solid"
                                onclick="return confirm('Finalizing consumes a document number, posts the receivable and mints the PDF. Continue?');">
                                Finalize
                            </button>
                        </form>
                    @endif
                </div>
                <p class="fin-note" style="margin: 0;">
                    @if (!$actions['finalize'])
                        Finalize is unavailable: the document must be a draft, synced, unflagged, and the operator needs
                        the approval permission with the ledger gate open.
                    @else
                        Finalizing is the accounting act. It does not charge a card — collection stays with the
                        scheduled collection run.
                    @endif
                </p>
            </div>
        </div>
    </div>
</div>

<div class="row">
    <div class="col-md-6">
        <div class="fin-card">
            <div class="fin-head">2. Issued by</div>
            <div class="fin-body">
                @foreach ($snapshots['Supplier'] as $label => $value)
                    <div class="d-flex justify-content-between" style="font-size: 13px; border-bottom: 1px solid #f0f0f0; padding: 4px 0;">
                        <span class="fin-note">{{ str_replace('_', ' ', (string) $label) }}</span>
                        <span>{{ is_bool($value) ? ($value ? 'yes' : 'no') : (string) ($value !== null && $value !== '' ? $value : '—') }}</span>
                    </div>
                @endforeach
                <p class="fin-note" style="margin: 8px 0 0;">Stored on the document when it was issued, so a later settings
                    change cannot rewrite an invoice that has already been sent.</p>
            </div>
        </div>
    </div>
    <div class="col-md-6">
        <div class="fin-card">
            <div class="fin-head">3. Billed to</div>
            <div class="fin-body">
                @foreach ($snapshots['Customer'] as $label => $value)
                    <div class="d-flex justify-content-between" style="font-size: 13px; border-bottom: 1px solid #f0f0f0; padding: 4px 0;">
                        <span class="fin-note">{{ str_replace('_', ' ', (string) $label) }}</span>
                        <span>{{ (string) ($value !== null && $value !== '' ? $value : '—') }}</span>
                    </div>
                @endforeach
                @if ($can('Statements'))
                    <a class="fin-btn" style="margin-top: 8px;" href="{{ route('admin.finance.statements.show', $period['business_id']) }}">Statement for this business</a>
                @endif
            </div>
        </div>
    </div>
</div>

<div class="fin-card">
    <div class="fin-head">4. Period and plan being billed</div>
    <div class="fin-body" style="overflow-x: auto;">
        <table class="fin-table">
            <thead>
                <tr>
                    <th>Plan</th>
                    <th>Service period</th>
                    <th class="fin-num">Days</th>
                    <th>Billing anchor</th>
                    <th>Subscription</th>
                    <th class="fin-num">Net</th>
                    <th class="fin-num">Total</th>
                </tr>
            </thead>
            <tbody>
                <tr>
                    <td>{{ $period['plan'] }}</td>
                    <td>{{ $period['period'] }}</td>
                    <td class="fin-num">{{ $period['days'] === null ? '—' : number_format($period['days']) }}</td>
                    <td>{{ $period['anchor'] }}</td>
                    <td>{{ $period['subscription_id'] ? 'Subscription #' . $period['subscription_id'] : '—' }}</td>
                    <td class="fin-num">{{ $period['net'] }}</td>
                    <td class="fin-num fin-money">{{ $period['total'] }}</td>
                </tr>
            </tbody>
        </table>
        <p class="fin-note" style="margin: 8px 0 0;">
            The period is what the subscription's own billing anniversary produced, not a calendar month. Prorated
            lines carry their own service dates below.
        </p>
    </div>
</div>

<div class="fin-card">
    <div class="fin-head">5. Lines as issued</div>
    <div class="fin-body" style="overflow-x: auto;">
        <table class="fin-table">
            <thead>
                <tr>
                    <th>Description</th>
                    <th>Charge type</th>
                    <th class="fin-num">Qty</th>
                    <th class="fin-num">Unit</th>
                    <th class="fin-num">List</th>
                    <th class="fin-num">Discount</th>
                    <th class="fin-num">Net</th>
                    <th class="fin-num">Rate</th>
                    <th class="fin-num">VAT</th>
                    <th class="fin-num">Gross</th>
                    <th>Service dates</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($printed['lines'] as $line)
                    <tr>
                        <td>
                            {{ $line['description'] }}
                            @if ($line['basis'] !== '')
                                <div class="fin-note">{{ $line['basis'] }}</div>
                            @endif
                        </td>
                        <td class="fin-note">{{ str_replace('_', ' ', $line['charge_type']) }}</td>
                        <td class="fin-num">{{ $line['quantity'] }}</td>
                        <td class="fin-num">{{ $line['unit'] }}</td>
                        <td class="fin-num">{{ $line['original'] }}</td>
                        <td class="fin-num">{{ $line['discount'] }}</td>
                        <td class="fin-num">{{ $line['net'] }}</td>
                        <td class="fin-num">{{ $line['classification'] }} @ {{ $line['rate'] }}</td>
                        <td class="fin-num">{{ $line['tax'] }}</td>
                        <td class="fin-num fin-money">{{ $line['gross'] }}</td>
                        <td class="fin-note">{{ $line['period'] ?: '—' }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="11" class="fin-note">
                            No invoice items are stored for this document. Either it predates the Phase 7 ledger or it
                            was mirrored from Stripe before line capture existed, so the totals above cannot be
                            reconciled line by line from here.
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
        <p class="fin-note" style="margin: 8px 0 0;">
            Each line prints the basis it was computed from. Discounts are applied per charge before VAT, and the
            stored line never re-reads a price that has since changed.
        </p>
    </div>
</div>

<div class="row">
    <div class="col-md-6">
        <div class="fin-card">
            <div class="fin-head">6. Totals as issued</div>
            <div class="fin-body">
                <table class="fin-table">
                    @foreach (['subtotal' => 'Subtotal', 'discount' => 'Discount', 'net' => 'Net after discount', 'tax' => 'VAT', 'total' => 'Total due'] as $key => $label)
                        <tr>
                            <th>{{ $label }}</th>
                            <td class="fin-num{{ $key === 'total' ? ' fin-money' : '' }}">{{ $printed['totals'][$key] }}</td>
                        </tr>
                    @endforeach
                </table>
            </div>
        </div>
    </div>
    <div class="col-md-6">
        <div class="fin-card">
            <div class="fin-head">7. Tax analysis</div>
            <div class="fin-body" style="overflow-x: auto;">
                <table class="fin-table">
                    <thead>
                        <tr>
                            <th>Classification</th>
                            <th class="fin-num">Rate</th>
                            <th class="fin-num">Net</th>
                            <th class="fin-num">VAT</th>
                            <th class="fin-num">Gross</th>
                            <th class="fin-num">Lines</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($printed['tax']['summary'] as $row)
                            <tr>
                                <td>{{ $row['classification'] }}</td>
                                <td class="fin-num">{{ $row['rate'] }}</td>
                                <td class="fin-num">{{ $row['net'] }}</td>
                                <td class="fin-num">{{ $row['tax'] }}</td>
                                <td class="fin-num">{{ $row['gross'] }}</td>
                                <td class="fin-num">{{ $row['lines'] }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="fin-note">No tax summary is stored on this document.</td></tr>
                        @endforelse
                    </tbody>
                </table>
                <p class="fin-note" style="margin: 8px 0 0;">
                    Pricing mode: {{ str_replace('_', ' ', $printed['tax']['mode']) }}.
                    Policy version: {{ $printed['tax']['policy'] ?: 'not recorded' }}.
                    VAT registration: {{ $printed['tax']['registered'] ? ($printed['tax']['number'] ?: 'registered, no number stored') : 'not VAT registered' }}.
                    @if ($printed['tax']['needs_approval'])
                        <span class="fin-pill fin-pill-red">tax needed approval</span>
                    @endif
                </p>
            </div>
        </div>
    </div>
</div>

<div class="fin-card" style="border-color: #14497d;">
    <div class="fin-head">
        8. Already collected
        <span class="fin-note" style="font-weight: 400; margin-left: auto;">Money received — not what is owed</span>
    </div>
    <div class="fin-body" style="overflow-x: auto;">
        <div class="fin-stats" style="grid-template-columns: repeat(3, 1fr);">
            <div class="fin-stat">
                <small>Payments received</small>
                <strong>{{ $collected['paid'] }}</strong>
            </div>
            <div class="fin-stat">
                <small>Credit applied</small>
                <strong>{{ $collected['credit_applied'] }}</strong>
                <span class="fin-note">Settled by credit note, not by money</span>
            </div>
            <div class="fin-stat">
                <small>Transactions recorded</small>
                <strong>{{ count($collected['transactions']) }}</strong>
            </div>
        </div>
        <table class="fin-table">
            <thead>
                <tr>
                    <th>Reference</th>
                    <th>Type</th>
                    <th>Status</th>
                    <th class="fin-num">Amount</th>
                    <th>Processed</th>
                    <th>Stripe</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
                @forelse ($collected['transactions'] as $txn)
                    <tr>
                        <td>{{ $txn['number'] }}</td>
                        <td>@include('admin::admin.finance.partials.state', ['state' => $txn['type']])</td>
                        <td>@include('admin::admin.finance.partials.state', ['state' => $txn['status']])</td>
                        <td class="fin-num">{{ $txn['amount'] }}</td>
                        <td class="fin-note">{{ $txn['processed'] }}</td>
                        <td class="fin-note">{{ $txn['reference'] }}</td>
                        <td>
                            @if ($can('Payments'))
                                <a class="fin-btn" href="{{ route('admin.finance.payments.show', $txn['id']) }}">Open</a>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="fin-note">Nothing has been collected against this document.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>

<div class="fin-card" style="border-color: {{ $payable['settled'] ? '#1b5e20' : '#8a5a00' }};">
    <div class="fin-head">
        9. Payable now
        <span style="margin-left: auto;">
            @include('admin::admin.finance.partials.state', ['state' => $payable['settled'] ? 'settled' : 'open'])
        </span>
    </div>
    <div class="fin-body" style="overflow-x: auto;">
        <table class="fin-table">
            <thead>
                <tr>
                    <th>Source of the figure</th>
                    <th class="fin-num">Amount</th>
                    <th>Meaning</th>
                </tr>
            </thead>
            <tbody>
                <tr>
                    <td>Collection lane</td>
                    <td class="fin-num fin-money">{{ $payable['remaining'] }}</td>
                    <td class="fin-note">What the platform chases, stored on the document</td>
                </tr>
                <tr>
                    <td>Total less credit less payments</td>
                    <td class="fin-num">{{ $payable['derived'] }}</td>
                    <td class="fin-note">What the document itself says is still owed</td>
                </tr>
                <tr>
                    <td>Ledger receivable balance</td>
                    <td class="fin-num">{{ $payable['receivable'] ?? 'no ledger' }}</td>
                    <td class="fin-note">{{ $payable['receivable'] === null ? 'The ledger gate is closed, so nothing was posted' : 'Summed from the postings this document caused' }}</td>
                </tr>
            </tbody>
        </table>
        @if (!$payable['aligned'])
            <div class="alert alert-warning" style="margin-top: 10px;" role="alert">
                These figures do not agree. The difference is itself a reconciliation matter: run the comparison and
                record what is found rather than correcting the prettiest number.
            </div>
        @endif
    </div>
</div>

<div class="fin-card">
    <div class="fin-head">10. The same document in Stripe</div>
    <div class="fin-body" style="overflow-x: auto;">
        <table class="fin-table">
            <thead>
                <tr>
                    <th>Figure</th>
                    <th class="fin-num">Motonos</th>
                    <th class="fin-num">Stripe (last read)</th>
                </tr>
            </thead>
            <tbody>
                <tr><td>Total</td><td class="fin-num">{{ $stripe['local_total'] }}</td><td class="fin-num">{{ $stripe['stripe_total'] }}</td></tr>
                <tr><td>VAT</td><td class="fin-num">{{ $stripe['local_tax'] }}</td><td class="fin-num">{{ $stripe['stripe_tax'] }}</td></tr>
                <tr><td>Subtotal</td><td class="fin-note">not stored per lane</td><td class="fin-num">{{ $stripe['stripe_subtotal'] }}</td></tr>
                <tr><td>Amount paid</td><td class="fin-num">{{ $collected['paid'] }}</td><td class="fin-num">{{ $stripe['stripe_amount_paid'] }}</td></tr>
                <tr>
                    <td>Status</td>
                    <td>@include('admin::admin.finance.partials.state', ['state' => $identity['status']])</td>
                    <td>@include('admin::admin.finance.partials.state', ['state' => $stripe['stripe_status']])</td>
                </tr>
            </tbody>
        </table>
        <p class="fin-note" style="margin: 8px 0 0;">
            Stripe invoice: {{ $stripe['stripe_invoice_id'] }}. These are the values stored by the last comparison, not
            a live read — the page describes the last known agreement rather than changing under the operator.
            @if ($stripe['hosted_url'] !== '')
                <a href="{{ $stripe['hosted_url'] }}" target="_blank" rel="noopener">Hosted invoice</a>.
            @endif
            @if ($stripe['invoice_pdf'] !== '')
                <a href="{{ $stripe['invoice_pdf'] }}" target="_blank" rel="noopener">Stripe PDF</a>.
            @endif
        </p>
    </div>
</div>

<div class="fin-card">
    <div class="fin-head">11. Documents that changed this one</div>
    <div class="fin-body" style="overflow-x: auto;">
        <table class="fin-table">
            <thead>
                <tr>
                    <th>Document</th>
                    <th>Reference</th>
                    <th>Status</th>
                    <th>Method</th>
                    <th class="fin-num">Amount</th>
                    <th>Issued</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($links['credit_notes'] as $note)
                    <tr>
                        <td><span class="fin-pill fin-pill-blue">credit note</span></td>
                        <td>
                            @if ($can('Credit Notes'))
                                <a href="{{ route('admin.finance.credit-notes.show', $note['id']) }}">{{ $note['number'] }}</a>
                            @else
                                {{ $note['number'] }}
                            @endif
                        </td>
                        <td>@include('admin::admin.finance.partials.state', ['state' => $note['status']])</td>
                        <td class="fin-note">{{ str_replace('_', ' ', $note['settlement']) }}</td>
                        <td class="fin-num">{{ $note['total'] }}</td>
                        <td class="fin-note">{{ $note['issued'] }}</td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="fin-note">No credit note has been raised against this invoice.</td></tr>
                @endforelse
                @forelse ($links['debit_notes'] as $note)
                    <tr>
                        <td><span class="fin-pill fin-pill-amber">debit note</span></td>
                        <td>
                            @if ($can('Debit Notes'))
                                <a href="{{ route('admin.finance.debit-notes.show', $note['id']) }}">{{ $note['number'] }}</a>
                            @else
                                {{ $note['number'] }}
                            @endif
                        </td>
                        <td>@include('admin::admin.finance.partials.state', ['state' => $note['status']])</td>
                        <td class="fin-note">{{ str_replace('_', ' ', $note['reason']) }}</td>
                        <td class="fin-num">{{ $note['total'] }}</td>
                        <td class="fin-note">{{ $note['issued'] }}</td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="fin-note">No debit note is attached to this invoice.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>

<div class="fin-card">
    <div class="fin-head">
        12. Reconciliation findings on this document
        @if ($can('Reconciliation'))
            <a class="fin-btn" style="margin-left: auto;" href="{{ route('admin.finance.reconciliation') }}">All findings</a>
        @endif
    </div>
    <div class="fin-body" style="overflow-x: auto;">
        <table class="fin-table">
            <thead>
                <tr>
                    <th>Type</th>
                    <th>Severity</th>
                    <th>Status</th>
                    <th>Field</th>
                    <th class="fin-num">Motonos</th>
                    <th class="fin-num">Stripe</th>
                    <th>Detail</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($findings as $finding)
                    <tr>
                        <td>{{ str_replace('_', ' ', (string) $finding->type) }}</td>
                        <td>@include('admin::admin.finance.partials.state', ['state' => (string) $finding->severity])</td>
                        <td>@include('admin::admin.finance.partials.state', ['state' => (string) $finding->status])</td>
                        <td class="fin-note">{{ (string) ($finding->field ?: '—') }}</td>
                        <td class="fin-num">{{ (string) ($finding->local_value ?? '—') }}</td>
                        <td class="fin-num">{{ (string) ($finding->stripe_value ?? '—') }}</td>
                        <td class="fin-note">{{ (string) ($finding->detail ?: '') }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="7" class="fin-note">
                            No findings name this document. That means the last comparison agreed, or that no
                            comparison has run since it changed — re-compare from the top of the page to know which.
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>

<div class="fin-card">
    <div class="fin-head">13. Ledger postings</div>
    <div class="fin-body" style="overflow-x: auto;">
        <table class="fin-table">
            <thead>
                <tr>
                    <th>Account</th>
                    <th>Charge type</th>
                    <th class="fin-num">Signed amount</th>
                    <th>Entry group</th>
                    <th>Document</th>
                    <th>Description</th>
                    <th>Posted</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($ledger as $entry)
                    <tr>
                        <td><strong>{{ str_replace('_', ' ', $entry['account']) }}</strong></td>
                        <td class="fin-note">{{ $entry['charge_type'] }}</td>
                        <td class="fin-num fin-money">{{ $entry['signed'] }}</td>
                        <td class="fin-note">{{ $entry['group'] }}</td>
                        <td class="fin-note">{{ $entry['document'] }}</td>
                        <td>{{ $entry['description'] }}</td>
                        <td class="fin-note">{{ $entry['posted'] }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="7" class="fin-note">
                            Nothing posted. Either the ledger gate was closed when this document was created, or it
                            predates the ledger. A finalized invoice must have a receivable posting; if this one is
                            finalized, that is a defect worth a finding.
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>

<div class="fin-card">
    <div class="fin-head">14. Sync log</div>
    <div class="fin-body">
        @forelse ($syncNotes as $note)
            <div style="font-size: 13px; border-bottom: 1px solid #f0f0f0; padding: 5px 0;">
                {{ is_scalar($note) ? (string) $note : json_encode($note) }}
            </div>
        @empty
            <p class="fin-note" style="margin: 0;">No sync attempts have been recorded on this document.</p>
        @endforelse
    </div>
</div>

@if ($actions['credit_note'] || $actions['debit_note'] || $actions['refund'])
    <div class="fin-card">
        <div class="fin-head">
            Raise an adjustment
            <span class="fin-note" style="font-weight: 400; margin-left: auto;">Drafts only — nothing is issued, mirrored or refunded until approved elsewhere</span>
        </div>
        <div class="fin-body">
            @if ($actions['credit_note'])
                <form method="POST" action="{{ route('admin.finance.invoices.credit-notes', $document->id) }}" class="mb-3">
                    @csrf
                    <h5 class="font-weight-bold" style="font-size: 14px;">Credit note</h5>
                    <div class="form-row">
                        <div class="form-group col-md-3">
                            <label for="cn_reason">Reason</label>
                            <select class="form-control" id="cn_reason" name="reason" required>
                                @foreach ($drafting['reasons'] as $reason)
                                    <option value="{{ $reason }}">{{ str_replace('_', ' ', $reason) }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="form-group col-md-3">
                            <label for="cn_settlement">Settlement</label>
                            <select class="form-control" id="cn_settlement" name="settlement" required>
                                @foreach ($drafting['settlements'] as $settlement)
                                    <option value="{{ $settlement }}">{{ str_replace('_', ' ', $settlement) }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="form-group col-md-4">
                            <label for="cn_memo">Memo</label>
                            <input class="form-control" id="cn_memo" name="memo" maxlength="2000" placeholder="Why is this being credited?">
                        </div>
                        <div class="form-group col-md-2">
                            <label for="cn_queue">Submit now</label>
                            <select class="form-control" id="cn_queue" name="queue">
                                <option value="0">Keep as draft</option>
                                <option value="1">Send for approval</option>
                            </select>
                        </div>
                    </div>
                    <table class="fin-table">
                        <thead>
                            <tr>
                                <th>Invoice line</th>
                                <th class="fin-num">Gross</th>
                                <th class="fin-num">Still creditable</th>
                                <th class="fin-num">Credit this much</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($drafting['items'] as $item)
                                <tr>
                                    <td>{{ $item['description'] }}</td>
                                    <td class="fin-num">{{ $item['gross'] }}</td>
                                    <td class="fin-num">{{ $item['creditable'] }}</td>
                                    <td class="fin-num">
                                        @if ($item['available'])
                                            <input name="lines[{{ $loop->index }}][amount]" value="{{ old('lines.' . $loop->index . '.amount') }}"
                                                placeholder="0.00" style="width: 110px; border: 1px solid #d9d9d9; border-radius: 7px; padding: 4px 8px;">
                                            <input type="hidden" name="lines[{{ $loop->index }}][invoice_item_id]" value="{{ $item['id'] }}">
                                        @else
                                            <span class="fin-note">fully credited</span>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="4" class="fin-note">No stored invoice lines to credit.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                    <button type="submit" class="fin-btn fin-btn-solid" style="margin-top: 10px;">Draft credit note</button>
                </form>
            @endif

            @if ($actions['debit_note'])
                <form method="POST" action="{{ route('admin.finance.invoices.debit-notes', $document->id) }}" class="mb-3">
                    @csrf
                    <h5 class="font-weight-bold" style="font-size: 14px;">Debit note</h5>
                    <div class="form-row">
                        <div class="form-group col-md-2">
                            <label for="dn_reason">Reason</label>
                            <select class="form-control" id="dn_reason" name="reason" required>
                                @foreach ($drafting['debit_reasons'] as $reason)
                                    <option value="{{ $reason }}">{{ str_replace('_', ' ', $reason) }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="form-group col-md-2">
                            <label for="dn_charge">Charge type</label>
                            <select class="form-control" id="dn_charge" name="charge_type" required>
                                @foreach ($drafting['charge_types'] as $chargeType)
                                    <option value="{{ $chargeType }}">{{ str_replace('_', ' ', $chargeType) }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="form-group col-md-2">
                            <label for="dn_collection">Collect via</label>
                            <select class="form-control" id="dn_collection" name="collection_method" required>
                                @foreach ($drafting['collections'] as $collection)
                                    <option value="{{ $collection }}">{{ str_replace('_', ' ', $collection) }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="form-group col-md-2">
                            <label for="dn_amount">Amount</label>
                            <input class="form-control" id="dn_amount" name="amount" placeholder="0.00" maxlength="20" required>
                        </div>
                        <div class="form-group col-md-3">
                            <label for="dn_description">Description</label>
                            <input class="form-control" id="dn_description" name="description" maxlength="2000" required>
                        </div>
                        <div class="form-group col-md-1">
                            <label for="dn_queue">Submit</label>
                            <select class="form-control" id="dn_queue" name="queue">
                                <option value="0">Draft</option>
                                <option value="1">Queue</option>
                            </select>
                        </div>
                    </div>
                    <small class="text-muted d-block mb-2">
                        "next_invoice" adds the charge to the next consolidated invoice; "standalone" can be drafted
                        but not issued while standalone collection remains an open decision.
                    </small>
                    <button type="submit" class="fin-btn fin-btn-solid">Draft debit note</button>
                </form>
            @endif

            @if ($actions['refund'])
                <form method="POST" action="{{ route('admin.finance.invoices.refunds', $document->id) }}">
                    @csrf
                    <h5 class="font-weight-bold" style="font-size: 14px;">Refund</h5>
                    <div class="form-row">
                        <div class="form-group col-md-3">
                            <label for="rf_payment">Payment to refund</label>
                            <select class="form-control" id="rf_payment" name="payment_id" required>
                                @foreach ($drafting['payments'] as $payment)
                                    <option value="{{ $payment['id'] }}" @disabled(!$payment['available'])>
                                        {{ $payment['number'] }} — {{ $payment['amount'] }} ({{ $payment['refundable'] }} left)
                                    </option>
                                @endforeach
                            </select>
                        </div>
                        <div class="form-group col-md-2">
                            <label for="rf_amount">Amount</label>
                            <input class="form-control" id="rf_amount" name="amount" placeholder="0.00" maxlength="20" required>
                        </div>
                        <div class="form-group col-md-3">
                            <label for="rf_reason">Reason</label>
                            <select class="form-control" id="rf_reason" name="reason" required>
                                @foreach ($drafting['reasons'] as $reason)
                                    <option value="{{ $reason }}">{{ str_replace('_', ' ', $reason) }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="form-group col-md-3">
                            <label for="rf_description">Description</label>
                            <input class="form-control" id="rf_description" name="description" maxlength="2000" required>
                        </div>
                        <div class="form-group col-md-1">
                            <label for="rf_queue">Submit</label>
                            <select class="form-control" id="rf_queue" name="queue">
                                <option value="0">Draft</option>
                                <option value="1">Queue</option>
                            </select>
                        </div>
                    </div>
                    <small class="text-muted d-block mb-2">
                        Drafting a refund records an intention against the payment that was actually collected. The
                        money only moves when the refund is issued, and only up to what has not been given back yet.
                    </small>
                    <button type="submit" class="fin-btn fin-btn-solid">Draft refund</button>
                </form>
            @endif
        </div>
    </div>
@endif
@endsection
