@extends('vender::layouts.master')

@section('css_custom')
    <style>
        /* ================= EXISTING STYLES ================= */

        .footers {
            bottom: 0;
            left: 0;
            border-top: 2px solid black;
            padding-top: 5px;
            width: 100%;
        }

        .btn-dark {
            border-color: black !important;
            background-color: black !important;
            color: #FFFFFF;
        }

        .round {
            border-radius: 0.5rem;
        }

        form .form-control {
            border: 2px solid #000000;
            color: #000000;
        }

        p {
            color: black;
        }

        .form-control:focus {
            color: #000000;
            background-color: #fff;
            border-color: #000000;
            outline: 0;
            box-shadow: none;
        }

        .form-control {
            width: 55%;
        }

        #headingCollapse1:before {
            position: absolute;
            top: 48%;
            right: 20px;
            margin-top: -8px;
            font-family: 'feather';
            content: "\e845" !important;
        }

        /* ================= RESPONSIVE FIXES ================= */

        /* Images responsive */
        img {
            max-width: 100%;
            height: auto;
        }

        /* Prevent overflow */
        h3,
        h4,
        span,
        p,
        label {
            word-wrap: break-word;
        }

        /* Tabs wrap */
        #contens .row {
            flex-wrap: wrap;
        }

        #contens .row a {
            display: inline-block;
            margin-bottom: 10px;
        }

        /* Remove float issues */
        .float-left {
            float: none !important;
        }

        /* Breadcrumb wrap */
        .breadcrumb {
            flex-wrap: wrap;
        }

        /* Buttons */
        .btn {
            white-space: normal;
        }

        /* Card */
        .card {
            overflow: hidden;
        }

        /* Checkbox spacing */
        .checkboxsas {
            display: block;
        }

        /* ================= MOBILE ================= */
        @media (max-width: 768px) {

            .col-md-3,
            .col-md-9 {
                flex: 0 0 100%;
                max-width: 100%;
            }

            .col-md-3 {
                margin-bottom: 15px;
            }

            /* Fix sidebar floats */
            .col-md-3 div[style*="float: left"] {
                width: 100% !important;
                float: none !important;
                margin-bottom: 5px;
            }

            /* Sidebar spacing */
            .col-md-3 div[style*="margin: 20px"] {
                margin: 10px !important;
            }

            /* Buttons full width */
            .footers button {
                width: 100% !important;
                margin-bottom: 8px;
                float: none !important;
            }

            /* Inputs full width */
            .form-control {
                width: 100% !important;
            }

            /* Checkbox grid → 1 per row */
            .form-group .col-md-3 {
                flex: 0 0 100%;
                max-width: 100%;
            }

            .checkboxsas {
                margin-bottom: 8px;
            }
        }

        /* ================= TABLET ================= */
        @media (min-width: 769px) and (max-width: 1024px) {

            .col-md-3 {
                flex: 0 0 35%;
                max-width: 35%;
            }

            .col-md-9 {
                flex: 0 0 65%;
                max-width: 65%;
            }

            /* Checkbox grid → 2 per row */
            .form-group .col-md-3 {
                flex: 0 0 50%;
                max-width: 50%;
            }
        }

        /* ================= DESKTOP ================= */
        @media (min-width: 1025px) {
            .form-group .col-md-3 {
                flex: 0 0 25%;
                max-width: 25%;
            }
        }

        .jt-toolbar {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 10px;
            margin-bottom: 14px;
        }
        .jt-search {
            flex: 1 1 220px;
            border: 1.5px solid #d1d5db;
            border-radius: 6px;
            padding: 7px 12px;
            font-size: 13.5px;
            color: #111;
            background: #fff;
        }
        .jt-search:focus {
            outline: none;
            border-color: #111;
        }
        .jt-count-badge {
            font-size: 12px;
            font-weight: 700;
            padding: 5px 10px;
            border-radius: 999px;
            background: #111;
            color: #fff;
            white-space: nowrap;
        }
        .jt-btn {
            border: 1px solid #d1d5db;
            background: #fff;
            color: #111;
            border-radius: 6px;
            padding: 6px 11px;
            font-size: 12px;
            font-weight: 600;
            cursor: pointer;
            white-space: nowrap;
        }
        .jt-btn:hover {
            background: #f3f4f6;
            border-color: #9ca3af;
        }
        .jt-group {
            border: 1px solid #e5e7eb;
            border-radius: 8px;
            margin-bottom: 12px;
            background: #fff;
            overflow: hidden;
        }
        .jt-group-head {
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 8px;
            padding: 10px 14px;
            background: #fafafa;
            border-bottom: 1px solid #e5e7eb;
            cursor: pointer;
        }
        .jt-group-title {
            font-size: 14px;
            font-weight: 700;
            color: #111;
            margin: 0;
        }
        .jt-group-meta {
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .jt-group-count {
            font-size: 11.5px;
            font-weight: 600;
            color: #6b7280;
        }
        .jt-group-body {
            padding: 12px 14px;
        }
        .jt-group.is-collapsed .jt-group-body {
            display: none;
        }
        .jt-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(210px, 1fr));
            gap: 8px;
        }
        .jt-item {
            display: flex;
            align-items: center;
            gap: 8px;
            padding: 8px 10px;
            border: 1px solid #e5e7eb;
            border-radius: 6px;
            background: #fff;
            cursor: pointer;
            margin: 0;
            font-size: 13px;
            font-weight: 500;
            color: #1f2937;
            transition: border-color .12s ease, background-color .12s ease;
        }
        .jt-item:hover {
            border-color: #9ca3af;
            background: #f9fafb;
        }
        .jt-item.is-checked {
            border-color: #111;
            background: #f3f4f6;
            color: #111;
            font-weight: 600;
        }
        .jt-item input[type="checkbox"] {
            accent-color: #111;
            width: 15px;
            height: 15px;
            margin: 0;
            flex: none;
            cursor: pointer;
        }
        .jt-empty {
            display: none;
            text-align: center;
            padding: 24px;
            color: #6b7280;
            font-size: 13.5px;
        }
    </style>
