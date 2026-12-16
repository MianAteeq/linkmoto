<?php

namespace Modules\Admin\Http\Controllers\Admin\Finance;

use App\Services\Commercial\FinancialAdjustmentService;
use App\Services\Commercial\Phase7Gates;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The approval queue: every drafted or pending money document in one list, regardless of which page created it.
 *
 * This page exists because separating raising from approving is only real if there is somewhere a second person
 * looks. Credit notes, debit notes and refunds each have their own register, but they share one state machine, so
 * the queue reads the shared table map from `FinancialAdjustmentService::documents()` instead of keeping its own -
 * when a fourth document type joins the lifecycle, it appears here without an edit.
 *
 * It writes nothing of its own. Approving and rejecting are the same service calls the document pages make, and the
 * self-approval rule lives in the service; this page only surfaces who raised each item so an approver can see why
 * their own request has no button.
 */
class FinanceAdjustmentController extends FinanceController
{
    /**
     * How each lifecycle document type is listed. Derived from the service's own map so the table names and the
     * create-permission labels cannot drift apart from the state machine; only the display vocabulary and the
     * amount column (which a payment row calls something else) live here.
     *
     * @var array<string, array{label: string, route: string, amount: string}>
     */
    private const PRESENTATION = [
        'credit_note' => ['label' => 'Credit note', 'route' => 'admin.finance.credit-notes.show', 'amount' => 'total_minor'],
        'debit_note' => ['label' => 'Debit note', 'route' => 'admin.finance.debit-notes.show', 'amount' => 'total_minor'],
        'refund' => ['label' => 'Refund', 'route' => 'admin.finance.refunds.show', 'amount' => 'amount_minor'],
    ];

    public function index(Request $request, Phase7Gates $gates)
    {
        $this->authorizeFinance(FinancialAdjustmentService::REQUEST);

        $status = in_array((string) $request->query('status'), ['draft', 'pending_approval'], true)
            ? (string) $request->query('status')
            : 'pending_approval';
        $wanted = array_key_exists((string) $request->query('type'), self::PRESENTATION)
            ? [(string) $request->query('type')]
            : array_keys(self::PRESENTATION);

        $items = [];
        $counts = [];

        foreach (FinancialAdjustmentService::documents() as $type => $document) {
            // The counts stay for every type even when the list is filtered, so the tabs never hide what they count.
            $counts[$type] = $this->tallies($document['table'], $type);

            if (! in_array($type, $wanted, true)) {
                continue;
            }

            foreach ($this->queue($document['table'], $type, $status) as $row) {
                $items[] = $row;
            }
        }

        // Oldest first within one severity-free queue: an approval is a judgement, not a race, and whoever has
        // waited longest is the item that was least likely to have been looked at already.
        usort($items, fn (array $a, array $b) => strcmp((string) $a['raised_at'], (string) $b['raised_at']));

        $names = $this->businessNames(array_column($items, 'business_id'));
        foreach ($items as $index => $item) {
            $items[$index]['business'] = $names[$item['business_id']] ?? ('Business #' . $item['business_id']);
        }

        return view('admin::admin.finance.adjustments', [
            'title' => 'Approval queue',
            'items' => $items,
            'counts' => $counts,
            'total' => array_sum(array_map('array_sum', $counts)),
            'status' => $status,
            'type' => (string) $request->query('type', ''),
            'types' => array_keys(self::PRESENTATION),
            'labels' => array_column(self::PRESENTATION, 'label'),
            'approvable' => $this->actor([FinancialAdjustmentService::APPROVE])->may(FinancialAdjustmentService::APPROVE),
            'me' => (int) (auth('admin')->user()->id ?? 0),
            'documents' => $gates->open('documents'),
            'missing' => $gates->outstanding('documents'),
        ]);
    }

