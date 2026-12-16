@extends('vender::layouts.master')

@section('css_custom')
    <link rel="stylesheet" type="text/css" href="/modules/admin/app-assets/vendors/css/tables/datatable/datatables.min.css">
    <style>
        .subscription-list { border: 2px solid #000; border-radius: 8px; background: #fff; }
        .subscription-list h3 { border-bottom: 2px solid #000; padding: 12px 16px; margin: 0; font-size: 21px; color: #000; }
        .subscription-list .subscription-body { padding: clamp(12px, 2vw, 24px); }
        .subscription-list .subscription-search { width: 100%; max-width: 30rem; border: 1px solid #64748b; border-radius: 8px; min-height: 44px; }
        .subscription-list table.dataTable tbody td { padding: 14px 12px; font-size: 14px; color: #172438; }
        .subscription-list table.dataTable thead th { padding: 12px; font-size: 13px; background: #f4f6f8; color: #172438; }
        .subscription-list .subscription-date { white-space: nowrap; }
        .subscription-list .subscription-status { font-weight: 600; }
        .subscription-list .subscription-status-active { color: #166534; }
        /* --- Table & UI cleanup --- */
        .dataTables_wrapper .dataTables_length,
        .dataTables_wrapper .dataTables_filter,
        .dataTables_wrapper .dataTables_info {
            display: none;
        }

        table.dataTable thead {
            background: #fafbfc;
            color: black;
        }

        .table-striped tbody tr:nth-of-type(odd) {
            background-color: white;
        }

        table.dataTable tbody td {
            padding: 8px 10px;
            font-size: 10px;
            color: black;
        }

        table.dataTable thead th {
            padding: 10px 18px;
            border-bottom: 1px solid #111;
            font-size: 11px;
        }

        /* Center align the table headings */
        table.dataTable thead th,
        table.dataTable thead td {
            text-align: center !important;
            vertical-align: middle !important;
        }

        /* Remove the default DataTables sorting icons (the purple arrows) */
        table.dataTable thead .sorting::before,
        table.dataTable thead .sorting::after,
        table.dataTable thead .sorting_asc::before,
        table.dataTable thead .sorting_asc::after,
        table.dataTable thead .sorting_desc::before,
        table.dataTable thead .sorting_desc::after {
            display: none !important;
            content: none !important;
        }

        .btn-dark {
            border-color: black !important;
            background-color: black !important;
            color: #FFFFFF;
        }

        .round {
            border-radius: 0.5rem;
        }

        /* --- Alignment Styles --- */
        .sidebar-box {
            border-radius: 7px;
            border: 2px solid black;
            padding: 10px;
            height: 100%;
            background: white;
        }

        #contens {
            height: auto !important;
            /* Prevents height freezing */
            margin-bottom: 10px;
        }

        /* Fixed alignment for the header buttons */
        .nav-link-box {
            border-radius: 7px;
            padding: 10px;
            font-weight: 600;
            font-size: 17px;
            display: block;
            text-align: center;
            margin-bottom: 10px;
        }

        /* Remove DataTables default bottom border */
        table.dataTable.no-footer {
            border-bottom: none !important;
        }

        .top-nav-group {
            display: flex;
            flex-wrap: wrap;
            gap: 15px;
            margin-bottom: 20px;
        }

        .nav-btn {
            border-radius: 7px;
            border: 2px solid black;
            padding: 10px 15px;
            font-weight: 600;
            font-size: 17px;
            color: black;
            text-decoration: none;
            text-align: center;
            flex: 1 1 auto;
            min-width: 160px;
            transition: 0.2s;
        }

        .nav-btn.active {
            border-color: #ff6600;
            color: #ff6600;
        }

        @media (max-width: 991px) {
            .nav-btn {
                width: 100%;
            }
        }

        /* --- RESPONSIVE MEDIA QUERIES --- */
        @media (min-width: 769px) {
            .nav-buttons-row {
                display: flex;
                margin-left: 0;
                margin-bottom: 15px;
            }

            .nav-link-box {
                margin-right: 15px;
                min-width: 160px;
            }
        }

        @media (max-width: 768px) {
            .headerbg {
                padding-left: 15px !important;
            }

            /* Stack Sidebar & Content */
            .col-lg-3,
            .col-lg-9 {
                width: 100% !important;
                padding-left: 15px !important;
                padding-right: 15px !important;
            }

            /* Adjust Nav Buttons (Subscriptions/Invoices) for Tablet */
            .nav-buttons-row {
                margin-left: 0 !important;
                margin-right: 0 !important;
            }

            .nav-link-box {
                width: 100%;
                margin-right: 0 !important;
            }

            /* Adjust search row for narrow screens */
            .search-row {
                flex-direction: row !important;
                display: flex;
                align-items: center;
            }

            #myInputTextField {
                margin-bottom: 0;
            }

            .table-responsive {
                border: none;
            }
        }
    </style>
@endsection

@section('header')
    <div class="content-header bg-white">
        <div class="row" style="border-bottom: 3px solid #949494;">
            <div class="col-xl-12 col-12 bg-white headerbg" style="padding-left: 32px; padding-top: 13px;">
                <h3 class="h3">Subscriptions</h3>
                <div class="breadcrumb-wrapper">
                    <ol class="breadcrumb p-0 m-0 pb-2 bg-transparent">
                        <li class="breadcrumb-item"><a>Billing</a></li>
                        <li class="breadcrumb-item">Subscriptions</li>
                    </ol>
                </div>
            </div>
        </div>
    </div>
@endsection

@section('content')
    <div class="row">
        <div class="col-lg-3 col-12 mb-2 align-self-start">
            <div class="sidebar-box">
                <h4 class="h3 d-flex align-items-center" style="font-weight: 600; font-size: 17px; margin: 0;">
                    <img src="/wallet.png" style="width: 22px; margin-right: 8px;"> Billing
                </h4>
            </div>
        </div>

        <div class="col-lg-9 col-12" id="contens">

            <div class="top-nav-group">
                <a href="{{ route('vender.subscription.index') }}" class="nav-btn active">Subscriptions</a>
                <a href="{{ route('vender.invoice.index') }}" class="nav-btn ">Invoices</a>
            </div>

            <div class="subscription-list">
                <div style="display: flex; align-items: center; justify-content: space-between; border-bottom: 2px solid #000; padding: 12px 16px; gap: 10px; flex-wrap: wrap;">
                    <h3 style="border-bottom: 0; padding: 0; margin: 0;">Subscriptions</h3>
                    @if ($canManageCommercialBilling && $commercialSubscriptions->isNotEmpty())
                        <a href="{{ route('vender.commercial.plans') }}" class="btn btn-dark round btn-sm">Change plan</a>
                    @elseif ($subscriptions->isNotEmpty())
                        <a href="{{ route('vender.package.index') }}" class="btn btn-dark round btn-sm">Change plan</a>
                    @endif
                </div>
                <div class="subscription-body">
                    <label for="myInputTextField" class="sr-only">Search subscriptions</label>
                    <input type="search" class="form-control subscription-search mb-2" id="myInputTextField"
                        placeholder="Search subscriptions">
                    <div class="table-responsive">
                        <table class="table table-striped table-bordered zero-configuration" style="width: 100%;">
                            <thead>
                                <tr class="text-center">
                                    <th>ID</th>
                                    <th>Product</th>
                                    <th>Plan</th>
                                    <th>Start Date</th>
                                    <th>End / renewal date</th>
                                    <th>Status</th>
                                    <th>Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($commercialSubscriptions as $subscription)
                                    <tr class="text-center">
                                        <td class="align-middle">C-{{ $subscription->id }}</td>
                                        <td class="align-middle">{{ $subscription->plan?->products->pluck('name')->join(', ') ?: '—' }}</td>
                                        <td class="align-middle">{{ $subscription->plan?->name ?? '—' }}</td>
                                        <td class="align-middle">{{ $subscription->activated_at ? \Illuminate\Support\Carbon::parse($subscription->activated_at)->format('d/m/Y') : '—' }}</td>
                                        <td class="align-middle subscription-date">
                                            @if ($subscription->ends_at)
                                                {{ \Illuminate\Support\Carbon::parse($subscription->ends_at)->format('d/m/Y') }}
                                                <small class="d-block text-muted">Subscription end</small>
                                            @elseif ($subscription->cancel_at_period_end && $subscription->current_period_end)
                                                {{ \Illuminate\Support\Carbon::parse($subscription->current_period_end)->format('d/m/Y') }}
                                                <small class="d-block text-muted">Scheduled cancellation</small>
                                            @elseif ($subscription->stripe_status === 'trialing' && $subscription->trial_ends_at)
                                                {{ \Illuminate\Support\Carbon::parse($subscription->trial_ends_at)->format('d/m/Y') }}
                                                <small class="d-block text-muted">Trial ends</small>
                                            @elseif (in_array($subscription->stripe_status, ['active', 'trialing', 'past_due'], true) && $subscription->current_period_end)
                                                {{ \Illuminate\Support\Carbon::parse($subscription->current_period_end)->format('d/m/Y') }}
                                                <small class="d-block text-muted">Billing period ends</small>
                                            @else
                                                <small class="text-muted">No date recorded</small>
                                            @endif
                                        </td>
                                        <td class="align-middle">
                                            <span class="subscription-status {{ $subscription->access_status === 'active' ? 'subscription-status-active' : '' }}">
                                                {{ $subscription->access_status === 'active' && $subscription->stripe_status === 'trialing'
                                                    ? 'Trialing' : \Illuminate\Support\Str::headline($subscription->access_status) }}
                                            </span>
                                            @if (in_array($subscription->payment_status, ['failed', 'overdue'], true))
                                                <small class="d-block text-danger">Payment outstanding</small>
                                            @endif
                                        </td>
                                        <td class="align-middle">
                                            @if ($canManageCommercialBilling)
                                                <a href="{{ route('vender.commercial.billing') }}" class="mr-1">Billing</a>
                                                <a href="{{ route('vender.commercial.plans') }}" style="color: #ff6600; font-weight: 600;">Change plan</a>
                                            @else
                                                —
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                                @if ($requestedPlan && $commercialSubscriptions->isEmpty())
                                    <tr class="text-center">
                                        <td class="align-middle">—</td>
                                        <td class="align-middle">{{ $requestedPlan->products->pluck('name')->join(', ') }}</td>
                                        <td class="align-middle">{{ $requestedPlan->name }}</td>
                                        <td class="align-middle">—</td>
                                        <td class="align-middle">—</td>
                                        <td class="align-middle">
                                            {{ $canManageCommercialBilling ? 'Awaiting activation' : ($cardVerified ? 'Card verified' : 'Card verification required') }}
                                        </td>
                                        <td class="align-middle">
                                            @if ($canManageCommercialBilling)
                                                <a href="{{ route('vender.commercial.billing') }}">Billing</a>
                                            @else
                                                <a href="{{ route('vender.profiles') }}">Application</a>
                                            @endif
                                        </td>
                                    </tr>
                                @endif
                                @foreach ($subscriptions as $account)
                                    <tr class="text-center">
                                        <td class="align-middle">{{ $loop->iteration }}</td>
                                        <td class="align-middle">Service Provider App</td>
                                        <td class="align-middle">{{ $account['plan']['name'] ?? '' }}</td>
                                        <td class="align-middle">
                                            {{ \Carbon\Carbon::parse($account['start_at'])->format('d/m/Y') }}</td>
                                        <td class="align-middle">
                                            {{ \Carbon\Carbon::parse($account['end_at'])->format('d/m/Y') }}</td>
                                        <td class="align-middle"><span class="text-success">Active</span></td>
                                        <td class="align-middle">
                                            <a href="{{ route('vender.subscription.detail', $account['id']) }}">
                                                <i class="ft-eye" style="color: #ff6600;"></i>
                                            </a>
                                            <a href="{{ route('vender.package.index') }}" style="color: #ff6600; font-weight: 600; margin-left: 8px;">Change plan</a>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
@endsection

@section('script')
    <script src="/modules/admin/app-assets/vendors/js/tables/datatable/datatables.min.js"></script>
    <script>
        $(document).ready(function() {
            var oTable = $('.zero-configuration').DataTable({
                "destroy": true, // <--- This line fixes the reinitialise error
                "bPaginate": $('.zero-configuration tbody tr').length > 10,
                "iDisplayLength": 10,
                "bAutoWidth": false,
                "ordering": false,
                "language": { "emptyTable": "No subscriptions or plan selections yet." },
            });

            $('#myInputTextField').on('input', function() {
                oTable.search($(this).val()).draw();
            });
        });
    </script>
@endsection