@endsection


@section('header')
    <div class="content-header bg-white">
        <div class="row" style="border-bottom: 3px solid #949494;">
            <div class="col-xl-12 col-12 bg-white headerbg" style="padding-left: 32px;padding-top: 13px;">
                <h3 class="h3">Edit Accreditation & schemes</h3>
                <div class="breadcrumb-wrapper col-12 p-0">
                    <ol class="breadcrumb">
                        <li class="breadcrumb-item"><a>Products</a></li>
                        <li class="breadcrumb-item"><a style="color: black"
                                href="{{ route('vender.service.provider') }}">Service
                                Provider</a></li>
                        <li class="breadcrumb-item"><a style="color: black"
                                href="{{ route('vender.service.provider.trading.unit') }}">Trade Units</a></li>
                        <li class="breadcrumb-item"><a style="color: black"
                                href="{{ route('vender.service.provider.trading.unit.view', $trading_unit['id']) }}">{{ $trading_unit['name'] }}</a>
                        </li>
                        <li class="breadcrumb-item"><a
                                href="{{ route('vender.service.provider.trading.unit.app.setting', $trading_unit['id']) }}"
                                style="color: black">App Settings</a></li>
                        <li class="breadcrumb-item"> <a
                                href="{{ url('vender/service/provider/trading/unit/app/setting/' . $trading_unit['id']) }}#accreditation"
                                style="color: black">Accreditation & Schemes</a>
                        </li>
                        <li class="breadcrumb-item">Edit Accreditation & schemes</li>
                    </ol>
                </div>
            </div>
        </div>
    </div>
@endsection


