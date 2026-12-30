@extends('admin::admin.layout.app')
@section('css_custom')
<link rel="stylesheet" type="text/css" href="{{ URL::to('modules/admin/app-assets/vendors/css/tables/datatable/datatables.min.css') }}">
<style>
    .dataTables_wrapper .dataTables_length{
        display: none;
    }
    .dataTables_wrapper .dataTables_filter{
        display: none;
    }
    table.dataTable thead{
        background: #fafbfc;
        color: black;
    }
    .table-striped tbody tr:nth-of-type(odd) {
        background-color: white;
    }
    table.dataTable tbody td {
        padding: 8px 10px;
        padding-bottom: 2px;
        padding-top: 2px;
        font-size: 10px;
        color: black;
    }
    .dataTables_wrapper .dataTables_info{
        display: none;
    }
    table.dataTable thead th, table.dataTable thead td {
        padding: 10px 18px;
        border-bottom: 1px solid #111;
        font-size: 11px;
        padding-left: 8px;
        padding-right: 1px;
    }
    th {
        white-space: pre-line;
    }
    table.dataTable tfoot th, table.dataTable tfoot td {
        padding: 10px 18px 6px 18px;
        border-top: 1px solid #111;
        font-size: 10px;
        padding-right: 0px;
        padding-left: 8px;
        color: black;
    }
    .footers{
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
</style>
@endsection
@section('header')
<div class="content-header bg-white">
    <div class="row" style="border-bottom: 3px solid #949494;">
        <div class="col-xl-12 col-12 bg-white headerbg" style="padding-left: 32px;padding-top: 13px;">
           <h3 class="h3">Vehicle Specialists</h3>
           <div class="breadcrumb-wrapper col-12">
            <ol class="breadcrumb">
                <li class="breadcrumb-item"><a style="color: black" href="{{route('admin.ref.data')}}">Product settings</a>
                </li>
                <li class="breadcrumb-item">Vehicle Specialists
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
        <div style="border-radius: 7px;border: 2px solid black; ">
            <h4 class="h3" style="font-weight: 600; font-size: 17px;padding: 10px; ">
                <img src="/settings.png" style="width: 29px; margin-top: 1px;"> Vehicle Specialists
            </h4>
        </div>
    </div>
    <div class="col-md-9" id="contens" style="border: 2px solid black;border-radius: 6px;margin-bottom: 10px;padding-left: 0;padding-right: 0;">
        <div class="row" style="margin-right: 0;margin-left: 0;">
            <div class="col-md-12" style="border-bottom: 2px solid black;">
                <h3 style="font-size: 20px; padding: 10px; margin-left: -11px; color: black;padding-bottom: 0px;">Vehicle Specialists</h3>
            </div>
        </div>

        <div class="row m-0 mt-2">
            <div class="col-md-11">
                <input type="text" class="form-control" id="myInputTextField" style="border: 2px solid black; border-radius: 6px;" placeholder="Search">
            </div>
            <div class="col-md-1" style="margin-top: 7px">
                <a href=""><i class="ft-filter" style="font-size: 30px;color: black;"></i></a>
            </div>
        </div>

        <div class="row mt-2 mb-4">
            <div class="col-md-12">
                <div class="table-responsive">
                    <table class="table table-striped table-bordered zero-configuration">
                        <thead>
                            <tr>
                                <th>Id</th>
                                <th>Name</th>
                                <th>Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($warranty_jobs as $warranty_job)
                            <tr>
                                <td>{{ $loop->iteration }}</td>
                                <td>{{ Str::ucfirst($warranty_job['name']) }}</td>
                                <td>
                                    <a href="{{route('admin.vehicle.specialist.edit',$warranty_job['id'])}}" class="primary edit mr-1"><i class="la la-pencil"></i></a>
                                    <a class="danger delete mr-1" onclick="delete_this(`{{ $warranty_job['id'] }}`,`{{ route('admin.vehicle.specialist.destroy',$warranty_job->id) }}`)"><i class="la la-trash-o"></i></a>
                                </td>
                            </tr>
                            @endforeach
                        </tbody>
                        <tfoot>
                            <tr>
                                <th>Id</th>
                                <th>Name</th>
                                <th>Action</th>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>
        </div>

        <div class="footers">
            <a href="{{route('admin.vehicle.specialist.add')}}">
                <button type="button" class="btn btn-dark round btn-min-width mr-1 mb-1" style="float: right;">ADD</button>
            </a>
        </div>
    </div>
</div>
@endsection

@section('script')
<script src="/modules/admin/app-assets/vendors/js/tables/datatable/datatables.min.js"></script>
<script>
    oTable = $('.zero-configuration').DataTable({
        "bPaginate": $('.zero-configuration tbody tr').length > 10,
        "iDisplayLength": 10,
        "bAutoWidth": false,
        "ordering": false,
    });
    $('#myInputTextField').keyup(function(){
        oTable.search($(this).val()).draw();
    });
</script>
<script>
    function delete_this(id, url) {
        swal({
                title: "Are you sure?",
                text: "But you will still be able to retrieve this file.",
                type: "warning",
                showCancelButton: true,
                confirmButtonColor: "#DD6B55",
                confirmButtonText: "Yes, archive it!",
                cancelButtonText: "No, cancel please!",
                closeOnConfirm: false,
                closeOnCancel: false
            },
            function(isConfirm) {
                if (isConfirm) {
                    window.location.href = url || ("{{ url('admin/reference/data/vehicle/specialist/destroy') }}/" + id);
                } else {
                    swal("Cancelled", "Your imaginary file is safe :)", "error");
                }
            });
    }
</script>
@endsection
