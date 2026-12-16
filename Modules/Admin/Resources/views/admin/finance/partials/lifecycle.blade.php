@php
    /*
     * One renderer for the lifecycle strip on credit note, debit note and refund pages. They are the same six
     * decisions on three documents, so a per-page copy would let the wording drift and would let a required reason
     * field be forgotten on one of them.
     *
     * Which buttons exist is decided by FinanceController::lifecycleActions(), which reads the state machine itself.
     * This partial only prints what it is given: a descriptor carries a route, a label, whether a written reason is
     * required or optional, and (when the action is unavailable to this actor) the sentence that says why.
     */
    $list = $actions ?? [];
    $heldBack = array_values(array_filter($list, fn (array $action) => !empty($action['blocked'])));
@endphp

@if ($list !== [])
    <div class="fin-actions" style="margin-top: 10px;">
        @foreach ($list as $action)
            @continue($action['blocked'])
            <form method="POST" action="{{ $action['route'] }}" class="fin-actions" style="gap: 4px;"
                  @if (!empty($action['confirm'])) onsubmit="return confirm('{{ $action['confirm'] }}');" @endif>
                @csrf
                @if (($action['reason'] ?? 'none') !== 'none')
                    <input type="text" name="reason" maxlength="2000" @required($action['reason'] === 'required')
                           style="border: 1px solid #d9d9d9; border-radius: 7px; padding: 5px 9px; font-size: 12px; min-width: 190px;"
                           placeholder="{{ $action['reason'] === 'required' ? 'Reason (kept in the trail)' : 'Optional note' }}">
                @endif
                <button type="submit" class="fin-btn {{ ($action['solid'] ?? false) ? 'fin-btn-solid' : '' }}">{{ $action['label'] }}</button>
            </form>
        @endforeach
    </div>
@endif

@foreach ($heldBack as $action)
    <p class="fin-note" style="margin: 6px 0 0;">
        <strong>{{ $action['label'] }}</strong> is not available: {{ $action['blocked'] }}
    </p>
@endforeach

@if (!empty($extraNote))
    <p class="fin-note" style="margin: 6px 0 0;">{{ $extraNote }}</p>
@endif
