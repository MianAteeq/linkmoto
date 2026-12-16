@extends('admin::admin.layout.app')

@php
    /*
     * The Phase 7 finance shell. It is a clone of admin/commercial/layout.blade.php on purpose: the same cnav card,
     * the same black-bordered panels and the same #f26622 focus ring, so the Finance section reads as part of the
     * existing admin design system rather than a new theme bolted on beside it.
     *
     * Two rules the pages depend on and that this file therefore enforces in one place:
     *   - every nav entry is gated by the same permission the route middleware uses, so a link nobody may follow is
     *     never offered;
     *   - icons are inline SVG, because no icon font is loaded by the admin layout and an `la la-*` class renders as
     *     an empty fixed-width gutter.
     */
    $sections = [
        ['route' => 'admin.finance.overview', 'match' => 'admin.finance.overview*', 'label' => 'Overview', 'can' => ['Finance Overview'], 'icon' => 'grid'],
        ['route' => 'admin.finance.invoices.index', 'match' => 'admin.finance.invoices*', 'label' => 'Invoices', 'can' => ['Commercial Invoices'], 'icon' => 'document'],
        ['route' => 'admin.finance.payments.index', 'match' => 'admin.finance.payments*', 'label' => 'Payments', 'can' => ['Payments'], 'icon' => 'card'],
        ['route' => 'admin.finance.hub-fees.index', 'match' => 'admin.finance.hub-fees*', 'label' => 'Hub fees & settlements', 'can' => ['Payments'], 'icon' => 'card'],
        ['route' => 'admin.finance.refunds.index', 'match' => 'admin.finance.refunds*', 'label' => 'Refunds', 'can' => ['Refunds'], 'icon' => 'refund'],
        ['route' => 'admin.finance.statements.index', 'match' => 'admin.finance.statements*', 'label' => 'Statements', 'can' => ['Statements'], 'icon' => 'ledger'],
        ['route' => 'admin.finance.credit-notes.index', 'match' => 'admin.finance.credit-notes*', 'label' => 'Credit notes', 'can' => ['Credit Notes'], 'icon' => 'minus'],
        ['route' => 'admin.finance.debit-notes.index', 'match' => 'admin.finance.debit-notes*', 'label' => 'Debit notes', 'can' => ['Debit Notes'], 'icon' => 'plus'],
        // Hidden on admin panel:
        // ['route' => 'admin.finance.adjustments', 'match' => 'admin.finance.adjustments*', 'label' => 'Adjustments', 'can' => ['Adjustment Request', 'Adjustment Approve'], 'icon' => 'clock'],
        // ['route' => 'admin.finance.reconciliation', 'match' => 'admin.finance.reconciliation*', 'label' => 'Reconciliation', 'can' => ['Reconciliation'], 'icon' => 'scale'],
        ['route' => 'admin.finance.vat-reports', 'match' => 'admin.finance.vat-reports*', 'label' => 'VAT reports', 'can' => ['VAT Configuration'], 'icon' => 'percent'],
        ['route' => 'admin.finance.settings', 'match' => 'admin.finance.settings*', 'label' => 'Billing and tax settings', 'can' => ['VAT Configuration'], 'icon' => 'cog'],
    ];
    $financeIcons = [
        'grid' => '<path d="M3 3h7v7H3zM14 3h7v7h-7zM14 14h7v7h-7zM3 14h7v7H3z"/>',
        'document' => '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6"/><path d="M8 13h8M8 17h5"/>',
        'card' => '<rect x="2" y="5" width="20" height="14" rx="2"/><path d="M2 10h20"/>',
        'refund' => '<path d="M3.5 12a8.5 8.5 0 1 0 2.8-6.3"/><path d="M3 4.5V9h4.5"/>',
        'ledger' => '<path d="M4 3h13a3 3 0 0 1 3 3v15H7a3 3 0 0 1-3-3z"/><path d="M4 18h16"/><path d="M9 7h7"/>',
        'minus' => '<circle cx="12" cy="12" r="9"/><path d="M8 12h8"/>',
        'plus' => '<circle cx="12" cy="12" r="9"/><path d="M12 8v8M8 12h8"/>',
        'clock' => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
        'scale' => '<path d="M12 3v18"/><path d="M5 7h14"/><path d="M7 7l-3 6h6zM17 7l-3 6h6"/>',
        'percent' => '<path d="M19 5L5 19"/><circle cx="7.5" cy="7.5" r="2.5"/><circle cx="16.5" cy="16.5" r="2.5"/>',
        'cog' => '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 1 1-4 0v-.09a1.65 1.65 0 0 0-1-1.51 1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06A1.65 1.65 0 0 0 4.6 15a1.65 1.65 0 0 0-1.51-1H3a2 2 0 1 1 0-4h.09a1.65 1.65 0 0 0 1.51-1 1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06A1.65 1.65 0 0 0 9 4.6a1.65 1.65 0 0 0 1-1.51V3a2 2 0 1 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06A1.65 1.65 0 0 0 19.4 9c.24.6.8 1 1.51 1H21a2 2 0 1 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"/>',
    ];
    $canSee = fn (array $names) => collect($names)->some(fn ($name) => auth()->user() && auth()->user()->can($name));
    $visible = array_values(array_filter($sections, fn (array $section) => $canSee($section['can'])));
