<?php

namespace Modules\Vender\Http\Controllers;

use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\Admin\Entities\CarMaker;
use Modules\Admin\Entities\JobType;
use Modules\Admin\Entities\PriceType;
use Modules\Admin\Entities\WarrantyJob;
use Modules\Vender\Entities\TradingUnit;
use Modules\Admin\Entities\PaymentMethod;
use Modules\Vender\Entities\QuickProduct;
use Illuminate\Contracts\Support\Renderable;
use Modules\Admin\Entities\VehicleSpecialist;
use Modules\Admin\Entities\AccreditationScheme;
use Modules\Vender\Entities\BookingJobRequest;
use Modules\Vender\Entities\JobRequest;
use Modules\Vender\Entities\TradingUnitJobType;
use Modules\Vender\Entities\QuickProductJobType;
use Modules\Vender\Entities\TradingUnitHubProfile;
use Modules\Vender\Entities\TradingUnitWarrentyJob;
use Modules\Vender\Entities\TradingUnitPaymentMethod;
use Modules\Vender\Entities\TradingUnitVehicleSpecialist;
use Modules\Vender\Entities\TradingUnitAccreditationScheme;

class ServiceProviderHubSettingController extends Controller
{
    public function onlineStatus($id)
    {


        $user = auth()->user();
        $is_hub = "on";
        $is_advertise = "off";


        if (isset($user->profile->package)) {

            $package_name = $user->profile->package['name'];

            if ($package_name == "MINI") {
                $is_hub = "off";
            }
            if ($package_name == "HATCHBACK") {
                $is_hub = "on";
                $is_advertise = "on";
            }
            if ($package_name == "Advertise only") {
                $is_hub = "on";
                $is_advertise = "on";
            }
        }


        $trading_unit = TradingUnit::with('warranty_jobs')->find($id);



        return view('vender::service_provider.trading_unit.hub_setting.edit_online_status', get_defined_vars());
    }
    public function jobTypes($id)
    {


        $user = auth()->user();


        $trading_unit = TradingUnit::with('warranty_jobs')->find($id);

        $job_types = JobType::all()->groupBy('parent_id');



        return view('vender::service_provider.trading_unit.hub_setting.job_types', get_defined_vars());
    }
    public function warrantyJob($id)
    {


        $user = auth()->user();


        $trading_unit = TradingUnit::with('warranty_jobs')->find($id);

        $job_types = WarrantyJob::all();



        return view('vender::service_provider.trading_unit.hub_setting.warrenty_job', get_defined_vars());
    }

    public function warrantyJobSubmit(Request $request)
    {


        // return $request;


        TradingUnitWarrentyJob::where('trading_id', $request['id'])->delete();
        foreach ($request->input('warrenty_id', []) as $warranty_id) {
            TradingUnitWarrentyJob::create([
                'trading_id' => $request['id'],
                'warranty_id' => $warranty_id
            ]);
        }

        return  redirect()->route('vender.service.provider.trading.unit.app.setting', $request['id']);
    }
    public function vehicleSpecialist($id)
    {
        $user = auth()->user();

        $trading_unit = TradingUnit::with('vehicle_specialists')->find($id);

        $car_makers = CarMaker::orderBy('name')->get();
        $job_types = VehicleSpecialist::all();

        return view('vender::service_provider.trading_unit.hub_setting.vehicle_specalist', get_defined_vars());
    }

