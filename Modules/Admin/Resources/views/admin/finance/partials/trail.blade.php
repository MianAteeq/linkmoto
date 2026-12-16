@php
    /*
     * The audit trail a document carries on itself. It is printed as a timeline rather than as a status badge
     * because the trail is append-only: the current status can be corrected by an opposing entry, but the record of
     * who moved what, when, and saying why, has to stay readable in order.
     *
     * $trail comes from FinanceController::trail(), which has already formatted the timestamp and named the actor.
     */
    $entries = $trail ?? [];
@endphp

<div class="fin-card">
    <div class="fin-head">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg>
        Approval trail
    </div>
    <div class="fin-body" style="overflow-x: auto;">
        <table class="fin-table">
            <thead>
                <tr>
                    <th>When</th>
                    <th>From</th>
                    <th>To</th>
                    <th>Who</th>
                    <th>Reason given</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($entries as $entry)
                    <tr>
                        <td class="fin-note">{{ $entry['at'] }}</td>
                        <td>@include('admin::admin.finance.partials.state', ['state' => (string) ($entry['from'] ?? '')])</td>
                        <td>@include('admin::admin.finance.partials.state', ['state' => (string) ($entry['to'] ?? '')])</td>
                        <td>{{ $entry['actor'] ?? 'system' }}</td>
                        <td>{{ $entry['reason'] ?: 'no reason recorded' }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="5" class="fin-note">
                            No lifecycle step has been recorded yet. A document with no trail has not been sent for
                            approval by anyone, which is worth knowing before it is issued.
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
        <p class="fin-note" style="margin: 8px 0 0;">
            Whoever raised a document may not approve it, so the actor column is read as carefully as the amounts.
        </p>
    </div>
</div>
