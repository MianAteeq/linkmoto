<?php

namespace App\Services\Commercial;

use App\Models\Commercial\BusinessInvoice;
use App\Models\Commercial\InvoiceItem;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Presents a Motonos financial document as a printable PDF, from stored history only.
 *
 * The document does not need Stripe to be reachable: every figure it shows was frozen on the invoice and its
 * lines when the document was issued, which is exactly what makes it defensible as a VAT invoice. Stripe's own
 * PDF stays linked as hosted_invoice_url / invoice_pdf for the payment receipt side, while this PDF is the
 * document Motonos presents (the outstanding decision in section 24 of the specification).
 *
 * Amounts are formatted here rather than in the template so the Blade file holds no arithmetic: what the PDF
 * shows and what the ledger posted come from the same integers.
 */
class InvoicePdfService
{
    public const DIRECTORY = 'phase7/invoices';

    public function __construct(private readonly FinancialSettings $settings)
    {
    }

    /** @return array<string, mixed> the whole display contract of a document, ready for the template */
    public function data(BusinessInvoice $document): array
    {
        $currency = strtoupper((string) $document->currency);
        $items = InvoiceItem::query()->where('invoice_id', $document->id)->orderBy('id')->get();

        $lines = $items->map(fn (InvoiceItem $item) => [
            'description' => (string) ($item->description ?: str_replace('_', ' ', $item->charge_type)),
            'charge_type' => (string) $item->charge_type,
            'quantity' => rtrim(rtrim(number_format((float) $item->quantity, 4), '0'), '.') ?: '1',
            'unit' => $this->money((int) $item->unit_amount, $currency),
            'original' => $this->money((int) $item->original_amount, $currency),
            'discount' => $this->money(-(int) $item->discount_amount, $currency),
            'net' => $this->money((int) $item->net_amount, $currency),
            'tax' => $this->money((int) $item->tax_amount, $currency),
            'gross' => $this->money((int) $item->gross_amount, $currency),
            'rate' => $this->rate((int) $item->tax_rate_bps),
            'classification' => str_replace('_', ' ', (string) $item->tax_classification),
            'period' => $item->service_period_start && $item->service_period_end
                ? CarbonImmutable::parse($item->service_period_start)->toDateString() . ' - ' . CarbonImmutable::parse($item->service_period_end)->toDateString()
                : '',
            // How the figure was arrived at, printed on the document so a customer can check it without asking.
            'basis' => (string) (((array) $item->metadata)['calculation'] ?? ''),
        ])->all();

        $totals = [
            'subtotal' => $this->money((int) $document->subtotal_minor, $currency),
            'discount' => $this->money(-(int) $document->discount_minor, $currency),
            'net' => $this->money((int) $document->net_minor, $currency),
            'tax' => $this->money((int) $document->tax_minor, $currency),
            'total' => $this->money((int) $document->total_minor, $currency),
            'credit' => $this->money((int) $document->credit_applied_minor, $currency),
            'paid' => $this->money((int) $document->paid_minor, $currency),
            'due' => $this->money((int) $document->remaining_minor, $currency),
        ];

        $snapshot = (array) $document->tax_snapshot;

        return [
            'document' => $document,
            'kind' => ucfirst((string) $document->invoice_kind) . ' invoice',
            'number' => (string) ($document->number ?: 'DRAFT-' . $document->id),
            'numbered_by' => $document->number_source === 'stripe' ? 'Stripe' : 'Motonos',
            'currency' => $currency,
            'status' => (string) $document->status,
            'issued' => $this->date($document->issued_at ?: $document->created_at),
            'finalized' => $this->date($document->finalized_at),
            'due' => $this->date($document->due_date),
            'period' => $document->period_start && $document->period_end
                ? $this->date($document->period_start) . ' - ' . $this->date($document->period_end)
                : '',
            'supplier' => (array) $document->supplier_snapshot ?: $this->settings->supplierSnapshot(),
            'customer' => (array) $document->customer_snapshot,
            'lines' => $lines,
            'totals' => $totals,
            'tax' => [
                // One row per classification and rate, which is what a VAT return needs to see.
                'summary' => array_map(fn (array $row) => [
                    'classification' => str_replace('_', ' ', (string) ($row['classification'] ?? 'outside_scope')),
                    'rate' => $this->rate((int) ($row['rate_bps'] ?? 0)),
                    'net' => $this->money((int) ($row['net_minor'] ?? 0), $currency),
                    'tax' => $this->money((int) ($row['tax_minor'] ?? 0), $currency),
                    'gross' => $this->money((int) ($row['gross_minor'] ?? 0), $currency),
                    'lines' => (int) ($row['lines'] ?? 0),
                ], array_values($snapshot['by_classification'] ?? [])),
                'mode' => (string) ($snapshot['mode'] ?? $this->settings->pricingMode()),
                'policy' => (string) ($snapshot['policy_version'] ?? ''),
                'needs_approval' => (bool) ($snapshot['needs_approval'] ?? false),
                'lines' => (int) ($snapshot['lines'] ?? count($lines)),
                'registered' => $this->settings->vatRegistered(),
                'number' => $this->settings->get('supplier.vat_number'),
            ],
            'payments' => $this->payments($document, $currency),
        ];
    }

