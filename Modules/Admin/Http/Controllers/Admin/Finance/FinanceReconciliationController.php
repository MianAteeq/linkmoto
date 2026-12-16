<?php

namespace Modules\Admin\Http\Controllers\Admin\Finance;

use App\Services\Commercial\AdjustmentActor;
use App\Services\Commercial\PaymentReconciliationService;
use App\Services\Commercial\Phase7Gates;
use Illuminate\Http\Request;
use Throwable;

/**
 * The reconciliation desk: where Motonos and Stripe disagree, with both sides quoted verbatim.
 *
 * The rule this page is built around is that a sweep describes a disagreement and a person closes it. So the only
 * writes reachable here are `review`, `dismiss` and `correct`, each of which needs a note and the Reconciliation
 * permission, and `correct` additionally refuses while the comparison still reproduces. There is no button that
 * edits an invoice to match Stripe, because Stripe is not automatically the side that is right.
 *
 * `run` is the same sweep the hourly job performs; it is offered here so an operator can check a single business or
 * invoice after fixing something, rather than waiting for the schedule to prove the fix worked.
 */
class FinanceReconciliationController extends FinanceController
{
    public function index(Request $request, PaymentReconciliationService $reconciliation, Phase7Gates $gates)
    {
        $this->authorizeFinance(PaymentReconciliationService::PERMISSION);

        $filters = [
            'limit' => min(500, max(1, (int) $request->query('limit', 100))),
        ];

        foreach (['status', 'type', 'severity'] as $key) {
            if ($request->filled($key)) {
                $filters[$key] = (string) $request->query($key);
            }
        }

        if ($request->filled('business_id')) {
            $filters['business_id'] = (int) $request->query('business_id');
        }

        $findings = $reconciliation->open($filters);
        $names = $this->businessNames(array_column($findings, 'business_id'));
        $currency = $this->currency();

        return view('admin::admin.finance.reconciliation', [
            'title' => 'Reconciliation',
            'rows' => array_map(fn (object $row) => [
                'id' => (int) $row->id,
                'type' => (string) $row->type,
                'dimension' => $this->label($this->dimensionFor((string) $row->type)),
                'severity' => (string) $row->severity,
                'status' => (string) $row->status,
                'business' => $row->business_id === null ? '—' : ($names[(int) $row->business_id] ?? ('Business #' . $row->business_id)),
                'document' => $this->label((string) $row->document_type) . ' #' . (int) $row->document_id,
                'reference' => (string) ($row->stripe_reference ?: '—'),
                'field' => (string) ($row->field ?: '—'),
                'local' => $this->value((string) ($row->local_value ?? ''), $currency),
                'stripe' => $this->value((string) ($row->stripe_value ?? ''), $currency),
                'detail' => (string) ($row->detail ?? ''),
                'noted' => (string) ($row->resolution_note ?? ''),
                'found' => $this->dateTime($row->created_at),
                'resolved' => $this->dateTime($row->resolved_at),
                'closable' => in_array((string) $row->status, ['open', 'reviewing'], true),
            ], $findings),
            'counts' => $reconciliation->counts(),
            'total' => array_sum($reconciliation->counts()),
            'types' => PaymentReconciliationService::TYPES,
            'dimensions' => PaymentReconciliationService::DIMENSIONS,
            'statuses' => PaymentReconciliationService::STATUSES,
            'severities' => ['critical', 'warning', 'notice'],
            'filters' => [
                'status' => (string) $request->query('status', ''),
                'type' => (string) $request->query('type', ''),
                'severity' => (string) $request->query('severity', ''),
                'business_id' => (string) $request->query('business_id', ''),
                'limit' => (string) $filters['limit'],
            ],
            'ledger' => $gates->open('invoice_ledger'),
            'missing' => $gates->outstanding('invoice_ledger'),
            'live' => $this->stripe() !== null,
        ]);
    }

