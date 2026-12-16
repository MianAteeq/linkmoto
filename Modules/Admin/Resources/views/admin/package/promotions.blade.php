@extends('admin::admin.commercial.layout')
@section('commercial_title', 'Promotional discounts')

@section('css_lib')
<link rel="stylesheet" type="text/css" href="{{ URL::to('modules/admin/app-assets/vendors/css/forms/selects/select2.min.css') }}">
@endsection

@section('css_custom')
<style>
    .select2-container { width: 100% !important; }
    .select2-container--default .select2-selection--multiple,
    .select2-container--default .select2-selection--single {
        border: 1px solid #d1d5db !important;
        border-radius: 6px !important;
        min-height: 42px !important;
        padding: 3px 28px 5px 8px !important;
        background-color: #fff !important;
    }
    .select2-container--default.select2-container--focus .select2-selection--multiple,
    .select2-container--default.select2-container--focus .select2-selection--single,
    .select2-container--default.select2-container--open .select2-selection--multiple,
    .select2-container--default.select2-container--open .select2-selection--single {
        border-color: #111 !important;
        box-shadow: 0 0 0 2px rgba(17, 24, 39, .1) !important;
        outline: 0 !important;
    }
    .select2-container--default .select2-selection--multiple .select2-selection__rendered {
        display: flex !important;
        flex-wrap: wrap !important;
        align-items: center !important;
        gap: 5px !important;
        padding: 0 !important;
        margin: 0 !important;
    }
    .select2-container--default .select2-selection--multiple .select2-selection__choice,
    .select2-container--classic .select2-selection--multiple .select2-selection__choice {
        background-color: #f3f4f6 !important;
        background-image: none !important;
        border: 1px solid #d1d5db !important;
        color: #111827 !important;
        font-size: 12px !important;
        font-weight: 600 !important;
        border-radius: 6px !important;
        padding: 3px 8px !important;
        margin: 0 !important;
        line-height: 1.4 !important;
        display: inline-flex !important;
        align-items: center !important;
    }
    .select2-container--default .select2-selection--multiple .select2-selection__choice__remove,
    .select2-container--classic .select2-selection--multiple .select2-selection__choice__remove {
        color: #6b7280 !important;
        font-weight: 700 !important;
        margin-right: 6px !important;
        border: 0 !important;
        background: transparent !important;
    }
    .select2-container--default .select2-selection--multiple .select2-selection__choice__remove:hover {
        color: #111827 !important;
    }
    .select2-container--default .select2-selection--multiple .select2-search--inline .select2-search__field {
        margin-top: 2px !important;
        color: #111827 !important;
        font-size: 13px !important;
    }
    .select2-container--default .select2-selection--multiple .select2-selection__clear {
        position: absolute !important;
        right: 10px !important;
        top: 50% !important;
        transform: translateY(-50%) !important;
        margin: 0 !important;
        color: #9ca3af !important;
        font-size: 16px !important;
    }
    .select2-container--default .select2-selection--multiple .select2-selection__clear:hover {
        color: #111827 !important;
    }
    .select2-dropdown {
        border: 1px solid #d1d5db !important;
        border-radius: 8px !important;
        box-shadow: 0 8px 20px rgba(17, 24, 39, .08) !important;
        overflow: hidden !important;
    }
    .select2-container--default .select2-results__option[aria-selected="true"] {
        background-color: #f3f4f6 !important;
        color: #111827 !important;
        font-weight: 600 !important;
    }
    .select2-container--default .select2-results__option--highlighted[aria-selected] {
        background-color: #111827 !important;
        color: #fff !important;
    }
</style>
@endsection

@section('commercial_content')
@php
    $statusPills = [
        'active' => 'pa-pill-green',
        'revoked' => 'pa-pill-grey',
        'awarded_pending_post_beta' => 'pa-pill-blue',
        'cancellation_grace_period' => 'pa-pill-amber',
        'permanently_forfeited' => 'pa-pill-red',
    ];
    $formatStatus = fn ($status) => ucwords(str_replace('_', ' ', (string) $status));
    $formatDate = fn ($date) => $date
        ? \Carbon\CarbonImmutable::parse($date, 'UTC')->setTimezone('Europe/London')->format('j M Y') : null;
    $formatRate = fn ($bps) => rtrim(rtrim(number_format($bps / 100, 2), '0'), '.') . '%';
    $businessLabel = fn ($business) => trim(($business->company_name ?: 'Business') . ' (#' . $business->id . ')');
    $businessNames = $businesses->pluck('company_name', 'id');
    $restrictedLabel = fn ($id) => ($businessNames[$id] ?? null) ? $businessNames[$id] . ' (#' . $id . ')' : 'Business #' . $id;

    $hasEditError = collect($errors->keys())->contains(fn ($key) => str_starts_with((string) $key, 'edit.'));
    $hasAssignOld = old('programme_id') !== null;
    $hasCreateError = $errors->any() && !$hasEditError && !$hasAssignOld;
    $hasFilter = $q !== '' || $status !== '' || request()->has('page');

    $defaultTab = 'promotions';
    if ($hasCreateError) {
        $defaultTab = 'create';
    } elseif ($hasAssignOld && $errors->any()) {
        $defaultTab = 'assign';
    } elseif ($hasFilter) {
        $defaultTab = 'redemptions';
    }
