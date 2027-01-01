@extends('vender::layouts.master')

@section('css_custom')
    <style>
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

        .form-control {
            width: 55%;
        }
    </style>
@endsection

@section('header')
    <div class="content-header bg-white">
        <div class="row" style="border-bottom: 3px solid #949494;">
            <div class="col-xl-12 col-12 bg-white headerbg" style="padding-left: 32px;padding-top: 13px;">
                <h3 class="h3">Edit Workstream</h3>
                <div class="breadcrumb-wrapper col-12 p-0">
                    <ol class="breadcrumb">
                        <li class="breadcrumb-item"><a>Products</a>
                        </li>

                        <li class="breadcrumb-item"><a style="color: black"
                                href="{{ route('vender.service.provider') }}">Service Provider</a>
                        </li>
                        <li class="breadcrumb-item"><a style="color: black"
                                href="{{ route('vender.service.provider.trading.unit') }}">Trade Units</a>
                        </li>
                        <li class="breadcrumb-item"><a style="color: black"
                                href="{{ route('vender.service.provider.trading.unit.view', $trading_unit['id']) }}">
                                {{ $trading_unit['name'] }}</a>
                        </li>
                        <li class="breadcrumb-item"><a style="color: black"
                                href="{{ route('vender.service.provider.trading.unit.app.setting', $trading_unit['id']) }}">
                                App Settings</a>
                        </li>
                        <li class="breadcrumb-item"><a style="color: black"
                                href="{{ url('vender/service/provider/trading/unit/app/setting/' . $trading_unit['id']) }}#collaptr_Workstream_info">Workstream
                            </a>
                        </li>
                        <li class="breadcrumb-item">
                            <a style="color: black"
                                href="{{ url('vender/service/provider/trading/unit/view/work/stream/7/' . $trading_unit['id']) }}">
                                View Workstream
                            </a>
                        </li>
                        <li class="breadcrumb-item">
                            Edit Workstream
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
                        style="border-radius: 7px; border: 2px solid #ff6600; padding: 10px; font-weight: 600; font-size: 17px; color: #ff6600;margin-left: 15px;">
                        App settings</h2>
                </a>
                <a href="{{ route('vender.service.provider.trading.unit.app.data', $trading_unit['id']) }}">
                    <h4 class="h3"
                        style="border-radius: 7px; border: 2px solid black; padding: 10px; font-weight: 600; font-size: 17px; color: black;margin-left: 15px;">
                        App data </h2>
                </a>
                {{-- <a href="{{route('vender.service.provider.trading.unit.hub.setting',$trading_unit['id'])}}"> <h4 class="h3" style="border-radius: 7px; border: 2px solid black; padding: 10px; font-weight: 600; font-size: 17px; color: black;margin-left: 15px;"> Hub profile settings </h2> </a> --}}


            </div>

            <div class="card default-collapse collapse-icon accordion-icon-rotate"
                style="box-shadow: none;margin-top: -6px;">









                <a id="headingCollapse1" href="{{ redirect()->back()->getTargetUrl() }}" class="card-header info mt-2"
                    style="border: 2px solid black;border-radius: 7px !important;padding: 1.2rem 1rem;color: black !important;"
                    data-toggle="" aria-expanded="false">
                    <div class="card-title lead collapsed">Update Workstream</div>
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
                        <form action="{{ route('vender.service.provider.trading.unit.update.work.stream.submit') }}"
                            id="contens" method="POST" enctype="multipart/form-data" id="contens">
                            @csrf
                            <div class="link-body" style="padding: 10px">

                                <input type="hidden" name="trading_unit_id" value="{{ $trading_unit['id'] }}">
                                <input type="hidden" name="id" value="{{ $workstream['id'] }}">
                                <div class="form-group row">
                                    <label class="col-md-4 label-control" for="eventRegInput5">Workstream name * </label>
                                    <div class="col-md-8 mx-auto">
                                        <input type="text" id="workstream_name" class="form-control"
                                            value="{{ $workstream['workstream_name'] }}" onkeyup="lookup(this);"
                                            name="workstream_name" placeholder="Workstream name">
                                        @if ($errors->has('workstream_name'))
                                            <p class="text-danger workstream_name"
                                                style="padding-left: 10px;width:100%;margin-bottom: -8px;">
                                                {{ $errors->first('workstream_name') }}</p>
                                        @else
                                            <p class="text-danger workstream_name"
                                                style="padding-left: 10px;width:100%;display: none;margin-bottom: -8px;">
                                                This Field is Required !</p>
                                        @endif
                                    </div>
                                </div>



                                <div class="form-group row" style="margin-bottom: 0.5rem ">
                                    <label class="col-md-4 label-control" for="eventRegInput5">Status *
                                    </label>
                                    <div class="col-md-8 mx-auto">
                                        <select class="form-control" name="status" id="workstream_status" onchange="syncDefaultWorkstreamField()">
                                            <option value="ACTIVE" @if ($workstream['status'] == 'ACTIVE') selected @endif>Active
                                            </option>
                                            <option value="INACTIVE" @if ($workstream['status'] == 'INACTIVE') selected @endif>
                                                Inactive</option>


                                        </select>

                                    </div>
                                </div>

                                <div class="form-group row" style="margin-bottom: 0.5rem ">
                                    <label class="col-md-4 label-control" for="is_default">Default Workstream
                                    </label>
                                    <div class="col-md-8 mx-auto">
                                        <select class="form-control" name="is_default" id="is_default">
                                            <option value="0" @if (empty($workstream['is_default'])) selected @endif>No</option>
                                            <option value="1" @if (!empty($workstream['is_default'])) selected @endif>Yes</option>
                                        </select>
                                        @if ($errors->has('is_default'))
                                            <p class="text-danger" style="padding-left: 10px;width:100%;margin-bottom: -8px;">
                                                {{ $errors->first('is_default') }}</p>
                                        @endif
                                    </div>
                                </div>



                            </div>
                            <div class="footers">

                                <button type="button" onclick="submitDetailsForm()"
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
        function syncDefaultWorkstreamField() {
            const statusVal = $('#workstream_status').val();
            const $defaultSelect = $('#is_default');
            if (statusVal !== 'ACTIVE') {
                $defaultSelect.val('0').prop('disabled', true);
            } else {
                $defaultSelect.prop('disabled', false);
            }
        }
        $(document).ready(syncDefaultWorkstreamField);

        function submitDetailsForm() {
            let array = ['workstream_name'];

            let status = false;
            array.some((item) => {
                let name = $(`#${item}`).val();
                console.log(name, item);

                if (name === "") {


                    $(`#${item}`).attr('style', 'border:2px solid red!important;');




                    return false;

                } else {

                    $(`#${item}`).attr('style', 'border:2px solid black!important;');


                }
            });
            array.some((item) => {
                let name = $(`#${item}`).val();
                console.log(name, item);

                if (name === "") {


                    $(`#${item}`).attr('style', 'border:2px solid red!important;');

                    status = false;


                    return true;

                } else {

                    $(`#${item}`).attr('style', 'border:2px solid black!important;');
                    status = true;

                }
            });



            // return;


            if (status == true) {
                $("form").submit();
            }






        }
    </script>
@endsection