    /**
     * Sweep now, optionally scoped. Findings are recorded, never fixed, and the flash report says how much of the
     * sweep could not be answered - a Stripe outage is not evidence that a document is missing.
     */
    public function run(Request $request, PaymentReconciliationService $reconciliation, Phase7Gates $gates)
    {
        $this->authorizeFinance(PaymentReconciliationService::PERMISSION);
        abort_unless($gates->open('invoice_ledger'), 503,
            'Reconciliation needs the ledger gate. Missing approval: ' . implode(', ', $gates->outstanding('invoice_ledger')) . '.');

        $stripe = $this->stripe();
        if ($stripe === null) {
            return back()->with('error', 'No Stripe key is configured, so the two sides cannot be compared. Findings on file stay as they are.');
        }

        $data = $request->validate([
            'business_id' => ['nullable', 'integer', 'min:1'],
            'invoice_id' => ['nullable', 'integer', 'min:1'],
            'dimensions' => ['nullable', 'array'],
            'dimensions.*' => ['in:' . implode(',', PaymentReconciliationService::DIMENSIONS)],
        ]);

        $filters = array_values(array_filter([
            'business_id' => isset($data['business_id']) ? (int) $data['business_id'] : null,
            'invoice_id' => isset($data['invoice_id']) ? (int) $data['invoice_id'] : null,
            'dimensions' => $data['dimensions'] ?? null,
        ], fn ($value) => $value !== null && $value !== []));

        try {
            $report = $reconciliation->run($stripe, $filters);
        } catch (Throwable $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', sprintf(
            'Sweep complete: %d disagreements found, %d new findings recorded, %d open in total%s.',
            $report['disagreements'],
            $report['recorded'],
            $report['open'],
            $report['unreachable'] > 0 ? ', ' . $report['unreachable'] . ' Stripe reads could not be answered' : ''
        ));
    }

    /**
     * Take responsibility for a finding. `review` keeps it live, `dismiss` closes it as understood, and `correct`
     * closes it only once the comparison stops reproducing - which the service re-checks against Stripe itself.
     */
    public function decide(Request $request, int $finding, PaymentReconciliationService $reconciliation, Phase7Gates $gates)
    {
        $this->authorizeFinance(PaymentReconciliationService::PERMISSION);

        $data = $request->validate([
            'action' => ['required', 'in:review,dismiss,correct'],
            'note' => ['required', 'string', 'max:2000'],
        ]);

        // Correcting needs a live comparison, so it needs the ledger gate; refusing before the try keeps a closed
        // gate a real 503 rather than a flash message that reads like a form error.
        if ($data['action'] === 'correct') {
            abort_unless($gates->open('invoice_ledger'), 503,
                'Marking a finding corrected needs the ledger gate to re-run the comparison. Missing approval: '
                . implode(', ', $gates->outstanding('invoice_ledger')) . '.');
        }

        $actor = $this->actor([PaymentReconciliationService::PERMISSION]);

        try {
            $row = match ($data['action']) {
                'review' => $reconciliation->review($finding, $actor, $data['note']),
                'dismiss' => $reconciliation->dismiss($finding, $actor, $data['note']),
                'correct' => $this->correct($reconciliation, $finding, $actor, $data['note']),
            };
        } catch (Throwable $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', 'Finding ' . (int) $row['id'] . ' is now "' . $row['status'] . '".');
    }

    /**
     * Maps a finding type back to the comparison it came from, so the list can be filtered by dimension. The
     * service's own lane table is the source; this page never invents a new category of disagreement.
     */
    private function dimensionFor(string $type): string
    {
        return match ($type) {
            'missing_local', 'missing_stripe', 'duplicate' => 'existence',
            'amount' => 'net',
            'discount' => 'discount',
            'vat' => 'vat',
            'booking_fee' => 'booking_fee',
            'settlement' => 'settlement',
            'refund' => 'refund',
            'credit' => 'credit',
            'status' => 'payment_status',
            'period' => 'period',
            'currency' => 'currency',
            'line_count' => 'line_count',
            'line_amount' => 'line_amount',
            'numbering' => 'numbering',
            default => '',
        };
    }

    /**
     * Both sides of a finding as stored. A pure integer is printed as money, because almost every disagreement is
     * about an amount; anything else is shown exactly as recorded, including JSON.
     */
    private function value(string $raw, string $currency): string
    {
        if ($raw === '') {
            return '—';
        }

        return preg_match('/^-?\d+$/', $raw) ? $this->money((int) $raw, $currency) . ' (' . $raw . ')' : $raw;
    }

    /** @return array<string, mixed> the finding row as it stands after the closure */
    private function correct(PaymentReconciliationService $reconciliation, int $finding, AdjustmentActor $actor, string $note): array
    {
        $stripe = $this->stripe();

        if ($stripe === null) {
            throw new \RuntimeException('No Stripe key is configured, so this comparison cannot be re-run and the finding cannot be marked corrected. Dismiss it with the reason instead.');
        }

        return $reconciliation->correct($stripe, $finding, $actor, $note);
    }
}