@endphp

@section('header')
<div class="content-header bg-white">
    <div class="row" style="border-bottom: 3px solid #949494;">
        <div class="col-12 headerbg" style="padding: 13px 32px 0;">
            <h3>@yield('finance_title')</h3>
            <ol class="breadcrumb">
                <li class="breadcrumb-item">Finance</li>
                @if (request()->routeIs('admin.finance.overview'))
                    <li class="breadcrumb-item active" aria-current="page">Overview</li>
                @else
                    <li class="breadcrumb-item"><a href="{{ route('admin.finance.overview') }}">Overview</a></li>
                    <li class="breadcrumb-item active" aria-current="page">@yield('finance_title')</li>
                @endif
            </ol>
        </div>
    </div>
</div>
@endsection

@section('content')
<style>
    .cnav-card { border: 2px solid #111; border-radius: 10px; background: #fff; overflow: hidden; }
    .cnav-head { display: flex; align-items: center; gap: 10px; padding: 12px 14px; border-bottom: 1.5px solid #111; }
    .cnav-head svg { width: 18px; height: 18px; flex: none; color: #111; }
    .cnav-head span { font-size: 14px; font-weight: 700; letter-spacing: .02em; color: #111; }
    .cnav-nav { display: flex; flex-direction: column; gap: 4px; padding: 10px; }
    .cnav-link { display: flex; align-items: center; gap: 10px; padding: 9px 12px; border-radius: 8px;
        font-size: 14px; line-height: 1.35; font-weight: 500; color: #333; text-decoration: none; }
    .cnav-link svg { width: 18px; height: 18px; flex: none; }
    .cnav-link span { flex: 1; min-width: 0; }
    .cnav-link:hover { background: #f4f4f4; color: #111; }
    .cnav-link:focus-visible { outline: 2px solid #f26622; outline-offset: 2px; }
    .cnav-link.is-active { background: #111; color: #fff; font-weight: 600; }
    .cnav-link.is-active:hover { background: #000; color: #fff; }
    /* Shared money-table furniture: every finance page lists minor units, so the figures align on the decimal point
       and never wrap, which is what makes a column of amounts scannable during a VAT check. */
    .fin-card { border: 1px solid #d9d9d9; border-radius: 10px; background: #fff; margin-bottom: 14px; }
    .fin-card > .fin-head { display: flex; align-items: center; gap: 8px; padding: 11px 14px; border-bottom: 1px solid #ececec;
        font-weight: 700; color: #111; }
    .fin-card > .fin-head svg { width: 16px; height: 16px; flex: none; }
    .fin-card > .fin-body { padding: 14px; }
    .fin-stats { display: grid; grid-template-columns: repeat(auto-fit, minmax(175px, 1fr)); gap: 10px; margin-bottom: 14px; }
    .fin-stat { display: flex; flex-direction: column; gap: 3px; border: 1px solid #d9d9d9; border-radius: 10px; background: #fff; padding: 12px 14px; color: inherit; text-decoration: none; transition: border-color .15s ease, box-shadow .15s ease; }
    a.fin-stat:hover { border-color: #111; box-shadow: 0 2px 6px rgba(0, 0, 0, .06); color: inherit; text-decoration: none; }
    a.fin-stat:focus-visible { outline: 2px solid #f26622; outline-offset: 2px; }
    .fin-stat-warn { border-color: #e6b800; background: #fffdf5; }
    .fin-stat-alert { border-color: #d9534f; background: #fff8f8; }
    .fin-stat small { display: block; color: #6b7280; font-size: 11px; text-transform: uppercase; letter-spacing: .06em; }
    .fin-stat strong { font-size: 21px; font-weight: 800; color: #111; font-variant-numeric: tabular-nums; line-height: 1.2; }
    .fin-panel { border: 2px solid #111; border-radius: 10px; background: #fff; overflow: hidden; }
    .fin-panel-head { margin: 0; padding: 12px 16px; border-bottom: 1.5px solid #111; font-size: 18px; font-weight: 700; color: #111; }
    .fin-table { width: 100%; border-collapse: collapse; font-size: 13px; }
    .fin-table th, .fin-table td { padding: 8px 10px; border-bottom: 1px solid #ececec; vertical-align: top; }
    .fin-table thead th { background: #fafafa; font-size: 11px; text-transform: uppercase; letter-spacing: .06em;
        color: #6b7280; white-space: nowrap; }
    .fin-table td.fin-num, .fin-table th.fin-num { text-align: right; white-space: nowrap; font-variant-numeric: tabular-nums; }
    .fin-table tbody tr:hover { background: #fcfcfc; }
    .fin-pill { display: inline-block; padding: 3px 10px; border-radius: 999px; font-size: 11px; font-weight: 700; white-space: nowrap; }
    .fin-pill-grey { background: #f1f1f1; color: #444; }
    .fin-pill-green { background: #e8f5e9; color: #1b5e20; }
    .fin-pill-amber { background: #fff6e0; color: #8a5a00; }
    .fin-pill-red { background: #fdecea; color: #8e1c14; }
    .fin-pill-blue { background: #e8f1fb; color: #14497d; }
    .fin-actions { display: flex; flex-wrap: wrap; gap: 6px; align-items: center; }
    .fin-btn { display: inline-block; border: 1px solid #111; background: #fff; color: #111; border-radius: 7px;
        font-size: 12px; font-weight: 600; line-height: 1.3; padding: 5px 11px; text-decoration: none; cursor: pointer;
        transition: background .15s ease, color .15s ease; }
    .fin-btn:hover { background: #111; color: #fff; }
    .fin-btn:focus-visible { outline: 2px solid #f26622; outline-offset: 2px; }
    .fin-btn-solid { background: #111; color: #fff; }
    .fin-btn-solid:hover { background: #000; }
    .fin-filter { display: flex; flex-wrap: wrap; gap: 8px; align-items: flex-end; margin-bottom: 12px; }
    .fin-filter label { display: block; font-size: 11px; text-transform: uppercase; letter-spacing: .06em;
        color: #6b7280; margin-bottom: 3px; }
    .fin-filter input, .fin-filter select { border: 1px solid #d9d9d9; border-radius: 7px; padding: 6px 9px; font-size: 13px; background: #fff; }
    .fin-note { font-size: 12px; color: #6b7280; }
    .fin-money { font-weight: 700; color: #111; }
    .fin-settled { color: #6b7280; text-decoration: line-through; }
</style>
<div class="row">
    <aside class="col-md-3 mb-2">
        <div class="cnav-card">
            <div class="cnav-head">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3v18"/><path d="M5 7h14"/><path d="M7 7l-3 6h6zM17 7l-3 6h6"/></svg>
                <span>Finance</span>
            </div>
            <nav class="cnav-nav" aria-label="Finance">
                @foreach ($visible as $section)
                    <a class="cnav-link {{ request()->routeIs($section['match']) ? 'is-active' : '' }}"
                       href="{{ route($section['route']) }}" @if (request()->routeIs($section['match'])) aria-current="page" @endif>
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">{!! $financeIcons[$section['icon']] !!}</svg>
                        <span>{{ $section['label'] }}</span>
                    </a>
                @endforeach
            </nav>
        </div>
    </aside>
    <section class="col-md-9 mb-2">
        <div class="fin-panel">
            <h3 class="fin-panel-head">@yield('finance_title')</h3>
            <div class="p-2">
                @if (session('success'))
                    <div class="alert alert-success" role="status">{{ session('success') }}</div>
                @endif
                @if (session('error'))
                    <div class="alert alert-danger" role="alert">{{ session('error') }}</div>
                @endif
                @if ($errors->any())
                    <div class="alert alert-danger" role="alert">{{ $errors->first() }}</div>
                @endif
                @yield('finance_content')
            </div>
        </div>
    </section>
</div>
@endsection
