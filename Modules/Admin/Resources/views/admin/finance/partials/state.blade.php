@php
    /*
     * A state word as a pill. One vocabulary for the whole Finance section, because the same word means the same
     * thing on an invoice, a credit note and a refund, and a colour that disagrees between pages teaches an operator
     * nothing.
     *
     * Amber is used for anything still in motion rather than for anything wrong: an open invoice is owed, not broken.
     * "Open" on a reconciliation finding is deliberately the same amber - it is waiting for a decision, and the
     * severity column next to it is what says how loud that wait should be.
     */
    $word = strtolower(trim((string) ($state ?? '')));
    $green = ['paid', 'succeeded', 'issued', 'approved', 'applied', 'collected', 'synced', 'active', 'corrected', 'settled', 'true'];
    $amber = ['draft', 'pending_approval', 'pending_sync', 'pending', 'collecting', 'reviewing', 'open', 'processing', 'partially_paid'];
    $red = ['void', 'uncollectible', 'sync_failed', 'payment_failed', 'failed', 'rejected', 'cancelled', 'overdue', 'critical', 'missing_local', 'missing_stripe', 'duplicate'];
    $blue = ['payment_pending', 'dismissed', 'retired', 'scheduled', 'notice', 'warning', 'write_off', 'reversal'];
    $tone = in_array($word, $green, true) ? 'green'
        : (in_array($word, $red, true) ? 'red'
        : (in_array($word, $amber, true) ? 'amber'
        : (in_array($word, $blue, true) ? 'blue' : 'grey')));
@endphp
<span class="fin-pill fin-pill-{{ $tone }}">{{ $label ?? str_replace('_', ' ', $word ?: '—') }}</span>
