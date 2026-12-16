@extends('admin::admin.layout.app')

@section('header')
<div class="content-header bg-white">
    <div class="row" style="border-bottom: 3px solid #949494;">
        <div class="col-12 headerbg" style="padding: 13px 32px 0;">
            <h3>@yield('commercial_title')</h3>
            <ol class="breadcrumb">
                <li class="breadcrumb-item">Product settings</li>
                <li class="breadcrumb-item"><a href="{{ route('admin.products') }}">Products</a></li>
                <li class="breadcrumb-item"><a href="{{ route('admin.packages') }}">Plans</a></li>
                <li class="breadcrumb-item"><a href="{{ route('admin.products.features') }}">Features</a></li>
                <li class="breadcrumb-item active" aria-current="page">@yield('commercial_title')</li>
            </ol>
        </div>
    </div>
</div>
@endsection

@section('content')
@php
    $commercialUri = request()->route()?->uri() ?? '';
    $isFounding = str_contains($commercialUri, 'admin/packages/founding-50');
    $isPromotions = str_contains($commercialUri, 'admin/packages/promotions');
    $isPlans = !$isFounding && !$isPromotions;
@endphp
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
</style>
<div class="row">
    <aside class="col-md-3 mb-2">
        <div class="cnav-card">
            <div class="cnav-head">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1 0 2.83 2 2 0 0 1-2.83 0l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-2 2 2 2 0 0 1-2-2v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83 0 2 2 0 0 1 0-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1-2-2 2 2 0 0 1 2-2h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 0-2.83 2 2 0 0 1 2.83 0l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 2-2 2 2 0 0 1 2 2v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 0 2 2 0 0 1 0 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 2 2 2 2 0 0 1-2 2h-.09a1.65 1.65 0 0 0-1.51 1z"/></svg>
                <span>Product settings</span>
            </div>
            <nav class="cnav-nav" aria-label="Product settings">
                <a class="cnav-link {{ $isPlans ? 'is-active' : '' }}" href="{{ route('admin.packages') }}" @if ($isPlans) aria-current="page" @endif>
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 8l-9-5-9 5v8l9 5 9-5V8z"/><path d="M3 8l9 5 9-5"/><path d="M12 13v8"/></svg>
                    <span>Plans</span>
                </a>
                <a class="cnav-link {{ $isFounding ? 'is-active' : '' }}" href="{{ route('admin.founding50.show') }}" @if ($isFounding) aria-current="page" @endif>
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="9" r="5"/><path d="M9 13.5L7.5 21l4.5-2.5L16.5 21 15 13.5"/></svg>
                    <span>Founding settings</span>
                </a>
                <a class="cnav-link {{ $isPromotions ? 'is-active' : '' }}" href="{{ route('admin.promotions.index') }}" @if ($isPromotions) aria-current="page" @endif>
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 9a3 3 0 0 1 0 6v2a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-2a3 3 0 0 1 0-6V7a2 2 0 0 0-2-2H4a2 2 0 0 0-2 2Z"/><path d="M13 5v2"/><path d="M13 11v2"/><path d="M13 17v2"/></svg>
                    <span>Promotional discounts</span>
                </a>
            </nav>
        </div>
    </aside>
    <section class="col-md-9 mb-2 p-0" style="border: 2px solid black; border-radius: 6px;">
        <h3 class="p-1" style="border-bottom: 2px solid black; font-size: 20px;">@yield('commercial_title')</h3>
        <div class="p-2">
            @if (session('success'))
                <div class="alert alert-success" role="status">{{ session('success') }}</div>
            @endif
            @yield('commercial_content')
        </div>
    </section>
</div>
@endsection
