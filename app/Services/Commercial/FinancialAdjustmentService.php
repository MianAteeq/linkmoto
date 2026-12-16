<?php

namespace App\Services\Commercial;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * The approval lifecycle every Phase 7 money document goes through.
 *
 * Credit notes, debit notes and refunds all change what a customer owes or has paid, so they share one set of
 * rules rather than three similar ones. The rules that matter are the ones a hostile or careless insider cannot
 * get around:
 *  - raising and approving are different permissions, and the person who raised a document can never approve it;
 *  - an automated actor (a scheduler, a webhook) has no approval right at all, so a bug cannot mint approvals;
 *  - a stage only moves along an allowed edge, and every move is written to the document's own metadata, so the
 *    trail survives even if the row is later corrected by an opposing entry;
 *  - nothing here is reversible: a wrong document is closed and a new one raised, because a financial record that
 *    can be moved back to draft is not evidence of anything.
 *
 * The `documents` gate is required for every transition. An approval recorded while the feature is switched off
 * would be an approval of a document the platform is not allowed to issue.
 */
class FinancialAdjustmentService
{
    public const REQUEST = 'Adjustment Request';
    public const APPROVE = 'Adjustment Approve';

    /**
     * @var array<string, array{table: string, create: string, terminals: array<int, string>}>
     */
    private const DOCUMENTS = [
        'credit_note' => ['table' => 'commercial_credit_notes', 'create' => 'Credit Notes', 'terminals' => ['issued']],
        'debit_note' => ['table' => 'commercial_debit_notes', 'create' => 'Debit Notes', 'terminals' => ['issued', 'collecting']],
        'refund' => ['table' => 'commercial_payment_transactions', 'create' => 'Refunds', 'terminals' => ['succeeded']],
    ];

    /**
     * Which stage may follow which, for the stages every document shares. The word a document lands on differs
     * per kind and is held in DOCUMENTS.terminals, which move() adds when the document is being completed.
     * Anything absent from these two maps is refused.
     */
    private const TRANSITIONS = [
        'draft' => ['pending_approval', 'cancelled'],
        'pending_approval' => ['approved', 'rejected', 'cancelled'],
        'approved' => ['processing', 'rejected', 'cancelled'],
        'processing' => ['failed'],
        'failed' => ['processing', 'cancelled'],
        // A document that has taken effect is never rewound; it is closed by an opposing document or voided.
        'issued' => ['void'],
        // The exception is a claim that came to nothing: a debit note picked up by an invoice that was later
        // voided has moved no money, so it goes back to the lane rather than being lost inside a dead document.
        'collecting' => ['collected', 'issued', 'void'],
        'collected' => ['void'],
        'applied' => ['void'],
        'void' => [],
        'rejected' => [],
        'cancelled' => [],
        'succeeded' => [],
    ];

    public function __construct(private readonly Phase7Gates $gates)
    {
    }

    /** @return array<string, array{table: string, create: string, terminals: array<int, string>}> */
    public static function documents(): array
    {
        return self::DOCUMENTS;
    }

    /**
     * Every stage the machine knows, in the order a person reads a lifecycle. The admin registers build their status
     * filters from this so a page never keeps a second copy of the vocabulary that could outlive an edge change.
     *
     * @return array<int, string>
     */
    public static function stages(): array
    {
        return array_keys(self::TRANSITIONS);
    }

    public function stage(string $type, int $id): string
    {
        return (string) $this->row($type, $id)->status;
    }

    /**
     * Send a drafted document for approval. Raising it is the lesser permission: whoever may edit the document
     * set may put one in the queue, and only the approval permission can let it through.
     */
    public function submit(string $type, int $id, AdjustmentActor $actor, ?string $note = null): string
    {
        $this->guard($type, $actor, self::REQUEST, true);

        // Already queued: a second click or a retried request must not add another entry to the approval list.
        if ($this->stage($type, $id) === 'pending_approval') {
            return 'pending_approval';
        }

        return $this->move($type, $id, 'pending_approval', $actor, $note, [
            'requested_by' => $actor->isPerson() ? $actor->id : null,
        ]);
    }

    /**
     * Approve a pending document. Self-approval is refused on the row, not only in the UI, because an admin tool
     * that checks the rule in JavaScript has no rule at all.
     */
    public function approve(string $type, int $id, AdjustmentActor $actor, ?string $note = null): string
    {
        $this->guard($type, $actor, self::APPROVE);
        $row = $this->row($type, $id);

        if ((string) $row->status === 'approved' || (string) $row->status === 'processing') {
            return (string) $row->status;
        }

        $raisedBy = $this->requestedBy($type, $row);
        if ($raisedBy !== null && $raisedBy === $actor->id) {
            throw new RuntimeException(
                "Adjustment {$type} #{$id} was raised by admin {$actor->id} and cannot be approved by the same account. Another holder of '" . self::APPROVE . "' must approve it."
            );
        }

        $this->assertStageIs($type, $id, ['pending_approval']);

        return $this->move($type, $id, 'approved', $actor, $note, [
            'approved_by' => $actor->id,
            'approved_at' => now(),
        ]);
    }

