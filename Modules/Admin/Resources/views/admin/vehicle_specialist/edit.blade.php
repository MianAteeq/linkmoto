@extends('admin::admin.layout.app')
@section('css_custom')
<style>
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
    .form-control {
        border: 2px solid black!important;
        height: calc(1em + 1.4rem + 0px);
        border-radius: 7px;
        width: 60%;
    }
    body{
        color: black;
    }
    .form-control:focus {
        color: #4e5154;
        background-color: #fff;
        border-color: black;
        outline: 0;
        box-shadow: none;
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
                <li class="breadcrumb-item"><a style="color: black" href="{{route('admin.vehicle.specialist')}}">Vehicle Specialists</a>
                </li>
                <li class="breadcrumb-item">Edit Vehicle Specialist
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
                <img src="/settings.png" style="width: 22px;margin-top: -5px;"> Edit Vehicle Specialist
            </h4>
        </div>
    </div>
    <div class="col-md-9" style="border: 2px solid black;border-radius: 6px;margin-bottom: 10px;padding-left: 0;padding-right: 0;">
        <div class="row" style="margin-right: 0;margin-left: 0;">
            <div class="col-md-12" style="border-bottom: 2px solid black;">
                <h3 style="font-size: 20px; padding: 10px; margin-left: -11px; color: black;padding-bottom: 0px;">Vehicle Specialist information</h3>
            </div>
        </div>
        <form action="{{route('admin.vehicle.specialist.update')}}" id="contens" method="POST" enctype="multipart/form-data">
            @csrf
            <input type="hidden" name="id" value="{{$warranty_job['id']}}">
            <input type="hidden" name="old_image" value="{{$warranty_job['image']}}">
            <div class="link-body" style="padding: 10px">
                <div class="form-group row">
                    <label class="col-md-4 label-control" for="name">Name *</label>
                    <div class="col-md-8 mx-auto">
                        <input type="text" id="name" class="form-control" value="{{$warranty_job['name']}}" onkeyup="lookup(this);" name="name" placeholder="Name">
                        <p class="text-danger name" style="padding-left: 10px;width:100%;display: none;margin-bottom: -8px;">This Field is Required !</p>
                        @if ($errors->has('name'))
                            <span class="text-danger">{{ $errors->first('name') }}</span>
                        @endif
                    </div>
                </div>
                <div class="form-group row">
                    <label class="col-md-4 label-control" for="image">Image</label>
                    <div class="col-md-8 mx-auto">
                        <input type="file" id="image" class="form-control" name="image">
                    </div>
                </div>
                @if (!empty($warranty_job['image']))
                <div class="form-group row">
                    <label class="col-md-4 label-control">Preview Image</label>
                    <div class="col-md-8 mx-auto">
                        <a class="btn btn-primary btn-primary_2" style="border-color: #ff6600 !important; background-color: #ff6600 !important;" target="_blank" href="{{URL::to($warranty_job['image'])}}">View</a>
                    </div>
                </div>
                @endif
            </div>
            <div class="footers">
                <button type="button" onclick="submitDetailsForm()" class="btn btn-dark round btn-min-width mr-1 mb-1" style="float: right;">UPDATE</button>
                <a href="{{route('admin.vehicle.specialist')}}"><button type="button" class="btn btn-dark round btn-min-width mr-1 mb-1" style="float: right;">CANCEL</button></a>
            </div>
        </form>
    </div>
</div>
@endsection
@section('script')
<script>
    function lookup(arg) {
        var id = arg.getAttribute('id');
        let val = $(`#${id}`).val();
        if (val === "") {
            $(`#${id}`).attr("style", "border:2px solid red!important;");
        } else {
            $(`#${id}`).attr("style", "border:2px solid black!important;");
            $(`.${id}`).hide();
        }
    }
    function submitDetailsForm() {
        let name = $('#name').val();
        if (name === "" || name === null) {
            $('#name').attr('style', 'border:2px solid red!important');
            $('.name').show();
            return;
        }
        $('#name').attr('style', 'border:2px solid black!important');
        $("form").submit();
    }
</script>
@endsection