    public function vehicleSpecialistSubmit(Request $request)
    {
        TradingUnitVehicleSpecialist::where('trading_id', $request['id'])->delete();

        foreach ($request->input('car_maker_id', []) as $carMakerId) {
            TradingUnitVehicleSpecialist::create([
                'trading_id' => $request['id'],
                'car_maker_id' => $carMakerId,
            ]);
        }

        foreach ($request->input('vehicle_specialist_id', []) as $specialistId) {
            TradingUnitVehicleSpecialist::create([
                'trading_id' => $request['id'],
                'vehicle_specialist_id' => $specialistId,
            ]);
        }

        return redirect()->route('vender.service.provider.trading.unit.app.setting', $request['id']);
    }
    public function accreditationSubmit(Request $request)
    {
        TradingUnitAccreditationScheme::where('trading_id', $request['id'])->delete();
        foreach ($request->input('warrenty_id', []) as $warranty_id) {
            TradingUnitAccreditationScheme::create([
                'trading_id' => $request['id'],
                'accreditation_scheme_id' => $warranty_id
            ]);
        }

        return redirect()->route('vender.service.provider.trading.unit.app.setting', $request['id']);
    }
    public function accreditation($id)
    {
        $user = auth()->user();

        $trading_unit = TradingUnit::with('accreditations')->find($id);

        $job_types = AccreditationScheme::all();

        return view('vender::service_provider.trading_unit.hub_setting.accreditation', get_defined_vars());
    }
    public function productOffer($id)
    {


        $user = auth()->user();


        $trading_unit = TradingUnit::with('warranty_jobs')->find($id);

        $job_types = PaymentMethod::all();

        $services_array = JobType::all();
        $price_types = PriceType::all();



        return view('vender::service_provider.trading_unit.hub_setting.products.add', get_defined_vars());
    }
    public function editProductOffer($id, $trading_id)
    {


        $user = auth()->user();

        $product = QuickProduct::with('job_types', 'job_types.jobtype')->find($id);
        $product_job_types = QuickProductJobType::where('quick_product_id', $id)->pluck('job_type_id')->toArray();
        $product_what_includes = collect(json_decode($product['what_include']))->pluck('job_type_id')->toArray();

        $product_what_include_id = 0;
        if ($product['what_include'] != null) {
            if (count(json_decode($product['what_include'])) > 0) {
                $product_what_include_id = collect(json_decode($product['what_include']))[0]->id;
            }
        }

        $jobstypes = JobType::whereIn('id', $product_job_types)->get();



        $trading_unit = TradingUnit::find($trading_id);

        $job_types = PaymentMethod::all();

        $services_array = JobType::all();
        $price_types = PriceType::all();
        $job_request = JobRequest::where('product_id', $id)->get();
        $job_request_products = BookingJobRequest::where('product_id', $id)->get();

        if (count($job_request) && count($job_request_products)) {

            $is_reference = 1;
        } else {
            $is_reference = 0;
        }



        return view('vender::service_provider.trading_unit.hub_setting.products.edit', get_defined_vars());
    }
    public function viewProductOffer($id, $trading_id)
    {


        $user = auth()->user();

        $product = QuickProduct::with('job_types', 'job_types.jobtype')->find($id);
        $product_job_types = QuickProductJobType::where('quick_product_id', $id)->pluck('job_type_id')->toArray();
        $product_what_includes = collect(json_decode($product['what_include']))->pluck('job_type_id')->toArray();

        $product_what_include_id = 0;
        if ($product['what_include'] != null) {

            if (count(json_decode($product['what_include'])) > 0) {
                $product_what_include_id = collect(json_decode($product['what_include']))[0]->id;
            }
        }

        $jobstypes = JobType::whereIn('id', $product_job_types)->get();



        $trading_unit = TradingUnit::find($trading_id);

        $job_types = PaymentMethod::all();

        $services = JobType::all();
        $price_types = PriceType::all();

        $job_request = JobRequest::where('product_id', $id)->get();
        $job_request_products = BookingJobRequest::where('product_id', $id)->get();

        if (count($job_request) && count($job_request_products)) {

            $is_reference = 1;
        } else {
            $is_reference = 0;
        }




        return view('vender::service_provider.trading_unit.hub_setting.products.view', get_defined_vars());
    }
    public function deleteProductOffer($id, $trading_id)
    {


        $user = auth()->user();

        $product = QuickProduct::with('job_types', 'job_types.jobtype')->find($id);

        $product->delete();




        return  redirect()->route('vender.service.provider.trading.unit.app.setting', $trading_id);
    }
    public function paymentMethod($id)
    {
        $user = auth()->user();

        $trading_unit = TradingUnit::with('payment_methods')->find($id);

        $job_types = PaymentMethod::all();

        return view('vender::service_provider.trading_unit.hub_setting.payment_methhod', get_defined_vars());
    }