    /**
     * Move a document along an edge its own lifecycle already allows.
     *
     * Services call this instead of writing the status column: a debit note becoming `collected` is a fact about a
     * payment that arrived, and it still has to carry who recorded it and when. The edge is validated here, so a
     * caller cannot invent a stage the state machine has never heard of.
     */
    public function advance(string $type, int $id, string $target, AdjustmentActor $actor, ?string $reason = null): string
    {
        return $this->transition($type, $id, $target, $actor, $reason);
    }

    /** Say no, with a reason that will still be readable next quarter. */
    public function reject(string $type, int $id, AdjustmentActor $actor, string $reason): string
    {
        $this->guard($type, $actor, self::APPROVE);

        return $this->transition($type, $id, 'rejected', $actor, $reason);
    }

    /**
     * Close a document that has not taken effect. The allocated number, if any, stays spent: a gap in the
     * sequence is the evidence that the document existed.
     */
    public function cancel(string $type, int $id, AdjustmentActor $actor, string $reason): string
    {
        $this->guard($type, $actor, self::REQUEST, true);

        return $this->transition($type, $id, 'cancelled', $actor, $reason);
    }

    /** Claim the document so a retried job cannot run the same adjustment twice. */
    public function begin(string $type, int $id, ?AdjustmentActor $actor = null): string
    {
        $actor ??= AdjustmentActor::system();
        $this->gates->require('documents', "processing a {$type}");
        $status = $this->stage($type, $id);

        if ($status === 'processing') {
            return 'processing';
        }

        return $this->move($type, $id, 'processing', $actor, null);
    }

    /** A movement that failed remotely. It stays visible and retryable rather than being written off. */
    public function fail(string $type, int $id, string $reason, ?AdjustmentActor $actor = null): string
    {
        return $this->transition($type, $id, 'failed', $actor ?? AdjustmentActor::system(), $reason);
    }

    /**
     * Land the document. Each kind has its own word for done - a credit note is issued, a debit note starts
     * collecting, a refund succeeds - and only the words in the map are accepted.
     */
    public function complete(string $type, int $id, ?string $terminal = null, ?AdjustmentActor $actor = null): string
    {
        $target = $terminal ?? 'applied';

        if (!in_array($target, $this->terminals($type), true) && $target !== 'applied') {
            throw new RuntimeException("A {$type} cannot become '{$target}'; it completes as " . implode(' or ', $this->terminals($type)) . '.');
        }

        return $this->transition($type, $id, $target, $actor ?? AdjustmentActor::system(), null);
    }

    /**
     * Withdraw a document that has already taken effect. It stays on file, because deleting a financial document
     * destroys the evidence that the platform once claimed something; the ledger is corrected by an opposing
     * entry instead, which is what keeps the statement reconcilable.
     */
    public function void(string $type, int $id, AdjustmentActor $actor, string $reason): string
    {
        $this->guard($type, $actor, self::APPROVE);

        return $this->transition($type, $id, 'void', $actor, $reason);
    }

    /** @return array<int, array<string, mixed>> the audit trail carried on the document itself */
    public function history(string $type, int $id): array
    {
        $metadata = $this->metadata($this->row($type, $id));

        return array_values((array) ($metadata['adjustment'] ?? []));
    }

    /**
     * The stages reachable from a status, read straight out of the map that governs the writes. The admin pages use
     * this to decide which buttons to offer: a second copy of the state machine in a view would drift the first
     * time an edge moved, and the operator would read the service's refusal as a bug in the page.
     *
     * @return array<int, string>
     */
    public static function stagesFrom(string $type, string $from): array
    {
        $edges = self::TRANSITIONS[$from] ?? [];

        return $from === 'processing' ? array_merge($edges, self::DOCUMENTS[$type]['terminals'] ?? []) : $edges;
    }

    /**
     * Who put this document into the queue, or null when no person did. The approval page withholds its button on
     * the strength of this answer so a self-approval reads as an explanation rather than as a failure.
     */
    public function raisedBy(string $type, int $id): ?int
    {
        try {
            return $this->requestedBy($type, $this->row($type, $id));
        } catch (Throwable $exception) {
            return null;
        }
    }

    /** The stage a document must be in for the caller to act on it, or a refusal that names what it is instead. */
    public function assertStageIs(string $type, int $id, array $stages): string
    {
        $status = $this->stage($type, $id);

        if (!in_array($status, $stages, true)) {
            throw new RuntimeException(
                "A {$type} must be " . implode(' or ', $stages) . " to do this; it is '{$status}'."
            );
        }

        return $status;
    }

    private function transition(string $type, int $id, string $target, AdjustmentActor $actor, ?string $reason): string
    {
        $this->gates->require('documents', "{$target} a {$type}");

        return $this->move($type, $id, $target, $actor, $reason);
    }