@section('content')
    <style>
        #headingCollapse1::before,
        #headingCollapse1::after {
            display: none !important;
        }

        #headingCollapse1[aria-expanded="true"] .custom-arrow {
            transform: rotate(180deg);
        }
    </style>

    <div class="row">
        <div class="col-md-3" style="margin-bottom: 20px;">
            <div
                style="border-radius: 7px; border: 2px solid black; background: white; display: flex; flex-direction: column;">

                <div style="padding: 15px; display: flex; flex-direction: column; gap: 12px;">
                    <div style="display: flex; align-items: flex-start; gap: 10px;">
                        <img src="/trading_unit.png" style="width: 22px; flex-shrink: 0; margin-top: 2px;">
                        <span style="font-weight: 600; font-size: 16px; line-height: 1.3; color: black;">Trading Unit :
                            {{ $trading_unit['name'] }}</span>
                    </div>

                    <div style="font-weight: 500; font-size: 13px; color: black;">
                        Trading Name : {{ $trading_unit['trading_name']['name'] ?? '' }}
                    </div>

                    <div style="font-weight: 500; font-size: 13px; color: #28a745;">
                        {{ $trading_unit['status'] }}
                    </div>

                    <div style="font-weight: 500; font-size: 13px; color: #28a745;">
                        {{ $trading_unit['active_status'] }}
                    </div>

                    <div style="font-weight: 500; font-size: 13px; color: black;">
                        Created: {{ \Carbon\Carbon::parse($trading_unit['created_at'])->format('d/m/Y') }} at
                        {{ \Carbon\Carbon::parse($trading_unit['created_at'])->format('h:i') }}
                    </div>
                </div>

                <div style="border-top: 2px solid black; padding: 15px; display: flex; flex-direction: column; gap: 10px;">
                    @if ($trading_unit['status'] == 'PENDING' || $trading_unit['status'] == 'INACTIVE')
                        <a href="{{ route('vender.service.provider.trading.unit.active', $trading_unit['id']) }}"
                            style="text-decoration: none;">
                            <button type="button" class="btn btn-dark"
                                style="width: 100%; border-radius: 5px; background: black; color: white; border: none; padding: 10px; font-weight: 600; white-space: normal;">ACTIVATE
                                TRADE UNIT</button>
                        </a>
                    @else
                        <a href="{{ route('vender.service.provider.trading.unit.in.active', $trading_unit['id']) }}"
                            style="text-decoration: none;">
                            <button type="button" class="btn btn-dark"
                                style="width: 100%; border-radius: 5px; background: black; color: white; border: none; padding: 10px; font-weight: 600; white-space: normal;">INACTIVATE
                                TRADE UNIT</button>
                        </a>
                    @endif

                    @if ($trading_unit['active_status'] == 'OFFLINE')
                        <a href="{{ route('vender.service.provider.trading.unit.Online', $trading_unit['id']) }}"
                            style="text-decoration: none;">
                            <button type="button" class="btn btn-dark"
                                style="width: 100%; border-radius: 5px; background: black; color: white; border: none; padding: 10px; font-weight: 600; white-space: normal;">SHOW
                                ONLINE</button>
                        </a>
                    @else
                        <a href="{{ route('vender.service.provider.trading.unit.offline', $trading_unit['id']) }}"
                            style="text-decoration: none;">
                            <button type="button" class="btn btn-dark"
                                style="width: 100%; border-radius: 5px; background: black; color: white; border: none; padding: 10px; font-weight: 600; white-space: normal;">SHOW
                                OFFLINE</button>
                        </a>
                    @endif
                </div>
            </div>
        </div>

        <div class="col-md-9" id="contens" style="margin-bottom: 20px;">

            <div class="row" style="display: flex; gap: 12px; margin-left: 15px; margin-bottom: 20px;">
                <a href="{{ route('vender.service.provider.trading.unit.view', $trading_unit['id']) }}"
                    style="text-decoration: none;">
                    <div
                        style="border: 2px solid black; border-radius: 5px; padding: 8px 20px; color: black; font-weight: 600; font-size: 15px; background: white;">
                        Overview</div>
                </a>
                <a href="{{ route('vender.service.provider.trading.unit.app.setting', $trading_unit['id']) }}"
                    style="text-decoration: none;">
                    <div
                        style="border: 2px solid #ff6600; border-radius: 5px; padding: 8px 20px; color: #ff6600; font-weight: 600; font-size: 15px; background: white;">
                        App settings</div>
                </a>
                <a href="{{ route('vender.service.provider.trading.unit.app.data', $trading_unit['id']) }}"
                    style="text-decoration: none;">
                    <div
                        style="border: 2px solid black; border-radius: 5px; padding: 8px 20px; color: black; font-weight: 600; font-size: 15px; background: white;">
                        App data</div>
                </a>
            </div>

            <div
                style="border: 2px solid black; border-radius: 7px; background: white; margin-left: 15px; overflow: hidden;">

                <a id="headingCollapse1" href="#collaptr_businesss_info"
                    class="card-header info d-flex justify-content-between align-items-center"
                    style="border-bottom: 2px solid black; padding: 15px 20px; color: black !important; text-decoration: none; background: white;"
                    data-toggle="collapse" aria-expanded="true">
                    <h4 style="margin: 0; font-size: 18px; font-weight: normal; color: #333;">Edit Accreditation & schemes
                    </h4>

                    <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" fill="currentColor"
                        class="custom-arrow" viewBox="0 0 16 16" style="transition: transform 0.3s ease;">
                        <path fill-rule="evenodd"
                            d="M1.646 4.646a.5.5 0 0 1 .708 0L8 10.293l5.646-5.647a.5.5 0 0 1 .708.708l-6 6a.5.5 0 0 1-.708 0l-6-6a.5.5 0 0 1 0-.708z" />
                    </svg>
                </a>

                <div id="collaptr_businesss_info" class="collapse show" aria-expanded="true">
                    <form action="{{ route('vender.service.provider.trading.unit.hub.setting.accreditation.submit') }}"
                        method="POST" enctype="multipart/form-data" style="margin: 0;">
                        @csrf
                        <input type="hidden" name="id" value="{{ $trading_unit['id'] }}">

                        <div style="padding: 16px 20px;">
                            @php
                                $selectedIds = collect($trading_unit['accreditations'] ?? [])
                                    ->pluck('accreditation_scheme_id')
                                    ->map(fn ($v) => (int) $v)
                                    ->flip()
                                    ->all();
                            @endphp

                            <div class="jt-toolbar">
                                <input type="search" id="jtSearch" class="jt-search" placeholder="Search accreditations & memberships (e.g. Bosch, AA, RAC)...">
                                <span class="jt-count-badge" id="jtTotalCount">0 selected</span>
                                <button type="button" class="jt-btn" id="jtSelectVisible">Select visible</button>
                                <button type="button" class="jt-btn" id="jtClearAll">Clear all</button>
                            </div>

                            <div id="jtGroups">
                                <div class="jt-group" data-jt-group>
                                    <div class="jt-group-head" data-jt-toggle-collapse>
                                        <h5 class="jt-group-title">Accreditations & Memberships</h5>
                                        <div class="jt-group-meta">
                                            <span class="jt-group-count" data-jt-group-count>0 / {{ count($job_types ?? []) }}</span>
                                            <button type="button" class="jt-btn" data-jt-group-select>Select all</button>
                                        </div>
                                    </div>
                                    <div class="jt-group-body">
                                        <div class="jt-grid">
                                            @foreach ($job_types ?? [] as $job_type)
                                                @php $checked = isset($selectedIds[(int) $job_type['id']]); @endphp
                                                <label class="jt-item {{ $checked ? 'is-checked' : '' }}" data-jt-item data-name="{{ strtolower($job_type['name']) }}">
                                                    <input type="checkbox" name="warrenty_id[]" value="{{ $job_type['id'] }}" @checked($checked)>
                                                    <span>{{ $job_type['name'] }}</span>
                                                </label>
                                            @endforeach
                                        </div>
                                    </div>
                                </div>
                            </div>
                            <div class="jt-empty" id="jtEmpty">No accreditations match your search.</div>
                        </div>

                        <div
                            style="padding: 15px 20px; border-top: 2px solid black; display: flex; justify-content: flex-end; gap: 10px; background: white;">
                            <a href="{{ redirect()->back()->getTargetUrl() }}" style="text-decoration: none;">
                                <button type="button" class="btn btn-dark"
                                    style="border-radius: 5px; padding: 8px 20px; background: black; color: white; border: none; font-weight: 500;">Cancel</button>
                            </a>
                            <button type="submit" class="btn btn-dark"
                                style="border-radius: 5px; padding: 8px 20px; background: black; color: white; border: none; font-weight: 500;">Save</button>
                        </div>

                    </form>
                </div>
            </div>
        </div>
    </div>
