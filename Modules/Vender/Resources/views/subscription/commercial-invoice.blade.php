@extends($forPdf ? 'vender::subscription.commercial-invoice-pdf' : 'vender::layouts.master')

@section('css_custom')
    <style>
        .invoice-document { max-width: 994px; margin: 0 auto 28px; padding: clamp(20px, 4vw, 42px); background: #fff; color: #111; font: 16px/1.45 Arial, sans-serif; }
        .invoice-document h2 { margin: 0; color: inherit; font-size: 32px; font-weight: 700; }
        .invoice-document h3 { margin: 0 0 8px; color: inherit; font-size: 15px; font-weight: 700; text-transform: uppercase; }
        .invoice-document .invoice-columns { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 16px clamp(20px, 7vw, 80px); }
        .invoice-document .invoice-masthead { display: grid; grid-template-columns: 43fr 35fr 22fr; gap: 12px; margin-bottom: clamp(28px, 6vw, 60px); }
        .invoice-document .invoice-issuer, .invoice-document .invoice-contact { font-size: 13px; line-height: 1.35; overflow-wrap: anywhere; }
        .invoice-document .invoice-contact p { margin: 0; }
        .invoice-document .invoice-address { white-space: pre-line; }
        .invoice-document .invoice-parties { grid-template-columns: 57fr 43fr; gap: 16px; }
        .invoice-document .invoice-rule { padding-top: 14px; margin-top: 16px; border-top: 1px solid #111; }
        .invoice-document dl { margin-bottom: 0; }
        .invoice-document .invoice-meta { display: grid; grid-template-columns: max-content minmax(0, 1fr); gap: 4px 14px; }
        .invoice-document .invoice-meta dt { font-weight: 400; }
        .invoice-document dd { margin: 0; overflow-wrap: anywhere; }
        .invoice-document .invoice-balance { margin: 8px 0 0; font-size: 16px; font-weight: 700; }
        .invoice-document .invoice-balance small { display: block; font-weight: 700; }
        .invoice-document .invoice-balance + .invoice-rule { margin-top: 8px; }
        .invoice-document .invoice-plan-details { grid-template-columns: minmax(90px, 16%) minmax(0, 1fr); }
        .invoice-document .invoice-line { display: flex; justify-content: space-between; gap: 12px; padding: 8px 0; border-bottom: 1px solid #bdbdbd; }
        .invoice-document .invoice-line:last-child { border-bottom: 0; }
        .invoice-document .invoice-line dd { text-align: right; font-variant-numeric: tabular-nums; }
        .invoice-document .invoice-actions { display: flex; flex-wrap: wrap; gap: 8px; }
        .invoice-document .invoice-actions .btn { background: #000; border-color: #000; color: #fff; }
        .invoice-document .invoice-items { width: 100%; border-collapse: collapse; }
        .invoice-document .invoice-items th, .invoice-document .invoice-items td { border-bottom: 1px solid #bdbdbd; padding: 8px 0; text-align: left; }
        .invoice-document .invoice-items .invoice-number { text-align: right; padding-left: 8px; }
        .invoice-document .invoice-items tr > :last-child { text-align: right; white-space: nowrap; padding-left: 12px; }
        @media (max-width: 620px) {
            .invoice-document .invoice-columns,
            .invoice-document .invoice-masthead { grid-template-columns: minmax(0, 1fr); }
        }
    </style>
@endsection

@section('header')
    <div class="content-header bg-white">
        <div class="px-2 pt-1 pb-2 border-bottom">
            <h3>Business subscription invoice</h3>
            <a href="{{ route('vender.invoice.index') }}">Back to invoices</a>
        </div>
    </div>
@endsection

@section('content')
    @php
        $currency = strtoupper($invoice->currency);
        $money = fn ($amount) => ($amount < 0 ? '−' : '') . ($currency === 'GBP' ? '£' : $currency . ' ') . number_format(abs($amount) / 100, 2);
        $date = fn ($value) => \Illuminate\Support\Carbon::parse($value)->format('j M Y');
        $stripeDate = fn ($timestamp) => \Illuminate\Support\Carbon::createFromTimestampUTC($timestamp)->format('j M Y');
        $issuer = config('commercial_billing.invoice_issuer', []);
        $total = $stripeInvoice?->total ?? $invoice->total_minor;
        $paid = $stripeInvoice?->amount_paid ?? $invoice->paid_minor;
        $remaining = $stripeInvoice?->amount_remaining ?? $invoice->remaining_minor;
        $status = $stripeInvoice?->status ?? $invoice->status;
        $net = $stripeInvoice?->total_excluding_tax ?? $invoice->subtotal_minor;
        $tax = $stripeInvoice?->tax ?? $invoice->tax_minor;
        $discounts = collect($stripeInvoice?->total_discount_amounts ?? [])->sum('amount');
        $taxRows = collect($stripeInvoice?->total_tax_amounts ?? []);
        $paymentMethod = $stripeInvoice?->default_payment_method ?? null;
        $scheduledDate = !empty($scheduledCollection?->collect_at)
            ? \Carbon\CarbonImmutable::parse($scheduledCollection->collect_at, 'UTC')->setTimezone('Europe/London')->format('j M Y, g:i a')
            : null;
        $statusLabel = $status === 'open'
            ? match ($scheduledCollection?->status ?? null) {
                'awaiting_date' => 'Awaiting payment date',
                'scheduled' => 'Payment scheduled',
                'review' => 'Payment needs attention',
                default => !empty($stripeInvoice?->due_date) && $stripeInvoice->due_date < time() ? 'Overdue' : 'Due',
            }
            : \Illuminate\Support\Str::headline($status);
        $itemNetAvailable = $items !== null && collect($items)->every(fn ($item) => $item->amount_excluding_tax !== null);
        $netMismatch = $itemNetAvailable && collect($items)->sum('amount_excluding_tax') - $discounts !== $net;
        $linePeriod = null;
        foreach ($items ?? [] as $it) {
            if (!empty($it->period?->start) && !empty($it->period?->end) && $it->period->start < $it->period->end) {
                $linePeriod = $it->period;
                break;
            }
        }
        $displayStart = ($invoice->period_start && $invoice->period_end && $invoice->period_start === $invoice->period_end && $linePeriod)
            ? $stripeDate($linePeriod->start)
            : ($invoice->period_start ? $date($invoice->period_start) : null);
        $displayEnd = ($invoice->period_start && $invoice->period_end && $invoice->period_start === $invoice->period_end && $linePeriod)
            ? $stripeDate($linePeriod->end)
            : ($invoice->period_end ? $date($invoice->period_end) : null);
    @endphp
    <article class="invoice-document" aria-label="Business subscription invoice">
        <header class="invoice-masthead">
            <h2>Motonos</h2>
            <div class="invoice-issuer">
                <strong>{{ config('commercial_billing.merchant_name') ?: 'Archizapp Ltd trading as Motonos' }}</strong>
                @if (!empty($issuer['registered_office']))
                    <div>Registered office address:</div>
                    <div class="invoice-address">{{ $issuer['registered_office'] }}</div>
                @endif
                @if (!empty($issuer['company_number']))<div>Registered in England &amp; Wales no: {{ $issuer['company_number'] }}</div>@endif
                @if (!empty($issuer['vat_number']))<div>UK VAT No: {{ $issuer['vat_number'] }}</div>@endif
            </div>
            <div class="invoice-contact">
                @if (!empty($issuer['website']))<p><strong>W:</strong>&nbsp;{{ $issuer['website'] }}</p>@endif
                @if (!empty($issuer['email']))<p><strong>E:</strong>&nbsp;{{ $issuer['email'] }}</p>@endif
            </div>
        </header>
        <div class="invoice-columns invoice-parties">
            <section>
                <h3>Bill to</h3>
                @php($address = $stripeInvoice?->customer_address ?? null)
                <p class="mb-0">
                    {{ ($stripeInvoice?->customer_name ?? null) ?: auth()->user()->name }}
                    @foreach ([$address?->line1, $address?->line2, $address?->city, $address?->state, $address?->postal_code, $address?->country] as $part)
                        @if ($part)<br>{{ $part }}@endif
                    @endforeach
                </p>
            </section>
            <section>
                <h3>Invoice</h3>
                <dl class="invoice-meta">
                    <dt>Invoice number</dt><dd>{{ $invoice->number ?: 'Pending' }}</dd>
                    @if (!empty($stripeInvoice?->status_transitions?->finalized_at))
                        <dt>Invoice date</dt><dd>{{ $stripeDate($stripeInvoice->status_transitions->finalized_at) }}</dd>
                    @endif
                    @if ($displayStart && $displayEnd)
                        <dt>Billing period</dt><dd>{{ $displayStart }} to {{ $displayEnd }}</dd>
                    @endif
                    @if ($invoice->paid_at)
                        <dt>Payment date</dt><dd>{{ $date($invoice->paid_at) }}</dd>
                    @endif
                    @if ($scheduledDate)
                        <dt>Scheduled payment</dt><dd>{{ $scheduledDate }} UK time</dd>
                    @endif
                    @if (!empty($stripeInvoice?->due_date))
                        <dt>Due date</dt><dd>{{ $stripeDate($stripeInvoice->due_date) }}</dd>
                    @endif
                    <dt>Status</dt><dd>{{ $statusLabel }}</dd>
                </dl>
            </section>
        </div>
        <div class="invoice-balance">
            <small>Invoice total including tax</small>
            {{ $money($total) }}
            @if ($paymentMethod instanceof \Stripe\PaymentMethod && $paymentMethod->type === 'card')
                <span class="ml-1">Card</span>
            @elseif ($paymentMethod instanceof \Stripe\PaymentMethod && in_array($paymentMethod->type, ['bacs_debit', 'sepa_debit'], true))
                <span class="ml-1">Direct Debit</span>
            @endif
        </div>
        <section class="invoice-rule">
            <h3>Subscription details</h3>
            <dl class="invoice-meta invoice-plan-details">
                @if ($invoicePlan)
                    <dt>Plan</dt><dd>{{ $invoicePlan->name }}</dd>
                    @if ($invoicePlan->products->isNotEmpty())
                        <dt>Products</dt><dd>{{ $invoicePlan->products->pluck('name')->join(', ') }}</dd>
                    @endif
                    @php($invoiceInterval = collect($items)->map(fn ($item) => $item->price?->recurring?->interval)->filter()->unique()->values())
                    @if ($invoiceInterval->count() === 1)
                        <dt>Billing</dt><dd>{{ $invoiceInterval->first() === 'day' ? 'Daily' : 'Monthly' }}</dd>
                    @endif
                @else
                    <dt>Subscription</dt><dd>C-{{ $invoice->business_subscription_id }}</dd>
                @endif
            </dl>
        </section>
        <section class="invoice-rule">
            <h3>Invoice items</h3>
            @if ($items === null)
                <p class="mb-0">Item details are unavailable here. See the original invoice PDF when available.</p>
            @elseif ($items === [])
                <p class="mb-0">This invoice has no line items.</p>
            @else
                <table class="invoice-items">
                    <thead><tr><th scope="col">Description</th><th scope="col" class="invoice-number">Qty</th><th scope="col" class="invoice-number">Unit price</th><th scope="col">{{ $itemNetAvailable ? 'Net (excl. tax)' : 'Line amount' }}</th></tr></thead>
                    <tbody>
                        @foreach ($items as $item)
                            @php($unit = $item->unit_amount_excluding_tax ?? null)
                            <tr>
                                <td>{{ $item->description ?: 'Invoice item' }}</td>
                                <td class="invoice-number">{{ $item->quantity ?? '—' }}</td>
                                <td class="invoice-number">{{ $unit !== null ? $money($unit) : '—' }}</td>
                                <td>{{ $money($itemNetAvailable ? $item->amount_excluding_tax : $item->amount) }}</td>
                            </tr>
                        @endforeach
                        @if ($discounts && $itemNetAvailable && !$netMismatch)
                            <tr><td colspan="3">Invoice discounts</td><td>{{ $money(-$discounts) }}</td></tr>
                        @endif
                    </tbody>
                    <tfoot><tr><th scope="row" colspan="3">Net total</th><td>{{ $money($net) }}</td></tr></tfoot>
                </table>
                @if ($netMismatch || $net + $tax !== $total)
                    <p>Invoice line items and adjustments require reconciliation. The recorded Stripe totals are shown below.</p>
                @endif
            @endif
        </section>
        <div class="invoice-columns invoice-rule">
            <section>
                <h3>VAT / tax breakdown</h3>
                <table class="invoice-items">
                    <thead><tr><th scope="col">Tax rate</th><th scope="col" class="invoice-number">Net</th><th scope="col">Tax</th></tr></thead>
                    <tbody>
                        @foreach ($taxRows as $row)
                            <tr>
                                <td>{{ $row->tax_rate instanceof \Stripe\TaxRate ? $row->tax_rate->display_name . ' (' . $row->tax_rate->percentage . '%)' : 'Tax' }}</td>
                                <td class="invoice-number">{{ $row->taxable_amount === null ? '—' : $money($row->taxable_amount) }}</td>
                                <td>{{ $money($row->amount) }}</td>
                            </tr>
                        @endforeach
                        <tr>
                            <th scope="row">{{ $taxRows->isEmpty() && !$tax ? 'No tax charged' : 'Total' }}</th>
                            <td class="invoice-number">{{ $money($net) }}</td>
                            <td>{{ $money($tax) }}</td>
                        </tr>
                    </tbody>
                </table>
            </section>
            <section>
                <h3>Original invoice total</h3>
                <dl>
                    <div class="invoice-line"><dt>Net total</dt><dd>{{ $money($net) }}</dd></div>
                    <div class="invoice-line"><dt>Tax</dt><dd>{{ $money($tax) }}</dd></div>
                    <div class="invoice-line"><dt>Total including tax</dt><dd>{{ $money($total) }}</dd></div>
                    <div class="invoice-line"><dt>Payments received</dt><dd>{{ $money($paid) }}</dd></div>
                    <div class="invoice-line"><dt>Outstanding balance</dt><dd>{{ $money($remaining) }}</dd></div>
                </dl>
            </section>
        </div>
        @unless ($forPdf)
        <div class="invoice-rule invoice-actions">
            <a class="btn btn-dark mb-50 mr-50" href="{{ route('vender.commercial.invoice.pdf', $invoice->id) }}">Download invoice PDF</a>
            @if ($invoice->status === 'open' && $invoice->remaining_minor > 0 && $invoice->hosted_invoice_url)
                <a class="btn btn-dark mb-50" href="{{ $invoice->hosted_invoice_url }}" rel="noopener">Pay invoice</a>
            @endif
        </div>
        @endunless
    </article>
@endsection
