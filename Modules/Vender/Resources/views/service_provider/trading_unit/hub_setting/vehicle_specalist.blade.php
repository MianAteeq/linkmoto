@extends('vender::layouts.master')

@section('css_custom')
    <style>
        /* --- ORIGINAL STYLES --- */
        .footers {
            /* position: absolute; */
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

        #headingCollapse1:before {
            position: absolute;
            top: 48%;
            right: 20px;
            margin-top: -8px;
            font-family: 'feather';
            content: "\e845" !important;
            transition: all 300ms linear 0s;
        }

        /* --- RESPONSIVE FIXES (Overrides inline styles safely) --- */

        /* 1. Base Mobile-First Rules */
        .form-control {
            width: 100%;
            /* Prevents input overflow on small screens */
        }

        .breadcrumb-wrapper {
            overflow-x: auto;
            /* Allows long breadcrumbs to be swiped horizontally */
            white-space: nowrap;
            padding-bottom: 5px;
        }

        /* Fix Sidebar Title & Image Floats */
        .col-md-3 h4>div:first-child {
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .col-md-3 h4>div:first-child>div {
            float: none !important;
            width: auto !important;
        }

        /* Fix Content Header Links (Overview, App Settings, etc.) */
        #contens>.row:first-child {
            display: flex;
            flex-direction: column;
            gap: 10px;
            padding: 0 15px;
        }

        #contens>.row:first-child a {
            display: block;
            width: 100%;
        }

        #contens>.row:first-child h4 {
            margin-left: 0 !important;
            text-align: center;
            width: 100%;
            box-sizing: border-box;
        }

        /* Fix Footer Buttons layout */
        .footers {
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: 10px;
            padding-bottom: 15px;
        }

        .footers a,
        .footers button {
            width: 100% !important;
            float: none !important;
            margin: 0 !important;
        }

        .checkboxsas {
            margin-bottom: 10px;
        }

        /* 2. Desktop Rules (md & up) */
        @media (min-width: 768px) {
            .form-control {
                width: 55%;
                /* Restores your original design width */
            }

            /* Restore header links horizontal layout */
            #contens>.row:first-child {
                flex-direction: row;
            }

            #contens>.row:first-child a {
                width: auto;
            }

            #contens>.row:first-child h4 {
                margin-left: 15px !important;
                text-align: left;
            }

            /* Restore sidebar buttons layout */
            .col-md-3 .footers {
                flex-direction: column;
                align-items: center;
            }

            .col-md-3 .footers a {
                width: 80% !important;
            }

            /* Restore form action buttons (Save/Cancel) */
            #contens form .footers {
                flex-direction: row;
                justify-content: flex-end;
                padding-right: 15px;
            }

            #contens form .footers a,
            #contens form .footers button {
                width: auto !important;
            }
        }

        @media (max-width: 767px) {
            .headerbg {
                padding-left: 15px !important;
                /* Adjusts the 32px padding for mobile screens */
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
                <h3 class="h3">Edit Vehicle Specialist</h3>
                <div class="breadcrumb-wrapper col-12 p-0">
                    <ol class="breadcrumb">
                        <li class="breadcrumb-item"><a>Products</a>
                        </li>

                        <li class="breadcrumb-item"><a style="color: black"
                                href="{{ route('vender.service.provider') }}">Service
                                Provider</a>
                        </li>
                        <li class="breadcrumb-item"><a style="color: black"
                                href="{{ route('vender.service.provider.trading.unit') }}">Trade Units</a>
                        </li>
                        <li class="breadcrumb-item"><a style="color: black"
                                href="{{ route('vender.service.provider.trading.unit.view', $trading_unit['id']) }}">
                                {{ $trading_unit['name'] }}</a>
                        </li>
                        <li class="breadcrumb-item"><a
                                href="{{ route('vender.service.provider.trading.unit.app.setting', $trading_unit['id']) }}"
                                style="color: black">App Settings</a></li>
                        <li class="breadcrumb-item"> <a
                                href="{{ url('vender/service/provider/trading/unit/app/setting/' . $trading_unit['id']) }}#vehicle_specialist"
                                style="color: black">Vehicle Specialist</a>
                        </li>
                        <li class="breadcrumb-item"> Edit Vehicle specialist
                        </li>



                    </ol>
                </div>
            </div>

        </div>
    </div>
@endsection

@section('content')
    <div class="row">
        <div class="col-md-3">
            <div style="border-radius: 7px;border: 2px solid black;  ">
                <h4 class="h3" style="font-weight: 600; font-size: 17px;padding: 10px; ">
                    <div>
                        <div style="float: left; width: 10%;">
                            <img src="/trading_unit.png" style="width: 22px;margin-top: -5px;">
                        </div>
                        <div style="float: left; width: 90%;">
                            <span>Trading Unit : {{ $trading_unit['name'] }}</span>
                        </div>



                    </div>
                    <div style="margin: 20px;margin-top: 53px;font-weight: 500;font-size: 13px;">
                        <span>Trading Name : {{ $trading_unit['trading_name']['name'] ?? '' }}</span>
                    </div>
                    <div style="margin: 20px;margin-top: 15px;font-weight: 500;font-size: 13px;">
                        <span class="success">{{ $trading_unit['status'] }}</span>
                    </div>
                    <div style="margin: 20px;margin-top: 15px;font-weight: 500;font-size: 13px;">
                        <span class="success">{{ $trading_unit['active_status'] }}</span>
                    </div>
                    <div style="margin: 20px;margin-top: 15px;font-weight: 500;font-size: 13px;margin-bottom:0px">
                        <span>Created: {{ \Carbon\Carbon::parse($trading_unit['created_at'])->format('d/m/Y') }} at
                            {{ \Carbon\Carbon::parse($trading_unit['created_at'])->format('h:i') }}</span>
                    </div>

                </h4>
                <div class="footers" style="text-align: center;">

                    @if ($trading_unit['status'] == 'PENDING' || $trading_unit['status'] == 'INACTIVE')
                        <a href="{{ route('vender.service.provider.trading.unit.active', $trading_unit['id']) }}"> <button
                                type="button" style="width: 80%;"
                                class="btn btn-dark round btn-min-width mr-1 mb-1">ACTIVATE TRADE UNIT</button></a>
                    @else
                        <a href="{{ route('vender.service.provider.trading.unit.in.active', $trading_unit['id']) }}">
                            <button type="button" style="width: 80%;"
                                class="btn btn-dark round btn-min-width mr-1 mb-1">INACTIVATE TRADE UNIT</button></a>
                    @endif
                    @if ($trading_unit['active_status'] == 'OFFLINE')
                        <a href="{{ route('vender.service.provider.trading.unit.Online', $trading_unit['id']) }}"> <button
                                type="button" style="width: 80%;" class="btn btn-dark round btn-min-width mr-1 mb-1">SHOW
                                ONLINE</button></a>
                    @else
                        <a href="{{ route('vender.service.provider.trading.unit.offline', $trading_unit['id']) }}"> <button
                                type="button" style="width: 80%;" class="btn btn-dark round btn-min-width mr-1 mb-1">SHOW
                                OFFLINE</button></a>
                    @endif



                </div>

            </div>
        </div>
        <div class="col-md-9" id="contens"
            style="border-radius: 6px;margin-bottom: 10px;padding-bottom: 10px;margin-top: 0px;">
            <div class="row ">
                <a href="{{ route('vender.service.provider.trading.unit.view', $trading_unit['id']) }}">
                    <h4 class="h3"
                        style="border-radius: 7px; border: 2px solid black; padding: 10px; font-weight: 600; font-size: 17px; color: black;margin-left: 15px;">
                        Overview</h2>
                </a>
                <a href="{{ route('vender.service.provider.trading.unit.app.setting', $trading_unit['id']) }}">
                    <h4 class="h3"
                        style="border-radius: 7px; border: 2px solid  #ff6600; padding: 10px; font-weight: 600; font-size: 17px; color:  #ff6600;margin-left: 15px;">
                        App settings</h2>
                </a>
                <a href="{{ route('vender.service.provider.trading.unit.app.data', $trading_unit['id']) }}">
                    <h4 class="h3"
                        style="border-radius: 7px; border: 2px solid black; padding: 10px; font-weight: 600; font-size: 17px; color: black;margin-left: 15px;">
                        App data </h2>
                </a>
                {{-- <a href="{{route('vender.service.provider.trading.unit.hub.setting',$trading_unit['id'])}}"> <h4 class="h3"
        style="border-radius: 7px; border: 2px solid #ff6600; padding: 10px; font-weight: 600; font-size: 17px; color: #ff6600;margin-left: 15px;">
        Hub profile settings </h2> </a> --}}



            </div>

            <div class="card default-collapse collapse-icon accordion-icon-rotate"
                style="box-shadow: none;margin-top: -6px;">





                <a id="headingCollapse1" href="{{ redirect()->back()->getTargetUrl() }}" class="card-header info mt-2"
                    style="border: 2px solid black;border-radius: 7px !important;padding: 1.2rem 1rem;color: black !important;"
                    data-toggle="" aria-expanded="false">
                    <div class="card-title lead collapsed">Edit Vehicle specialist</div>
                </a>
                <div id="collaptr_businesss_info" role="tabpanel" aria-labelledby="headingCollapsebusinesss_info"
                    style="border-left: 2px solid black;
            margin-top: -4px;
            border-right: 2px solid black;
            border-bottom: 2px solid black;
            border-bottom-left-radius: 6px;
            border-bottom-right-radius: 6px;"
                    class="collapse show" aria-expanded="false">
                    <div class="card-content">
                        <form
                            action="{{ route('vender.service.provider.trading.unit.hub.setting.vehicle.specialist.submit') }}"
                            id="contens" method="POST" enctype="multipart/form-data" id="contens"> @csrf
                            <div class="link-body" style="padding: 14px">
                                <input type="hidden" name="id" value="{{ $trading_unit['id'] }}">

                                @php
                                    $selectedMakerIds = collect($trading_unit['vehicle_specialists'] ?? [])
                                        ->pluck('car_maker_id')
                                        ->filter()
                                        ->map(fn ($v) => (int) $v)
                                        ->flip()
                                        ->all();
                                    $selectedOtherIds = collect($trading_unit['vehicle_specialists'] ?? [])
                                        ->pluck('vehicle_specialist_id')
                                        ->filter()
                                        ->map(fn ($v) => (int) $v)
                                        ->flip()
                                        ->all();
                                @endphp

                                <div class="jt-toolbar">
                                    <input type="search" id="jtSearch" class="jt-search" placeholder="Search vehicle specialists (e.g. Audi, BMW, EV, Classic)...">
                                    <span class="jt-count-badge" id="jtTotalCount">0 selected</span>
                                    <button type="button" class="jt-btn" id="jtSelectVisible">Select visible</button>
                                    <button type="button" class="jt-btn" id="jtClearAll">Clear all</button>
                                </div>

                                <div id="jtGroups">
                                    <div class="jt-group" data-jt-group>
                                        <div class="jt-group-head" data-jt-toggle-collapse>
                                            <h5 class="jt-group-title">Manufacturer specialists</h5>
                                            <div class="jt-group-meta">
                                                <span class="jt-group-count" data-jt-group-count>0 / {{ count($car_makers ?? []) }}</span>
                                                <button type="button" class="jt-btn" data-jt-group-select>Select all</button>
                                            </div>
                                        </div>
                                        <div class="jt-group-body">
                                            <div class="jt-grid">
                                                @foreach ($car_makers ?? [] as $maker)
                                                    @php $checked = isset($selectedMakerIds[(int) $maker['id']]); @endphp
                                                    <label class="jt-item {{ $checked ? 'is-checked' : '' }}" data-jt-item data-name="{{ strtolower($maker['name']) }}">
                                                        <input type="checkbox" name="car_maker_id[]" value="{{ $maker['id'] }}" @checked($checked)>
                                                        <span>{{ $maker['name'] }}</span>
                                                    </label>
                                                @endforeach
                                            </div>
                                        </div>
                                    </div>

                                    <div class="jt-group" data-jt-group>
                                        <div class="jt-group-head" data-jt-toggle-collapse>
                                            <h5 class="jt-group-title">Other vehicle specialisms</h5>
                                            <div class="jt-group-meta">
                                                <span class="jt-group-count" data-jt-group-count>0 / {{ count($job_types ?? []) }}</span>
                                                <button type="button" class="jt-btn" data-jt-group-select>Select all</button>
                                            </div>
                                        </div>
                                        <div class="jt-group-body">
                                            <div class="jt-grid">
                                                @foreach ($job_types ?? [] as $job_type)
                                                    @php $checked = isset($selectedOtherIds[(int) $job_type['id']]); @endphp
                                                    <label class="jt-item {{ $checked ? 'is-checked' : '' }}" data-jt-item data-name="{{ strtolower($job_type['name']) }}">
                                                        <input type="checkbox" name="vehicle_specialist_id[]" value="{{ $job_type['id'] }}" @checked($checked)>
                                                        <span>{{ $job_type['name'] }}</span>
                                                    </label>
                                                @endforeach
                                            </div>
                                        </div>
                                    </div>
                                </div>
                                <div class="jt-empty" id="jtEmpty">No vehicle specialists match your search.</div>
                            </div>
                            <div class="footers">
                                <button type="submit"
                                    class="btn btn-dark round btn-min-width mr-1 mb-1" style="float: right;">Save</button>
                                <a href="{{ redirect()->back()->getTargetUrl() }}"><button type="button"
                                        class="btn btn-dark round btn-min-width mr-1 mb-1"
                                        style="float: right;">Cancel</button></a>
                            </div>
                        </form>
                    </div>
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
