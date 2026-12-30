<?php

namespace Modules\Vender\Http\Controllers;

use App\Models\Log;
use App\Models\User;
use Exception;
use Illuminate\Contracts\Support\Renderable;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\Vender\Entities\Invoice;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Modules\Vender\Entities\Booking;
use Modules\Vender\Entities\BookingTransaction;
// use App\Models\User;
use stdClass;
use Illuminate\Support\Facades\Log as InLog;
use Modules\Vender\Entities\TradingUnit;

use function Symfony\Component\Translation\t;

class InvoiceController extends Controller
{
    public function getInvoices(Request $request)
    {
        try {


            $vender_id = $request->user()->vender_id == 0 ? $request->user()->id : $request->user()->vender_id;
            $trading_id = User::find($request->user()->id)['default_trading_unit'];

            $invoices = Invoice::with(['booking', 'booking.contact_detail', 'booking.service', 'booking.job_requests', 'booking.booking_items', 'booking.vehicle.vehicle_model', 'booking.vehicle.vehicle_make', 'booking.vehicle.engine_size', 'booking.vehicle.transmission_type', 'booking.vehicle.fuel_type', 'booking.vehicle.color', 'payment', 'payments'])->where('vender_id', $vender_id)->where('trading_id', $trading_id)->orderBy('invoice_date', 'desc')->get();
            return response()->json([
                'status' => true,
                'invoices' => $invoices,
                'message' => "Invoice Fetch Successfully",
            ]);
        } catch (Exception $e) {

            return response()->json([
                'status' => false,
                'error' => $e->getMessage(),
                'message' => "Error while getting Invoice",
            ]);
        }
    }
  public function getInvoicesLoadMore(Request $request)
{
    try {

        $user = $request->user();

        $vendorId = $user->vender_id == 0
            ? $user->id
            : $user->vender_id;

        $tradingId = $user->default_trading_unit;

        $baseQuery = Invoice::where([
            'vender_id' => $vendorId,
            'trading_id' => $tradingId,
        ]);

       $invoices = (clone $baseQuery)
    ->with([
        'booking.contact_detail',
        'booking.service',
        'booking.job_requests',
        'booking.booking_items',
        'booking.vehicle.vehicle_model',
        'booking.vehicle.vehicle_make',
        'booking.vehicle.engine_size',
        'booking.vehicle.transmission_type',
        'booking.vehicle.fuel_type',
        'booking.vehicle.color',
        'payment',
        'payments',
    ])
    ->orderByRaw("
        CASE
            WHEN status = 'DUE' THEN 0
            ELSE 1
        END
    ")
    ->orderByDesc('invoice_date')
    ->paginate(10);

        $counts = (clone $baseQuery)
            ->selectRaw("
                COUNT(*) as allCount,
                SUM(CASE WHEN status = 'DUE' THEN 1 ELSE 0 END) as dueCount
            ")
            ->first();

        return response()->json([
            'status'    => true,
            'invoices'  => $invoices,
            'dueCount'  => (int) $counts->dueCount,
            'allCount'  => (int) $counts->allCount,
            'message'   => 'Invoice Fetch Successfully',
        ]);

    } catch (\Exception $e) {

        return response()->json([
            'status'  => false,
            'error'   => $e->getMessage(),
            'message' => 'Error while getting Invoice',
        ], 500);
    }
}
    public function fetchSingleInvoice(Request $request)
    {
        try {

            $validator = \Validator::make($request->all(), [
                'invoice_id' =>  ['required'],


            ]);
            if ($validator->fails()) {

                $responseArr['message'] = $validator->errors()->first();
                $responseArr['token'] = '';
                return response()->json($responseArr);
            }

            $vender_id = $request->user()->vender_id == 0 ? $request->user()->id : $request->user()->vender_id;

            $invoices = Invoice::with(['booking', 'booking.contact_detail', 'booking.service', 'booking.job_requests', 'booking.booking_items', 'booking.booking_items.price_type', 'booking.vehicle.vehicle_model', 'booking.vehicle.vehicle_make', 'booking.vehicle.engine_size', 'booking.vehicle.transmission_type', 'booking.vehicle.fuel_type', 'booking.vehicle.color', 'payment', 'payments', 'job_logs', 'booking.booking_items.job_types', 'booking.booking_items.job_types.job_type'])->where('vender_id', $vender_id)->find($request['invoice_id']);

            foreach($invoices['booking']['booking_items'] as $item){
                if($item->is_inclusive==1){
                   $item['unit_price'] = $item->unit_price - ($item->vat_price / $item->qty);
                }
            }

            $invoices['invoice_item'] = $invoices['booking']['booking_items'];
            $invoices['invoice_item'] = $invoices['booking']['booking_items'];
            return response()->json([
                'status' => true,
                'invoice' => $invoices,
                'message' => "Invoice Fetch Successfully",
            ]);
        } catch (Exception $e) {

            return response()->json([
                'status' => false,
                'error' => $e->getMessage(),
                'message' => "Error while getting Invoice",
            ]);
        }
    }
    public function sendMail(Request $request)
    {
        try {
            // 1️⃣ Validate input
            $validator = \Validator::make($request->all(), [
                'invoice_id' => ['required'],
                'email'      => ['required', 'email'],
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'status' => false,
                    'message' => $validator->errors()->first(),
                ]);
            }

            // 2️⃣ Determine vendor ID
            $vender_id = $request->user()->vender_id == 0 ? $request->user()->id : $request->user()->vender_id;

            // 3️⃣ Load invoice with relationships
            $invoice = Invoice::with([
                'booking',
                'trading_name',
                'trading_name.app_setting',
                'booking.contact_detail',
                'booking.service',
                'booking.job_requests',
                'booking.booking_items',
                'booking.booking_items.price_type',
                'booking.vehicle.vehicle_model',
                'booking.vehicle.vehicle_make',
                'booking.vehicle.engine_size',
                'booking.vehicle.transmission_type',
                'booking.vehicle.fuel_type',
                'booking.vehicle.color',
                'payment',
                'payments',
                'job_logs'
            ])->where('vender_id', $vender_id)->find($request->invoice_id);
            $trading_unit = TradingUnit::with(['trading_name', 'app_setting', 'site'])
                ->find(optional($invoice->booking)->trading_id ?? $invoice->trading_id ?? $request->user()->default_trading_unit);


            $profile = $request->user()['profile'];

            if (!$invoice) {
                return response()->json([
                    'status' => false,
                    'message' => 'Invoice not found.',
                ]);
            }

            // 4️⃣ Load vendor info
            $vender = User::with('profile')->find(auth()->user()->id);

            // 5️⃣ Ensure invoice file exists
            $files = [];
            $invoicePath = $invoice['invoice_path'];

            // Remove domain if it's a full URL
            $relativePath = parse_url($invoicePath, PHP_URL_PATH); // e.g., /pdf/INV-TRU00048-00280_1765775201.pdf

            $fullPath = public_path($relativePath); // e.g., /home2/.../public/pdf/INV-TRU00048-00280_1765775201.pdf

            if (file_exists($fullPath)) {
                $files[] = $fullPath;
            } else {
                InLog::error('Invoice file not found', ['path' => $fullPath]);
            }

            // 6️⃣ Prepare data for email (keep objects for Blade)
          

            // 7️⃣ Log info safely (convert trading_name to array for logging)
            $tradingName = $invoice->trading_name ? $invoice->trading_name->toArray() : [];

            InLog::info('Invoice email sending', [

                'file'        => $invoice['trading_name']['app_setting'],
            ]);

            $profile = optional($vender->profile);
            $tradingName = optional($invoice->trading_name);
            $appSetting = optional($tradingName->app_setting);

            $company = ucfirst($profile->company_name ?? '');
            $trading = optional($tradingName->trading_name)->name ?? '';

            if ($appSetting->header_option == 1) {
                $CNAME = $company;
            } elseif ($appSetting->header_option == 2) {
                $CNAME = $company . ' trading as ' . $trading;
            } else {
                $CNAME = $trading;
            }

              $data = [
                'invoice' => $invoice, // object for optional() in Blade
                'vender'  => $vender,
                'CNAME'   => $CNAME,   // string
            ];


            // 8️⃣ Send email
            Mail::send('email.invoice', $data, function ($message) use ($data, $files, $request, $CNAME) {
                $message->to($request->email)
                    ->from(config('mail.from.address'), $CNAME) // ✅ static
                    ->subject('Your invoice');

                foreach ($files as $file) {
                    $message->attach($file);
                }
            });

            // 9️⃣ Log success
            InLog::info('Invoice email sent successfully', [
                'invoice_id' => $invoice->id,
                'vender_id'  => $vender->id,
                'email'      => $request->email,
            ]);

            return response()->json([
                'status' => true,
                'invoice' => $invoice,
                'message' => "Invoice Email Sent Successfully",
            ]);
        } catch (\Exception $e) {
            // 10️⃣ Log failure
            InLog::error('Invoice email failed', [
                'invoice_id' => $invoice->id ?? null,
                'vender_id'  => auth()->user()->id ?? null,
                'email'      => $request->email ?? 'N/A',
                'error'      => $e->getMessage(),
            ]);

            return response()->json([
                'status' => false,
                'error' => $e->getMessage(),
                'message' => "Error while sending Invoice",
            ]);
        }
    }
    public function sendMailBooking(Request $request)
    {
        try {
            // 1️⃣ Validate input
            $validator = \Validator::make($request->all(), [
                'booking_id' => ['required'],
                'email'      => ['required', 'email'],
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'status' => false,
                    'message' => $validator->errors()->first(),
                ]);
            }

            // 2️⃣ Determine vendor ID
            $vender_id = $request->user()->vender_id == 0 ? $request->user()->id : $request->user()->vender_id;

            $booking = Booking::with(['contact_detail', 'service', 'job_requests',
             'booking_items', 'vehicle.vehicle_model', 'vehicle.vehicle_make',
              'vehicle.engine_size', 'vehicle.transmission_type', 'vehicle.fuel_type', 'vehicle.color'])->where('vender_id', $vender_id)->find($request->booking_id);
            if (!$booking) {
                return response()->json([
                    'status' => false,
                    'message' => 'Booking not found.',
                ]);
            }
            // 4️⃣ Load vendor info

            $tradingName='';
            $trade_unit = TradingUnit::find($booking->trading_id);
            $user=User::with('profile')->find($vender_id);

            if ($trade_unit['trading_template'] == 1){

                $tradingName=$user->profile->company_name;
            }
            if($trade_unit['trading_template'] == 2){
                $tradingName = $user->profile->company_name . ' Trading as ' . ($trade_unit['trading_name']['name'] ?? '');
            }else if($trade_unit['trading_template'] == 3){
                $tradingName = $trade_unit['trading_name']['name'] ?? '';
            }

             
                                   


            Mail::send('email.booking-email', [
                'booking' => $booking,
                'trade_unit' => $trade_unit,
                'user' => $user,
                'tradingName' => $tradingName,
            ], function ($message) use ($booking, $request, $tradingName, ) {
                $message->to($request->email)->from(config('mail.from.address'), $tradingName) 
                    ->subject(
                        'Your booking with ' . $tradingName
                    );
            });

            return response()->json([
                'status' => true,
                'message' => "Booking Email Sent Successfully",
            ]);
        } catch (\Exception $e) {
            // 10️⃣ Log failure
            InLog::error('Booking email failed', [
                'booking_id' => $booking->id ?? null,
                'vender_id'  => auth()->user()->id ?? null,
                'email'      => $request->email ?? 'N/A',
                'error'      => $e->getMessage(),
            ]);

            return response()->json([
                'status' => false,
                'error' => $e->getMessage(),
                'message' => "Error while sending Booking Email",
            ]);
        }
    }

    public function sendPaymentMail(Request $request)
    {
        try {

            $validator = \Validator::make($request->all(), [
                'payment_id' =>  ['required'],


            ]);
            if ($validator->fails()) {

                $responseArr['message'] = $validator->errors()->first();
                $responseArr['token'] = '';
                return response()->json($responseArr);
            }

            $vender_id = $request->user()->vender_id == 0 ? $request->user()->id : $request->user()->vender_id;

            $invoices = BookingTransaction::with('invoice.booking', 'invoice.trading_name.app_setting')->where('vender_id', $vender_id)->find($request['payment_id']);
            if (!$invoices) {
                return response()->json([
                    'status' => false,
                    'message' => 'Payment not found.',
                ], 404);
            }

            $tradingId = optional(optional($invoices->invoice)->booking)->trading_id
                ?? optional($invoices->invoice)->trading_id
                ?? $request->user()->default_trading_unit;
            $trading_unit = TradingUnit::with(['trading_name', 'app_setting', 'site'])->find($tradingId);


            $profile = $request->user()['profile'];

            $item_array = [];



            $first_array = [];
            $second_array = [];
            $third_array = [];
            $count = 0;

            foreach ($item_array as $key => $value) {
                if ($count <= 9) {
                    $first_array[$key] = $value;
                    $first_array[$key]['exlusive_vat'] = $value['sub_total_ex_vat'];
                    $first_array[$key]['totalPrice'] = $value['total_price'];
                } else if ($count <= 19) {
                    $second_array[$key] = $value;
                    $second_array[$key]['exlusive_vat'] = $value['sub_total_ex_vat'];
                    $second_array[$key]['totalPrice'] = $value['total_price'];
                } else {
                    $third_array[$key] = $value;
                    $third_array[$key]['exlusive_vat'] = $value['sub_total_ex_vat'];
                    $third_array[$key]['totalPrice'] = $value['total_price'];
                }

                $count++;
            }

            $vender = User::with('profile')->find(auth()->user()->id);

            $profile = optional($vender->profile);
            $tradingName = optional($invoices->invoice)->trading_name ?? $trading_unit;
            $appSetting = optional(optional($tradingName)->app_setting);

            $company = ucfirst($profile->company_name ?? '');
            $trading = optional(optional($tradingName)->trading_name)->name ?? optional($trading_unit)->name ?? '';

            if ($appSetting->header_option == 1) {
                $CNAME = $company;
            } elseif ($appSetting->header_option == 2) {
                $CNAME = $company . ' trading as ' . $trading;
            } else {
                $CNAME = $trading;
            }
            $metaLog = Log::where('type', 'PaymentMeta')->where('type_id', $invoices->id)->first();
            $meta = $metaLog ? (json_decode((string) $metaLog->event_detail, true) ?: []) : [];
            $contactName = $meta['contact_name']
                ?? optional(optional(optional($invoices->invoice)->booking)->contact_detail)->name
                ?? 'Customer';

            $data = [
                'invoice' => $invoices,
                'trading_unit' => $trading_unit,
                'profile' => $profile,
                'vender' => $vender,
                'item_array' => $item_array,
                'first_array' => $first_array,
                'second_array' => $second_array,
                'third_array' => $third_array,
                'CNAME' => $CNAME,
                'contactName' => $contactName,
            ];

            if (!is_dir(public_path('pdf'))) {
                @mkdir(public_path('pdf'), 0755, true);
            }
            $pdfFileName = $invoices['pay_no'] . time() . '.pdf';
            $pdfPath = public_path('pdf/' . $pdfFileName);
            $pdf = Pdf::loadView('pdf.payment', $data);
            $content = $pdf->download()->getOriginalContent();
            file_put_contents($pdfPath, $content);
            $files = [$pdfPath];
            // Mail::send('email.payment', $data, function ($message) use ($data, $files, $request) {
            //     $message->to($request["email"])
            //         ->subject('Payment Receipt');

            //     foreach ($files as $file) {
            //         $message->attach($file);
            //     }
            // });

           


            
            


            // 8️⃣ Send email
            Mail::send('email.payment', $data, function ($message) use ($data, $files, $request, $CNAME) {
                $message->to($request->email)
                    ->from(config('mail.from.address'), $CNAME) // ✅ static
                    ->subject('Your payment receipt');

                foreach ($files as $file) {
                    $message->attach($file);
                }
            });
            return response()->json([
                'status' => true,
                'invoice' => $invoices,
                'message' => "Payment Receipt Email Send Successfully",
            ]);
        } catch (Exception $e) {

            return response()->json([
                'status' => false,
                'error' => $e->getMessage(),
                'message' => "Error while getting Invoice",
            ]);
        }
    }