    /**
     * Write one move: the stage, the reviewer fields this document type has, and the trail entry. Done in a
     * transaction so a document can never carry a new status without the audit that explains it.
     */
    private function move(string $type, int $id, string $target, AdjustmentActor $actor, ?string $reason, array $extra = []): string
    {
        $row = $this->row($type, $id);
        $from = (string) $row->status;

        if (!in_array($target, $this->allowed($type, $from), true)) {
            throw new RuntimeException("A {$type} cannot go from '{$from}' to '{$target}'.");
        }

        $metadata = $this->metadata($row);
        $trail = array_values((array) ($metadata['adjustment'] ?? []));
        $trail[] = [
            'from' => $from,
            'to' => $target,
            'actor' => $actor->label,
            'actor_id' => $actor->id ?: null,
            'reason' => $reason ?: null,
            'at' => now()->toIso8601String(),
        ];
        $metadata['adjustment'] = $trail;

        DB::transaction(function () use ($type, $id, $target, $metadata, $extra, $reason, $from) {
            $update = ['status' => $target, 'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR), 'updated_at' => now()];

            foreach ($extra as $column => $value) {
                if (Schema::hasColumn(self::DOCUMENTS[$type]['table'], $column)) {
                    $update[$column] = $value;
                }
            }
            if ($reason !== null && $target === 'failed' && Schema::hasColumn(self::DOCUMENTS[$type]['table'], 'failure_reason')) {
                $update['failure_reason'] = $reason;
            }

            // The status is part of the where clause, so two jobs racing on the same document cannot both move it
            // out of the stage they each read.
            $moved = DB::table(self::DOCUMENTS[$type]['table'])->where('id', $id)
                ->where('status', $from)
                ->update($update);

            if (!$moved) {
                throw new RuntimeException("{$type} #{$id} was changed by another process and has not been moved to '{$target}'.");
            }
        });

        return $target;
    }

    /** Whoever raised it: from the column, from the request written on the row, or from the trail. */
    private function requestedBy(string $type, object $row): ?int
    {
        if (Schema::hasColumn(self::DOCUMENTS[$type]['table'], 'requested_by')) {
            $column = (int) ($row->requested_by ?? 0);
            if ($column > 0) {
                return $column;
            }
        }

        $metadata = $this->metadata($row);

        // A refund has no requested_by column - the payment row is the document - so the person who asked for the
        // money to go back out is recorded in its metadata. Without this, the requester could approve their own
        // refund simply because no lifecycle step had yet named them.
        if (!empty($metadata['requested_by'])) {
            return (int) $metadata['requested_by'];
        }

        foreach (array_values((array) ($metadata['adjustment'] ?? [])) as $entry) {
            if (($entry['to'] ?? null) === 'pending_approval' && !empty($entry['actor_id'])) {
                return (int) $entry['actor_id'];
            }
        }

        return null;
    }

    /**
     * Permission check. Approval is deliberately stricter than raising: holding the permission to edit credit
     * notes must not quietly buy the right to sign them off, or the separation of duties is only cosmetic.
     */
    private function guard(string $type, AdjustmentActor $actor, string $permission, bool $acceptsDocumentRight = false): void
    {
        $this->gates->require('documents', "{$permission} for a {$type}");

        $allowed = $actor->may($permission)
            || ($acceptsDocumentRight && $actor->may($this->documents()[$type]['create']));

        if (!$allowed) {
            throw new RuntimeException(
                "Actor '{$actor->label}' #{$actor->id} may not '{$permission}' a {$type}; the document permission '" . $this->documents()[$type]['create'] . "' was also absent."
            );
        }
    }

    /** @return array<int, string> */
    private function terminals(string $type): array
    {
        return self::DOCUMENTS[$type]['terminals'] ?? [];
    }

    /**
     * The stages reachable from where this document now sits. Completion is allowed out of `processing` only in
     * the document's own vocabulary, which is why the per-kind terminals are merged there rather than globally:
     * letting a refund go back to `issued` would borrow another document's word for done.
     *
     * @return array<int, string>
     */
    private function allowed(string $type, string $from): array
    {
        return self::stagesFrom($type, $from);
    }

    private function metadata(object $row): array
    {
        $raw = $row->metadata ?? null;
        if (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);

            return is_array($decoded) ? $decoded : [];
        }

        return is_array($raw) ? $raw : [];
    }

    private function row(string $type, int $id): object
    {
        if (!isset(self::DOCUMENTS[$type])) {
            throw new RuntimeException("Unknown adjustment document type '{$type}'.");
        }

        $table = self::DOCUMENTS[$type]['table'];
        if (!Schema::hasTable($table)) {
            throw new RuntimeException("The {$table} table has not been migrated, so no {$type} can be adjusted.");
        }

        $row = DB::table($table)->where('id', $id)->first();
        if ($row === null) {
            throw new RuntimeException("No {$type} #{$id} exists.");
        }

        return $row;
    }
}