@endphp

<style>
    .pa-stats { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 12px; margin-bottom: 18px; }
    .pa-stat { border: 1px solid #e5e7eb; border-radius: 10px; background: #fff; padding: 12px 14px; }
    .pa-stat.is-accent { border-color: #d1d5db; }
    .pa-stat small { display: block; color: #6b7280; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: .06em; margin-bottom: 4px; }
    .pa-stat strong { font-size: 24px; font-weight: 800; color: #111; font-variant-numeric: tabular-nums; line-height: 1.1; }

    .pa-tabs { display: flex; flex-wrap: wrap; gap: 6px; border-bottom: 1.5px solid #e5e7eb; margin-bottom: 18px; padding-bottom: 0; }
    .pa-tab { appearance: none; background: transparent; border: 0; border-bottom: 2px solid transparent; margin-bottom: -1.5px;
        padding: 10px 14px; font-size: 13px; font-weight: 600; color: #6b7280; cursor: pointer; display: inline-flex; align-items: center; gap: 7px; border-radius: 6px 6px 0 0; }
    .pa-tab:hover { color: #111; background: #f9fafb; }
    .pa-tab.is-active { color: #111; border-bottom-color: #111; font-weight: 700; }
    .pa-tab-count { font-size: 11px; font-weight: 700; padding: 1px 7px; border-radius: 999px; background: #f3f4f6; color: #374151; }
    .pa-tab.is-active .pa-tab-count { background: #111; color: #fff; }
    .pa-panel { display: none; }
    .pa-panel.is-active { display: block; }

    .pa-card { border: 1px solid #e5e7eb; border-radius: 10px; background: #fff; overflow: hidden; }
    .pa-card > .card-header { background: #fafafa; border-bottom: 1px solid #e5e7eb; padding: 12px 16px;
        font-weight: 700; font-size: 14px; color: #111; display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 10px; }
    .pa-card-title { display: inline-flex; align-items: center; gap: 8px; }
    .pa-card-title svg { width: 17px; height: 17px; color: #111; flex: none; }

    .pa-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 14px; }
    .pa-promo { border: 1px solid #e5e7eb; border-radius: 10px; padding: 14px 16px; background: #fff; transition: border-color .15s ease; }
    .pa-promo:hover { border-color: #9ca3af; }
    .pa-promo-head { display: flex; align-items: flex-start; justify-content: space-between; gap: 10px; }
    .pa-promo-name { font-size: 15px; font-weight: 700; color: #111; line-height: 1.3; }
    .pa-rate-badge { display: inline-flex; align-items: center; padding: 3px 10px; border-radius: 999px;
        background: #f3f4f6; color: #111; border: 1px solid #d1d5db; font-size: 12px; font-weight: 700; white-space: nowrap; }

    .pa-code-row { display: flex; align-items: center; gap: 6px; margin-top: 8px; }
    .pa-code { font-family: SFMono-Regular, Menlo, Consolas, monospace; font-size: 12px; background: #f3f4f6;
        border: 1px solid #e5e7eb; border-radius: 6px; padding: 3px 8px; color: #111; font-weight: 600; }
    .pa-copy { border: 1px solid #d1d5db; background: #fff; border-radius: 6px; font-size: 11px; font-weight: 600; padding: 3px 9px; color: #374151; cursor: pointer; }
    .pa-copy:hover { background: #f3f4f6; color: #111; }

    .pa-meter { height: 6px; border-radius: 999px; background: #f3f4f6; overflow: hidden; margin: 10px 0 5px; }
    .pa-meter div { height: 100%; background: #111; border-radius: 999px; }
    .pa-tags { display: flex; flex-wrap: wrap; gap: 5px; margin-top: 10px; }
    .pa-tag { display: inline-block; padding: 3px 8px; border-radius: 6px; background: #f3f4f6; color: #374151;
        font-size: 11px; font-weight: 600; }
    .pa-tag-warn { background: #f3f4f6; color: #111; border: 1px solid #d1d5db; }
    .pa-tag-stop { background: #f3f4f6; color: #4b5563; text-decoration: line-through; }

    .pa-promo-form { border-top: 1px solid #e5e7eb; margin-top: 12px; padding-top: 12px; }
    .pa-group { font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: .07em; color: #6b7280;
        border-bottom: 1px solid #f3f4f6; padding-bottom: 5px; margin: 16px 0 12px; }
    .pa-group:first-child { margin-top: 0; }
    .pa-preview { display: inline-block; margin-top: 6px; padding: 4px 10px; border-radius: 999px;
        background: #f3f4f6; color: #374151; font-size: 12px; font-weight: 600; }

    .pa-btn-primary { background: #111; border: 1px solid #111; color: #fff; font-weight: 600; border-radius: 8px; padding: 8px 16px; }
    .pa-btn-primary:hover { background: #000; border-color: #000; color: #fff; }
    .pa-btn-dark { background: #111; border: 1px solid #111; color: #fff; font-weight: 600; border-radius: 8px; padding: 6px 14px; }
    .pa-btn-dark:hover { background: #000; color: #fff; }

    .pa-pill { display: inline-block; padding: 3px 10px; border-radius: 999px; font-size: 11px; font-weight: 700; }
    .pa-pill-green { background: #e8f5e9; color: #1b5e20; }
    .pa-pill-grey { background: #eeeeee; color: #424242; }
    .pa-pill-blue { background: #e3f2fd; color: #0d47a1; }
    .pa-pill-amber { background: #fff8e1; color: #8d6e00; }
    .pa-pill-red { background: #fdecea; color: #b71c1c; }

    .pa-table thead th { font-size: 11px; text-transform: uppercase; letter-spacing: .06em; color: #6b7280;
        border-bottom: 1.5px solid #111; border-top: 0; font-weight: 700; background: #fafafa; }
    .pa-table td { vertical-align: middle; border-top: 1px solid #f3f4f6; }
    .pa-table .pa-num { font-variant-numeric: tabular-nums; font-weight: 700; }
    .pa-empty { text-align: center; color: #6b7280; padding: 36px 16px; }

    @media (max-width: 991px) { .pa-grid { grid-template-columns: 1fr; } }
    @media (max-width: 767px) { .pa-stats { grid-template-columns: repeat(2, 1fr); } }
</style>

@if ($errors->any())
    <div class="alert alert-danger" role="alert">
        <strong>Could not save your changes.</strong>
        <ul class="mb-0 mt-1">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
    </div>
@endif
@if (!$canManage)
    <div class="alert alert-warning" role="alert">
        Promotion creation, assignment and revocation require test billing mode. The catalogue below is read-only.
    </div>
@endif

<div class="pa-stats">
    <div class="pa-stat is-accent"><small>Live promotions</small><strong>{{ $stats['programmes'] }}</strong></div>
    <div class="pa-stat"><small>Total redemptions</small><strong>{{ $stats['redemptions'] }}</strong></div>
    <div class="pa-stat"><small>Active discounts</small><strong>{{ $stats['active'] }}</strong></div>
    <div class="pa-stat"><small>Revoked</small><strong>{{ $stats['revoked'] }}</strong></div>
</div>

<div class="pa-tabs" role="tablist" aria-label="Promotional discounts sections">
    <button type="button" class="pa-tab {{ $defaultTab === 'promotions' ? 'is-active' : '' }}" data-pa-tab="promotions" role="tab" aria-selected="{{ $defaultTab === 'promotions' ? 'true' : 'false' }}">
        Live promotions <span class="pa-tab-count">{{ $programmes->count() }}</span>
    </button>
    <button type="button" class="pa-tab {{ $defaultTab === 'redemptions' ? 'is-active' : '' }}" data-pa-tab="redemptions" role="tab" aria-selected="{{ $defaultTab === 'redemptions' ? 'true' : 'false' }}">
        Redemptions &amp; assignments <span class="pa-tab-count">{{ $assignments->total() }}</span>
    </button>
    <button type="button" class="pa-tab {{ $defaultTab === 'create' ? 'is-active' : '' }}" data-pa-tab="create" role="tab" aria-selected="{{ $defaultTab === 'create' ? 'true' : 'false' }}">
        + Create promotion
    </button>
    <button type="button" class="pa-tab {{ $defaultTab === 'assign' ? 'is-active' : '' }}" data-pa-tab="assign" role="tab" aria-selected="{{ $defaultTab === 'assign' ? 'true' : 'false' }}">
        Assign to business
    </button>
</div>

{{-- TAB 1: LIVE PROMOTIONS --}}
<div class="pa-panel {{ $defaultTab === 'promotions' ? 'is-active' : '' }}" data-pa-panel="promotions">
    @if ($programmes->isEmpty())
        <div class="pa-card">
            <div class="pa-empty">
                <p class="mb-2 font-weight-bold text-dark">No live promotions yet</p>
                <p class="mb-3">Create your first promotional discount to offer percentage savings at checkout or assign directly to a business.</p>
                <button type="button" class="btn pa-btn-primary btn-sm" data-pa-jump="create">+ Create promotion</button>
            </div>
        </div>
    @else
        <div class="pa-grid">
            @foreach ($programmes as $programme)
                @php
                    $oldKey = "edit.{$programme->id}";
                    $editOpen = collect($errors->keys())->contains(fn ($key) => str_starts_with((string) $key, $oldKey.'.'));
                @endphp
                <div class="pa-promo">
                    <div class="pa-promo-head">
                        <div>
                            <div class="pa-promo-name">{{ $programme->name }}</div>
                            <div class="pa-code-row">
                                <code class="pa-code">{{ $programme->code }}</code>
                                <button type="button" class="pa-copy" data-copy="{{ $programme->code }}">Copy</button>
                            </div>
                        </div>
                        <div class="d-flex align-items-center" style="gap: 6px;">
                            <span class="pa-rate-badge">{{ $formatRate($programme->rate_bps) }} OFF</span>
                            @if ($canManage)
                                <button type="button" class="btn btn-sm btn-outline-secondary"
                                    data-toggle="collapse" data-target="#edit-{{ $programme->id }}"
                                    aria-controls="edit-{{ $programme->id }}" aria-expanded="{{ $editOpen ? 'true' : 'false' }}">Edit</button>
                            @endif
                        </div>
                    </div>

                    @if ($programme->cap !== null)
                        <div class="pa-meter"><div style="width: {{ min(100, (int) round($programme->used / max(1, $programme->cap) * 100)) }}%"></div></div>
                        <small class="text-muted">{{ $programme->used }} of {{ $programme->cap }} redemptions used · {{ $programme->active_redemptions }} active</small>
                    @else
                        <small class="text-muted d-block mt-2">{{ $programme->used }} redemptions · {{ $programme->active_redemptions }} active · unlimited cap</small>
                    @endif

                    <div class="pa-tags">
                        <span class="pa-tag">{{ $programme->months ? $programme->months . ' months' : 'Lifetime' }}</span>
                        <span class="pa-tag">{{ $programme->expires_at ? 'Until ' . $formatDate($programme->expires_at) : 'No expiry' }}</span>
                        @if ($programme->plan_ids)<span class="pa-tag">{{ count($programme->plan_ids) }} plan(s)</span>@endif
                        @if ($programme->restricted_business_id)<span class="pa-tag pa-tag-warn">{{ $restrictedLabel($programme->restricted_business_id) }} only</span>@endif
                        @if ($programme->expired)<span class="pa-tag pa-tag-stop">Expired</span>@endif
                        @if ($programme->full)<span class="pa-tag pa-tag-stop">Full</span>@endif
                    </div>

                    @if ($canManage)
                        <div class="collapse{{ $editOpen ? ' show' : '' }}" id="edit-{{ $programme->id }}">
                            @php
                                $expiryValue = $programme->expires_at
                                    ? $programme->expires_at->copy()->setTimezone('Europe/London')->subDay()->toDateString() : '';
                            @endphp
                            <form method="POST" action="{{ route('admin.promotions.update', $programme->id) }}" class="pa-promo-form">
                                @csrf
                                <div class="pa-group">Edit terms</div>
                                <div class="form-row">
                                    <div class="form-group col-md-7">
                                        <label for="edit-{{ $programme->id }}-name">Name</label>
                                        <input id="edit-{{ $programme->id }}-name" class="form-control form-control-sm" maxlength="255" required
                                            name="edit[{{ $programme->id }}][name]" value="{{ old("$oldKey.name", $programme->name) }}">
                                    </div>
                                    <div class="form-group col-md-5">
                                        <label for="edit-{{ $programme->id }}-percentage">Discount (%)</label>
                                        <input id="edit-{{ $programme->id }}-percentage" class="form-control form-control-sm" type="number"
                                            min="1" max="100" required name="edit[{{ $programme->id }}][percentage]"
                                            value="{{ old("$oldKey.percentage", (int) round($programme->rate_bps / 100)) }}">
                                    </div>
                                </div>
                                <div class="form-row">
                                    <div class="form-group col-md-4">
                                        <label for="edit-{{ $programme->id }}-months">Months</label>
                                        <input id="edit-{{ $programme->id }}-months" class="form-control form-control-sm" type="number" min="1" max="120"
                                            placeholder="Lifetime" name="edit[{{ $programme->id }}][months]" value="{{ old("$oldKey.months", $programme->months) }}">
                                    </div>
                                    <div class="form-group col-md-4">
                                        <label for="edit-{{ $programme->id }}-limit">Max</label>
                                        <input id="edit-{{ $programme->id }}-limit" class="form-control form-control-sm" type="number" min="1"
                                            placeholder="Unlimited" name="edit[{{ $programme->id }}][max_redemptions]" value="{{ old("$oldKey.max_redemptions", $programme->cap) }}">
                                    </div>
                                    <div class="form-group col-md-4">
                                        <label for="edit-{{ $programme->id }}-expiry">Last date</label>
                                        <input id="edit-{{ $programme->id }}-expiry" class="form-control form-control-sm" type="date"
                                            name="edit[{{ $programme->id }}][expires_on]"
                                            value="{{ old("$oldKey.expires_on", $expiryValue) }}">
                                    </div>
                                </div>
                                <div class="form-group">
                                    <label for="edit-{{ $programme->id }}-plans">Eligible plans</label>
                                    @php $editPlans = (array) old("$oldKey.plan_ids", $programme->plan_ids ?: []); @endphp
                                    <select id="edit-{{ $programme->id }}-plans" class="form-control form-control-sm pa-select2" multiple
                                        data-placeholder="All plans (leave empty)"
                                        name="edit[{{ $programme->id }}][plan_ids][]">
                                        @foreach ($plans as $plan)
                                            <option value="{{ $plan->id }}" @selected(in_array($plan->id, $editPlans))>{{ $plan->name }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="form-group">
                                    <label for="edit-{{ $programme->id }}-business">Restrict to one business</label>
                                    <select id="edit-{{ $programme->id }}-business" class="form-control form-control-sm" name="edit[{{ $programme->id }}][business_id]">
                                        <option value="">Any business</option>
                                        @foreach ($businesses as $business)
                                            <option value="{{ $business->id }}" @selected(old("$oldKey.business_id", $programme->restricted_business_id) == $business->id)>{{ $businessLabel($business) }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="form-group">
                                    <label for="edit-{{ $programme->id }}-reason">Reason for the change</label>
                                    <input id="edit-{{ $programme->id }}-reason" class="form-control form-control-sm" maxlength="2000" required
                                        name="edit[{{ $programme->id }}][reason]" value="{{ old("$oldKey.reason") }}">
                                </div>
                                <div class="d-flex align-items-center flex-wrap" style="gap: 8px;">
                                    <button class="btn btn-sm pa-btn-primary">Save promotion</button>
                                    <small class="text-muted">Saved as a new policy version; existing redemptions keep their granted rate.</small>
                                </div>
                            </form>
                        </div>
                    @endif
                </div>
            @endforeach
        </div>
    @endif
</div>

{{-- TAB 2: REDEMPTIONS & ASSIGNMENTS --}}
<div class="pa-panel {{ $defaultTab === 'redemptions' ? 'is-active' : '' }}" data-pa-panel="redemptions">
    <div class="card pa-card">
        <div class="card-header">
            <span class="pa-card-title">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 9a3 3 0 0 1 0 6v2a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-2a3 3 0 0 1 0-6V7a2 2 0 0 0-2-2H4a2 2 0 0 0-2 2Z"/><path d="M13 5v2"/><path d="M13 11v2"/><path d="M13 17v2"/></svg>
                Redemptions and assignments
                <span class="pa-pill pa-pill-grey">{{ $assignments->total() }}</span>
            </span>
            <form method="GET" action="{{ route('admin.promotions.index') }}" class="form-inline my-1 my-md-0" style="gap: 6px;">
                <input class="form-control form-control-sm" type="search" name="q" value="{{ $q }}"
                    placeholder="Business, code or promotion" style="min-width: 210px;">
                <select class="form-control form-control-sm" name="status">
                    <option value="">All statuses</option>
                    @foreach (['active', 'revoked', 'awarded_pending_post_beta', 'cancellation_grace_period', 'permanently_forfeited'] as $option)
                        <option value="{{ $option }}" @selected($status === $option)>{{ $formatStatus($option) }}</option>
                    @endforeach
                </select>
                <button class="btn btn-sm pa-btn-dark">Filter</button>
                @if ($q !== '' || $status !== '')
                    <a class="btn btn-sm btn-outline-secondary" href="{{ route('admin.promotions.index') }}">Reset</a>
                @endif
            </form>
        </div>
        <div class="table-responsive">
            <table class="table table-hover pa-table mb-0">
                <thead>
                    <tr>
                        <th scope="col">Business</th>
                        <th scope="col">Promotion</th>
                        <th scope="col" class="text-right">Discount</th>
                        <th scope="col">Status</th>
                        <th scope="col">Effective window</th>
                        <th scope="col">Redeemed</th>
                        <th scope="col" class="text-center" style="width: 1%;">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($assignments as $assignment)
                        <tr>
                            <td>
                                <span class="font-weight-bold d-block">{{ $assignment->company_name ?: 'Business' }}</span>
                                <small class="text-muted">#{{ $assignment->business_id }}</small>
                            </td>
                            <td>
                                <span class="d-block font-weight-bold">{{ $assignment->programme_name }}</span>
                                <div class="mt-1">
                                    <code class="pa-code">{{ $assignment->code }}</code>
                                    <button type="button" class="pa-copy" data-copy="{{ $assignment->code }}">Copy</button>
                                </div>
                            </td>
                            <td class="text-right text-nowrap pa-num">{{ $formatRate($assignment->rate_bps) }}</td>
                            <td><span class="pa-pill {{ $statusPills[$assignment->status] ?? 'pa-pill-grey' }}">{{ $formatStatus($assignment->status) }}</span></td>
                            <td class="text-nowrap small">
                                {{ $formatDate($assignment->effective_from) ?? '—' }}
                                &rarr; {{ $formatDate($assignment->effective_until) ?? 'ongoing' }}
                            </td>
                            <td class="text-nowrap small">{{ $formatDate($assignment->created_at) ?? '—' }}</td>
                            <td class="text-center">
                                @if ($assignment->status === 'active' && $canManage)
                                    <button class="btn btn-sm btn-outline-danger" type="button"
                                        data-toggle="collapse" data-target="#revoke-{{ $assignment->id }}"
                                        aria-controls="revoke-{{ $assignment->id }}" aria-expanded="false">Revoke</button>
                                @else
                                    <span class="text-muted">&mdash;</span>
                                @endif
                            </td>
                        </tr>
                        @if ($assignment->status === 'active' && $canManage)
                            <tr>
                                <td colspan="7" class="p-0 border-0">
                                    <div class="collapse bg-light" id="revoke-{{ $assignment->id }}">
                                        <form method="POST" action="{{ route('admin.promotions.revoke', $assignment->id) }}"
                                            class="form-row align-items-end px-3 py-2 mb-0">
                                            @csrf
                                            <div class="form-group col-md-9 mb-1">
                                                <label for="revoke-reason-{{ $assignment->id }}">Revocation reason</label>
                                                <input id="revoke-reason-{{ $assignment->id }}" class="form-control form-control-sm"
                                                    name="reason" maxlength="2000" required>
                                            </div>
                                            <div class="form-group col-md-3 mb-1">
                                                <button class="btn btn-sm btn-danger btn-block">Confirm revoke</button>
                                            </div>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        @endif
                    @empty
                        <tr>
                            <td colspan="7">
                                <div class="pa-empty">
                                    @if ($q !== '' || $status !== '')
                                        No redemptions match this filter. <a href="{{ route('admin.promotions.index') }}">Reset filters</a>.
                                    @else
                                        No promotions redeemed or assigned yet.
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($assignments->hasPages())
            <div class="card-footer bg-white">{{ $assignments->links() }}</div>
        @endif
    </div>
</div>

{{-- TAB 3: CREATE PROMOTION --}}
<div class="pa-panel {{ $defaultTab === 'create' ? 'is-active' : '' }}" data-pa-panel="create">
    <div class="card pa-card">
        <div class="card-header">
            <span class="pa-card-title">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 5v14"/><path d="M5 12h14"/></svg>
                Create promotion
            </span>
        </div>
        <div class="card-body">
            <form method="POST" action="{{ route('admin.promotions.store') }}">
                @csrf
                <fieldset{{ !$canManage ? ' disabled' : '' }}>
                    <div class="pa-group">Identity</div>
                    <div class="form-row">
                        <div class="form-group col-md-7">
                            <label for="promo-name">Name</label>
                            <input id="promo-name" class="form-control" name="name" maxlength="255"
                                placeholder="Winter launch offer" value="{{ old('name') }}" required>
                        </div>
                        <div class="form-group col-md-5">
                            <label for="promo-code">Code <span class="font-weight-normal text-muted">(optional)</span></label>
                            <input id="promo-code" class="form-control" name="code" placeholder="Generated from the name" maxlength="64"
                                pattern="[A-Za-z0-9][A-Za-z0-9_-]{2,63}" title="3-64 letters, numbers, hyphens or underscores"
                                value="{{ old('code') }}">
                            <small class="form-text text-muted">Leave blank to auto-generate. Only needed for self-serve checkout entry.</small>
                        </div>
                    </div>

                    <div class="pa-group">Discount &amp; Limits</div>
                    <div class="form-row">
                        <div class="form-group col-md-4">
                            <label for="promo-percentage">Discount (%)</label>
                            <input id="promo-percentage" class="form-control" name="percentage" type="number"
                                min="1" max="100" value="{{ old('percentage') }}" required>
                            <span class="pa-preview" id="promo-preview">Enter a percentage to preview the customer price.</span>
                        </div>
                        <div class="form-group col-md-4">
                            <label for="promo-months">Duration (months)</label>
                            <input id="promo-months" class="form-control" name="months" type="number" min="1" max="120"
                                placeholder="Lifetime" value="{{ old('months') }}">
                            <small class="form-text text-muted">Empty = for as long as the subscription runs.</small>
                        </div>
                        <div class="form-group col-md-4">
                            <label for="promo-limit">Max redemptions</label>
                            <input id="promo-limit" class="form-control" name="max_redemptions" type="number" min="1"
                                placeholder="Unlimited" value="{{ old('max_redemptions') }}">
                        </div>
                    </div>
                    <div class="form-row">
                        <div class="form-group col-md-6">
                            <label for="promo-expiry">Last redemption date</label>
                            <input id="promo-expiry" class="form-control" name="expires_on" type="date" value="{{ old('expires_on') }}">
                            <small class="form-text text-muted">UK time. Empty = no expiry.</small>
                        </div>
                        <div class="form-group col-md-6">
                            <label for="promo-business">Restrict to one business</label>
                            <select id="promo-business" class="form-control" name="business_id">
                                <option value="">Any business</option>
                                @foreach ($businesses as $business)
                                    <option value="{{ $business->id }}" @selected(old('business_id') == $business->id)>{{ $businessLabel($business) }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>

                    <div class="pa-group">Eligibility &amp; Audit</div>
                    <div class="form-row">
                        <div class="form-group col-md-6">
                            <label for="promo-plans">Eligible plans</label>
                            <select id="promo-plans" class="form-control pa-select2" name="plan_ids[]" multiple data-placeholder="All plans (leave empty)">
                                @foreach ($plans as $plan)
                                    <option value="{{ $plan->id }}" @selected(in_array($plan->id, old('plan_ids', [])))>{{ $plan->name }}</option>
                                @endforeach
                            </select>
                            <small class="form-text text-muted">Leave empty for all plans. Applies to subscription, trade-unit and proration charges.</small>
                        </div>
                        <div class="form-group col-md-6">
                            <label for="promo-reason">Reason</label>
                            <textarea id="promo-reason" class="form-control" name="reason" rows="3" maxlength="2000"
                                placeholder="Why is this promotion being created?" required>{{ old('reason') }}</textarea>
                        </div>
                    </div>
                    <button class="btn pa-btn-primary">Create promotion</button>
                </fieldset>
            </form>
        </div>
    </div>
</div>

{{-- TAB 4: ASSIGN TO BUSINESS --}}
<div class="pa-panel {{ $defaultTab === 'assign' ? 'is-active' : '' }}" data-pa-panel="assign">
    <div class="card pa-card">
        <div class="card-header">
            <span class="pa-card-title">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M19 8v6"/><path d="M22 11h-6"/></svg>
                Assign promotion to a business
            </span>
        </div>
        <div class="card-body">
            @if ($programmes->isEmpty())
                <div class="pa-empty">
                    <p class="mb-2 font-weight-bold text-dark">No redeemable promotions yet</p>
                    <p class="mb-3">Create a promotion first before assigning one to a business.</p>
                    <button type="button" class="btn pa-btn-primary btn-sm" data-pa-jump="create">+ Create promotion</button>
                </div>
            @else
                <form method="POST" action="{{ route('admin.promotions.assign') }}" style="max-width: 680px;">
                    @csrf
                    <fieldset{{ !$canManage ? ' disabled' : '' }}>
                        <div class="form-group">
                            <label for="assign-programme">Promotion</label>
                            <select id="assign-programme" class="form-control" name="programme_id" required>
                                <option value="" disabled @selected(!old('programme_id'))>Choose a promotion&hellip;</option>
                                @foreach ($programmes as $programme)
                                    <option value="{{ $programme->id }}"
                                        data-restricted="{{ $programme->restricted_business_id }}"
                                        data-unavailable="{{ ($programme->expired || $programme->full) ? '1' : '0' }}"
                                        @disabled($programme->expired || $programme->full) @selected(old('programme_id') == $programme->id)>
                                        {{ $programme->name }} — {{ $formatRate($programme->rate_bps) }}@if ($programme->expired) — expired @elseif ($programme->full) — full @endif @if ($programme->restricted_business_id) — {{ $restrictedLabel($programme->restricted_business_id) }} only @endif
                                    </option>
                                @endforeach
                            </select>
                            <small id="assign-guard-note" class="form-text text-danger"></small>
                        </div>
                        <div class="form-group">
                            <label for="assign-business">Business</label>
                            <select id="assign-business" class="form-control" name="business_id" required>
                                <option value="" disabled @selected(!old('business_id'))>Choose a business…</option>
                                @foreach ($businesses as $business)
                                    <option value="{{ $business->id }}" @selected(old('business_id') == $business->id)>{{ $businessLabel($business) }}</option>
                                @endforeach
                            </select>
                            <small class="form-text text-muted">Accepted businesses only. Assignment bypasses plan restrictions, not expiry or caps.</small>
                        </div>
                        <div class="form-group">
                            <label for="assign-reason">Reason</label>
                            <input id="assign-reason" class="form-control" name="reason" maxlength="2000" value="{{ old('reason') }}" required>
                        </div>
                        <button class="btn pa-btn-primary">Assign promotion</button>
                    </fieldset>
                </form>
            @endif
        </div>
    </div>
</div>

<script>
    (function () {
        var activateTab = function (name) {
            document.querySelectorAll('[data-pa-tab]').forEach(function (btn) {
                var active = btn.getAttribute('data-pa-tab') === name;
                btn.classList.toggle('is-active', active);
                btn.setAttribute('aria-selected', active ? 'true' : 'false');
            });
            document.querySelectorAll('[data-pa-panel]').forEach(function (panel) {
                panel.classList.toggle('is-active', panel.getAttribute('data-pa-panel') === name);
            });
        };
        document.querySelectorAll('[data-pa-tab]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                activateTab(btn.getAttribute('data-pa-tab'));
            });
        });
        document.querySelectorAll('[data-pa-jump]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                activateTab(btn.getAttribute('data-pa-jump'));
            });
        });

        var pct = document.getElementById('promo-percentage');
        var preview = document.getElementById('promo-preview');
        var sync = function () {
            var v = parseFloat(pct.value);
            preview.textContent = (v > 0 && v <= 100)
                ? 'Customer pays ' + (Math.round((100 - v) * 100) / 100) + '% of the recurring price.'
                : 'Enter a percentage to preview the customer price.';
        };
        if (pct && preview) { pct.addEventListener('input', sync); sync(); }

        var code = document.getElementById('promo-code');
        if (code) {
            code.addEventListener('input', function () {
                code.value = code.value.toLowerCase().replace(/[^a-z0-9_-]/g, '');
            });
        }

        document.querySelectorAll('.pa-copy').forEach(function (btn) {
            btn.addEventListener('click', function () {
                if (!navigator.clipboard) { return; }
                navigator.clipboard.writeText(btn.getAttribute('data-copy'));
                var original = btn.textContent;
                btn.textContent = 'Copied';
                setTimeout(function () { btn.textContent = original; }, 1200);
            });
        });

        var codeSel = document.getElementById('assign-programme');
        var bizSel = document.getElementById('assign-business');
        var note = document.getElementById('assign-guard-note');
        var guard = function () {
            if (!codeSel || !bizSel) { return; }
            var biz = bizSel.value;
            var reset = false;
            Array.prototype.forEach.call(codeSel.options, function (opt) {
                var restricted = opt.getAttribute('data-restricted');
                var blocked = restricted && biz && restricted !== biz;
                opt.disabled = opt.getAttribute('data-unavailable') === '1' || !!blocked;
                if (opt.selected && opt.disabled) { reset = true; }
            });
            if (reset) { codeSel.value = ''; }
            if (note) {
                note.textContent = reset ? 'The selected promotion is not available for this business. Choose another.' : '';
            }
        };
        if (codeSel && bizSel) {
            bizSel.addEventListener('change', guard);
            guard();
        }
    })();
</script>
@endsection

@section('scripts_lib')
<script src="{{ URL::to('modules/admin/app-assets/vendors/js/forms/select/select2.full.min.js') }}"></script>
@endsection

@section('script')
<script>
    $(function () {
        if ($.fn.select2) {
            $('.pa-select2').each(function () {
                var $el = $(this);
                $el.select2({
                    width: '100%',
                    placeholder: $el.data('placeholder') || 'Select...',
                    allowClear: true
                });
            });
        }
    });
</script>
@endsection