    public function fetchInvoicePdf(Request $request)
    {
        try {

            $validator = \Validator::make($request->all(), [
                'invoice_id' =>  ['required'],


            ]);
            if ($validator->fails()) {

                $responseArr['message'] = $validator->errors()->first();
                $responseArr['token'] = '';
                return response()->json($responseArr);
            }

            $vender_id = $request->user()->vender_id == 0 ? $request->user()->id : $request->user()->vender_id;



            $invoices = Invoice::with(['booking', 'booking.contact_detail', 'booking.service', 'booking.job_requests', 'booking.booking_items', 'booking.vehicle.vehicle_model', 'booking.vehicle.vehicle_make', 'booking.vehicle.engine_size', 'booking.vehicle.transmission_type', 'booking.vehicle.fuel_type', 'booking.vehicle.color', 'payments'])->where('vender_id', $vender_id)->find($request['invoice_id']);
            $trading_unit = TradingUnit::find($invoices->booking->trading_id);


            $profile = $request->user()['profile'];

            $fileExists = false;

            if (!empty($invoices->invoice_path)) {

                $fileName = basename($invoices->invoice_path);
                $filePath = public_path('pdf/' . $fileName);

                $fileExists = file_exists($filePath);
            }

            if ($invoices['invoice_path'] == null || !$fileExists) {


                $item_array = $invoices['booking']['booking_items'];

                $first_array = [];
                $second_array = [];
                $third_array = [];
                $count = 0;

                foreach ($item_array as $key => $value) {
                    if ($count <= 9) {
                        $first_array[$key] = $value;
                        $first_array[$key]['totalPrice'] = $value['total_price'];
                        if($value['is_inclusive']==1){
                            $first_array[$key]['unit_price'] = $value['unit_price'] - ($value['vat_price'] / $value['qty']);
                        }
                    } else if ($count <= 19) {
                        $second_array[$key] = $value;
                        $second_array[$key]['totalPrice'] = $value['total_price'];
                         if($value['is_inclusive']==1){
                            $second_array[$key]['unit_price'] = $value['unit_price'] - ($value['vat_price'] / $value['qty']);
                        }
                    } else {
                        $third_array[$key] = $value;
                        $third_array[$key]['totalPrice'] = $value['total_price'];
                         if($value['is_inclusive']==1){
                            $third_array[$key]['unit_price'] = $value['unit_price'] - ($value['vat_price'] / $value['qty']);
                        }
                    }

                    $count++;
                }





                // return User::with('profile')->find(auth()->user()->id);
                $data = [
                    'invoice'    => $invoices,
                    'vender' => User::with('profile')->find(auth()->user()->id),
                    'item_array' => $item_array,
                    'first_array' => $first_array,
                    'second_array' => $second_array,
                    'third_array' => $third_array,
                    'trading_unit' => $trading_unit,
                    'profile' => $profile
                ];

                //     // return $records;
                //     $data = [
                //         'invoice'    => $invoices,
                //         'vender'=>User::with('profile')->find(auth()->user()->id),
                //         'item_array'=>$item_array
                //    ];
                $pdf = Pdf::loadView('pdf.invoice', $data);
                $content = $pdf->download()->getOriginalContent();
                file_put_contents('pdf/' . $invoices['invoice_no'] . time()  . ".pdf", $content);

                return response()->json([
                    'status' => true,
                    'invoice' => asset('pdf/' . $invoices['invoice_no'] . time() . ".pdf"),
                    // 'invoice' => $pdf->download('invoice.pdf'),

                    'message' => "Invoice Pdf Fetch Successfully",
                ]);
            } else {
                return response()->json([
                    'status' => true,
                    'invoice' => $invoices['invoice_path'],
                    // 'invoice' => $pdf->download('invoice.pdf'),

                    'message' => "Invoice Pdf Fetch Successfully",
                ]);
            }
        } catch (Exception $e) {

            return response()->json([
                'status' => false,
                'error' => $e->getMessage(),
                'message' => "Error while getting Invoice",
            ]);
        }
    }
    public function fetchPaymentPdf(Request $request)
    {
        try {

            $validator = \Validator::make($request->all(), [
                'payment_id' =>  ['required'],


            ]);
            if ($validator->fails()) {

                $responseArr['message'] = $validator->errors()->first();
                $responseArr['token'] = '';
                return response()->json($responseArr);
            }

            $vender_id = $request->user()->vender_id == 0 ? $request->user()->id : $request->user()->vender_id;

            $invoices = BookingTransaction::with('invoice.booking')->where('vender_id', $vender_id)->find($request['payment_id']);
            if (!$invoices) {
                return response()->json([
                    'status' => false,
                    'message' => 'Payment not found.',
                ], 404);
            }

            $tradingId = optional(optional($invoices->invoice)->booking)->trading_id
                ?? optional($invoices->invoice)->trading_id
                ?? $request->user()->default_trading_unit;
            $trading_unit = TradingUnit::with(['trading_name', 'app_setting', 'site'])->find($tradingId);


            $profile = $request->user()['profile'];
            $item_array = [];

            $first_array = [];
            $second_array = [];
            $third_array = [];
            $count = 0;

            foreach ($item_array as $key => $value) {
                if ($count <= 9) {
                    $first_array[$key] = $value;
                    $first_array[$key]['exlusive_vat'] = $value['sub_total_ex_vat'];
                    $first_array[$key]['totalPrice'] = $value['total_price'];
                } else if ($count <= 19) {
                    $second_array[$key] = $value;
                    $second_array[$key]['exlusive_vat'] = $value['sub_total_ex_vat'];
                    $second_array[$key]['totalPrice'] = $value['total_price'];
                } else {
                    $third_array[$key] = $value;
                    $third_array[$key]['exlusive_vat'] = $value['sub_total_ex_vat'];
                    $third_array[$key]['totalPrice'] = $value['total_price'];
                }

                $count++;
            }


            $book_invoice = $invoices->invoice_id ? Invoice::with([
                'booking',
                'trading_name',
                'trading_name.app_setting',
                'booking.contact_detail',
                'booking.service',
                'booking.job_requests',
                'booking.booking_items',
                'booking.booking_items.price_type',
                'booking.vehicle.vehicle_model',
                'booking.vehicle.vehicle_make',
                'booking.vehicle.engine_size',
                'booking.vehicle.transmission_type',
                'booking.vehicle.fuel_type',
                'booking.vehicle.color',
                'payment',
                'payments',
                'job_logs'
            ])->find($invoices->invoice_id) : null;

            $data = [
                'invoice' => $invoices,
                'book_invoice' => $book_invoice,
                'trading_unit' => $trading_unit,
                'profile' => $profile,
                'vender' => User::with('profile')->find($invoices['vender_id']),
                'item_array' => $item_array,
                'first_array' => $first_array,
                'second_array' => $second_array,
                'third_array' => $third_array,
            ];

            if (!is_dir(public_path('pdf'))) {
                @mkdir(public_path('pdf'), 0755, true);
            }
            $pdfFileName = $invoices['pay_no'] . time() . '.pdf';
            $pdf = Pdf::loadView('pdf.payment', $data);
            $content = $pdf->download()->getOriginalContent();
            file_put_contents(public_path('pdf/' . $pdfFileName), $content);

            return response()->json([
                'status' => true,
                'invoice' => asset('pdf/' . $pdfFileName),
                'message' => "Payment Pdf Fetch Successfully",
            ]);
        } catch (Exception $e) {

            return response()->json([
                'status' => false,
                'error' => $e->getMessage(),
                'message' => "Error while getting Invoice",
            ]);
        }
    }


    public function index()
    {

        $vender_id = auth()->user()->id;

        $invoices = Invoice::with(['booking', 'booking.contact_detail', 'booking.service', 'booking.job_requests', 'booking.booking_items', 'booking.vehicle.vehicle_model', 'booking.vehicle.vehicle_make', 'booking.vehicle.engine_size', 'booking.vehicle.transmission_type', 'booking.vehicle.fuel_type', 'booking.vehicle.color', 'payment'])->where('vender_id', $vender_id)->limit(20)->get();





        return view('vender::invoice.index', get_defined_vars());
    }

    public function printInvoice($id)
    {
        $vender_id = auth()->user()->id;

        $invoice = Invoice::with(['booking', 'booking.contact_detail', 'booking.service', 'booking.job_requests', 'booking.booking_items', 'booking.vehicle.vehicle_model', 'booking.vehicle.vehicle_make', 'booking.vehicle.engine_size', 'booking.vehicle.transmission_type', 'booking.vehicle.fuel_type', 'booking.vehicle.color', 'payment'])->where('vender_id', $vender_id)->find($id);


        return view('vender::invoice.final_invoice', get_defined_vars());
    }


