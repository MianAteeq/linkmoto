@php
    /*
     * Prev/next rather than a page-number bar. A finance list is filtered and sorted, so the honest question is
     * "what comes after what I am looking at", and a row of numbers that drops the middle of a 400-page register is
     * how someone ends up missing an overdue invoice.
     *
     * Both links come from the paginator itself, which already carries the query string, so a filter can never be
     * lost by turning the page.
     */
@endphp
@if ($pager->hasPages())
    <div class="d-flex flex-wrap align-items-center justify-content-between" style="padding-top: 10px;">
        <span class="fin-note">
            Showing {{ $pager->firstItem() }}–{{ $pager->lastItem() }} of {{ number_format($pager->total()) }} {{ $label }}
        </span>
        <span class="fin-actions">
            @if ($pager->onFirstPage())
                <span class="fin-btn" style="opacity: .4; pointer-events: none;">Newer</span>
            @else
                <a class="fin-btn" href="{{ $pager->previousPageUrl() }}">Newer</a>
            @endif
            @if ($pager->hasMorePages())
                <a class="fin-btn" href="{{ $pager->nextPageUrl() }}">Older</a>
            @else
                <span class="fin-btn" style="opacity: .4; pointer-events: none;">Older</span>
            @endif
        </span>
    </div>
@else
    <div class="fin-note" style="padding-top: 10px;">{{ number_format($pager->total()) }} {{ $label }} in total.</div>
@endif
