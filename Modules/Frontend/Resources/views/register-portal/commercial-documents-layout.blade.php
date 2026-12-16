{{--
    Chrome shared by the business-facing Phase 7 document pages: statement, receipt, and the note/refund pages.

    It exists so a business sees one design language across documents, and so the money rules stay in PHP: this
    layout prints only strings the controller formatted, and defines no helper that a page could use to do
    arithmetic. Note that Blade renders a child's @section blocks before the parent runs, which is why nothing here
    tries to hand a PHP variable down into @yield('billing-body').
--}}
@extends('vender::layouts.master')

@section('css_custom')
<style>
    .content-wrapper:has(.motonos-billing) { background: #f8fafc; }
    .content-wrapper > .content-body:has(.motonos-billing) {
        padding: clamp(16px, 2vw, 28px) !important;
    }
    .motonos-billing, .billing-header {
        --billing-orange: #ff6600;
        --billing-hover: #e65c00;
        --billing-text: #1e293b;
        --billing-muted: #64748b;
        --billing-border: #e2e8f0;
        --billing-card: #fff;
        color: var(--billing-text);
        font-size: 15px;
        line-height: 1.55;
    }
    .billing-header .billing-header-row { border-bottom: 1px solid var(--billing-border); }
    .billing-header .h3 { color: var(--billing-text); font-size: clamp(24px, 2.5vw, 32px); letter-spacing: -.025em; font-weight: 650; }
    .billing-header .breadcrumb a { color: #ff6600; }
    .motonos-billing .billing-area-label {
        border: 1px solid var(--billing-border); border-radius: 12px; background: var(--billing-card);
        box-shadow: 0 2px 8px rgba(30, 41, 59, .05); padding: 14px 16px;
    }
    .motonos-billing .billing-tabs { display: flex; flex-wrap: wrap; gap: 12px; margin-bottom: 18px; }
    .motonos-billing .billing-tabs a {
        flex: 1 1 150px; border: 1px solid var(--billing-border); border-radius: 8px;
        background: var(--billing-card); padding: 11px 15px; font-weight: 600;
        color: var(--billing-text); text-align: center;
    }
    .motonos-billing .billing-tabs a:hover,
    .motonos-billing .billing-tabs a[aria-current="page"] { border-color: #ff6600; color: #ff6600; background: #fff7ed; }
    .motonos-billing .billing-shell-title { font-size: 26px; letter-spacing: -.025em; font-weight: 650; margin: 0 0 16px; }
    .motonos-billing .card {
        min-width: 0; border: 1px solid var(--billing-border); border-radius: 12px;
        box-shadow: 0 6px 18px rgba(30, 41, 59, .05);
    }
    .motonos-billing .billing-shell-body > .card { margin-bottom: 20px !important; }
    .motonos-billing .billing-shell-body > .card:last-child { margin-bottom: 0 !important; }
    .motonos-billing .card-body { padding: 24px; }
    .motonos-billing h3, .motonos-billing h4, .motonos-billing h5 { color: var(--billing-text); font-weight: 600; }
    .motonos-billing .text-muted { color: var(--billing-muted) !important; }
    .motonos-billing a:focus-visible, .motonos-billing button:focus-visible { outline: 2px solid #ff6600; outline-offset: 3px; }
    .motonos-billing .btn {
        display: inline-flex; align-items: center; justify-content: center; min-height: 44px;
        padding: 9px 16px; border-radius: 9px; font-size: 15px; font-weight: 650; line-height: 1.4;
    }
    .motonos-billing .btn.btn-dark { background: #000; border-color: #000; color: #fff; box-shadow: none; }
    .motonos-billing .btn.btn-dark:not(:disabled):hover { background: #262626; border-color: #262626; color: #fff; }
    .motonos-billing .btn.btn-outline-secondary { color: #000; border-color: #000; background: #fff; }
    .motonos-billing .btn.btn-outline-secondary:hover { color: #fff; border-color: #000; background: #000; }
    .motonos-billing .billing-section-title { font-size: 24px; letter-spacing: -.025em; margin: 0 0 14px; }
    .motonos-billing .billing-pill {
        display: inline-flex; align-items: center; border-radius: 999px; padding: 4px 10px;
        font-size: .8rem; font-weight: 600; line-height: 1.35; background: #eff6ff; color: #1d4ed8;
    }
    .motonos-billing .billing-pill--success { background: #dcfce7; color: #166534; }
    .motonos-billing .billing-pill--warning { background: #fff7ed; color: #ff6600; border: 1px solid #ff6600; }
    .motonos-billing .billing-pill--danger { background: #fef2f2; color: #b91c1c; }
    .motonos-billing .billing-metrics {
        display: grid; grid-template-columns: repeat(auto-fit, minmax(min(180px, 100%), 1fr));
        gap: 12px 16px; margin: 0; padding: 0;
    }
    .motonos-billing .billing-metrics--4 {
        grid-template-columns: repeat(auto-fit, minmax(min(170px, 100%), 1fr));
    }
    .motonos-billing .billing-metric {
        min-width: 0; margin: 0; background: #f8fafc; border: 1px solid var(--billing-border);
        border-radius: 10px; padding: 14px 16px;
    }
    .motonos-billing .billing-metric--highlight {
        background: #fff7ed; border-color: #ff6600;
    }
    .motonos-billing .billing-metric dt { color: var(--billing-muted); font-size: 12.5px; font-weight: 600; margin-bottom: 6px; text-transform: uppercase; letter-spacing: .02em; }
    .motonos-billing .billing-metric dd { margin: 0; font-size: 20px; font-weight: 700; font-variant-numeric: tabular-nums; color: var(--billing-text); }
    .motonos-billing .billing-metric--highlight dd { color: #ff6600; }
    .motonos-billing .billing-credit-strip {
        display: flex; flex-wrap: wrap; gap: 10px 24px; margin-top: 14px; padding-top: 12px;
        border-top: 1px dashed var(--billing-border); font-size: 13.5px; color: var(--billing-muted);
    }
    .motonos-billing .billing-credit-strip strong { color: var(--billing-text); font-variant-numeric: tabular-nums; }
    .motonos-billing .billing-price { display: inline-block; font-size: 24px; line-height: 1.25; letter-spacing: -.025em; }
    .motonos-billing .billing-amounts { margin: 0; }
    .motonos-billing .billing-amounts > div {
        display: flex; flex-wrap: wrap; justify-content: space-between; gap: 4px 16px;
        padding: 10px 0; border-bottom: 1px solid var(--billing-border);
    }
    .motonos-billing .billing-amounts dt { color: var(--billing-muted); font-weight: 500; }
    .motonos-billing .billing-amounts dd { margin: 0; font-weight: 600; font-variant-numeric: tabular-nums; }
    .motonos-billing .billing-amounts .billing-net { border-bottom: 0; padding-top: 14px; font-size: 16px; }
    .motonos-billing .billing-amounts .billing-net dd { color: #ff6600; }
    .motonos-billing .billing-table-scroll { overflow-x: auto; }
    .motonos-billing .billing-table { min-width: 560px; margin-bottom: 8px; color: var(--billing-text); }
    .motonos-billing .billing-table th { background: #f1f5f9; color: #475569; font-size: 13px; font-weight: 650; border: 0; }
    .motonos-billing .billing-table th, .motonos-billing .billing-table td { padding: 14px; vertical-align: top; border-bottom: 1px solid var(--billing-border); }
    .motonos-billing .billing-table tbody tr:hover { background: #f8fafc; }
    .motonos-billing .billing-table .billing-currency { text-align: right; white-space: nowrap; font-variant-numeric: tabular-nums; }
    .motonos-billing .billing-table .billing-detail { color: var(--billing-muted); font-size: 13px; }
    .motonos-billing .billing-invoice-action { display: inline-flex; align-items: center; gap: 6px; color: #ff6600; font-weight: 600; white-space: nowrap; }
    .motonos-billing .billing-invoice-action:hover { color: #e65c00; text-decoration: underline; }
    .motonos-billing .billing-note {
        background: #f8fafc; border-left: 3px solid var(--billing-orange); border-radius: 10px;
        padding: 16px 20px; margin: 0;
    }
    .motonos-billing .billing-filters {
        display: flex; flex-wrap: wrap; align-items: flex-end; gap: 12px 16px; margin-bottom: 4px;
    }
    .motonos-billing .billing-filters label { display: block; font-size: 13px; font-weight: 600; color: var(--billing-muted); margin-bottom: 4px; }
    .motonos-billing .billing-filters .form-control { min-height: 44px; max-width: 200px; border-color: #cbd5e1; border-radius: 8px; color: var(--billing-text); }
    .motonos-billing .billing-filters .form-control:focus { border-color: var(--billing-orange); outline: 2px solid var(--billing-hover); outline-offset: 2px; box-shadow: none; }
    .motonos-billing .billing-check { display: flex; align-items: center; gap: 8px; font-size: 14px; min-height: 44px; }
    .motonos-billing .billing-check .form-check-input { position: static; margin: 0; flex-shrink: 0; }
    .motonos-billing .billing-check label { margin-bottom: 0; }
    .motonos-billing .billing-actions { display: flex; flex-wrap: wrap; gap: 12px; align-items: center; }
    .motonos-billing .billing-actions--spread { justify-content: space-between; }
    .motonos-billing .billing-proof { display: flex; flex-wrap: wrap; gap: 8px 24px; margin: 0; }
    .motonos-billing .billing-proof div { min-width: 0; }
    .motonos-billing .billing-proof dt { color: var(--billing-muted); font-size: 13px; font-weight: 600; }
    .motonos-billing .billing-proof dd { margin: 0; font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: 14px; overflow-wrap: anywhere; }
    @media (max-width: 575px) {
        .motonos-billing .card-body { padding: 16px; }
        .motonos-billing .billing-tabs a { flex-basis: 100px; }
        .motonos-billing .billing-section-title { font-size: 22px; }
        .motonos-billing .billing-filters .form-control { max-width: none; }
    }
</style>
@endsection

@section('header')
<div class="content-header bg-white billing-header">
    <div class="row billing-header-row">
        <div class="col-12 bg-white headerbg" style="padding: 13px 32px 0;">
            <h3 class="h3">{{ $docTitle }}</h3>
            <nav aria-label="Breadcrumb">
                <ol class="breadcrumb p-0 m-0 pb-2 bg-transparent">
                    <li class="breadcrumb-item"><a href="{{ route('vender.subscription.index') }}">Billing</a></li>
                    <li class="breadcrumb-item"><a href="{{ route('vender.commercial.billing') }}">Subscription</a></li>
                    <li class="breadcrumb-item active" aria-current="page">{{ $docTitle }}</li>
                </ol>
            </nav>
        </div>
    </div>
</div>
@endsection

@section('content')
@php
    $docTabs = [
        'billing' => ['Subscription', route('vender.commercial.billing')],
        'statement' => ['Statement', route('vender.commercial.statement.index')],
        'credit_note' => ['Credit notes', route('vender.commercial.credit-notes')],
        'debit_note' => ['Debit notes', route('vender.commercial.debit-notes')],
        'refund' => ['Refunds', route('vender.commercial.refunds')],
    ];
@endphp
<div class="row motonos-billing">
    <div class="col-12 col-lg-3 mb-2">
        <div class="billing-area-label">
            <h4 class="h3 d-flex align-items-center mb-0" style="font-size: 17px; font-weight: 600;">
                <img src="{{ asset('wallet.png') }}" width="22" class="mr-50" alt=""> Billing
            </h4>
        </div>
    </div>
    <div class="col-12 col-lg-9">
        <nav class="billing-tabs" aria-label="Billing sections">
            @foreach ($docTabs as $key => [$label, $href])
                <a href="{{ $href }}" @if ($docActive === $key) aria-current="page" @endif>{{ $label }}</a>
            @endforeach
        </nav>
        <div class="billing-shell">
            <h2 class="billing-shell-title">{{ $docTitle }}</h2>
            <div class="billing-shell-body">
                @if (session('billing_message'))<div class="alert alert-info" role="status">{{ session('billing_message') }}</div>@endif
                @yield('billing-body')
            </div>
        </div>
    </div>
</div>
@endsection