    /**
     * Act on a queued document from the list. Delegates entirely to the lifecycle service, so the queue cannot be
     * a side door: the same permission check, the same no-self-approval rule and the same gate apply as on the
     * document's own page.
     */
    public function decide(Request $request, FinancialAdjustmentService $adjustments)
    {
        $this->authorizeFinance(FinancialAdjustmentService::REQUEST);

        $data = $request->validate([
            'type' => ['required', 'in:' . implode(',', array_keys(self::PRESENTATION))],
            'id' => ['required', 'integer', 'min:1'],
            'action' => ['required', 'in:submit,approve,reject,cancel,void'],
            'reason' => ['nullable', 'string', 'max:2000'],
        ]);

        // Approving (and voiding something that already took effect) needs the heavier permission, and the route
        // middleware only carries the request-side one because both decisions are made from this same page.
        if (in_array($data['action'], ['approve', 'reject', 'void'], true)) {
            $this->authorizeFinance(FinancialAdjustmentService::APPROVE);
        }

        return $this->lifecycle(
            $adjustments,
            $data['type'],
            (int) $data['id'],
            $data['action'],
            $this->actor([FinancialAdjustmentService::REQUEST, FinancialAdjustmentService::APPROVE]),
            $data['reason'] ?? null
        );
    }

    /**
     * One type's contribution to the queue.
     *
     * @return array<int, array<string, mixed>>
     */
    private function queue(string $table, string $type, string $status): array
    {
        if (! Schema::hasTable($table)) {
            return [];
        }

        $amount = self::PRESENTATION[$type]['amount'];
        $columns = array_values(array_unique(array_merge(
            ['id', 'business_id', 'status', 'created_at', 'currency', 'metadata'],
            [$amount],
            Schema::hasColumn($table, 'requested_by') ? ['requested_by'] : []
        )));

        return DB::table($table)
            ->select($columns)
            ->when($type === 'refund', fn ($query) => $query->where('transaction_type', 'refund'))
            ->where('status', $status)
            ->orderBy('created_at')
            ->orderBy('id')
            ->limit(100)
            ->get()
            ->map(fn (object $row) => [
                'type' => $type,
                'label' => self::PRESENTATION[$type]['label'],
                'route' => self::PRESENTATION[$type]['route'],
                'id' => (int) $row->id,
                'business_id' => (int) $row->business_id,
                'business' => '',
                'amount' => $this->money((int) $row->{$amount}, strtoupper((string) $row->currency)),
                'status' => (string) $row->status,
                'raised' => $this->date($row->created_at),
                'raised_at' => (string) $row->created_at,
                'raised_by' => $this->raisedBy($row),
            ])
            ->all();
    }

    /**
     * Who put each item in the queue, so the page can withhold Approve from that same account. Read from the column
     * where the document type has one and from metadata where it does not (a refund is a payment row), which is the
     * same precedence the service uses when it refuses a self-approval.
     */
    private function raisedBy(object $row): ?int
    {
        if ((int) ($row->requested_by ?? 0) > 0) {
            return (int) $row->requested_by;
        }

        $metadata = is_string($row->metadata ?? null) ? json_decode((string) $row->metadata, true) : (array) ($row->metadata ?? []);

        return ! empty($metadata['requested_by']) ? (int) $metadata['requested_by'] : null;
    }

    /**
     * @return array<string, int> how many documents of this type wait in each queueable stage
     */
    private function tallies(string $table, string $type): array
    {
        if (! Schema::hasTable($table)) {
            return ['draft' => 0, 'pending_approval' => 0];
        }

        $counts = ['draft' => 0, 'pending_approval' => 0];

        $query = DB::table($table)->whereIn('status', ['draft', 'pending_approval']);
        if ($type === 'refund') {
            $query->where('transaction_type', 'refund');
        }

        foreach ($query->selectRaw('status, count(*) as total')->groupBy('status')->get() as $row) {
            $counts[(string) $row->status] = (int) $row->total;
        }

        return $counts;
    }
}