    public function paymentMethodSubmit(Request $request)
    {
        TradingUnitPaymentMethod::where('trading_id', $request['id'])->delete();
        foreach ($request->input('warrenty_id', []) as $warranty_id) {
            TradingUnitPaymentMethod::create([
                'trading_id' => $request['id'],
                'payment_method_id' => $warranty_id
            ]);
        }

        return redirect()->route('vender.service.provider.trading.unit.app.setting', $request['id']);
    }
    public function addProductOffer(Request $request)
    {


        // return $request;

        $request->validate(
            [
                'product_name' => ['required', 'string', 'max:255'],
                'price' => ['required', 'numeric'],
                // 'job_type_id' => 'required',
                'job_coverage_id' => 'required',

            ]
        );

        $vender_id = $request->user()->vender_id == 0 ? $request->user()->id : $request->user()->vender_id;
        $latestOrder = QuickProduct::orderBy('created_at', 'DESC')->first();

        if (!empty($request->what_include_id)) {

            $what_include_id = json_decode($request->what_include_id);
        } else {
            $what_include_id = [];
        }

        $obj = QuickProduct::create([
            "vender_id" => $vender_id,
            "trading_id" => $request['id'],
            "product_no" => 'PRD-' . "SVP" . str_pad($vender_id, 5, "0", STR_PAD_LEFT) . "-" . str_pad($latestOrder ? $latestOrder->id + 1 : 0 + 1, 5, "0", STR_PAD_LEFT),
            "job_type_id" => count(json_decode($request->service_id)) > 0 ? json_decode($request->service_id)[0] : 0,
            "job_coverage_id" => $request->job_coverage_id,
            "product_name" => $request->product_name,
            "description" => $request->description,
            "price_type" => $request->price_type,
            "what_include" => json_encode(JobType::whereIn('id', $what_include_id)->get()),
            "term_condition" => $request->term_condition,
            "price" => $request->price,
            "status" => $request->status,


        ]);

        if (isset($request->service_id)) {

            foreach (json_decode($request->service_id) as $key => $job_id) {
                QuickProductJobType::create([
                    "quick_product_id" => $obj['id'],
                    "job_type_id" => $job_id,

                ]);
            }

            # code...
        }




        return  redirect()->route('vender.service.provider.trading.unit.hub.setting.view.product.offer', [$obj['id'], $request['id']]);
    }
    public function updateProductOffer(Request $request)
    {

        // return $request;


        if ($request['is_reference'] == 0) {




            $request->validate(
                [
                    'product_name' => ['required', 'string', 'max:255'],
                    'price' => ['required', 'numeric'],
                    // 'job_type_id' => 'required',
                    'job_coverage_id' => 'required',

                ]
            );

            $vender_id = $request->user()->vender_id == 0 ? $request->user()->id : $request->user()->vender_id;
            $latestOrder = QuickProduct::orderBy('created_at', 'DESC')->first();

            if (!empty($request->what_include_id)) {

                $what_include_id = json_decode($request->what_include_id);
            } else {
                $what_include_id = [];
            }
            $obj = QuickProduct::find($request['product_id'])->update([

                "vender_id" => $vender_id,
                "trading_id" => $request['id'],
                "product_no" => 'PRD-' . "SVP" . str_pad($vender_id, 5, "0", STR_PAD_LEFT) . "-" . str_pad($latestOrder ? $latestOrder->id + 1 : 0 + 1, 5, "0", STR_PAD_LEFT),
                "job_type_id" => count(json_decode($request->service_id)) > 0 ? json_decode($request->service_id)[0] : 0,
                "job_coverage_id" => $request->job_coverage_id,
                "product_name" => $request->product_name,
                "description" => $request->description,
                "price_type" => $request->price_type,
                "what_include" => json_encode(JobType::whereIn('id', $what_include_id)->get()),
                "term_condition" => $request->term_condition,
                "price" => $request->price,
                "status" => $request->status,


            ]);

            if (isset($request->service_id)) {
                QuickProductJobType::where('quick_product_id', $request['product_id'])->delete();

                foreach (json_decode($request->service_id) as $key => $job_id) {
                    QuickProductJobType::create([
                        "quick_product_id" => $request['product_id'],
                        "job_type_id" => $job_id,

                    ]);
                }

                # code...
            }
        } else {
            QuickProduct::find($request['product_id'])->update([


                "status" => $request->status,


            ]);
        }



        return redirect()->route(
            'vender.service.provider.trading.unit.hub.setting.view.product.offer',
            [$request->product_id, $request->id]
        );
    }

    public function jobTypesSubmit(Request $request)
    {
        $actor = $request->user();
        $unit = TradingUnit::where('vender_id', $actor->vender_id ?: $actor->id)->findOrFail($request['id']);

        TradingUnitJobType::where('trading_id', $request['id'])->delete();
        foreach ($request->input('job_type_id', []) as $job_type_id) {
            TradingUnitJobType::create([
                'trading_id' => $request['id'],
                'job_type_id' => $job_type_id
            ]);
        }
        app(\App\Services\Commercial\Founding50AllocationService::class)->afterVerification((int) $unit->vender_id);

        return  redirect()->route('vender.service.provider.trading.unit.app.setting', $request['id']);
    }

    public function socialMedia($id)
    {


        $user = auth()->user();


        $trading_unit = TradingUnit::with('warranty_jobs')->find($id);

        $hub_setting = TradingUnitHubProfile::where('trading_id', $id)->first();

        if (!isset($hub_setting)) {
            TradingUnitHubProfile::create([
                'trading_id' => $id
            ]);
        }



        return view('vender::service_provider.trading_unit.hub_setting.social_media', get_defined_vars());
    }

