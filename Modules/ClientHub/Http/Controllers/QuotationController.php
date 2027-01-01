<?php

namespace Modules\ClientHub\Http\Controllers;

use App\Models\User;
use Exception;
use Illuminate\Contracts\Support\Renderable;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\Vender\Entities\Booking;
use Modules\Vender\Entities\BookingJobItem;
use Modules\Vender\Entities\BookingJobRequest;
use Modules\Vender\Entities\CustomNotification;
use Modules\Vender\Entities\Quotation;
use Modules\Vender\Entities\QuotationJobRequestJobType;
use Kutia\Larafirebase\Facades\Larafirebase;
use Modules\Vender\Entities\ContactDetail;
use Modules\Vender\Entities\TradingUnit;
use Modules\Vender\Entities\Vehicle;
use Modules\Vender\Entities\JobRequest;
use Modules\Vender\Entities\QuickProduct;
use Illuminate\Support\Facades\DB;

class QuotationController extends Controller
{
    public function requestQuotation(Request $request)
    {
        $validator = \Validator::make($request->all(), [
            'provider_id' => ['required', 'integer', 'exists:trading_units,id'],
            'vehicle_id' => ['required', 'integer'],
            'service_type' => ['required', 'in:On-site,Mobile'],
            'quotation_date' => ['nullable', 'date_format:Y-m-d'],
            'quotation_time' => ['nullable', 'string', 'max:50'],
            'note' => ['nullable', 'string', 'max:2000'],
            'address_line_1' => ['nullable', 'string', 'max:1000'],
            'city_and_postcode' => ['nullable', 'string', 'max:500'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'job_requests' => ['required', 'array', 'min:1'],
            'job_requests.*.job_type_id' => ['nullable', 'integer'],
            'job_requests.*.price_type_id' => ['nullable', 'integer'],
            'job_requests.*.product_id' => ['nullable', 'integer'],
            'job_requests.*.name' => ['required', 'string', 'max:500'],
            'job_requests.*.description' => ['nullable', 'string', 'max:2000'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => $validator->errors()->first(),
                'errors' => $validator->errors(),
            ], 422);
        }

        $client = $request->user();
        $vehicle = Vehicle::where('vender_id', $client->id)->find($request->integer('vehicle_id'));
        if (!$vehicle) {
            return response()->json([
                'status' => false,
                'message' => 'The selected vehicle does not belong to this account.',
            ], 422);
        }

        $tradingUnit = TradingUnit::findOrFail($request->integer('provider_id'));
        abort_unless(app(\App\Services\Commercial\EntitlementService::class)->canAcceptHubRequests((int) $tradingUnit->vender_id),
            403, 'This provider does not accept quote requests through Hub.');

        try {
            $quotation = DB::transaction(function () use ($request, $client, $vehicle, $tradingUnit) {
                $contact = ContactDetail::firstOrCreate(
                    ['hub_id' => $client->id, 'vender_id' => $tradingUnit->vender_id],
                    [
                        'contact_no' => 'CON-SVP' . str_pad((string) $tradingUnit->vender_id, 5, '0', STR_PAD_LEFT) . '-' . str_pad((string) (ContactDetail::max('id') + 1), 5, '0', STR_PAD_LEFT),
                        'name' => $client->name,
                        'mobile_no' => $client->phone_no,
                        'email' => $client->email,
                    ]
                );

                if ($request->filled('address_line_1') || $request->filled('city_and_postcode')) {
                    $contact->update([
                        'address' => $request->input('address_line_1'),
                        'city' => $request->input('city_and_postcode'),
                    ]);
                }

                $requests = $request->input('job_requests', []);
                $firstServiceId = collect($requests)->pluck('service_id')->filter()->first();
                $quote = Quotation::create([
                    'vender_id' => $tradingUnit->vender_id,
                    'trading_id' => $tradingUnit->id,
                    'contact_detail_id' => $contact->id,
                    'vehicle_id' => $vehicle->id,
                    'service_id' => $firstServiceId ?: 0,
                    'is_hub' => 1,
                    'quotation_no' => 'QTE-TRU' . str_pad((string) $tradingUnit->id, 5, '0', STR_PAD_LEFT) . '-' . str_pad((string) (Quotation::max('id') + 1), 5, '0', STR_PAD_LEFT),
                    'service_type' => $request->input('service_type'),
                    'status' => 'REQUEST_FOR_PRICE',
                    'quotation_date' => $request->input('quotation_date'),
                    'quotation_time' => $request->input('quotation_time'),
                    'note' => $request->input('note'),
                ]);

                \Modules\Vender\Jobs\SendVendorPushNotificationJob::dispatch(
                    (int) $quote->vender_id,
                    'New Quote Request',
                    'You have received a new quote request (' . $quote->quotation_no . ').',
                    [
                        'type' => 'quote_request',
                        'quotation_id' => (string) $quote->id,
                    ]
                );

                foreach ($requests as $job) {
                    $explicitJobTypeId = $job['job_type_id'] ?? $job['service_id'] ?? null;
                    $productId = $job['product_id'] ?? null;
                    $product = !empty($productId)
                        ? QuickProduct::with('job_types')->find($productId)
                        : null;

                    $jobTypeIds = collect([$explicitJobTypeId])
                        ->merge($product ? $product->job_types->pluck('job_type_id') : [])
                        ->push($product?->job_type_id)
                        ->filter(fn ($id) => !empty($id))
                        ->map(fn ($id) => (int) $id)
                        ->unique()
                        ->values();

                    $primaryJobTypeId = $jobTypeIds->first();

                    $createdJobRequest = JobRequest::create([
                        'vender_id' => $tradingUnit->vender_id,
                        'quotation_id' => $quote->id,
                        'job_type_id' => $primaryJobTypeId,
                        'price_type_id' => $job['price_type_id'] ?? $product?->job_coverage_id ?? null,
                        'product_id' => $productId,
                        'name' => $job['name'],
                        'job_description' => $job['description'] ?? $job['note'] ?? null,
                    ]);

                    foreach ($jobTypeIds as $jtId) {
                        QuotationJobRequestJobType::create([
                            'job_request_id' => $createdJobRequest->id,
                            'job_type_id' => $jtId,
                        ]);
                    }
                }

                return $quote->load([
                    'vehicle.vehicle_model', 'vehicle.vehicle_make', 'vehicle.engine_size',
                    'vehicle.transmission_type', 'vehicle.fuel_type', 'vehicle.color',
                    'contact_detail', 'service', 'job_requests', 'job_requests.job_type',
                    'job_requests.job_types', 'job_requests.job_types.job_type',
                    'job_requests.price_type', 'vender', 'vender.profile',
                ]);
            });

            return response()->json([
                'status' => true,
                'quotation' => $quotation,
                'message' => 'Quote request sent successfully.',
            ], 201);
        } catch (Exception $e) {
            \Log::error('Client quote request failed.', ['exception' => $e]);
            return response()->json([
                'status' => false,
                'message' => 'Unable to send the quote request. Please try again.',
            ], 500);
        }
    }

    public function saveQuotation(Request $request)
    {

        try {
            $validator = \Validator::make($request->all(), [
                'vehicle_id' =>  ['required'],
                'trading_id' =>  ['required'],
                'service_id' =>  ['required'],

            ]);

            if ($validator->fails()) {

                $responseArr['message'] = $validator->errors()->first();
                $responseArr['token'] = '';
                return response()->json($responseArr);
            }


            $vender_id = TradingUnit::find($request['trading_id'])->vender_id;
            if (!app(\App\Services\Commercial\EntitlementService::class)->canAcceptHubRequests((int) $vender_id)) {
                return response()->json(['status' => false, 'message' => 'This provider does not accept quote requests through Hub.'], 403);
            }
            $latestOrderContact = ContactDetail::orderBy('created_at', 'DESC')->first();
            // return 'BKG-SVP' . str_pad($latestOrder->id? $latestOrder->id+1 :0 + 1, 8, "0", STR_PAD_LEFT);
            $contact_detail=ContactDetail::where('hub_id',$request->user()->id)->where('vender_id',$vender_id)->first();
            if($contact_detail==null){
                $contact_detail = ContactDetail::create([
                    "vender_id" => $vender_id,
                    "contact_no"=>'CON-'."SVP".str_pad($vender_id, 5, "0", STR_PAD_LEFT)."-". str_pad($latestOrderContact?$latestOrderContact->id+1: 0 + 1, 5, "0", STR_PAD_LEFT),
                    'name'=>$request->user()->name,
                    'mobile_no'=>$request->user()->phone_no,
                    'email'=>$request->user()->email,
                    'hub_id'=>$request->user()->id

                ]);
            }


            $latestOrder = Quotation::orderBy('created_at', 'DESC')->first();

            $obj = Quotation::create([
                "vender_id" => $vender_id,
                "trading_id" => $request->trading_id,
                "contact_detail_id"=>$contact_detail->id,
                'is_hub'=>1,
                "quotation_no" =>'QTE-'."SVP".str_pad($vender_id, 5, "0", STR_PAD_LEFT)."-".str_pad($latestOrder ? $latestOrder->id + 1 : 0 + 1, 5, "0", STR_PAD_LEFT),
                ...$request->all(),
            ]);

            $quotation = Quotation::with([
                'vehicle.vehicle_model', 'vehicle.vehicle_make', 'vehicle.engine_size', 'vehicle.transmission_type', 'vehicle.fuel_type', 'vehicle.color',
                'contact_detail', 'service', 'job_requests', 'quotation_item'
            ])->find($obj->id);

            \Modules\Vender\Jobs\SendVendorPushNotificationJob::dispatch(
                (int) $obj->vender_id,
                'New Quote Request',
                'You have received a new quote request (' . $obj->quotation_no . ').',
                [
                    'type' => 'quote_request',
                    'quotation_id' => (string) $obj->id,
                ]
            );

            return response()->json([
                'status' => true,
                'quotation' => $quotation,
                'message' => "Quotation Added Successfully",
            ]);
        } catch (Exception $e) {

            return response()->json([
                'status' => false,
                'error' => $e->getMessage(),
                'message' => "Error while Add Quotation".$e,
            ]);
        }
    }

    /***********  Get Single Quotation    ***************/

    public function getSingleQuotation(Request $request)
    {

        try {
            $validator = \Validator::make($request->all(), [
                'id' =>  ['required'],


            ]);

            if ($validator->fails()) {

                $responseArr['message'] = $validator->errors()->first();
                $responseArr['token'] = '';
                return response()->json($responseArr);
            }


            $vender_id = $request->user()->id;

            $quotations = Quotation::with([
                'vehicle.vehicle_model', 'vehicle.vehicle_make', 'vehicle.engine_size', 'vehicle.transmission_type', 'vehicle.fuel_type', 'vehicle.color',
                'contact_detail', 'service', 'job_requests', 'job_requests.job_type', 'job_requests.price_type', 'quotation_item', 'vender', 'vender.profile','job_requests.job_types','job_requests.job_types.job_type',
                'quotation_item.job_types','quotation_item.job_types.job_type','quotation_item.price_type',
                'booking', 'trading_unit.site', 'trading_unit.trading_name'
            ])->whereHas('contact_detail', function ($query) use ($vender_id) {
                $query->where('hub_id', $vender_id);
            })->find($request['id']);

            if ($quotations == null) {
                return response()->json([
                    'status' => false,
                    'quotation' => $quotations,
                    'message' => "Quotation Not Exist",
                ]);
            }

            return response()->json([
                'status' => true,
                'quotation' => $quotations,
                'message' => "Quotation Fetch Successfully",
            ]);
        } catch (Exception $e) {

            return response()->json([
                'status' => false,
                'error' => $e->getMessage(),
                'message' => "Error while getting Quotation",
            ]);
        }
    }

    public function confirmQuotation(Request $request)
    {

        try {
            $validator = \Validator::make($request->all(), [
                'quotation_id' =>  ['required'],

            ]);

            if ($validator->fails()) {

                $responseArr['message'] = $validator->errors()->first();
                $responseArr['token'] = '';
                return response()->json($responseArr);
            }




            Quotation::find($request['quotation_id'])->update([
                "status" => 'REQUEST_FOR_PRICE',

            ]);



            $quotation = Quotation::with(['contact_detail', 'service', 'job_requests', 'quotation_item'])->with('vehicle.vehicle_make')->with('vehicle.vehicle_model')->find($request->quotation_id);

            $notification= new CustomNotification();
            $notification->vender_id= Quotation::find($request['quotation_id'])->vender_id;
            $notification->hub_id=$request->user()->id;
            $notification->hub_id=$request->user()->id;
            $notification->message="You Have the new Quotation Request from Customer Please View";
            $notification->save();

            // Larafirebase::fromArray(['title' => 'Quotation Request', 'body' => 'You Have the new Quotation Request from Customer Please View'])->withAdditionalData([
            //     'vender_id' => Quotation::find($request['quotation_id'])->vender_id,
            //     'user_id' =>0,
            // ])->sendNotification(User::find(Quotation::find($request['quotation_id'])->vender_id)['token']);





            return response()->json([
                'status' => true,
                'quotation' => $quotation,
                'message' => "Quotation Send Successfully",
            ]);
        } catch (Exception $e) {

            return response()->json([
                'status' => false,
                'error' => $e->getMessage(),
                'message' => "Error while Send Quotation ",
            ]);
        }
    }
    public function rejectQuotation(Request $request)
    {

        try {
            $validator = \Validator::make($request->all(), [
                'quotation_id' =>  ['required'],

            ]);

            if ($validator->fails()) {

                $responseArr['message'] = $validator->errors()->first();
                $responseArr['token'] = '';
                return response()->json($responseArr);
            }




            Quotation::find($request['quotation_id'])->update([
                "status" => 'CANCELLED',

            ]);



            $quotation = Quotation::with(['contact_detail', 'service', 'job_requests', 'quotation_item'])->with('vehicle.vehicle_make')->with('vehicle.vehicle_model')->find($request->quotation_id);

            $notification= new CustomNotification();
            $notification->vender_id= Quotation::find($request['quotation_id'])->vender_id;
            $notification->hub_id=$request->user()->id;
            $notification->message="Customer Rejected the Quotation Please View";
            $notification->save();



            // Larafirebase::fromArray(['title' => 'Quotation Request', 'body' => 'Customer Rejected the Quotation Please View'])->withAdditionalData([
            //     'vender_id' => Quotation::find($request['quotation_id'])->vender_id,
            //     'user_id' => 0,
            // ])->sendNotification(User::find(Quotation::find($request['quotation_id'])->vender_id)['token']);





            return response()->json([
                'status' => true,
                'quotation' => $quotation,
                'message' => "Quotation REJECT Successfully",
            ]);
        } catch (Exception $e) {

            return response()->json([
                'status' => false,
                'error' => $e->getMessage(),
                'message' => "Error while Send Quotation ",
            ]);
        }
    }


    public function acceptQuotation(Request $request)
    {

        try {
            $validator = \Validator::make($request->all(), [
                'quotation_id' =>  ['required'],
                'booking_date' => ['required', 'date'],
                'booking_time' => ['required'],

            ]);

            if ($validator->fails()) {

                $responseArr['message'] = $validator->errors()->first();
                $responseArr['token'] = '';
                return response()->json($responseArr);
            }



            Quotation::find($request['quotation_id'])->update([
                "status" => 'EXPIRED',
            ]);

            $latestOrder = Booking::orderBy('created_at', 'DESC')->first();
            $quotation = Quotation::find($request->quotation_id);

            $already_book = Booking::where('quotation_id', $request['quotation_id'])->first();

            if (isset($already_book)) {

                return response()->json([
                    'status' => false,
                    // 'booking' => $bookings,
                    'message' => "Booking already created for this Booking",
                ]);
            }


            $defaultWorkstreamId = !empty($quotation['trading_id'])
                ? \Modules\Vender\Entities\WorkStream::where('trading_id', $quotation['trading_id'])
                    ->where('status', 'ACTIVE')
                    ->where('is_default', true)
                    ->value('id')
                : null;

            $booking = Booking::create([
                "vender_id" => $quotation['vender_id'],
                "booking_no" => 'BK' . str_pad($latestOrder->id ?? 0 + 1, 8, "0", STR_PAD_LEFT),
                "contact_detail_id" => $quotation['contact_detail_id'],
                "vehicle_id" => $quotation['vehicle_id'],
                "service_id" => $quotation['service_id'],
                "workstream_id" => $defaultWorkstreamId ?: null,
                "total" => $quotation['total'],
                "sub_total" => $quotation['sub_total'],
                "vat" => $quotation['vat'],
                "status" => 'DRAFT',
                "booking_date" => $request['booking_date'],
                "booking_time" => $request['booking_time'],
                "quotation_id" => $request['quotation_id'],
            ]);

            foreach ($quotation['job_requests'] as $key => $job_request) {

                BookingJobRequest::create([
                    'booking_id' => $booking['id'],
                    ...collect($job_request)->except('quotation_id', 'created_at', 'updated_at', 'id'),

                ]);
            }
            foreach ($quotation['quotation_item'] as $key => $job_request) {

                BookingJobItem::create([
                    'booking_id' => $booking['id'],
                    ...collect($job_request)->except('quotation_id', 'created_at', 'updated_at', 'id'),

                ]);
            }

            $bookings = Booking::with([
                'vehicle.vehicle_model', 'vehicle.vehicle_make', 'vehicle.engine_size', 'vehicle.transmission_type', 'vehicle.fuel_type', 'vehicle.color',
                'contact_detail', 'service', 'job_requests', 'booking_items'
            ])->find($booking->id);


            $notification = new CustomNotification();
            $notification->vender_id = Quotation::find($request['quotation_id'])->vender_id;
            $notification->hub_id = $request->user()->id;
            $notification->message = "Customer Accept the Quotation Please View";
            $notification->save();


            // Larafirebase::fromArray(['title' => 'Quotation Request', 'body' => 'Customer Accept the Quotation Please View'])->withAdditionalData([
            //     'vender_id' => Quotation::find($request['quotation_id'])->vender_id,
            //     'user_id' => 0,
            // ])->sendNotification(User::find(Quotation::find($request['quotation_id'])->vender_id)['token']);




            return response()->json([
                'status' => true,
                'bookings' => $bookings,
                'message' => "Booking Create Successfully",
            ]);
        } catch (Exception $e) {

            return response()->json([
                'status' => false,
                'error' => $e->getMessage(),
                'message' => "Error while Send Booking ",
            ]);
        }
    }

    /***********  Get Quotation    ***************/

    public function getQuotationDetail(Request $request)
    {

        try {


            $vender_id = $request->user()->id;

            $quotations = Quotation::with([
                'vehicle.vehicle_model', 'vehicle.vehicle_make', 'vehicle.engine_size', 'vehicle.transmission_type', 'vehicle.fuel_type', 'vehicle.color',
                'contact_detail', 'service', 'job_requests', 'quotation_item','vender','vender.profile'
            ])->whereHas('contact_detail', function($q) use($vender_id){
                $q->where('hub_id', '>=', $vender_id);
            })->orderBy('id','desc')->limit(10)->orderBy('id','desc')->get();
            return response()->json([
                'status' => true,
                'quotations' => $quotations,
                'message' => "Quotation Fetch Successfully",
            ]);
        } catch (Exception $e) {

            return response()->json([
                'status' => false,
                'error' => $e->getMessage(),
                'message' => "Error while getting Quotation",
            ]);
        }
    }

    public function statusQuotation(Request $request)
    {
        try {
            $validator = \Validator::make($request->all(), [
                'quotation_id' =>  ['required'],
                'status' =>  ['required'],

            ]);

            if ($validator->fails()) {

                $responseArr['message'] = $validator->errors()->first();
                $responseArr['token'] = '';
                return response()->json($responseArr);
            }


            $notification = new CustomNotification();
            $notification->vender_id = Quotation::find($request['quotation_id'])->vender_id;
            $notification->hub_id = $request->user()->id;
            $notification->message = "Customer Change Status of the Quotation Please View";
            $notification->save();


            // Larafirebase::fromArray(['title' => 'Quotation Request', 'body' => 'Customer Change Status of the Quotation Please View'])->withAdditionalData([
            //     'vender_id' => Quotation::find($request['quotation_id'])->vender_id,
            //     'user_id' => 0,
            // ])->sendNotification(User::find(Quotation::find($request['quotation_id'])->vender_id)['token']);




            Quotation::find($request['quotation_id'])->update([
                "status" => $request['status'],
                "note" => $request['note'] ?? '',
            ]);





            return response()->json([
                'status' => true,
                'message' => "Quotation " . $request['status'] . " Successfully",
            ]);
        } catch (Exception $e) {

            return response()->json([
                'status' => false,
                'error' => $e->getMessage(),
                'message' => "Error while Status Quotation ",
            ]);
        }
    }

    public function updateQuotation(Request $request)
    {
        try {
            $validator = \Validator::make($request->all(), [
                'quotation_id' => ['required'],
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'status' => false,
                    'message' => $validator->errors()->first(),
                ], 422);
            }

            $quotation = Quotation::find($request['quotation_id']);
            if (!$quotation) {
                return response()->json([
                    'status' => false,
                    'message' => 'Quotation not found',
                ], 404);
            }

            $updateData = [];
            if ($request->filled('quotation_date')) {
                $updateData['quotation_date'] = $request['quotation_date'];
            }
            if ($request->has('quotation_time')) {
                $updateData['quotation_time'] = $request['quotation_time'];
            }
            if ($request->has('note')) {
                $updateData['note'] = $request['note'];
            }
            if ($request->filled('service_type')) {
                $updateData['service_type'] = $request['service_type'];
            }
            if ($quotation->status === 'REQUEST_FOR_INFO') {
                $updateData['status'] = 'REQUEST_FOR_PRICE';
            }

            $quotation->update($updateData);

            $notification = new CustomNotification();
            $notification->vender_id = $quotation->vender_id;
            $notification->hub_id = $request->user()->id;
            $notification->message = "Customer Updated Quotation " . $quotation->quotation_no . " Please View";
            $notification->save();

            return response()->json([
                'status' => true,
                'quotation' => $quotation->fresh(),
                'message' => 'Quotation Updated Successfully',
            ]);
        } catch (Exception $e) {
            return response()->json([
                'status' => false,
                'error' => $e->getMessage(),
                'message' => 'Error while Updating Quotation',
            ]);
        }
    }
}