@endsection

@section('script')
    <script>
        (function () {
            var totalBadge = document.getElementById('jtTotalCount');
            var searchInput = document.getElementById('jtSearch');
            var emptyNotice = document.getElementById('jtEmpty');

            function updateCounts() {
                var totalChecked = document.querySelectorAll('[data-jt-item] input[type="checkbox"]:checked').length;
                if (totalBadge) {
                    totalBadge.textContent = totalChecked + ' selected';
                }
                document.querySelectorAll('[data-jt-group]').forEach(function (group) {
                    var checkboxes = group.querySelectorAll('[data-jt-item] input[type="checkbox"]');
                    var checked = group.querySelectorAll('[data-jt-item] input[type="checkbox"]:checked').length;
                    var countEl = group.querySelector('[data-jt-group-count]');
                    var toggleBtn = group.querySelector('[data-jt-group-select]');
                    if (countEl) {
                        countEl.textContent = checked + ' / ' + checkboxes.length;
                    }
                    if (toggleBtn) {
                        toggleBtn.textContent = (checked === checkboxes.length && checkboxes.length > 0)
                            ? 'Deselect all'
                            : 'Select all';
                    }
                });
            }

            document.querySelectorAll('[data-jt-item] input[type="checkbox"]').forEach(function (cb) {
                cb.addEventListener('change', function () {
                    cb.closest('[data-jt-item]').classList.toggle('is-checked', cb.checked);
                    updateCounts();
                });
            });

            document.querySelectorAll('[data-jt-group-select]').forEach(function (btn) {
                btn.addEventListener('click', function (e) {
                    e.stopPropagation();
                    var group = btn.closest('[data-jt-group]');
                    var checkboxes = Array.prototype.slice.call(group.querySelectorAll('[data-jt-item] input[type="checkbox"]'));
                    var allChecked = checkboxes.length > 0 && checkboxes.every(function (cb) { return cb.checked; });
                    checkboxes.forEach(function (cb) {
                        cb.checked = !allChecked;
                        cb.closest('[data-jt-item]').classList.toggle('is-checked', cb.checked);
                    });
                    updateCounts();
                });
            });

            document.querySelectorAll('[data-jt-toggle-collapse]').forEach(function (head) {
                head.addEventListener('click', function (e) {
                    if (e.target.closest('button')) return;
                    head.closest('[data-jt-group]').classList.toggle('is-collapsed');
                });
            });

            var selectVisibleBtn = document.getElementById('jtSelectVisible');
            if (selectVisibleBtn) {
                selectVisibleBtn.addEventListener('click', function () {
                    document.querySelectorAll('[data-jt-item]').forEach(function (item) {
                        if (item.style.display === 'none') return;
                        var group = item.closest('[data-jt-group]');
                        if (group && group.style.display === 'none') return;
                        var cb = item.querySelector('input[type="checkbox"]');
                        cb.checked = true;
                        item.classList.add('is-checked');
                    });
                    updateCounts();
                });
            }

            var clearAllBtn = document.getElementById('jtClearAll');
            if (clearAllBtn) {
                clearAllBtn.addEventListener('click', function () {
                    document.querySelectorAll('[data-jt-item] input[type="checkbox"]').forEach(function (cb) {
                        cb.checked = false;
                        cb.closest('[data-jt-item]').classList.remove('is-checked');
                    });
                    updateCounts();
                });
            }

            if (searchInput) {
                searchInput.addEventListener('input', function () {
                    var term = searchInput.value.trim().toLowerCase();
                    var visibleGroups = 0;
                    document.querySelectorAll('[data-jt-group]').forEach(function (group) {
                        var visibleInGroup = 0;
                        group.querySelectorAll('[data-jt-item]').forEach(function (item) {
                            var match = term === '' || (item.getAttribute('data-name') || '').indexOf(term) !== -1;
                            item.style.display = match ? '' : 'none';
                            if (match) visibleInGroup++;
                        });
                        group.style.display = visibleInGroup > 0 ? '' : 'none';
                        if (term !== '' && visibleInGroup > 0) {
                            group.classList.remove('is-collapsed');
                        }
                        if (visibleInGroup > 0) visibleGroups++;
                    });
                    if (emptyNotice) {
                        emptyNotice.style.display = visibleGroups === 0 ? 'block' : 'none';
                    }
                });
            }

            updateCounts();
        })();
    </script>
@endsection
