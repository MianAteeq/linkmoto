{{--
    The business-facing statement (section 44). Every figure arrives as a string from
    SubscriptionStatementService::data(), the same call the PDF and the CSV make, so the screen, the download and
    the filed copy cannot disagree. Nothing on this page can change a balance.
--}}
@extends('frontend::register-portal.commercial-documents-layout', ['docTitle' => 'Account statement', 'docActive' => 'statement'])

@section('billing-body')
    @if ($blocked !== '')
        <section class="card mb-0">
            <div class="card-body">
                <h4 class="billing-section-title">Statement unavailable</h4>
                <p class="billing-note mb-0">{{ $blocked }}</p>
                <p class="mt-3 mb-0"><a class="billing-invoice-action" href="{{ route('vender.commercial.billing') }}">Back to subscription</a></p>
            </div>
        </section>
    @else
        <section class="card mb-2">
            <div class="card-body">
                <div class="d-flex flex-wrap justify-content-between align-items-center mb-3" style="gap: 12px;">
                    <div>
                        <span class="billing-pill billing-pill--warning mb-2">Account statement</span>
                        <h4 class="billing-section-title mb-0">{{ $reference }}</h4>
                        <span class="text-muted" style="font-size: 13.5px;">Prepared {{ \Illuminate\Support\Carbon::parse($generated_at)->setTimezone('Europe/London')->format('j M Y, H:i') }} UK &middot; {{ $currency }}</span>
                    </div>
                    @if ($downloads !== [])
                        <div class="billing-actions">
                            <a class="btn btn-dark" href="{{ $downloads['pdf'] }}">Download PDF</a>
                            <a class="btn btn-outline-secondary" href="{{ $downloads['csv'] }}">Export CSV</a>
                        </div>
                    @endif
                </div>

                <form class="billing-filters pt-2 border-top" method="GET" action="{{ route('vender.commercial.statement.index') }}">
                    <div>
                        <label for="from">From</label>
                        <input class="form-control" type="date" id="from" name="from" value="{{ $filters['from'] ?? '' }}">
                    </div>
                    <div>
                        <label for="to">To</label>
                        <input class="form-control" type="date" id="to" name="to" value="{{ $filters['to'] ?? '' }}">
                    </div>
                    <div class="billing-check">
                        <input class="form-check-input" type="checkbox" id="open_items_only" name="open_items_only" value="1"
                            @checked(!empty($filters['open_items_only']))>
                        <label class="mb-0 text-reset" for="open_items_only">Only unpaid documents</label>
                    </div>
                    <button class="btn btn-dark" type="submit">Apply</button>
                    @if (($filters['from'] ?? '') !== '' || ($filters['to'] ?? '') !== '' || !empty($filters['open_items_only']))
                        <a class="billing-invoice-action" href="{{ route('vender.commercial.statement.index') }}">Clear filters</a>
                    @endif
                </form>
                <p class="text-muted mt-3 mb-0" style="font-size: 13.5px;">
                    Showing {{ $from ?: 'the beginning of your account' }} to {{ $to ?: 'today' }}. PDF and CSV exports match these filters.
                </p>
            </div>
        </section>

        <section class="card mb-2">
            <div class="card-body">
                <h4 class="billing-section-title">Balance summary</h4>
                <dl class="billing-metrics billing-metrics--4">
                    <div class="billing-metric"><dt>Opening owed</dt><dd>{{ $opening_text['owed'] }}</dd></div>
                    <div class="billing-metric"><dt>Charged</dt><dd>{{ $totals_text['charged'] }}</dd></div>
                    <div class="billing-metric"><dt>Settled</dt><dd>{{ $totals_text['settled'] }}</dd></div>
                    <div class="billing-metric billing-metric--highlight"><dt>Balance owed now</dt><dd>{{ $closing_text['owed'] }}</dd></div>
                </dl>
                <div class="billing-credit-strip">
                    <span>Credit granted: <strong>{{ $totals_text['granted'] }}</strong></span>
                    <span>Credit spent: <strong>{{ $totals_text['spent'] }}</strong></span>
                    <span>Credit balance held: <strong>{{ $closing_text['credit'] }}</strong></span>
                </div>
            </div>
        </section>

        <section class="card mb-2">
            <div class="card-body">
                <h4 class="billing-section-title">Movements</h4>
                <div class="table-responsive billing-table-scroll" role="region" aria-label="Statement movements" tabindex="0">
                    <table class="table billing-table">
                        <thead>
                            <tr>
                                <th scope="col">Date</th>
                                <th scope="col">Reference</th>
                                <th scope="col">Details</th>
                                <th scope="col" class="billing-currency">Charge</th>
                                <th scope="col" class="billing-currency">Payment</th>
                                <th scope="col" class="billing-currency">Credit</th>
                                <th scope="col" class="billing-currency">Balance</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr>
                                <td>{{ $from ?: '-' }}</td>
                                <td class="text-muted">&mdash;</td>
                                <td>Opening balance</td>
                                <td class="billing-currency"></td>
                                <td class="billing-currency"></td>
                                <td class="billing-currency">{{ $opening_text['credit'] }}</td>
                                <td class="billing-currency">{{ $opening_text['owed'] }}</td>
                            </tr>
                            @forelse ($rows as $row)
                                <tr>
                                    <td>{{ $row['date'] }}</td>
                                    <td>
                                        @if ($row['href'] !== '')
                                            <a class="billing-invoice-action" href="{{ $row['href'] }}">{{ $row['reference'] ?: 'View' }}</a>
                                        @else
                                            <span class="text-muted">{{ $row['reference'] ?: '&mdash;' }}</span>
                                        @endif
                                    </td>
                                    <td>
                                        <div>{{ $row['description'] }}</div>
                                        <div class="billing-detail">
                                            {{ ucfirst(str_replace('_', ' ', $row['document_type'])) }}
                                            @if ($row['lane'] === 'credit') &middot; account credit @endif
                                        </div>
                                    </td>
                                    <td class="billing-currency">{{ $row['charge_text'] }}</td>
                                    <td class="billing-currency">{{ $row['payment_text'] }}</td>
                                    <td class="billing-currency">{{ $row['credit_text'] }}</td>
                                    <td class="billing-currency">{{ $row['lane'] === 'owed' ? $row['balance_text'] : '' }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="7">No charges, payments or credit movements fall inside this period.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                <p class="text-muted mb-0">{{ count($rows) }} {{ \Illuminate\Support\Str::plural('movement', count($rows)) }} listed for this period.</p>
            </div>
        </section>

        @if ($folded['groups'] > 0)
            <section class="card mb-2">
                <div class="card-body">
                    <h4 class="billing-section-title">Settled documents</h4>
                    <p class="billing-note mb-0">
                        {{ $folded['groups'] }} fully settled {{ $folded['groups'] === 1 ? 'document is' : 'documents are' }} not listed above.
                        Each one contributes a charge and a matching settlement, so leaving them out does not change
                        the balance shown.
                    </p>
                </div>
            </section>
        @endif

        @if (!empty($pendingCharges['items']))
            <section class="card mb-2">
                <div class="card-body">
                    <div class="d-flex flex-wrap justify-content-between align-items-center mb-2" style="gap: 8px;">
                        <h4 class="billing-section-title mb-0">Pending next-cycle charges</h4>
                        <span class="billing-pill billing-pill--warning">Not yet invoiced</span>
                    </div>
                    <p class="text-muted mb-3" style="font-size: 13.5px;">
                        These upcoming items have not been invoiced yet and are not included in <strong>Balance owed now</strong>.
                    </p>
                    <div class="table-responsive billing-table-scroll">
                        <table class="table billing-table mb-0">
                            <thead>
                                <tr>
                                    <th scope="col">Item</th>
                                    <th scope="col">Status</th>
                                    <th scope="col" class="billing-currency">Amount</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($pendingCharges['items'] as $item)
                                    <tr>
                                        <td>{{ $item['label'] }}</td>
                                        <td>
                                            <span class="billing-pill {{ str_contains($item['status'], 'Accrued') ? 'billing-pill--success' : 'billing-pill--warning' }}">
                                                {{ $item['status'] }}
                                            </span>
                                        </td>
                                        <td class="billing-currency"><strong>{{ $item['amount_text'] }}</strong></td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            </section>
        @endif

        <section class="card mb-0">
            <div class="card-body">
                <div class="d-flex flex-wrap justify-content-between align-items-center mb-2" style="gap: 8px;">
                    <h4 class="billing-section-title mb-0">Ledger verification</h4>
                    @if (! $balanced || $ledger_check['owed'] !== $closing['owed'] || $ledger_check['credit'] !== $closing['credit'])
                        <span class="billing-pill billing-pill--danger">Needs review</span>
                    @else
                        <span class="billing-pill billing-pill--success">Balanced</span>
                    @endif
                </div>
                @if (! $balanced || $ledger_check['owed'] !== $closing['owed'] || $ledger_check['credit'] !== $closing['credit'])
                    <p class="billing-note mb-3">
                        This statement does not agree with the ledger. Contact Motonos billing and quote reference
                        <strong>{{ $reference }}</strong> &mdash; we would rather find the difference than have you pay it.
                    </p>
                @else
                    <p class="text-muted mb-2">Opening balance plus every movement listed above equals the closing balance, and both agree with the account ledger.</p>
                @endif
                <p class="text-muted mb-0" style="font-size: 13.5px;">
                    A statement reports what has happened to your account; it is not an invoice and asks for no payment.
                </p>
            </div>
        </section>
    @endif
@endsection