    public function payInvoice(Request $request)
    {
        try {

            $validator = \Validator::make($request->all(), [
                'invoice_id'     => ['required'],
                'payment_date'   => ['required', 'date'],
                'payment_type'   => ['required', 'in:Invoice Received,Refund,Credit Note'],
                'amount'         => ['required', 'numeric', 'gt:0'],
                'payment_method' => ['required_if:payment_type,Invoice Received,Refund'],
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'status'  => false,
                    'message' => $validator->errors()->first(),
                ]);
            }

            // ---------------- VENDOR ----------------
            $vender_id = $request->user()->vender_id == 0
                ? $request->user()->id
                : $request->user()->vender_id;

            // ---------------- INVOICE ----------------
            $invoice = Invoice::with('payments')->find($request->invoice_id);

            if (!$invoice) {
                return response()->json([
                    'status' => false,
                    'message' => 'Invoice not found',
                ]);
            }

            if ($invoice->status === 'PAID' && $request->payment_type !== 'Refund') {
                return response()->json([
                    'status' => false,
                    'message' => 'Invoice already paid',
                ]);
            }

            // ---------------- NORMALIZE AMOUNT ----------------
            $amount = $request->amount;
            if (in_array($request->payment_type, ['Refund'])) {
                $amount = -abs($request->amount); // store negative
            }

            // ---------------- TOTAL PAID ----------------
            $total_paid = BookingTransaction::where('invoice_id', $invoice->id)->sum('amount');
            $new_total_paid = $total_paid + $amount;

            // ---------------- PAY NUMBER ----------------
            $lastPayment = BookingTransaction::latest('id')->first();
            $pay_number = 'PAY-SVP' . str_pad($vender_id, 5, '0', STR_PAD_LEFT)
                . '-' . str_pad(($lastPayment ? $lastPayment->id + 1 : 1), 5, '0', STR_PAD_LEFT);

            // ---------------- SAVE TRANSACTION ----------------
            $savedTx = BookingTransaction::create([
                'vender_id'      => $vender_id,
                'pay_no'         => $pay_number,
                'invoice_id'     => $invoice->id,
                'payment_date'   => $request->payment_date,
                'payment_type'   => $request->payment_type,
                'payment_method' => $request->payment_method,
                'amount'         => $amount,
                'payment_ref'    => $request->payment_ref,
            ]);

            $tradingIdForLog = (int) ($invoice->trading_id ?? $request->user()->default_trading_unit ?? 0);
            $truPayNo = 'PAY-TRU' . str_pad((string) $tradingIdForLog, 5, '0', STR_PAD_LEFT)
                . '-' . str_pad((string) $savedTx->id, 5, '0', STR_PAD_LEFT);
            $latestPayLog = Log::orderByDesc('id')->first();
            Log::saveLog((object) [
                'log_no' => 'LOG-TRU' . str_pad((string) $tradingIdForLog, 5, '0', STR_PAD_LEFT) . '-' . str_pad((string) ($latestPayLog ? $latestPayLog->id + 1 : 1), 5, '0', STR_PAD_LEFT),
                'user_id' => $request->user()->id,
                'type' => 'Payment',
                'event' => 'Payment Added',
                'event_detail' => "Payment {$truPayNo} added, Invoice (Payment Type), {$request->payment_method} (Payment Method), £" . number_format(abs((float) $amount), 2) . ' (Amount).',
                'type_id' => $savedTx->id,
            ]);

            // ---------------- INVOICE STATUS ----------------
            $balance = $invoice->total - $new_total_paid;

            if ($balance <= 0 && $new_total_paid > 0) {
                $invoice->status = 'PAID';
            } elseif ($balance > 0) {
                $invoice->status = 'DUE';
            } else {
                $invoice->status = 'CREDIT';
            }

            $invoice->save();

            // ---------------- LOG ----------------
            $lastLog = Log::latest('id')->first();
            $log_no = 'LOG-SVP' . str_pad($request->user()->id, 5, '0', STR_PAD_LEFT)
                . '-' . str_pad(($lastLog ? $lastLog->id + 1 : 1), 5, '0', STR_PAD_LEFT);

            Log::saveLog((object) [
                'log_no'   => $log_no,
                'user_id'  => $request->user()->id,
                'type'     => 'Invoice',
                'event'    => 'Invoice Payment',
                'event_detail' => 'Invoice payment updated',
                'type_id'  => $invoice->id,
            ]);

            // -------- PDF GENERATION ----------
            $invoice = Invoice::with([
                'trading_name',
                'trading_name.app_setting',
                'booking',
                'booking.trading_name',
                'booking.trading_name.trading_name',
                'booking.trading_name.app_setting',
                'booking.contact_detail',
                'booking.service',
                'booking.job_requests',
                'booking.booking_items',
                'booking.vehicle.vehicle_model',
                'booking.vehicle.vehicle_make',
                'booking.vehicle.engine_size',
                'booking.vehicle.transmission_type',
                'booking.vehicle.fuel_type',
                'booking.vehicle.color',
                'payments'
            ])->find($invoice->id);

            $items = optional($invoice->booking)->booking_items ?? collect();

            // SPLIT ITEMS INTO 3 ARRAYS
            $first_array = [];
            $second_array = [];
            $third_array = [];

            foreach ($items as $index => $row) {
                $row['exlusive_vat'] = $row['sub_total_ex_vat'];
                $row['totalPrice']    = $row['total_price'];

                if ($index < 10) {
                    $first_array[] = $row;
                     if($row['is_inclusive']==1){
                            $first_array[$index]['unit_price'] = $row['unit_price'] - ($row['vat_price'] / $row['qty']);
                        }
                } elseif ($index < 20) {
                    $second_array[] = $row;
                       if($row['is_inclusive']==1){
                            $second_array[$index]['unit_price'] = $row['unit_price'] - ($row['vat_price'] / $row['qty']);
                        }
                } else {
                    $third_array[] = $row;
                      if($row['is_inclusive']==1){
                            $third_array[$index]['unit_price'] = $row['unit_price'] - ($row['vat_price'] / $row['qty']);
                        }
                }
            }

            InLog::error('Invoice file not found', ['path' => $first_array]);

            $trading_unit = TradingUnit::with(['trading_name', 'app_setting', 'site'])
                ->find(optional($invoice->booking)->trading_id ?? $invoice->trading_id ?? $request->user()->default_trading_unit);


            $profile = $request->user()['profile'];

            $data = [
                'invoice'      => $invoice,
                'vender'       => User::with('profile')->find($invoice->vender_id),
                'item_array'   => $items,
                'first_array'  => $first_array,
                'second_array' => $second_array,
                'third_array'  => $third_array,
                'trading_unit' => $trading_unit,
                'profile'      => $profile
            ];

            try {
                $pdf = Pdf::loadView('pdf.invoice', $data);
                $content = $pdf->download()->getOriginalContent();

                // SAVE PDF
                $folder = public_path("pdf/");
                if (!file_exists($folder)) {
                    mkdir($folder, 0777, true);
                }

                $filename = $invoice->invoice_no . '_' . time() . ".pdf";
                file_put_contents($folder . $filename, $content);

                // Store PDF path in invoice
                $invoice->invoice_path = asset("pdf/" . $filename);
                $invoice->save();
            } catch (\Throwable $pdfEx) {
                InLog::warning('payInvoice PDF generation failed: ' . $pdfEx->getMessage());
            }

            $invBalance = max(0, round((float) $invoice->total - (float) $new_total_paid, 2));
            return response()->json([
                'status' => true,
                'payment' => $savedTx,
                'formatted_payment' => [
                    'id' => $savedTx->id,
                    'pay_no' => $truPayNo,
                    'invoice_id' => $invoice->id,
                    'invoice_no' => $invoice->invoice_no,
                    'payment_date' => $savedTx->payment_date,
                    'date_time_display' => $savedTx->created_at
                        ? \Carbon\Carbon::parse($savedTx->created_at)->format('j M Y, H:i:s')
                        : '',
                    'payment_type' => $savedTx->payment_type === 'Invoice Received' ? 'Invoice' : $savedTx->payment_type,
                    'payment_method' => $savedTx->payment_method ?: 'Manual',
                    'amount' => abs((float) $amount),
                    'raw_amount' => (float) $amount,
                    'payment_ref' => $savedTx->payment_ref,
                    'category' => 'Invoice',
                    'refund_status' => null,
                    'refunded_amount' => 0,
                    'invoice' => [
                        'id' => $invoice->id,
                        'invoice_no' => $invoice->invoice_no,
                        'invoice_date' => $invoice->invoice_date,
                        'date_display' => $invoice->invoice_date
                            ? \Carbon\Carbon::parse($invoice->invoice_date)->format('j M Y')
                            : '',
                        'total' => (float) $invoice->total,
                        'paid' => (float) $new_total_paid,
                        'balance' => $invBalance,
                        'status' => $invoice->status,
                    ],
                ],
                'message' => "Invoice Paid Successfully",
            ]);
        } catch (Exception $e) {

            return response()->json([
                'status'  => false,
                'error'   => $e->getMessage(),
                'message' => "Error while Paying Invoice",
            ]);
        }
    }


    public function voidInvoice(Request $request)
    {
        try {
            $validator = \Validator::make($request->all(), [
                'invoice_id' =>  ['required'],


            ]);

            if ($validator->fails()) {

                $responseArr['message'] = $validator->errors()->first();
                $responseArr['token'] = '';
                return response()->json($responseArr);
            }
            $vender_id = $request->user()->vender_id == 0 ? $request->user()->id : $request->user()->vender_id;

            $invoice = Invoice::find($request['invoice_id']);

            //    Booking::find($invoice['booking_id'])->update([

            //     'status'=>'READY_FOR_COLLECTION'
            //    ]);

            Invoice::find($request['invoice_id'])->update([
                "status" => "REJECTED"
            ]);


            $invoice = Invoice::with([
                'trading_name',
                'trading_name.app_setting',
                'booking',
                'booking.trading_name',
                'booking.trading_name.trading_name',
                'booking.trading_name.app_setting',
                'booking.contact_detail',
                'booking.service',
                'booking.job_requests',
                'booking.booking_items',
                'booking.vehicle.vehicle_model',
                'booking.vehicle.vehicle_make',
                'booking.vehicle.engine_size',
                'booking.vehicle.transmission_type',
                'booking.vehicle.fuel_type',
                'booking.vehicle.color',
                'payments'
            ])->find($invoice->id);

            $items = optional($invoice->booking)->booking_items ?? collect();

            // SPLIT ITEMS INTO 3 ARRAYS
            $first_array = [];
            $second_array = [];
            $third_array = [];

            foreach ($items as $index => $row) {
                $row['exlusive_vat'] = $row['sub_total_ex_vat'];
                $row['totalPrice']    = $row['total_price'];

                if ($index < 10) {
                    $first_array[] = $row;
                } elseif ($index < 20) {
                    $second_array[] = $row;
                } else {
                    $third_array[] = $row;
                }
            }

            InLog::error('Invoice file not found', ['path' => $first_array]);

            $trading_unit = TradingUnit::with(['trading_name', 'app_setting', 'site'])
                ->find(optional($invoice->booking)->trading_id ?? $invoice->trading_id ?? $request->user()->default_trading_unit);


            $profile = $request->user()['profile'];

            $data = [
                'invoice'      => $invoice,
                'vender'       => User::with('profile')->find($invoice->vender_id),
                'item_array'   => $items,
                'first_array'  => $first_array,
                'second_array' => $second_array,
                'third_array'  => $third_array,
                'trading_unit' => $trading_unit,
                'profile'      => $profile
            ];

            try {
                $pdf = Pdf::loadView('pdf.invoice', $data);
                $content = $pdf->download()->getOriginalContent();

                // SAVE PDF
                $folder = public_path("pdf/");
                if (!file_exists($folder)) {
                    mkdir($folder, 0777, true);
                }

                $filename = $invoice->invoice_no . '_' . time() . ".pdf";
                file_put_contents($folder . $filename, $content);

                // Store PDF path in invoice
                $invoice->invoice_path = asset("pdf/" . $filename);
                $invoice->save();
            } catch (\Throwable $pdfEx) {
                InLog::warning('payInvoice PDF generation failed: ' . $pdfEx->getMessage());
            }

            $latestOrder = Log::orderBy('created_at', 'DESC')->first();
            $data = new stdClass();
            $data->log_no = 'lOG-' . "SVP" . str_pad($request->user()->id, 5, "0", STR_PAD_LEFT) . "-" . str_pad($latestOrder ? $latestOrder->id + 1 : 0 + 1, 5, "0", STR_PAD_LEFT);
            $data->user_id = $request->user()->id;
            $data->type = "Invoice";
            $data->event = "Invoice Void";
            $data->event_detail = "Invoice Void";
            $data->type_id = $request['invoice_id'];

            Log::saveLog($data);




            return response()->json([
                'status' => true,
                'message' => "Invoice Void Successfully",
            ]);
        } catch (Exception $e) {

            return response()->json([
                'status' => false,
                'error' => $e->getMessage(),
                'message' => "Error while Status Invoice ",
            ]);
        }
    }

    /**
     * Create a Stripe Connect Checkout payment link for a customer invoice, deducting the
     * 0.25% (+ VAT) platform fee and any uncollected £1.00 (+ VAT) Hub booking fee via application_fee_amount.
     */
    public function createPaymentLink(Request $request)
    {
        $prepared = $this->prepareConnectInvoiceCharge($request, 'Please complete Stripe Connect onboarding before creating an online payment link.');
        if ($prepared instanceof \Illuminate\Http\JsonResponse) {
            return $prepared;
        }

        /** @var Invoice $invoice */
        $invoice = $prepared['invoice'];
        $venderId = $prepared['vender_id'];
        $amount = $prepared['amount'];
        $grossMinor = $prepared['gross_minor'];
        $connectAccount = $prepared['connect_account'];
        $fee = $prepared['fee'];

        $customerEmail = trim((string) ($request->input('email') ?: ($invoice->contact_email ?: $invoice->booking?->contact_detail?->email ?? '')));
        $emailSent = false;

        $stripe = app(\App\Services\Commercial\StripeConnect::class)->client();
        $sessionPayload = [
            'mode' => 'payment',
            'line_items' => [[
                'price_data' => [
                    'currency' => 'gbp',
                    'unit_amount' => $grossMinor,
                    'product_data' => [
                        'name' => 'Invoice ' . ($invoice->invoice_no ?: '#' . $invoice->id),
                    ],
                ],
                'quantity' => 1,
            ]],
            'payment_intent_data' => [
                'application_fee_amount' => $fee['application_fee_minor'],
                'metadata' => [
                    'invoice_id' => (string) $invoice->id,
                    'booking_id' => (string) ($invoice->booking_id ?? ''),
                    'trade_unit_id' => (string) ($invoice->trading_id ?? ''),
                    'business_id' => (string) $venderId,
                ],
            ],
            'success_url' => route('vender.invoice.payment-link.complete') . '?session_id={CHECKOUT_SESSION_ID}&account_id=' . urlencode($connectAccount->stripe_account_id),
            'cancel_url' => route('vender.invoice.payment-link.cancel'),
        ];
        if ($customerEmail !== '') {
            $sessionPayload['customer_email'] = $customerEmail;
        }
        $session = $stripe->checkout->sessions->create($sessionPayload, ['stripe_account' => $connectAccount->stripe_account_id]);

        $paymentDate = $request->input('payment_date')
            ? \Carbon\Carbon::parse($request->input('payment_date'))->toDateString()
            : \Carbon\Carbon::now()->toDateString();
        $tradingId = (int) ($invoice->trading_id ?? $request->user()->default_trading_unit ?? 0);
        $lastPay = BookingTransaction::orderByDesc('id')->first();
        $payNo = 'PAY-SVP' . str_pad((string) $venderId, 5, '0', STR_PAD_LEFT)
            . '-' . str_pad((string) ($lastPay ? $lastPay->id + 1 : 1), 5, '0', STR_PAD_LEFT);

        $txAttrs = [
            'vender_id' => $venderId,
            'pay_no' => $payNo,
            'invoice_id' => $invoice->id,
            'payment_date' => $paymentDate,
            'payment_type' => 'Invoice Received',
            'payment_method' => 'Payment Link',
            'amount' => $amount,
            'payment_ref' => '',
        ];
        if (Schema::hasColumn('booking_transactions', 'payment_link_url')) {
            $txAttrs['payment_link_url'] = (string) $session->url;
            $txAttrs['stripe_session_id'] = (string) $session->id;
            $txAttrs['payment_link_status'] = 'Awaiting Payment';
        }
        $tx = BookingTransaction::create($txAttrs);

        $truPayNo = 'PAY-TRU' . str_pad((string) $tradingId, 5, '0', STR_PAD_LEFT)
            . '-' . str_pad((string) $tx->id, 5, '0', STR_PAD_LEFT);
        $latestLog = Log::orderByDesc('id')->first();
        $nextLogSeq = ($latestLog ? $latestLog->id + 1 : 1);

        Log::saveLog((object) [
            'log_no' => 'LOG-TRU' . str_pad((string) $tradingId, 5, '0', STR_PAD_LEFT) . '-' . str_pad((string) $nextLogSeq, 5, '0', STR_PAD_LEFT),
            'user_id' => $request->user()->id,
            'type' => 'Payment',
            'event' => 'Payment Added',
            'event_detail' => "Payment {$truPayNo} added, Invoice (Payment Type), Payment Link (Payment Method), £" . number_format($amount, 2) . ' (Amount).',
            'type_id' => $tx->id,
        ]);

        Log::saveLog((object) [
            'log_no' => 'LOG-META-' . $tx->id,
            'user_id' => $request->user()->id,
            'type' => 'PaymentMeta',
            'event' => 'Payment Description',
            'event_detail' => json_encode([
                'session_id' => (string) $session->id,
                'link_status' => 'Awaiting Payment',
            ]),
            'type_id' => $tx->id,
        ]);

        foreach (str_split((string) $session->url, 200) as $idx => $chunk) {
            Log::saveLog((object) [
                'log_no' => 'LOG-URL-' . $tx->id . '-' . $idx,
                'user_id' => $request->user()->id,
                'type' => 'PaymentLinkUrl',
                'event' => (string) $idx,
                'event_detail' => $chunk,
                'type_id' => $tx->id,
            ]);
        }

        if ($customerEmail !== '' && filter_var($customerEmail, FILTER_VALIDATE_EMAIL)) {
            try {
                $tradingName = TradingUnit::find($invoice->trading_id)?->name ?: config('app.name', 'Motonos');
                $invoiceLabel = $invoice->invoice_no ?: ('#' . $invoice->id);
                $formattedAmount = '£' . number_format($amount, 2);
                $customerName = e((string) ($invoice->name ?: 'Customer'));
                $safeUrl = e($session->url);
                $html = '<div style="font-family:Arial,sans-serif;max-width:560px;margin:0 auto;padding:24px;color:#111;">'
                    . '<h2 style="margin:0 0 12px;">Payment link for Invoice ' . e($invoiceLabel) . '</h2>'
                    . '<p>Hi ' . $customerName . ',</p>'
                    . '<p>Please use the secure link below to pay <strong>' . e($formattedAmount) . '</strong> to <strong>' . e($tradingName) . '</strong>:</p>'
                    . '<p style="margin:20px 0;"><a href="' . $safeUrl . '" style="display:inline-block;background:#f26622;color:#fff;text-decoration:none;padding:12px 20px;border-radius:6px;font-weight:700;">Pay ' . e($formattedAmount) . ' Now</a></p>'
                    . '<p style="font-size:12px;color:#555;word-break:break-all;">Or copy this link: <a href="' . $safeUrl . '">' . $safeUrl . '</a></p>'
                    . '</div>';

                Mail::html($html, function ($message) use ($customerEmail, $tradingName, $invoiceLabel) {
                    $message->to($customerEmail)
                        ->from(config('mail.from.address'), $tradingName)
                        ->subject('Payment link for Invoice ' . $invoiceLabel);
                });
                $emailSent = true;
            } catch (\Throwable $e) {
                report($e);
            }
        }

        $paidSoFar = (float) BookingTransaction::where('invoice_id', $invoice->id)->sum('amount');
        $invBalance = max(0, round((float) $invoice->total - $paidSoFar, 2));

        return response()->json([
            'status' => true,
            'url' => $session->url,
            'session_id' => $session->id,
            'amount_minor' => $grossMinor,
            'fee_breakdown' => $fee,
            'email_sent' => $emailSent,
            'emailed_to' => $emailSent ? $customerEmail : null,
            'payment' => $tx,
            'formatted_payment' => [
                'id' => $tx->id,
                'pay_no' => $truPayNo,
                'invoice_id' => $invoice->id,
                'invoice_no' => $invoice->invoice_no,
                'payment_date' => $tx->payment_date,
                'date_time_display' => $tx->created_at
                    ? \Carbon\Carbon::parse($tx->created_at)->format('j M Y, H:i:s')
                    : '',
                'payment_type' => 'Invoice',
                'payment_method' => 'Payment Link',
                'amount' => abs($amount),
                'raw_amount' => $amount,
                'payment_ref' => '',
                'category' => 'Invoice',
                'refund_status' => null,
                'refunded_amount' => 0,
                'link_url' => (string) $session->url,
                'session_id' => (string) $session->id,
                'link_status' => 'Awaiting Payment',
                'invoice' => [
                    'id' => $invoice->id,
                    'invoice_no' => $invoice->invoice_no,
                    'invoice_date' => $invoice->invoice_date,
                    'date_display' => $invoice->invoice_date
                        ? \Carbon\Carbon::parse($invoice->invoice_date)->format('j M Y')
                        : '',
                    'total' => (float) $invoice->total,
                    'paid' => $paidSoFar,
                    'balance' => $invBalance,
                    'status' => $invoice->status,
                ],
            ],
        ]);
    }

    public function verifyPaymentLink(Request $request)
    {
        $request->validate(['session_id' => ['required', 'string']]);
        $venderId = $this->resolveVenderId($request->user());
        $stripeAccountId = $venderId > 0
            ? $this->resolveConnectAccount($venderId)?->stripe_account_id
            : null;

        $paid = $this->syncCheckoutSession($request->input('session_id'), $stripeAccountId ?: null);

        return response()->json([
            'status' => $paid,
            'message' => $paid ? 'Payment confirmed.' : 'Payment is still pending.',
        ]);
    }

    /**
     * Issue a Stripe Terminal connection token and ensure a Terminal Location exists on the vendor's connected account.
     */
    public function createTerminalConnectionToken(Request $request)
    {
        $venderId = $this->resolveVenderId($request->user());
        $connectAccount = $this->resolveConnectAccount($venderId);
        if (!$connectAccount) {
            return response()->json([
                'status' => false,
                'message' => 'Please complete Stripe Connect onboarding before using Stripe Terminal.',
            ], 422);
        }

        $stripe = app(\App\Services\Commercial\StripeConnect::class)->client();
        $opts = ['stripe_account' => $connectAccount->stripe_account_id];
        $token = $stripe->terminal->connectionTokens->create([], $opts);
        $locationId = $this->resolveTerminalLocationId($stripe, $connectAccount->stripe_account_id, $venderId, (int) $request->input('trading_id', 0));

        return response()->json([
            'status' => true,
            'secret' => $token->secret,
            'location_id' => $locationId,
            'stripe_account_id' => $connectAccount->stripe_account_id,
        ]);
    }

    /**
     * Create a card_present Direct Charge PaymentIntent on the vendor's connected Stripe account for Stripe Terminal.
     */
    public function createTerminalPaymentIntent(Request $request)
    {
        $prepared = $this->prepareConnectInvoiceCharge($request, 'Please complete Stripe Connect onboarding before accepting Terminal payments.');
        if ($prepared instanceof \Illuminate\Http\JsonResponse) {
            return $prepared;
        }

        /** @var Invoice $invoice */
        $invoice = $prepared['invoice'];
        $venderId = $prepared['vender_id'];
        $grossMinor = $prepared['gross_minor'];
        $connectAccount = $prepared['connect_account'];
        $fee = $prepared['fee'];

        $stripe = app(\App\Services\Commercial\StripeConnect::class)->client();
        $opts = ['stripe_account' => $connectAccount->stripe_account_id];
        $locationId = $this->resolveTerminalLocationId($stripe, $connectAccount->stripe_account_id, $venderId, (int) ($invoice->trading_id ?? 0));

        $intent = $stripe->paymentIntents->create([
            'amount' => $grossMinor,
            'currency' => 'gbp',
            'payment_method_types' => ['card_present'],
            'capture_method' => 'automatic',
            'application_fee_amount' => $fee['application_fee_minor'],
            'description' => 'Invoice ' . ($invoice->invoice_no ?: '#' . $invoice->id),
            'metadata' => [
                'invoice_id' => (string) $invoice->id,
                'booking_id' => (string) ($invoice->booking_id ?? ''),
                'trade_unit_id' => (string) ($invoice->trading_id ?? ''),
                'business_id' => (string) $venderId,
                'channel' => 'stripe_terminal',
            ],
        ], $opts);

        return response()->json([
            'status' => true,
            'client_secret' => $intent->client_secret,
            'payment_intent_id' => $intent->id,
            'location_id' => $locationId,
            'stripe_account_id' => $connectAccount->stripe_account_id,
            'amount_minor' => $grossMinor,
            'fee_breakdown' => $fee,
        ]);
    }

    /**
     * Confirm a completed Stripe Terminal PaymentIntent and record the invoice transaction, Hub fee, and settlement.
     */
    public function confirmTerminalPayment(Request $request)
    {
        $request->validate(['payment_intent_id' => ['required', 'string']]);

        $venderId = $this->resolveVenderId($request->user());
        $connectAccount = $this->resolveConnectAccount($venderId);
        if (!$connectAccount) {
            return response()->json([
                'status' => false,
                'message' => 'Stripe Connect account is not enabled for this business.',
            ], 422);
        }

        $stripe = app(\App\Services\Commercial\StripeConnect::class)->client();
        $intent = $stripe->paymentIntents->retrieve(
            $request->input('payment_intent_id'),
            [],
            ['stripe_account' => $connectAccount->stripe_account_id]
        );

        if ($intent->status !== 'succeeded') {
            return response()->json([
                'status' => false,
                'message' => 'Terminal payment is not completed yet (status: ' . $intent->status . ').',
            ], 422);
        }

        $recorded = $this->recordConnectIntentSettlement($stripe, $intent, $connectAccount->stripe_account_id);
        $formattedPayment = null;
        if ($recorded) {
            $tx = BookingTransaction::with('invoice')->where('payment_ref', $intent->id)->latest('id')->first();
            if ($tx) {
                $tx->payment_method = 'Tap to Pay';
                $tx->save();
                $inv = $tx->invoice;
                $invTradingId = (int) (optional($inv)->trading_id ?? $request->user()->default_trading_unit ?? 0);
                $truPayNo = 'PAY-TRU' . str_pad((string) $invTradingId, 5, '0', STR_PAD_LEFT)
                    . '-' . str_pad((string) $tx->id, 5, '0', STR_PAD_LEFT);
                $paidSoFar = $inv ? (float) BookingTransaction::where('invoice_id', $inv->id)->sum('amount') : 0.0;
                $formattedPayment = [
                    'id' => $tx->id,
                    'pay_no' => $truPayNo,
                    'invoice_id' => $tx->invoice_id,
                    'invoice_no' => optional($inv)->invoice_no,
                    'payment_date' => $tx->payment_date,
                    'date_time_display' => $tx->created_at
                        ? \Carbon\Carbon::parse($tx->created_at)->format('j M Y, H:i:s')
                        : '',
                    'payment_type' => 'Invoice',
                    'payment_method' => 'Tap to Pay',
                    'amount' => abs((float) $tx->amount),
                    'raw_amount' => (float) $tx->amount,
                    'payment_ref' => $tx->payment_ref,
                    'category' => 'Invoice',
                    'refund_status' => null,
                    'refunded_amount' => 0,
                    'invoice' => $inv ? [
                        'id' => $inv->id,
                        'invoice_no' => $inv->invoice_no,
                        'invoice_date' => $inv->invoice_date,
                        'date_display' => $inv->invoice_date
                            ? \Carbon\Carbon::parse($inv->invoice_date)->format('j M Y')
                            : '',
                        'total' => (float) $inv->total,
                        'paid' => $paidSoFar,
                        'balance' => max(0, round((float) $inv->total - $paidSoFar, 2)),
                        'status' => $inv->status,
                    ] : null,
                ];
            }
        }

        return response()->json([
            'status' => $recorded,
            'formatted_payment' => $formattedPayment,
            'message' => $recorded ? 'Terminal payment confirmed.' : 'Unable to match invoice for this payment.',
        ]);
    }

    public function completePaymentLink(Request $request)
    {
        $sessionId = (string) $request->query('session_id', '');
        $accountId = trim((string) $request->query('account_id', ''));
        $paid = $sessionId !== '' && $this->syncCheckoutSession($sessionId, $accountId !== '' ? $accountId : null);

        $heading = $paid ? 'Payment received' : 'Payment pending';
        $body = $paid
            ? 'Thank you! Your electronic payment has been confirmed. You may close this window.'
            : 'Your payment is being processed. You may close this window.';

        return response('<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . $heading . '</title></head><body style="font-family:Arial,sans-serif;max-width:520px;margin:60px auto;padding:24px;text-align:center;border:2px solid #111;border-radius:10px;"><h2>' . $heading . '</h2><p>' . $body . '</p></body></html>');
    }

    public function cancelPaymentLink()
    {
        return response('<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Payment cancelled</title></head><body style="font-family:Arial,sans-serif;max-width:520px;margin:60px auto;padding:24px;text-align:center;border:2px solid #111;border-radius:10px;"><h2>Payment cancelled</h2><p>No charge was made. You may close this window.</p></body></html>');
    }

    private function syncCheckoutSession(string $sessionId, ?string $stripeAccountId = null): bool
    {
        $stripe = app(\App\Services\Commercial\StripeConnect::class)->client();
        $opts = $stripeAccountId ? ['stripe_account' => $stripeAccountId] : [];
        $session = $stripe->checkout->sessions->retrieve($sessionId, ['expand' => ['payment_intent']], $opts);
        if ($session->payment_status !== 'paid' || !$session->payment_intent) {
            return false;
        }

        return $this->recordConnectIntentSettlement($stripe, $session->payment_intent, $stripeAccountId);
    }

    private function recordConnectIntentSettlement(\Stripe\StripeClient $stripe, object $intent, ?string $stripeAccountId = null): bool
    {
        $invoiceId = (int) ($intent->metadata->invoice_id ?? 0);
        $isExpress = ((string) ($intent->metadata->express_payment ?? '')) === '1';
        $amountMinor = (int) ($intent->amount_received ?: ($intent->amount ?? 0));

        if ($invoiceId <= 0 && $isExpress) {
            $venderId = (int) ($intent->metadata->business_id ?? 0);
            if ($venderId <= 0) {
                return false;
            }
            $method = ((string) ($intent->metadata->channel ?? '')) === 'stripe_terminal'
                ? 'Tap to Pay'
                : 'Payment Link';

            \Illuminate\Support\Facades\DB::transaction(function () use ($venderId, $intent, $amountMinor, $method) {
                if (!BookingTransaction::where('payment_ref', $intent->id)->exists()) {
                    $latestPay = BookingTransaction::orderBy('id', 'DESC')->first();
                    BookingTransaction::create([
                        'vender_id' => $venderId,
                        'pay_no' => 'PAY-SVP' . str_pad($venderId, 5, '0', STR_PAD_LEFT)
                            . '-' . str_pad($latestPay ? $latestPay->id + 1 : 1, 5, '0', STR_PAD_LEFT),
                        'invoice_id' => null,
                        'payment_date' => \Carbon\Carbon::now(),
                        'payment_type' => 'Express Payment',
                        'payment_method' => $method,
                        'amount' => round($amountMinor / 100, 2),
                        'payment_ref' => $intent->id,
                    ]);
                }
            });

            return true;
        }

        if ($invoiceId <= 0) {
            return false;
        }
        $bookingId = (int) ($intent->metadata->booking_id ?? 0);
        $chargeId = is_object($intent->latest_charge ?? null)
            ? (string) $intent->latest_charge->id
            : (string) ($intent->latest_charge ?? $intent->id);

        \Illuminate\Support\Facades\DB::transaction(function () use ($invoiceId, $intent, $amountMinor, $bookingId, $chargeId) {
            $invoice = Invoice::with('payments')->lockForUpdate()->find($invoiceId);
            if (!$invoice) {
                return;
            }

            if (!BookingTransaction::where('payment_ref', $intent->id)->exists()) {
                $latestPay = BookingTransaction::orderBy('id', 'DESC')->first();
                BookingTransaction::create([
                    'vender_id' => $invoice->vender_id,
                    'pay_no' => 'PAY-SVP' . str_pad($invoice->vender_id, 5, '0', STR_PAD_LEFT)
                        . '-' . str_pad($latestPay ? $latestPay->id + 1 : 1, 5, '0', STR_PAD_LEFT),
                    'invoice_id' => $invoice->id,
                    'payment_date' => \Carbon\Carbon::now(),
                    'payment_type' => 'Invoice Received',
                    'payment_method' => 'Electronic',
                    'amount' => round($amountMinor / 100, 2),
                    'payment_ref' => $intent->id,
                ]);
            }

            $newPaid = (float) BookingTransaction::where('invoice_id', $invoice->id)->sum('amount');
            $invoice->status = ($invoice->total - $newPaid) <= 0 ? 'PAID' : 'DUE';
            $invoice->save();

            if ($bookingId > 0) {
                $hubFees = app(\App\Services\Commercial\HubBookingFeeService::class);
                $hubFees->reserve($bookingId, 'stripe_connect', $intent->id);
                $hubFees->confirmElectronicCollection($bookingId, $intent->id, $chargeId);
            }
        });

        app(\App\Services\Commercial\ConnectSettlementService::class)->project($stripe, (object) [
            'type' => 'payment_intent.succeeded',
            'account' => $stripeAccountId ?: (string) ($intent->transfer_data->destination ?? ''),
            'data' => (object) ['object' => (object) ['id' => $intent->id]],
        ]);

        return true;
    }

    private function resolveVenderId($user): int
    {
        if (!$user) {
            return 0;
        }

        return (int) ($user->vender_id == 0 ? $user->id : $user->vender_id);
    }

    private function encodeSafeMeta(array $meta): string
    {
        $json = json_encode($meta);
        if ($json !== false && strlen($json) <= 255) {
            return $json;
        }
        foreach (['reason', 'contact_name'] as $trimKey) {
            if (!empty($meta[$trimKey]) && is_string($meta[$trimKey])) {
                $meta[$trimKey] = mb_substr($meta[$trimKey], 0, 32);
                $json = json_encode($meta);
                if ($json !== false && strlen($json) <= 255) {
                    return $json;
                }
            }
        }
        return substr((string) $json, 0, 255);
    }

    private function resolveConnectAccount(int $venderId): ?\App\Models\Commercial\BusinessStripeAccount
    {
        if ($venderId <= 0) {
            return null;
        }

        return \App\Models\Commercial\BusinessStripeAccount::query()
            ->where('business_id', $venderId)
            ->where('charges_enabled', true)
            ->whereNotNull('stripe_account_id')
            ->first();
    }

    public function getPayments(Request $request)
    {
        try {
            $user = $request->user();
            $venderId = $this->resolveVenderId($user);
            $tradingId = (int) ($user->default_trading_unit ?? 0);

            $query = BookingTransaction::with(['invoice.booking'])
                ->where('vender_id', $venderId)
                ->where(function ($q) use ($tradingId) {
                    $q->whereNull('invoice_id')
                        ->orWhereHas('invoice', fn ($inv) => $inv->where('trading_id', $tradingId));
                })
                ->orderByDesc('payment_date')
                ->orderByDesc('id');

            $transactions = $query->get();

            $metaLogsByTxId = Log::where('type', 'PaymentMeta')
                ->whereIn('type_id', $transactions->pluck('id')->all())
                ->get()
                ->keyBy('type_id');

            $linkUrlLogsByTxId = Log::where('type', 'PaymentLinkUrl')
                ->whereIn('type_id', $transactions->pluck('id')->all())
                ->orderBy('id')
                ->get()
                ->groupBy('type_id');

            $sessionLogsByTxId = Log::where('type', 'PaymentSession')
                ->whereIn('type_id', $transactions->pluck('id')->all())
                ->get()
                ->keyBy('type_id');

            // Auto-sync any Awaiting Payment links with Stripe Checkout Session status
            $connectAccountForSync = null;
            $stripeForSync = null;
            foreach ($transactions as $t) {
                $metaLog = $metaLogsByTxId->get($t->id);
                $decoded = $metaLog ? json_decode((string) $metaLog->event_detail, true) : [];
                if (!is_array($decoded)) {
                    $decoded = [];
                }
                $currentLinkStatus = $t->payment_link_status ?? ($decoded['link_status'] ?? '');
                $sessionId = $t->stripe_session_id ?: ($sessionLogsByTxId->get($t->id)?->event_detail ?: ($decoded['session_id'] ?? null));
                if ($currentLinkStatus === 'Awaiting Payment' && !empty($sessionId)) {
                    try {
                        if ($connectAccountForSync === null) {
                            $connectAccountForSync = $this->resolveConnectAccount($venderId);
                        }
                        if ($connectAccountForSync) {
                            if ($stripeForSync === null) {
                                $stripeForSync = app(\App\Services\Commercial\StripeConnect::class)->client();
                            }
                            $session = $stripeForSync->checkout->sessions->retrieve(
                                $sessionId,
                                [],
                                ['stripe_account' => $connectAccountForSync->stripe_account_id]
                            );
                            if (($session->payment_status ?? '') === 'paid') {
                                $decoded['link_status'] = 'Paid';
                                $t->payment_ref = (string) ($session->payment_intent ?: $session->id);
                                if (Schema::hasColumn('booking_transactions', 'payment_link_status')) {
                                    $t->payment_link_status = 'Paid';
                                }
                                $t->save();
                                if ($metaLog) {
                                    $metaLog->event_detail = $this->encodeSafeMeta($decoded);
                                    $metaLog->save();
                                }
                                if (!empty($decoded['deposit_id'])) {
                                    $depUpdate = [];
                                    if (Schema::hasColumn('deposits', 'payment_link_status')) {
                                        $depUpdate['payment_link_status'] = 'Paid';
                                    }
                                    if (Schema::hasColumn('deposits', 'status')) {
                                        $depUpdate['status'] = 'Paid';
                                    }
                                    if (!empty($depUpdate)) {
                                        \Modules\Vender\Entities\Deposit::where('id', (int) $decoded['deposit_id'])
                                            ->update($depUpdate);
                                    }
                                }
                            } elseif (($session->status ?? '') === 'expired') {
                                $decoded['link_status'] = 'Cancelled';
                                if (Schema::hasColumn('booking_transactions', 'payment_link_status')) {
                                    $t->payment_link_status = 'Cancelled';
                                    $t->save();
                                }
                                if ($metaLog) {
                                    $metaLog->event_detail = $this->encodeSafeMeta($decoded);
                                    $metaLog->save();
                                }
                                if (!empty($decoded['deposit_id'])) {
                                    $depUpdate = [];
                                    if (Schema::hasColumn('deposits', 'payment_link_status')) {
                                        $depUpdate['payment_link_status'] = 'Cancelled';
                                    }
                                    if (Schema::hasColumn('deposits', 'status')) {
                                        $depUpdate['status'] = 'Cancelled';
                                    }
                                    if (!empty($depUpdate)) {
                                        \Modules\Vender\Entities\Deposit::where('id', (int) $decoded['deposit_id'])
                                            ->update($depUpdate);
                                    }
                                }
                            }
                        }
                    } catch (\Throwable $e) {
                        // Ignore transient Stripe sync failures during list fetch
                    }
                }
            }

            $refundTotalsByOriginalId = [];
            $refundsByOriginalId = [];
            foreach ($transactions as $t) {
                if ((float) $t->amount < 0 && str_starts_with((string) ($t->payment_ref ?? ''), 'REF-')) {
                    $origId = (int) substr((string) $t->payment_ref, 4);
                    if ($origId > 0) {
                        $refundTotalsByOriginalId[$origId] = ($refundTotalsByOriginalId[$origId] ?? 0.0) + abs((float) $t->amount);
                    }
                }
            }

            $invoiceIds = $transactions->pluck('invoice_id')->filter()->unique()->values()->all();
            $invoicePaidTotals = !empty($invoiceIds)
                ? BookingTransaction::whereIn('invoice_id', $invoiceIds)
                    ->selectRaw('invoice_id, SUM(amount) as paid')
                    ->groupBy('invoice_id')
                    ->pluck('paid', 'invoice_id')
                : collect();

            $formatTx = function (BookingTransaction $tx) use ($tradingId, $refundTotalsByOriginalId, $metaLogsByTxId, $linkUrlLogsByTxId, $invoicePaidTotals) {
                $txTradingId = optional(optional($tx->invoice)->booking)->trading_id
                    ?? optional($tx->invoice)->trading_id
                    ?? $tradingId;
                $payNo = 'PAY-TRU' . str_pad((string) $txTradingId, 5, '0', STR_PAD_LEFT)
                    . '-' . str_pad((string) $tx->id, 5, '0', STR_PAD_LEFT);

                $type = strtolower((string) ($tx->payment_type ?? ''));
                $method = (string) ($tx->payment_method ?? '');
                $amount = (float) ($tx->amount ?? 0);

                if (str_contains($type, 'refund') || $amount < 0) {
                    $category = 'Refund';
                } elseif (strtoupper($method) === 'DEPOSIT' || str_contains($type, 'deposit')) {
                    $category = 'Deposit';
                } elseif (!$tx->invoice_id || str_contains($type, 'express')) {
                    $category = 'Express';
                } else {
                    $category = 'Invoice';
                }

                $timestamp = $tx->created_at
                    ? \Carbon\Carbon::parse($tx->created_at)->format('j M Y, H:i:s')
                    : ($tx->payment_date ? \Carbon\Carbon::parse($tx->payment_date)->format('j M Y, H:i:s') : '');

                $refundedAmount = round((float) ($refundTotalsByOriginalId[$tx->id] ?? 0.0), 2);
                $refundStatus = null;
                if ($amount > 0 && $refundedAmount > 0) {
                    $refundStatus = $refundedAmount >= $amount ? 'Fully Refunded' : 'Partially Refunded';
                }

                $meta = [];
                if ($metaLog = $metaLogsByTxId->get($tx->id)) {
                    $decoded = json_decode((string) $metaLog->event_detail, true);
                    if (is_array($decoded)) {
                        $meta = $decoded;
                    }
                }

                $linkUrl = $tx->payment_link_url ?: ($meta['link_url'] ?? null);
                if (!$linkUrl && ($urlChunks = $linkUrlLogsByTxId->get($tx->id))) {
                    $linkUrl = $urlChunks->pluck('event_detail')->implode('');
                }
                $linkStatus = $tx->payment_link_status ?: ($meta['link_status'] ?? null);
                $sessionIdVal = $tx->stripe_session_id ?: ($meta['session_id'] ?? null);

                $invObj = null;
                if ($tx->invoice) {
                    $invTotal = (float) ($tx->invoice->total ?? 0);
                    $invPaid = (float) ($invoicePaidTotals->get($tx->invoice->id) ?? 0);
                    $invObj = [
                        'id' => $tx->invoice->id,
                        'invoice_no' => $tx->invoice->invoice_no,
                        'invoice_date' => $tx->invoice->invoice_date,
                        'date_display' => $tx->invoice->invoice_date
                            ? \Carbon\Carbon::parse($tx->invoice->invoice_date)->format('j M Y')
                            : '',
                        'total' => $invTotal,
                        'paid' => $invPaid,
                        'balance' => max(0, round($invTotal - $invPaid, 2)),
                        'status' => $tx->invoice->status,
                    ];
                }

                $quoteObj = null;
                if (!empty($meta['quote_no'])) {
                    $quoteObj = [
                        'id' => $meta['quote_id'] ?? null,
                        'quote_no' => $meta['quote_no'],
                        'price' => (float) ($meta['quote_price'] ?? 0),
                        'status' => $meta['quote_status'] ?? 'Booked',
                        'type' => $meta['quote_type'] ?? (str_starts_with((string) $meta['quote_no'], 'JOB-') ? 'Job' : (str_starts_with((string) $meta['quote_no'], 'BKG-') ? 'Booking' : 'Quote')),
                    ];
                }

                return [
                    'id' => $tx->id,
                    'pay_no' => $payNo,
                    'invoice_id' => $tx->invoice_id,
                    'invoice_no' => $tx->invoice?->invoice_no,
                    'invoice' => $invObj,
                    'quote' => $quoteObj,
                    'payment_date' => $tx->payment_date,
                    'date_time_display' => $timestamp,
                    'payment_type' => $tx->payment_type === 'Invoice Received' ? 'Invoice' : $tx->payment_type,
                    'payment_method' => $method ?: 'Manual',
                    'amount' => abs($amount),
                    'raw_amount' => $amount,
                    'payment_ref' => !empty($meta['stripe_refund_id']) ? $meta['stripe_refund_id'] : $tx->payment_ref,
                    'category' => $category,
                    'refund_status' => $refundStatus,
                    'refunded_amount' => $refundedAmount,
                    'link_url' => $linkUrl ?: null,
                    'session_id' => $sessionIdVal,
                    'link_status' => $linkStatus,
                    'contact_name' => $meta['contact_name'] ?? null,
                    'contact_number' => $meta['contact_number'] ?? null,
                    'vehicle_vrm' => $meta['vehicle_vrm'] ?? null,
                    'vehicle_make' => $meta['vehicle_make'] ?? null,
                    'vehicle_model' => $meta['vehicle_model'] ?? null,
                    'reason' => !empty($meta['reason'])
                        ? $meta['reason']
                        : ($category === 'Express' ? 'Express Payment' : ($tx->payment_type === 'Invoice Received' ? 'Invoice' : ($tx->payment_type ?: $category))),
                ];
            };

            $formattedById = [];
            foreach ($transactions as $t) {
                $item = $formatTx($t);
                $formattedById[$t->id] = $item;
                if ((float) $t->amount < 0 && str_starts_with((string) ($t->payment_ref ?? ''), 'REF-')) {
                    $origId = (int) substr((string) $t->payment_ref, 4);
                    if ($origId > 0) {
                        $refundsByOriginalId[$origId][] = $item;
                    }
                }
            }

            $payments = $transactions->map(function (BookingTransaction $tx) use ($formattedById, $refundsByOriginalId) {
                $item = $formattedById[$tx->id];
                $item['refunds'] = $refundsByOriginalId[$tx->id] ?? [];
                if ($item['category'] === 'Refund' && str_starts_with((string) ($tx->payment_ref ?? ''), 'REF-')) {
                    $origId = (int) substr((string) ($tx->payment_ref ?? ''), 4);
                    $orig = $formattedById[$origId] ?? null;
                    if ($orig) {
                        $orig['refunds'] = $refundsByOriginalId[$origId] ?? [];
                        $item['payment_type'] = $orig['category'] ?? $item['payment_type'];
                    }
                    $item['original_payment'] = $orig;
                } else {
                    $item['original_payment'] = null;
                }
                return $item;
            })->values();

            return response()->json([
                'status' => true,
                'payments' => $payments,
                'message' => 'Payments fetched successfully',
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'status' => false,
                'error' => $e->getMessage(),
                'message' => 'Error while fetching payments',
            ], 500);
        }
    }

    public function getPaymentLogs(Request $request)
    {
        $request->validate(['payment_id' => ['required', 'integer']]);
        $user = $request->user();
        $venderId = $this->resolveVenderId($user);
        $tradingId = (int) ($user->default_trading_unit ?? 0);

        $tx = BookingTransaction::with('invoice.booking')
            ->where('vender_id', $venderId)
            ->find($request->integer('payment_id'));

        if (!$tx) {
            return response()->json([
                'status' => false,
                'message' => 'Payment not found.',
            ], 404);
        }

        $txTradingId = optional(optional($tx->invoice)->booking)->trading_id
            ?? optional($tx->invoice)->trading_id
            ?? $tradingId;
        $payNo = 'PAY-TRU' . str_pad((string) $txTradingId, 5, '0', STR_PAD_LEFT)
            . '-' . str_pad((string) $tx->id, 5, '0', STR_PAD_LEFT);

        $logs = Log::with('user')
            ->where('type', 'Payment')
            ->where('type_id', $tx->id)
            ->orderBy('id')
            ->get()
            ->map(function (Log $log) use ($txTradingId) {
                $userName = trim((string) (optional($log->user)->name . ' ' . optional($log->user)->last_name));
                return [
                    'id' => $log->id,
                    'log_no' => $log->log_no ?: ('LOG-TRU' . str_pad((string) $txTradingId, 5, '0', STR_PAD_LEFT) . '-' . str_pad((string) $log->id, 5, '0', STR_PAD_LEFT)),
                    'user_id' => $log->user_id,
                    'user_name' => $userName ?: 'System',
                    'host_app' => 'SVP',
                    'timestamp' => $log->created_at ? \Carbon\Carbon::parse($log->created_at)->format('j M Y, H:i:s') : '',
                    'event' => $log->event,
                    'detail' => $log->event_detail,
                ];
            })
            ->values();

        if ($logs->isEmpty()) {
            $typeLabel = (float) $tx->amount < 0 ? 'Refund' : (!$tx->invoice_id ? 'Express' : 'Invoice');
            $amountStr = ((float) $tx->amount < 0 ? '-' : '') . '£' . number_format(abs((float) $tx->amount), 2);
            $logs = collect([[
                'id' => 0,
                'log_no' => 'LOG-TRU' . str_pad((string) $txTradingId, 5, '0', STR_PAD_LEFT) . '-' . str_pad((string) $tx->id, 5, '0', STR_PAD_LEFT),
                'user_id' => $user->id,
                'user_name' => trim((string) ($user->name . ' ' . ($user->last_name ?? ''))) ?: 'System',
                'host_app' => 'SVP',
                'timestamp' => $tx->created_at ? \Carbon\Carbon::parse($tx->created_at)->format('j M Y, H:i:s') : '',
                'event' => 'Payment Added',
                'detail' => "Payment {$payNo} added, {$typeLabel} (Payment Type), {$tx->payment_method} (Payment Method), {$amountStr} (Amount).",
            ]]);
        }

        return response()->json([
            'status' => true,
            'logs' => $logs,
        ]);
    }

    public function issuePaymentRefund(Request $request)
    {
        $validator = \Validator::make($request->all(), [
            'payment_id' => ['required', 'integer'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'payment_method' => ['nullable', 'string', 'max:100'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => $validator->errors()->first(),
            ], 422);
        }

        $user = $request->user();
        $venderId = $this->resolveVenderId($user);
        $tradingId = (int) ($user->default_trading_unit ?? 0);

        $original = BookingTransaction::with('invoice.booking')
            ->where('vender_id', $venderId)
            ->find($request->integer('payment_id'));

        if (!$original || (float) $original->amount <= 0) {
            return response()->json([
                'status' => false,
                'message' => 'Original payment not found or cannot be refunded.',
            ], 404);
        }

        $alreadyRefunded = (float) BookingTransaction::where('vender_id', $venderId)
            ->where('payment_ref', 'REF-' . $original->id)
            ->sum('amount');
        $alreadyRefundedAbs = abs($alreadyRefunded);
        $remaining = round((float) $original->amount - $alreadyRefundedAbs, 2);
        $refundAmount = round((float) $request->input('amount'), 2);

        if ($refundAmount > $remaining) {
            return response()->json([
                'status' => false,
                'message' => 'Refund amount exceeds remaining refundable balance (£' . number_format($remaining, 2) . ').',
            ], 422);
        }

        $txTradingId = optional(optional($original->invoice)->booking)->trading_id
            ?? optional($original->invoice)->trading_id
            ?? $tradingId;

        $lastPay = BookingTransaction::orderByDesc('id')->first();
        $payNo = 'PAY-SVP' . str_pad((string) $venderId, 5, '0', STR_PAD_LEFT)
            . '-' . str_pad((string) ($lastPay ? $lastPay->id + 1 : 1), 5, '0', STR_PAD_LEFT);

        $method = trim((string) ($request->input('payment_method') ?: $original->payment_method ?: 'Cash'));
        $paymentDate = $request->input('payment_date')
            ? \Carbon\Carbon::parse($request->input('payment_date'))->toDateString()
            : \Carbon\Carbon::now()->toDateString();
        $origTypeLower = strtolower((string) ($original->payment_type ?? ''));
        $origCategory = (!$original->invoice_id || str_contains($origTypeLower, 'express'))
            ? 'Express'
            : ((strtoupper((string) $original->payment_method) === 'DEPOSIT' || str_contains($origTypeLower, 'deposit')) ? 'Deposit' : 'Invoice');
        $origPayNo = 'PAY-TRU' . str_pad((string) $txTradingId, 5, '0', STR_PAD_LEFT)
            . '-' . str_pad((string) $original->id, 5, '0', STR_PAD_LEFT);
        $reason = trim((string) ($request->input('reason') ?? ''));
        if ($reason === '') {
            if ($origCategory === 'Express' && strcasecmp((string) $original->payment_method, 'Payment Link') === 0) {
                $reason = "Refund {$origPayNo}";
            } else {
                $reason = $origCategory === 'Express' ? 'Express Payment' : 'Refund';
            }
        }

        $stripeRefundId = null;
        if (str_starts_with((string) ($original->payment_ref ?? ''), 'pi_')) {
            $connectAccount = $this->resolveConnectAccount($venderId);
            if ($connectAccount) {
                try {
                    $stripe = app(\App\Services\Commercial\StripeConnect::class)->client();
                    $stripeRefund = $stripe->refunds->create([
                        'payment_intent' => (string) $original->payment_ref,
                        'amount' => (int) round($refundAmount * 100),
                    ], ['stripe_account' => $connectAccount->stripe_account_id]);
                    $stripeRefundId = (string) ($stripeRefund->id ?? '');
                } catch (\Throwable $e) {
                    return response()->json([
                        'status' => false,
                        'message' => 'Stripe refund failed: ' . $e->getMessage(),
                    ], 422);
                }
            }
        }

        $refundTx = BookingTransaction::create([
            'vender_id' => $venderId,
            'pay_no' => $payNo,
            'invoice_id' => $original->invoice_id,
            'payment_date' => $paymentDate,
            'payment_type' => 'Refund',
            'payment_method' => $method,
            'amount' => -abs($refundAmount),
            'payment_ref' => 'REF-' . $original->id,
        ]);

        if ($original->invoice_id) {
            $invoice = Invoice::find($original->invoice_id);
            if ($invoice) {
                $totalPaid = (float) BookingTransaction::where('invoice_id', $invoice->id)->sum('amount');
                $invoice->status = ((float) $invoice->total - $totalPaid) <= 0 ? 'PAID' : 'DUE';
                $invoice->save();
            }
        }

        $refundPayNo = 'PAY-TRU' . str_pad((string) $txTradingId, 5, '0', STR_PAD_LEFT)
            . '-' . str_pad((string) $refundTx->id, 5, '0', STR_PAD_LEFT);
        $newTotalRefunded = round($alreadyRefundedAbs + $refundAmount, 2);
        $refundStatusLabel = $newTotalRefunded >= (float) $original->amount ? 'Fully Refunded' : 'Partially Refunded';

        $latestLog = Log::orderByDesc('id')->first();
        $nextLogSeq = ($latestLog ? $latestLog->id + 1 : 1);
        Log::saveLog((object) [
            'log_no' => 'LOG-TRU' . str_pad((string) $txTradingId, 5, '0', STR_PAD_LEFT) . '-' . str_pad((string) $nextLogSeq, 5, '0', STR_PAD_LEFT),
            'user_id' => $user->id,
            'type' => 'Payment',
            'event' => 'Refund Issued',
            'event_detail' => "Refund {$refundPayNo} issued, -£" . number_format($refundAmount, 2) . ' (Amount).',
            'type_id' => $original->id,
        ]);
        Log::saveLog((object) [
            'log_no' => 'LOG-TRU' . str_pad((string) $txTradingId, 5, '0', STR_PAD_LEFT) . '-' . str_pad((string) ($nextLogSeq + 1), 5, '0', STR_PAD_LEFT),
            'user_id' => $user->id,
            'type' => 'Payment',
            'event' => 'Refund Status Change',
            'event_detail' => "Refund Status changed to {$refundStatusLabel}",
            'type_id' => $original->id,
        ]);
        Log::saveLog((object) [
            'log_no' => 'LOG-TRU' . str_pad((string) $txTradingId, 5, '0', STR_PAD_LEFT) . '-' . str_pad((string) ($nextLogSeq + 2), 5, '0', STR_PAD_LEFT),
            'user_id' => $user->id,
            'type' => 'Payment',
            'event' => 'Payment Added',
            'event_detail' => "Payment {$refundPayNo} added, Refund (Payment Type), {$method} (Payment Method), -£" . number_format($refundAmount, 2) . ' (Amount).',
            'type_id' => $refundTx->id,
        ]);
        $refundMeta = array_filter([
            'reason' => $reason,
            'stripe_refund_id' => $stripeRefundId,
        ], fn ($v) => $v !== null && $v !== '');
        Log::saveLog((object) [
            'log_no' => 'LOG-META-' . $refundTx->id,
            'user_id' => $user->id,
            'type' => 'PaymentMeta',
            'event' => 'Payment Description',
            'event_detail' => json_encode($refundMeta),
            'type_id' => $refundTx->id,
        ]);

        $origMeta = [];
        if ($origMetaLog = Log::where('type', 'PaymentMeta')->where('type_id', $original->id)->first()) {
            $decodedOrigMeta = json_decode((string) $origMetaLog->event_detail, true);
            if (is_array($decodedOrigMeta)) {
                $origMeta = $decodedOrigMeta;
            }
        }

        $refundSummary = [
            'id' => $refundTx->id,
            'pay_no' => $refundPayNo,
            'invoice_id' => $refundTx->invoice_id,
            'invoice_no' => $original->invoice?->invoice_no,
            'payment_date' => $refundTx->payment_date,
            'date_time_display' => $refundTx->created_at
                ? \Carbon\Carbon::parse($refundTx->created_at)->format('j M Y, H:i:s')
                : '',
            'payment_type' => $origCategory,
            'payment_method' => $method,
            'amount' => abs($refundAmount),
            'raw_amount' => -abs($refundAmount),
            'payment_ref' => $stripeRefundId ?: '',
            'category' => 'Refund',
            'refund_status' => null,
            'refunded_amount' => 0,
            'reason' => $reason,
        ];

        $allOriginalRefunds = BookingTransaction::where('vender_id', $venderId)
            ->where('payment_ref', 'REF-' . $original->id)
            ->orderByDesc('id')
            ->get()
            ->map(function (BookingTransaction $rt) use ($txTradingId, $origCategory) {
                $rPayNo = 'PAY-TRU' . str_pad((string) $txTradingId, 5, '0', STR_PAD_LEFT)
                    . '-' . str_pad((string) $rt->id, 5, '0', STR_PAD_LEFT);
                return [
                    'id' => $rt->id,
                    'pay_no' => $rPayNo,
                    'date_time_display' => $rt->created_at
                        ? \Carbon\Carbon::parse($rt->created_at)->format('j M Y, H:i:s')
                        : '',
                    'payment_type' => $origCategory,
                    'payment_method' => $rt->payment_method ?: 'Manual',
                    'amount' => abs((float) $rt->amount),
                    'raw_amount' => (float) $rt->amount,
                    'category' => 'Refund',
                ];
            })
            ->values()
            ->all();

        return response()->json([
            'status' => true,
            'refund' => $refundTx,
            'refund_status' => $refundStatusLabel,
            'formatted_refund' => array_merge($refundSummary, [
                'original_payment' => [
                    'id' => $original->id,
                    'pay_no' => $origPayNo,
                    'invoice_id' => $original->invoice_id,
                    'invoice_no' => $original->invoice?->invoice_no,
                    'payment_date' => $original->payment_date,
                    'date_time_display' => $original->created_at
                        ? \Carbon\Carbon::parse($original->created_at)->format('j M Y, H:i:s')
                        : '',
                    'payment_type' => $original->payment_type === 'Invoice Received' ? 'Invoice' : $original->payment_type,
                    'payment_method' => $original->payment_method ?: 'Manual',
                    'amount' => abs((float) $original->amount),
                    'raw_amount' => (float) $original->amount,
                    'payment_ref' => $original->payment_ref,
                    'category' => $origCategory,
                    'refund_status' => $refundStatusLabel,
                    'refunded_amount' => $newTotalRefunded,
                    'link_url' => $origMeta['link_url'] ?? null,
                    'session_id' => $origMeta['session_id'] ?? null,
                    'link_status' => $origMeta['link_status'] ?? null,
                    'contact_name' => $origMeta['contact_name'] ?? null,
                    'contact_number' => $origMeta['contact_number'] ?? null,
                    'vehicle_vrm' => $origMeta['vehicle_vrm'] ?? null,
                    'vehicle_make' => $origMeta['vehicle_make'] ?? null,
                    'vehicle_model' => $origMeta['vehicle_model'] ?? null,
                    'reason' => !empty($origMeta['reason'])
                        ? $origMeta['reason']
                        : ($origCategory === 'Express' ? 'Express Payment' : ($original->payment_type === 'Invoice Received' ? 'Invoice' : ($original->payment_type ?: $origCategory))),
                    'refunds' => $allOriginalRefunds,
                ],
            ]),
            'message' => 'Refund issued successfully.',
        ]);
    }

    public function recordExpressManualPayment(Request $request)
    {
        $validator = \Validator::make($request->all(), [
            'amount' => ['required', 'numeric', 'gt:0'],
            'payment_date' => ['required', 'date'],
            'payment_method' => ['required', 'string', 'max:100'],
            'payment_type' => ['nullable', 'string', 'max:50'],
            'payment_ref' => ['nullable', 'string', 'max:255'],
            'booking_id' => ['nullable', 'integer'],
            'contact_id' => ['nullable', 'integer'],
            'quote_no' => ['nullable', 'string', 'max:100'],
            'quote_price' => ['nullable', 'numeric'],
            'quote_status' => ['nullable', 'string', 'max:50'],
            'quote_type' => ['nullable', 'string', 'max:20'],
            'contact_name' => ['nullable', 'string', 'max:255'],
            'contact_number' => ['nullable', 'string', 'max:50'],
            'vehicle_vrm' => ['nullable', 'string', 'max:50'],
            'vehicle_make' => ['nullable', 'string', 'max:100'],
            'vehicle_model' => ['nullable', 'string', 'max:100'],
            'reason' => ['nullable', 'string', 'max:100'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => $validator->errors()->first(),
            ], 422);
        }

        $user = $request->user();
        $venderId = $this->resolveVenderId($user);
        $tradingId = (int) ($user->default_trading_unit ?? 0);
        $lastPay = BookingTransaction::orderByDesc('id')->first();
        $payNo = 'PAY-SVP' . str_pad((string) $venderId, 5, '0', STR_PAD_LEFT)
            . '-' . str_pad((string) ($lastPay ? $lastPay->id + 1 : 1), 5, '0', STR_PAD_LEFT);

        $amount = round((float) $request->input('amount'), 2);
        $method = $request->input('payment_method');
        $isDeposit = strcasecmp((string) $request->input('payment_type', ''), 'Deposit') === 0;
        $storedPaymentType = $isDeposit ? 'Deposit' : 'Express Payment';
        $categoryLabel = $isDeposit ? 'Deposit' : 'Express';

        $tx = BookingTransaction::create([
            'vender_id' => $venderId,
            'pay_no' => $payNo,
            'invoice_id' => null,
            'payment_date' => $request->input('payment_date'),
            'payment_type' => $storedPaymentType,
            'payment_method' => $method,
            'amount' => $amount,
            'payment_ref' => (string) ($request->input('payment_ref') ?? ''),
        ]);

        $createdDeposit = null;
        if ($isDeposit && $request->filled('booking_id')) {
            try {
                $depAttrs = [
                    'booking_id' => $request->integer('booking_id'),
                    'contact_id' => $request->input('contact_id'),
                    'amount' => $amount,
                    'payment_method' => $method,
                    'deposit_date' => $request->input('payment_date'),
                    'note' => trim((string) ($request->input('reason') ?? '')),
                ];
                if (Schema::hasColumn('deposits', 'payment_link_status')) {
                    $depAttrs['payment_link_status'] = 'Paid';
                }
                if (Schema::hasColumn('deposits', 'status')) {
                    $depAttrs['status'] = 'Paid';
                }
                if (Schema::hasColumn('deposits', 'deposit_type')) {
                    $depAttrs['deposit_type'] = trim((string) ($request->input('quote_type') ?? '')) ?: null;
                }
                $createdDeposit = \Modules\Vender\Entities\Deposit::create($depAttrs);
            } catch (\Throwable $e) {
                InLog::warning('Deposit mirror create skipped: ' . $e->getMessage());
            }
        }

        $meta = array_filter([
            'contact_name' => trim((string) ($request->input('contact_name') ?? '')),
            'contact_number' => trim((string) ($request->input('contact_number') ?? '')),
            'vehicle_vrm' => strtoupper(trim((string) ($request->input('vehicle_vrm') ?? ''))),
            'vehicle_make' => trim((string) ($request->input('vehicle_make') ?? '')),
            'vehicle_model' => trim((string) ($request->input('vehicle_model') ?? '')),
            'reason' => trim((string) ($request->input('reason') ?? '')),
            'quote_id' => $request->filled('booking_id') ? $request->integer('booking_id') : null,
            'quote_no' => trim((string) ($request->input('quote_no') ?? '')),
            'quote_price' => $request->filled('quote_price') ? round((float) $request->input('quote_price'), 2) : null,
            'quote_status' => trim((string) ($request->input('quote_status') ?? '')),
            'quote_type' => trim((string) ($request->input('quote_type') ?? '')),
        ], fn ($v) => $v !== null && $v !== '');

        if (empty($meta['reason'])) {
            $meta['reason'] = $isDeposit ? 'Deposit' : 'Express Payment';
        }

        $truPayNo = 'PAY-TRU' . str_pad((string) $tradingId, 5, '0', STR_PAD_LEFT)
            . '-' . str_pad((string) $tx->id, 5, '0', STR_PAD_LEFT);
        $latestLog = Log::orderByDesc('id')->first();
        $nextLogSeq = ($latestLog ? $latestLog->id + 1 : 1);

        Log::saveLog((object) [
            'log_no' => 'LOG-TRU' . str_pad((string) $tradingId, 5, '0', STR_PAD_LEFT) . '-' . str_pad((string) $nextLogSeq, 5, '0', STR_PAD_LEFT),
            'user_id' => $user->id,
            'type' => 'Payment',
            'event' => 'Payment Added',
            'event_detail' => "Payment {$truPayNo} added, {$categoryLabel} (Payment Type), {$method} (Payment Method), £" . number_format($amount, 2) . ' (Amount).',
            'type_id' => $tx->id,
        ]);

        Log::saveLog((object) [
            'log_no' => 'LOG-META-' . $tx->id,
            'user_id' => $user->id,
            'type' => 'PaymentMeta',
            'event' => 'Payment Description',
            'event_detail' => json_encode($meta),
            'type_id' => $tx->id,
        ]);

        $quoteObj = !empty($meta['quote_no']) ? [
            'id' => $meta['quote_id'] ?? null,
            'quote_no' => $meta['quote_no'],
            'price' => (float) ($meta['quote_price'] ?? 0),
            'status' => $meta['quote_status'] ?? 'Booked',
            'type' => $meta['quote_type'] ?? (str_starts_with((string) $meta['quote_no'], 'JOB-') ? 'Job' : (str_starts_with((string) $meta['quote_no'], 'BKG-') ? 'Booking' : 'Quote')),
        ] : null;

        return response()->json([
            'status' => true,
            'payment' => $tx,
            'deposit' => $createdDeposit,
            'formatted_payment' => [
                'id' => $tx->id,
                'pay_no' => $truPayNo,
                'invoice_id' => null,
                'invoice_no' => null,
                'quote' => $quoteObj,
                'payment_date' => $tx->payment_date,
                'date_time_display' => $tx->created_at
                    ? \Carbon\Carbon::parse($tx->created_at)->format('j M Y, H:i:s')
                    : '',
                'payment_type' => $tx->payment_type,
                'payment_method' => $tx->payment_method,
                'amount' => abs($amount),
                'raw_amount' => $amount,
                'payment_ref' => $tx->payment_ref,
                'category' => $categoryLabel,
                'refund_status' => null,
                'refunded_amount' => 0,
                'contact_name' => $meta['contact_name'] ?? null,
                'contact_number' => $meta['contact_number'] ?? null,
                'vehicle_vrm' => $meta['vehicle_vrm'] ?? null,
                'vehicle_make' => $meta['vehicle_make'] ?? null,
                'vehicle_model' => $meta['vehicle_model'] ?? null,
                'reason' => $meta['reason'] ?? $categoryLabel,
            ],
            'message' => $isDeposit ? 'Deposit payment recorded successfully' : 'Express payment recorded successfully',
        ]);
    }

    public function createExpressPaymentLink(Request $request)
    {
        $validator = \Validator::make($request->all(), [
            'amount' => ['required', 'numeric', 'gt:0'],
            'payment_date' => ['nullable', 'date'],
            'payment_type' => ['nullable', 'string', 'max:50'],
            'booking_id' => ['nullable', 'integer'],
            'contact_id' => ['nullable', 'integer'],
            'quote_no' => ['nullable', 'string', 'max:100'],
            'quote_price' => ['nullable', 'numeric'],
            'quote_status' => ['nullable', 'string', 'max:50'],
            'quote_type' => ['nullable', 'string', 'max:20'],
            'email' => ['nullable', 'email'],
            'description' => ['nullable', 'string', 'max:255'],
            'contact_name' => ['nullable', 'string', 'max:255'],
            'contact_number' => ['nullable', 'string', 'max:50'],
            'vehicle_vrm' => ['nullable', 'string', 'max:50'],
            'vehicle_make' => ['nullable', 'string', 'max:100'],
            'vehicle_model' => ['nullable', 'string', 'max:100'],
            'reason' => ['nullable', 'string', 'max:100'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => $validator->errors()->first(),
            ], 422);
        }

        $user = $request->user();
        $venderId = $this->resolveVenderId($user);
        $tradingId = (int) ($user->default_trading_unit ?? 0);
        $connectAccount = $this->resolveConnectAccount($venderId);
        if (!$connectAccount) {
            return response()->json([
                'status' => false,
                'message' => 'Please complete Stripe Connect onboarding before creating an online payment link.',
            ], 422);
        }

        $isDeposit = strcasecmp((string) $request->input('payment_type', ''), 'Deposit') === 0;
        $storedPaymentType = $isDeposit ? 'Deposit' : 'Express Payment';
        $categoryLabel = $isDeposit ? 'Deposit' : 'Express';

        $amount = round((float) $request->input('amount'), 2);
        $grossMinor = (int) round($amount * 100);
        $reason = trim((string) ($request->input('reason') ?: $request->input('description') ?: ($isDeposit ? 'Deposit' : 'Express Payment')));
        $customerEmail = trim((string) ($request->input('email') ?? ''));
        $paymentDate = $request->input('payment_date')
            ? \Carbon\Carbon::parse($request->input('payment_date'))->toDateString()
            : \Carbon\Carbon::now()->toDateString();

        $stripe = app(\App\Services\Commercial\StripeConnect::class)->client();
        $sessionPayload = [
            'mode' => 'payment',
            'line_items' => [[
                'price_data' => [
                    'currency' => 'gbp',
                    'unit_amount' => $grossMinor,
                    'product_data' => ['name' => $reason],
                ],
                'quantity' => 1,
            ]],
            'payment_intent_data' => [
                'metadata' => [
                    'express_payment' => $isDeposit ? '0' : '1',
                    'deposit_payment' => $isDeposit ? '1' : '0',
                    'booking_id' => (string) ($request->input('booking_id') ?? ''),
                    'trade_unit_id' => (string) $tradingId,
                    'business_id' => (string) $venderId,
                    'channel' => 'payment_link',
                ],
            ],
            'success_url' => route('vender.invoice.payment-link.complete') . '?session_id={CHECKOUT_SESSION_ID}&account_id=' . urlencode($connectAccount->stripe_account_id),
            'cancel_url' => route('vender.invoice.payment-link.cancel'),
        ];
        if ($customerEmail !== '') {
            $sessionPayload['customer_email'] = $customerEmail;
        }
        $session = $stripe->checkout->sessions->create($sessionPayload, ['stripe_account' => $connectAccount->stripe_account_id]);

        $lastPay = BookingTransaction::orderByDesc('id')->first();
        $payNo = 'PAY-SVP' . str_pad((string) $venderId, 5, '0', STR_PAD_LEFT)
            . '-' . str_pad((string) ($lastPay ? $lastPay->id + 1 : 1), 5, '0', STR_PAD_LEFT);

        $txAttrs = [
            'vender_id' => $venderId,
            'pay_no' => $payNo,
            'invoice_id' => null,
            'payment_date' => $paymentDate,
            'payment_type' => $storedPaymentType,
            'payment_method' => 'Payment Link',
            'amount' => $amount,
            'payment_ref' => '',
        ];
        if (Schema::hasColumn('booking_transactions', 'payment_link_url')) {
            $txAttrs['payment_link_url'] = (string) $session->url;
            $txAttrs['stripe_session_id'] = (string) $session->id;
            $txAttrs['payment_link_status'] = 'Awaiting Payment';
        }
        $tx = BookingTransaction::create($txAttrs);

        $createdDeposit = null;
        if ($isDeposit && $request->filled('booking_id')) {
            try {
                $depAttrs = [
                    'booking_id' => $request->integer('booking_id'),
                    'contact_id' => $request->input('contact_id'),
                    'amount' => $amount,
                    'payment_method' => 'Payment Link',
                    'deposit_date' => $paymentDate,
                    'note' => $reason,
                ];
                if (Schema::hasColumn('deposits', 'payment_link_url')) {
                    $depAttrs['payment_link_url'] = (string) $session->url;
                    $depAttrs['stripe_session_id'] = (string) $session->id;
                    $depAttrs['payment_link_status'] = 'Awaiting Payment';
                }
                if (Schema::hasColumn('deposits', 'status')) {
                    $depAttrs['status'] = 'Awaiting Payment';
                }
                if (Schema::hasColumn('deposits', 'deposit_type')) {
                    $depAttrs['deposit_type'] = trim((string) ($request->input('quote_type') ?? '')) ?: null;
                }
                $createdDeposit = \Modules\Vender\Entities\Deposit::create($depAttrs);
            } catch (\Throwable $e) {
                InLog::warning('Deposit mirror create skipped: ' . $e->getMessage());
            }
        }

        $meta = array_filter([
            'contact_name' => trim((string) ($request->input('contact_name') ?? '')),
            'contact_number' => trim((string) ($request->input('contact_number') ?? '')),
            'vehicle_vrm' => strtoupper(trim((string) ($request->input('vehicle_vrm') ?? ''))),
            'vehicle_make' => trim((string) ($request->input('vehicle_make') ?? '')),
            'vehicle_model' => trim((string) ($request->input('vehicle_model') ?? '')),
            'reason' => $reason,
            'link_status' => 'Awaiting Payment',
            'deposit_id' => $createdDeposit?->id,
            'quote_id' => $request->filled('booking_id') ? $request->integer('booking_id') : null,
            'quote_no' => trim((string) ($request->input('quote_no') ?? '')),
            'quote_price' => $request->filled('quote_price') ? round((float) $request->input('quote_price'), 2) : null,
            'quote_status' => trim((string) ($request->input('quote_status') ?? '')),
            'quote_type' => trim((string) ($request->input('quote_type') ?? '')),
        ], fn ($v) => $v !== null && $v !== '');

        $truPayNo = 'PAY-TRU' . str_pad((string) $tradingId, 5, '0', STR_PAD_LEFT)
            . '-' . str_pad((string) $tx->id, 5, '0', STR_PAD_LEFT);
        $latestLog = Log::orderByDesc('id')->first();
        $nextLogSeq = ($latestLog ? $latestLog->id + 1 : 1);

        Log::saveLog((object) [
            'log_no' => 'LOG-TRU' . str_pad((string) $tradingId, 5, '0', STR_PAD_LEFT) . '-' . str_pad((string) $nextLogSeq, 5, '0', STR_PAD_LEFT),
            'user_id' => $user->id,
            'type' => 'Payment',
            'event' => 'Payment Added',
            'event_detail' => "Payment {$truPayNo} added, {$categoryLabel} (Payment Type), Payment Link (Payment Method), £" . number_format($amount, 2) . ' (Amount).',
            'type_id' => $tx->id,
        ]);

        Log::saveLog((object) [
            'log_no' => 'LOG-META-' . $tx->id,
            'user_id' => $user->id,
            'type' => 'PaymentMeta',
            'event' => 'Payment Description',
            'event_detail' => $this->encodeSafeMeta($meta),
            'type_id' => $tx->id,
        ]);

        Log::saveLog((object) [
            'log_no' => 'LOG-SESS-' . $tx->id,
            'user_id' => $user->id,
            'type' => 'PaymentSession',
            'event' => 'Stripe Session',
            'event_detail' => (string) $session->id,
            'type_id' => $tx->id,
        ]);

        foreach (str_split((string) $session->url, 200) as $idx => $chunk) {
            Log::saveLog((object) [
                'log_no' => 'LOG-URL-' . $tx->id . '-' . $idx,
                'user_id' => $user->id,
                'type' => 'PaymentLinkUrl',
                'event' => (string) $idx,
                'event_detail' => $chunk,
                'type_id' => $tx->id,
            ]);
        }

        $quoteObj = !empty($meta['quote_no']) ? [
            'id' => $meta['quote_id'] ?? null,
            'quote_no' => $meta['quote_no'],
            'price' => (float) ($meta['quote_price'] ?? 0),
            'status' => $meta['quote_status'] ?? 'Booked',
            'type' => $meta['quote_type'] ?? (str_starts_with((string) $meta['quote_no'], 'JOB-') ? 'Job' : (str_starts_with((string) $meta['quote_no'], 'BKG-') ? 'Booking' : 'Quote')),
        ] : null;

        return response()->json([
            'status' => true,
            'url' => $session->url,
            'session_id' => $session->id,
            'amount_minor' => $grossMinor,
            'payment' => $tx,
            'deposit' => $createdDeposit,
            'formatted_payment' => [
                'id' => $tx->id,
                'pay_no' => $truPayNo,
                'invoice_id' => null,
                'invoice_no' => null,
                'quote' => $quoteObj,
                'payment_date' => $tx->payment_date,
                'date_time_display' => $tx->created_at
                    ? \Carbon\Carbon::parse($tx->created_at)->format('j M Y, H:i:s')
                    : '',
                'payment_type' => $tx->payment_type,
                'payment_method' => 'Payment Link',
                'amount' => abs($amount),
                'raw_amount' => $amount,
                'payment_ref' => '',
                'category' => $categoryLabel,
                'refund_status' => null,
                'refunded_amount' => 0,
                'link_url' => (string) $session->url,
                'session_id' => (string) $session->id,
                'link_status' => 'Awaiting Payment',
                'contact_name' => $meta['contact_name'] ?? null,
                'contact_number' => $meta['contact_number'] ?? null,
                'vehicle_vrm' => $meta['vehicle_vrm'] ?? null,
                'vehicle_make' => $meta['vehicle_make'] ?? null,
                'vehicle_model' => $meta['vehicle_model'] ?? null,
                'reason' => $meta['reason'] ?? $categoryLabel,
            ],
        ]);
    }

    public function cancelExpressPaymentLink(Request $request)
    {
        $validator = \Validator::make($request->all(), [
            'payment_id' => ['required', 'integer'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => $validator->errors()->first(),
            ], 422);
        }

        $user = $request->user();
        $venderId = $this->resolveVenderId($user);
        $tradingId = (int) ($user->default_trading_unit ?? 0);

        $tx = BookingTransaction::where('vender_id', $venderId)->find($request->integer('payment_id'));
        if (!$tx) {
            return response()->json([
                'status' => false,
                'message' => 'Payment not found.',
            ], 404);
        }

        $metaLog = Log::where('type', 'PaymentMeta')->where('type_id', $tx->id)->first();
        $meta = $metaLog ? (json_decode((string) $metaLog->event_detail, true) ?: []) : [];
        $sessionLog = Log::where('type', 'PaymentSession')->where('type_id', $tx->id)->first();
        $sessionId = $tx->stripe_session_id ?: ($sessionLog?->event_detail ?: ($meta['session_id'] ?? null));

        if ($sessionId) {
            $connectAccount = $this->resolveConnectAccount($venderId);
            if ($connectAccount) {
                try {
                    $stripe = app(\App\Services\Commercial\StripeConnect::class)->client();
                    $stripe->checkout->sessions->expire(
                        $sessionId,
                        [],
                        ['stripe_account' => $connectAccount->stripe_account_id]
                    );
                } catch (\Throwable $e) {
                    // Session may already be expired or completed
                }
            }
        }

        $meta['link_status'] = 'Cancelled';
        if (Schema::hasColumn('booking_transactions', 'payment_link_status')) {
            $tx->payment_link_status = 'Cancelled';
            $tx->save();
        }
        if (!empty($meta['deposit_id'])) {
            $depUpdate = [];
            if (Schema::hasColumn('deposits', 'payment_link_status')) {
                $depUpdate['payment_link_status'] = 'Cancelled';
            }
            if (Schema::hasColumn('deposits', 'status')) {
                $depUpdate['status'] = 'Cancelled';
            }
            if (!empty($depUpdate)) {
                \Modules\Vender\Entities\Deposit::where('id', (int) $meta['deposit_id'])
                    ->update($depUpdate);
            }
        }
        if ($metaLog) {
            $metaLog->event_detail = json_encode($meta);
            $metaLog->save();
        } else {
            Log::saveLog((object) [
                'log_no' => 'LOG-META-' . $tx->id,
                'user_id' => $user->id,
                'type' => 'PaymentMeta',
                'event' => 'Payment Description',
                'event_detail' => json_encode($meta),
                'type_id' => $tx->id,
            ]);
        }

        $latestLog = Log::orderByDesc('id')->first();
        $nextLogSeq = ($latestLog ? $latestLog->id + 1 : 1);
        $truPayNo = 'PAY-TRU' . str_pad((string) $tradingId, 5, '0', STR_PAD_LEFT)
            . '-' . str_pad((string) $tx->id, 5, '0', STR_PAD_LEFT);
        Log::saveLog((object) [
            'log_no' => 'LOG-TRU' . str_pad((string) $tradingId, 5, '0', STR_PAD_LEFT) . '-' . str_pad((string) $nextLogSeq, 5, '0', STR_PAD_LEFT),
            'user_id' => $user->id,
            'type' => 'Payment',
            'event' => 'Payment Link Cancelled',
            'event_detail' => "Payment Link {$truPayNo} cancelled.",
            'type_id' => $tx->id,
        ]);

        return response()->json([
            'status' => true,
            'link_status' => 'Cancelled',
            'message' => 'Payment link cancelled.',
        ]);
    }

    public function emailExpressPaymentLink(Request $request)
    {
        $validator = \Validator::make($request->all(), [
            'payment_id' => ['required', 'integer'],
            'email' => ['required', 'email'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => $validator->errors()->first(),
            ], 422);
        }

        $user = $request->user();
        $venderId = $this->resolveVenderId($user);
        $tx = BookingTransaction::where('vender_id', $venderId)->find($request->integer('payment_id'));
        if (!$tx) {
            return response()->json([
                'status' => false,
                'message' => 'Payment not found.',
            ], 404);
        }

        $metaLog = Log::where('type', 'PaymentMeta')->where('type_id', $tx->id)->first();
        $meta = $metaLog ? (json_decode((string) $metaLog->event_detail, true) ?: []) : [];
        $linkUrl = (string) ($tx->payment_link_url ?: ($meta['link_url'] ?? ''));
        if ($linkUrl === '') {
            $linkUrl = Log::where('type', 'PaymentLinkUrl')
                ->where('type_id', $tx->id)
                ->orderBy('id')
                ->pluck('event_detail')
                ->implode('');
        }
        if ($linkUrl === '') {
            return response()->json([
                'status' => false,
                'message' => 'Payment link URL not found.',
            ], 422);
        }

        $email = trim((string) $request->input('email'));
        $amountFormatted = '£' . number_format(abs((float) $tx->amount), 2);
        $reason = (string) ($meta['reason'] ?? 'Express Payment');

        try {
            Mail::raw(
                "Please complete your payment of {$amountFormatted} ({$reason}) using the link below:\n\n{$linkUrl}",
                function ($message) use ($email, $amountFormatted) {
                    $message->to($email)->subject("Payment Link - {$amountFormatted}");
                }
            );
        } catch (\Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Failed to send email: ' . $e->getMessage(),
            ], 500);
        }

        return response()->json([
            'status' => true,
            'message' => 'Payment link emailed successfully.',
        ]);
    }

    public function createExpressTerminalIntent(Request $request)
    {
        $validator = \Validator::make($request->all(), [
            'amount' => ['required', 'numeric', 'gt:0'],
            'description' => ['nullable', 'string', 'max:255'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => $validator->errors()->first(),
            ], 422);
        }

        $user = $request->user();
        $venderId = $this->resolveVenderId($user);
        $connectAccount = $this->resolveConnectAccount($venderId);
        if (!$connectAccount) {
            return response()->json([
                'status' => false,
                'message' => 'Please complete Stripe Connect onboarding before accepting Terminal payments.',
            ], 422);
        }

        $amount = round((float) $request->input('amount'), 2);
        $grossMinor = (int) round($amount * 100);
        $description = trim((string) ($request->input('description') ?: 'Express Payment'));
        $tradingId = (int) ($user->default_trading_unit ?? 0);

        $stripe = app(\App\Services\Commercial\StripeConnect::class)->client();
        $opts = ['stripe_account' => $connectAccount->stripe_account_id];
        $locationId = $this->resolveTerminalLocationId($stripe, $connectAccount->stripe_account_id, $venderId, $tradingId);

        $intent = $stripe->paymentIntents->create([
            'amount' => $grossMinor,
            'currency' => 'gbp',
            'payment_method_types' => ['card_present'],
            'capture_method' => 'automatic',
            'description' => $description,
            'metadata' => [
                'express_payment' => '1',
                'trade_unit_id' => (string) $tradingId,
                'business_id' => (string) $venderId,
                'channel' => 'stripe_terminal',
            ],
        ], $opts);

        return response()->json([
            'status' => true,
            'client_secret' => $intent->client_secret,
            'payment_intent_id' => $intent->id,
            'location_id' => $locationId,
            'stripe_account_id' => $connectAccount->stripe_account_id,
            'amount_minor' => $grossMinor,
        ]);
    }

    private function prepareConnectInvoiceCharge(Request $request, string $onboardingMessage)
    {
        $validator = \Validator::make($request->all(), [
            'invoice_id' => ['required', 'integer'],
            'amount' => ['nullable', 'numeric', 'gt:0'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => $validator->errors()->first(),
            ], 422);
        }

        $venderId = $this->resolveVenderId($request->user());
        $invoice = Invoice::with('payments')->where('vender_id', $venderId)->find($request->invoice_id);
        if (!$invoice) {
            return response()->json([
                'status' => false,
                'message' => 'Invoice not found.',
            ], 404);
        }

        $paidTotal = (float) $invoice->payments->sum('amount');
        $remaining = max(0, round(((float) $invoice->total) - $paidTotal, 2));
        if ($remaining <= 0) {
            return response()->json([
                'status' => false,
                'message' => 'This invoice has no remaining balance.',
            ], 422);
        }

        $amount = $request->filled('amount') ? round((float) $request->amount, 2) : $remaining;
        if ($amount > $remaining) {
            return response()->json([
                'status' => false,
                'message' => 'Amount exceeds the remaining invoice balance.',
            ], 422);
        }

        $connectAccount = $this->resolveConnectAccount($venderId);
        if (!$connectAccount) {
            return response()->json([
                'status' => false,
                'message' => $onboardingMessage,
            ], 422);
        }

        $grossMinor = (int) round($amount * 100);
        $hubFee = $invoice->booking_id
            ? \Illuminate\Support\Facades\DB::table('hub_booking_fees')
                ->where('booking_id', (int) $invoice->booking_id)
                ->whereIn('eligibility_status', ['pending', 'eligible'])
                ->whereIn('collection_status', ['uncollected', 'accrued'])
                ->first()
            : null;

        $vatRateBps = (int) ($hubFee->vat_rate_bps
            ?? config('commercial_billing.hub_booking_fee_vat_bps')
            ?? app(\App\Services\Commercial\FinancialSettings::class)->get('tax_policy.hub_booking_fee_vat_bps', 2000)
            ?? 2000);

        $fee = app(\App\Services\Commercial\CustomerPaymentFeeCalculator::class)
            ->calculate($grossMinor, $hubFee !== null, $vatRateBps);

        return [
            'vender_id' => $venderId,
            'invoice' => $invoice,
            'amount' => $amount,
            'gross_minor' => $grossMinor,
            'connect_account' => $connectAccount,
            'fee' => $fee,
        ];
    }

    private function resolveTerminalLocationId(\Stripe\StripeClient $stripe, string $stripeAccountId, int $venderId, int $tradingId = 0): string
    {
        $opts = ['stripe_account' => $stripeAccountId];
        $existing = $stripe->terminal->locations->all(['limit' => 1], $opts);
        if (!empty($existing->data[0]->id)) {
            return (string) $existing->data[0]->id;
        }

        $trading = $tradingId > 0 ? TradingUnit::find($tradingId) : null;
        $displayName = trim((string) ($trading?->name ?: config('app.name', 'Motonos') . ' Garage #' . $venderId));
        $line1 = trim((string) ($trading?->address_line_1 ?? '')) ?: '123 High Street';
        $city = trim((string) ($trading?->city ?? '')) ?: 'London';
        $postalCode = trim((string) ($trading?->postcode ?? '')) ?: 'SW1A 1AA';

        $location = $stripe->terminal->locations->create([
            'display_name' => $displayName,
            'address' => [
                'line1' => $line1,
                'city' => $city,
                'postal_code' => $postalCode,
                'country' => 'GB',
            ],
        ], $opts);

        return (string) $location->id;
    }
}