    public function openingHour($id)
    {


        $user = auth()->user();


        $trading_unit = TradingUnit::with('warranty_jobs')->find($id);
        $startPeriod = Carbon::parse('9:00');
        $endPeriod = Carbon::parse('18:00');
        $period = CarbonPeriod::create($startPeriod, '15 minutes', $endPeriod);

        $hours  = [];

        foreach ($period as $date) {
            $hours[] = $date->format('h:i A');
        }



        return view('vender::service_provider.trading_unit.hub_setting.edit_opening_hour', get_defined_vars());
    }

    public function openingHourSubmit(Request $request)
    {



        $hub_setting = TradingUnitHubProfile::where('trading_id', $request['id'])->first();

        if (isset($hub_setting)) {

            TradingUnitHubProfile::find($hub_setting['id'])->update([

                'trading_id' => $request['id'],
                'is_monday' => $request['is_monday'] ? 1 : 0,
                'is_tuesday' => $request['is_tuesday'] ? 1 : 0,
                'is_wednesday' => $request['is_wednesday'] ? 1 : 0,
                'is_thursday' => $request['is_thursday'] ? 1 : 0,
                'is_friday' => $request['is_friday'] ? 1 : 0,
                'is_saturday' => $request['is_saturday'] ? 1 : 0,
                'is_sunday' => $request['is_sunday'] ? 1 : 0,
                ...$request->except('id', '_token')

            ]);
        } else {

            TradingUnitHubProfile::create([

                'trading_id' => $request['id'],
                'is_monday' => $request['is_monday'] ? 1 : 0,
                'is_tuesday' => $request['is_tuesday'] ? 1 : 0,
                'is_wednesday' => $request['is_wednesday'] ? 1 : 0,
                'is_thursday' => $request['is_thursday'] ? 1 : 0,
                'is_friday' => $request['is_friday'] ? 1 : 0,
                'is_saturday' => $request['is_saturday'] ? 1 : 0,
                'is_sunday' => $request['is_sunday'] ? 1 : 0,
                ...$request->except('id', '_token')

            ]);
        }



        return  redirect()->route('vender.service.provider.trading.unit.app.setting', $request['id']);
    }
    public function socialMediaSubmit(Request $request)
    {
        $request->validate([
            'google_rating' => ['nullable', 'numeric', 'min:0', 'max:5'],
            'google_review_count' => ['nullable', 'integer', 'min:0'],
            'trustpilot_rating' => ['nullable', 'numeric', 'min:0', 'max:5'],
            'trustpilot_review_count' => ['nullable', 'integer', 'min:0'],
        ]);

        $payload = array_merge(
            ['trading_id' => $request['id']],
            $request->except('id', '_token')
        );

        foreach (['google_rating', 'trustpilot_rating'] as $col) {
            $payload[$col] = ($request->filled($col)) ? round((float) $request->input($col), 1) : null;
        }
        foreach (['google_review_count', 'trustpilot_review_count'] as $col) {
            $payload[$col] = ($request->filled($col)) ? (int) $request->input($col) : null;
        }

        $hub_setting = TradingUnitHubProfile::where('trading_id', $request['id'])->first();

        if (isset($hub_setting)) {
            TradingUnitHubProfile::find($hub_setting['id'])->update($payload);
        } else {
            TradingUnitHubProfile::create($payload);
        }

        return redirect()->route('vender.service.provider.trading.unit.app.setting', $request['id']);
    }

    public function onlineStatusSubmit(Request $request)
    {
        $actor = $request->user();
        $unit = TradingUnit::where('vender_id', $actor->vender_id ?: $actor->id)->findOrFail($request['id']);

        $hub_setting = TradingUnitHubProfile::where('trading_id', $request['id'])->first();

        if (isset($hub_setting)) {

            TradingUnitHubProfile::find($hub_setting['id'])->update([

                'trading_id' => $request['id'],
                'is_marketplace' => $request['is_marketplace'] ? 1 : 0,
                'is_quote' => $request['is_quote'] ? 1 : 0,
                'is_booking' => $request['is_booking'] ? 1 : 0,

            ]);
        } else {

            TradingUnitHubProfile::create([

                'trading_id' => $request['id'],
                'is_marketplace' => $request['is_marketplace'] ? 1 : 0,
                'is_quote' => $request['is_quote'] ? 1 : 0,
                'is_booking' => $request['is_booking'] ? 1 : 0,

            ]);
        }



        app(\App\Services\Commercial\Founding50AllocationService::class)->afterVerification((int) $unit->vender_id);
        return  redirect()->route('vender.service.provider.trading.unit.app.setting', $request['id']);
    }
}