    /** The rendered HTML. Kept public so the on-screen invoice page and the PDF use one template. */
    public function html(BusinessInvoice $document): string
    {
        return view('vender::finance.invoice', $this->data($document))->render();
    }

    /**
     * Present the document to a person: the same rendered PDF that `store()` files, streamed to the browser.
     * Kept here rather than in the controller so the admin page, the business portal and the stored copy can
     * never drift apart into three renderings of one document.
     */
    public function response(BusinessInvoice $document, string $disposition = 'inline'): \Illuminate\Http\Response
    {
        $pdf = $this->render($document);

        if ($pdf === null) {
            throw new \RuntimeException('Invoice ' . $document->id . ' could not be rendered as a PDF.');
        }

        $filename = $this->filename($document);

        return $disposition === 'attachment' ? $pdf->download($filename) : $pdf->stream($filename);
    }

    /**
     * Write the PDF next to the document. A filesystem or rendering failure is reported rather than allowed to
     * invalidate a financially correct document, so the caller gets null and keeps the Stripe PDF link.
     */
    public function store(BusinessInvoice $document): ?string
    {
        try {
            $pdf = $this->render($document);
            if ($pdf === null) {
                return null;
            }

            $path = self::DIRECTORY . '/' . $this->filename($document);
            Storage::disk('local')->put($path, $pdf->output());

            return $path;
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }
    }

    /**
     * The one place the template is turned into a paginated PDF: A4, with the page footer drawn on the canvas so a
     * multi-page VAT invoice still says which page of how many it is.
     *
     * @return \Barryvdh\DomPDF\PDF|null null when rendering is unavailable, which callers treat as "keep the Stripe PDF"
     */
    private function render(BusinessInvoice $document): ?\Barryvdh\DomPDF\PDF
    {
        try {
            $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('vender::finance.invoice', $this->data($document))
                ->setPaper('a4');
            $pdf->render();
            $canvas = $pdf->getDomPDF()->getCanvas();
            $canvas->page_text(265, 816, 'Page {PAGE_NUM} of {PAGE_COUNT}',
                $pdf->getDomPDF()->getFontMetrics()->getFont('Helvetica'), 9, [0, 0, 0]);

            return $pdf;
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }
    }

    /** @return array<int, array<string, string>> credit and other settlement lines shown under the totals */
    private function payments(BusinessInvoice $document, string $currency): array
    {
        $outstanding = (int) $document->total_minor - (int) $document->credit_applied_minor - (int) $document->paid_minor;

        $rows = [];
        if ((int) $document->credit_applied_minor > 0) {
            $rows[] = ['label' => 'Account credit applied', 'amount' => $this->money(-(int) $document->credit_applied_minor, $currency)];
        }
        if ((int) $document->paid_minor > 0) {
            $rows[] = ['label' => 'Paid', 'amount' => $this->money(-(int) $document->paid_minor, $currency)];
        }
        $rows[] = [
            'label' => $outstanding > 0 ? 'Amount due' : 'Balance settled',
            'amount' => $this->money(max(0, $outstanding), $currency),
        ];

        return $rows;
    }

    private function filename(BusinessInvoice $document): string
    {
        return preg_replace('/[^A-Za-z0-9_-]/', '-', (string) ($document->number ?: 'invoice-' . $document->id)) . '.pdf';
    }

    private function money(int $minor, string $currency): string
    {
        $sign = $minor < 0 ? '-' : '';

        return $sign . ($currency === 'GBP' ? '£' : $currency . ' ') . number_format(abs($minor) / 100, 2);
    }

    private function rate(int $bps): string
    {
        return $bps <= 0 ? 'No VAT' : rtrim(rtrim(number_format($bps / 100, 2), '0'), '.') . '%';
    }

    private function date($value): string
    {
        return $value ? CarbonImmutable::parse($value)->toDateString() : '';
    }
}
