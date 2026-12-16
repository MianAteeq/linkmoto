<?php

namespace Modules\ClientHub\Http\Controllers;

use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;
use Exception;
use Illuminate\Contracts\Support\Renderable;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\Vender\Entities\Booking;
use Modules\Vender\Entities\BookingTransaction;
use Modules\Vender\Entities\Invoice;
use Modules\Vender\Entities\TradingUnit;

class InvoiceController extends Controller
{
    public function getInvoices(Request $request)
    {
        try {




            $invoices = Invoice::with([
                'booking',
                'booking.contact_detail',
                'booking.service',
                'booking.job_requests',
                'booking.job_requests.job_type',
                'booking.booking_items',
                'booking.booking_items.job_types',
                'booking.booking_items.job_types.job_type',
                'booking.vehicle.vehicle_model',
                'booking.vehicle.vehicle_make',
                'booking.vehicle.engine_size',
                'booking.vehicle.transmission_type',
                'booking.vehicle.fuel_type',
                'booking.vehicle.color',
                'booking.trading_name.trading_name',
                'booking.vender.profile',
                'payment',
                'payments',
            ])->whereHas('contact', function ($q) use ($request) {
                $q->where('hub_id', '=', $request->user()->id);
            })->latest('id')->limit(50)->get();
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

            // $vender_id = $request->user()->vender_id == 0 ? $request->user()->id : $request->user()->vender_id;

            $invoices = Invoice::with([
                'booking',
                'booking.contact_detail',
                'booking.service',
                'booking.job_requests',
                'booking.job_requests.job_type',
                'booking.booking_items',
                'booking.booking_items.job_types',
                'booking.booking_items.job_types.job_type',
                'booking.vehicle.vehicle_model',
                'booking.vehicle.vehicle_make',
                'booking.vehicle.engine_size',
                'booking.vehicle.transmission_type',
                'booking.vehicle.fuel_type',
                'booking.vehicle.color',
                'booking.trading_name.trading_name',
                'booking.vender.profile',
                'payment',
                'payments',
                'booking.booking_items.price_type',
            ])->find($request['invoice_id']);

            if ($invoices && $invoices->booking) {
                $invoices['invoice_item'] = $invoices['booking']['booking_items'];
            }
            if ($invoices) {
                $invoices['can_pay_online'] = \App\Models\Commercial\BusinessStripeAccount::query()
                    ->where('business_id', (int) $invoices->vender_id)
                    ->where('charges_enabled', true)
                    ->whereNotNull('stripe_account_id')
                    ->exists();
            }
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

            // $vender_id = $request->user()->vender_id == 0 ? $request->user()->id : $request->user()->vender_id;

            $invoices = Invoice::with([
                'booking',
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
                'payments',
            ])->whereHas('contact', function ($q) use ($request) {
                $q->where('hub_id', '=', $request->user()->id);
            })->find($request['invoice_id']);

            if (!$invoices) {
                return response()->json([
                    'status' => false,
                    'message' => 'Invoice not found',
                ], 404);
            }

            $fileExists = false;
            if (!empty($invoices->invoice_path)) {
                $fileName = basename($invoices->invoice_path);
                $filePath = public_path('pdf/' . $fileName);
                $fileExists = file_exists($filePath);
            }

            if ($invoices->invoice_path != null && $fileExists) {
                return response()->json([
                    'status' => true,
                    'invoice' => $invoices->invoice_path,
                    'message' => "Invoice Pdf Fetch Successfully",
                ]);
            }

            $folder = public_path('pdf/');
            if (!file_exists($folder)) {
                mkdir($folder, 0777, true);
            }

            $trading_unit = $invoices->booking ? TradingUnit::find($invoices->booking->trading_id) : null;
            $vender = User::with('profile')->find($invoices->vender_id);
            $profile = $vender ? $vender->profile : null;

            $item_array = $invoices->booking ? ($invoices->booking->booking_items ?? []) : [];
            $first_array = [];
            $second_array = [];
            $third_array = [];
            $count = 0;

            foreach ($item_array as $key => $value) {
                if ($count <= 9) {
                    $first_array[$key] = $value;
                    $first_array[$key]['totalPrice'] = $value['total_price'];
                    if ($value['is_inclusive'] == 1 && !empty($value['qty'])) {
                        $first_array[$key]['unit_price'] = $value['unit_price'] - ($value['vat_price'] / $value['qty']);
                    }
                } else if ($count <= 19) {
                    $second_array[$key] = $value;
                    $second_array[$key]['totalPrice'] = $value['total_price'];
                    if ($value['is_inclusive'] == 1 && !empty($value['qty'])) {
                        $second_array[$key]['unit_price'] = $value['unit_price'] - ($value['vat_price'] / $value['qty']);
                    }
                } else {
                    $third_array[$key] = $value;
                    $third_array[$key]['totalPrice'] = $value['total_price'];
                    if ($value['is_inclusive'] == 1 && !empty($value['qty'])) {
                        $third_array[$key]['unit_price'] = $value['unit_price'] - ($value['vat_price'] / $value['qty']);
                    }
                }
                $count++;
            }

            $data = [
                'invoice' => $invoices,
                'vender' => $vender,
                'item_array' => $item_array,
                'first_array' => $first_array,
                'second_array' => $second_array,
                'third_array' => $third_array,
                'trading_unit' => $trading_unit,
                'profile' => $profile,
            ];

            $pdf = Pdf::loadView('pdf.invoice', $data);
            $content = $pdf->download()->getOriginalContent();
            $filename = ($invoices['invoice_no'] ?: 'INV-' . $invoices->id) . '_' . time() . ".pdf";
            file_put_contents($folder . $filename, $content);

            return response()->json([
                'status' => true,
                'invoice' => asset('pdf/' . $filename),
                'message' => "Invoice Pdf Fetch Successfully",
            ]);
        } catch (Exception $e) {

            return response()->json([
                'status' => false,
                'error' => $e->getMessage(),
                'message' => "Error while getting Invoice",
            ]);
        }
    }

    public function fetchSinglePayment(Request $request)
    {
        try {
            $validator = \Validator::make($request->all(), [
                'payment_id' => ['required'],
            ]);
            if ($validator->fails()) {
                return response()->json([
                    'status' => false,
                    'message' => $validator->errors()->first(),
                ]);
            }

            $payment = BookingTransaction::with([
                'invoice',
                'invoice.booking',
                'invoice.booking.trading_name.trading_name',
                'invoice.booking.vender.profile',
            ])->whereHas('invoice.contact', function ($q) use ($request) {
                $q->where('hub_id', '=', $request->user()->id);
            })->find($request['payment_id']);

            if (!$payment) {
                return response()->json([
                    'status' => false,
                    'message' => 'Payment not found',
                ], 404);
            }

            return response()->json([
                'status' => true,
                'payment' => $payment,
                'message' => "Payment Fetch Successfully",
            ]);
        } catch (Exception $e) {
            return response()->json([
                'status' => false,
                'error' => $e->getMessage(),
                'message' => "Error while getting Payment",
            ]);
        }
    }

    public function fetchPaymentPdf(Request $request)
    {
        try {
            $validator = \Validator::make($request->all(), [
                'payment_id' => ['required'],
            ]);
            if ($validator->fails()) {
                return response()->json([
                    'status' => false,
                    'message' => $validator->errors()->first(),
                ]);
            }

            $transaction = BookingTransaction::with(['invoice', 'invoice.booking'])
                ->whereHas('invoice.contact', function ($q) use ($request) {
                    $q->where('hub_id', '=', $request->user()->id);
                })
                ->find($request['payment_id']);

            if (!$transaction) {
                return response()->json([
                    'status' => false,
                    'message' => 'Payment not found',
                ], 404);
            }

            $folder = public_path('pdf/');
            if (!file_exists($folder)) {
                mkdir($folder, 0777, true);
            }

            $trading_unit = ($transaction->invoice && $transaction->invoice->booking)
                ? TradingUnit::find($transaction->invoice->booking->trading_id)
                : null;
            $vender = User::with('profile')->find($transaction->vender_id);
            $profile = $vender ? $vender->profile : null;

            $item_array = [];
            $first_array = [];
            $second_array = [];
            $third_array = [];

            $book_invoice = Invoice::with([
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
                'job_logs',
            ])->find($transaction->invoice_id);

            $data = [
                'invoice' => $transaction,
                'book_invoice' => $book_invoice,
                'trading_unit' => $trading_unit,
                'profile' => $profile,
                'vender' => $vender,
                'item_array' => $item_array,
                'first_array' => $first_array,
                'second_array' => $second_array,
                'third_array' => $third_array,
            ];

            $pdf = Pdf::loadView('pdf.payment', $data);
            $content = $pdf->download()->getOriginalContent();
            $filename = ($transaction['pay_no'] ?: 'PAY-' . $transaction->id) . '_' . time() . ".pdf";
            file_put_contents($folder . $filename, $content);

            return response()->json([
                'status' => true,
                'payment_pdf' => asset('pdf/' . $filename),
                'invoice' => asset('pdf/' . $filename),
                'message' => "Payment Pdf Fetch Successfully",
            ]);
        } catch (Exception $e) {
            return response()->json([
                'status' => false,
                'error' => $e->getMessage(),
                'message' => "Error while getting Payment PDF",
            ]);
        }
    }

    public function payInvoice(Request $request)
    {
        try {

            $validator = \Validator::make($request->all(), [
                'invoice_id' =>  ['required'],
                'payment_date' =>  ['required', 'date'],
                'payment_type' =>  ['required'],
                'payment_method' =>  ['required'],
                'amount' =>  ['required', 'numeric'],

            ]);

            if ($validator->fails()) {

                $responseArr['message'] = $validator->errors()->first();
                $responseArr['token'] = '';
                return response()->json($responseArr);
            }

            $vender_id = $request->user()->id;

            $invoice = Invoice::find($request['invoice_id']);

            if (isset($invoice)) {

                if ($invoice['status'] == "PAID") {
                    return response()->json([
                        'status' => false,
                        'message' => "Invoice Already Paid",
                    ]);
                }
                BookingTransaction::create([
                    'vender_id' => $invoice->vender_id,
                    'contact_id' => $invoice->contact_id,
                    'invoice_id' => $request['invoice_id'],
                    'payment_date' => $request['payment_date'],
                    'payment_type' => $request['payment_type'],
                    'payment_method' => $request['payment_method'],
                    'amount' => $request['amount'],
                    'payment_ref' => $request['payment_ref'],
                    'payment_id' => $request['payment_id']??null,
                ]);

                $invoice->status = "PAID";
                $invoice->update();


                return response()->json([
                    'status' => true,
                    'message' => "Invoice Paid Successfully",
                ]);
            } else {
                return response()->json([
                    'status' => false,
                    'message' => "Error while Paying Invoice",
                ]);
            }
        } catch (Exception $e) {

            return response()->json([
                'status' => false,
                'error' => $e->getMessage(),
                'message' => "Error while Paying Invoice",
            ]);
        }
    }

    public function paymentIntent(Request $request)
    {
        $stripe = new \Stripe\StripeClient(
            env('STRIPE_SECRET')
        );
        $paymentIntent=    $stripe->paymentIntents->create([
            'amount' => 2000,
            'currency' => 'gbp',
            'payment_method_types' => ['card'],
        ]);
        echo json_encode(
            [
                'paymentIntent' => $paymentIntent->client_secret,
                // 'ephemeralKey' => $ephemeralKey->secret,

                'publishableKey' => env('STRIPE_KEY')
            ]
        );
        http_response_code(200);
        }

    /**
     * Create an in-app Stripe PaymentIntent (Direct Charge on vendor's connected account) for PaymentSheet.
     */
    public function createCardPaymentIntent(Request $request)
    {
        $prepared = $this->prepareCardCharge($request);
        if ($prepared instanceof \Illuminate\Http\JsonResponse) {
            return $prepared;
        }

        /** @var Invoice $invoice */
        $invoice = $prepared['invoice'];
        $connectAccount = $prepared['connect_account'];
        $grossMinor = $prepared['gross_minor'];
        $fee = $prepared['fee'];

        $stripe = app(\App\Services\Commercial\StripeConnect::class)->client();
        $intent = $stripe->paymentIntents->create([
            'amount' => $grossMinor,
            'currency' => 'gbp',
            'payment_method_types' => ['card'],
            'application_fee_amount' => $fee['application_fee_minor'],
            'description' => 'Invoice ' . ($invoice->invoice_no ?: '#' . $invoice->id),
            'metadata' => [
                'invoice_id' => (string) $invoice->id,
                'booking_id' => (string) ($invoice->booking_id ?? ''),
                'trade_unit_id' => (string) ($invoice->trading_id ?? ''),
                'business_id' => (string) $invoice->vender_id,
                'channel' => 'client_hub_in_app_card',
            ],
        ], ['stripe_account' => $connectAccount->stripe_account_id]);

        return response()->json([
            'status' => true,
            'client_secret' => $intent->client_secret,
            'payment_intent_id' => $intent->id,
            'publishable_key' => (string) config('commercial_billing.key'),
            'stripe_account_id' => $connectAccount->stripe_account_id,
            'amount_minor' => $grossMinor,
        ]);
    }

    /**
     * Confirm a completed in-app PaymentIntent and record the transaction, Hub booking fee, and settlement.
     */
    public function confirmCardPaymentIntent(Request $request)
    {
        $validator = \Validator::make($request->all(), [
            'invoice_id' => ['required', 'integer'],
            'payment_intent_id' => ['required', 'string'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => $validator->errors()->first(),
            ], 422);
        }

        $client = $request->user();
        $invoice = Invoice::with('booking.contact_detail')->find($request->invoice_id);
        if (!$invoice || !$this->clientOwnsInvoice($client, $invoice)) {
            return response()->json([
                'status' => false,
                'message' => 'Invoice not found.',
            ], 404);
        }

        $stripeAccountId = \App\Models\Commercial\BusinessStripeAccount::query()
            ->where('business_id', (int) $invoice->vender_id)
            ->where('charges_enabled', true)
            ->value('stripe_account_id');

        if (!$stripeAccountId) {
            return response()->json([
                'status' => false,
                'message' => 'This garage has not enabled online card payments.',
            ], 422);
        }

        $stripe = app(\App\Services\Commercial\StripeConnect::class)->client();
        $intent = $stripe->paymentIntents->retrieve(
            $request->input('payment_intent_id'),
            [],
            ['stripe_account' => $stripeAccountId]
        );

        if ($intent->status !== 'succeeded') {
            return response()->json([
                'status' => false,
                'message' => 'Card payment is not completed yet (status: ' . $intent->status . ').',
            ], 422);
        }

        $this->recordConnectPayment($stripe, $invoice, $intent, $stripeAccountId);

        return response()->json([
            'status' => true,
            'message' => 'Payment confirmed.',
        ]);
    }

    /**
     * Create a Stripe Connect Direct Charge Checkout link for a customer paying a vendor's invoice in Motonos Hub.
     */
    public function createCardPaymentLink(Request $request)
    {
        $prepared = $this->prepareCardCharge($request);
        if ($prepared instanceof \Illuminate\Http\JsonResponse) {
            return $prepared;
        }

        $client = $prepared['client'];
        /** @var Invoice $invoice */
        $invoice = $prepared['invoice'];
        $connectAccount = $prepared['connect_account'];
        $grossMinor = $prepared['gross_minor'];
        $fee = $prepared['fee'];

        $customerEmail = trim((string) ($client?->email ?: ($invoice->contact_email ?: $invoice->booking?->contact_detail?->email ?? '')));
        $stripe = app(\App\Services\Commercial\StripeConnect::class)->client();
        $session = $stripe->checkout->sessions->create([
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
                    'business_id' => (string) $invoice->vender_id,
                    'channel' => 'client_hub_card',
                ],
            ],
            'customer_email' => $customerEmail !== '' ? $customerEmail : null,
            'success_url' => route('vender.invoice.payment-link.complete') . '?session_id={CHECKOUT_SESSION_ID}&account_id=' . urlencode($connectAccount->stripe_account_id),
            'cancel_url' => route('vender.invoice.payment-link.cancel'),
        ], ['stripe_account' => $connectAccount->stripe_account_id]);

        return response()->json([
            'status' => true,
            'url' => $session->url,
            'session_id' => $session->id,
            'amount_minor' => $grossMinor,
        ]);
    }

    /**
     * Verify a completed Stripe Checkout session from Motonos Hub and record the payment + settlement.
     */
    public function verifyCardPaymentLink(Request $request)
    {
        $validator = \Validator::make($request->all(), [
            'invoice_id' => ['required', 'integer'],
            'session_id' => ['required', 'string'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => $validator->errors()->first(),
            ], 422);
        }

        $client = $request->user();
        $invoice = Invoice::with('booking.contact_detail')->find($request->invoice_id);
        if (!$invoice || !$this->clientOwnsInvoice($client, $invoice)) {
            return response()->json([
                'status' => false,
                'message' => 'Invoice not found.',
            ], 404);
        }

        $stripeAccountId = \App\Models\Commercial\BusinessStripeAccount::query()
            ->where('business_id', (int) $invoice->vender_id)
            ->where('charges_enabled', true)
            ->value('stripe_account_id');

        if (!$stripeAccountId) {
            return response()->json([
                'status' => false,
                'message' => 'This garage has not enabled online card payments.',
            ], 422);
        }

        $stripe = app(\App\Services\Commercial\StripeConnect::class)->client();
        $session = $stripe->checkout->sessions->retrieve(
            $request->input('session_id'),
            ['expand' => ['payment_intent']],
            ['stripe_account' => $stripeAccountId]
        );

        if ($session->payment_status !== 'paid' || !$session->payment_intent) {
            return response()->json([
                'status' => false,
                'message' => 'Payment is still pending.',
            ]);
        }

        $this->recordConnectPayment($stripe, $invoice, $session->payment_intent, $stripeAccountId);

        return response()->json([
            'status' => true,
            'message' => 'Payment confirmed.',
        ]);
    }

    private function prepareCardCharge(Request $request)
    {
        $validator = \Validator::make($request->all(), [
            'invoice_id' => ['required', 'integer'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => $validator->errors()->first(),
            ], 422);
        }

        $client = $request->user();
        $invoice = Invoice::with(['payments', 'booking.contact_detail'])
            ->find($request->invoice_id);

        if (!$invoice || !$this->clientOwnsInvoice($client, $invoice)) {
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
                'message' => 'This invoice has already been paid.',
            ], 422);
        }

        $connectAccount = \App\Models\Commercial\BusinessStripeAccount::query()
            ->where('business_id', (int) $invoice->vender_id)
            ->where('charges_enabled', true)
            ->whereNotNull('stripe_account_id')
            ->first();

        if (!$connectAccount) {
            return response()->json([
                'status' => false,
                'message' => 'This garage has not enabled online card payments.',
            ], 422);
        }

        $grossMinor = (int) round($remaining * 100);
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
            'client' => $client,
            'invoice' => $invoice,
            'connect_account' => $connectAccount,
            'gross_minor' => $grossMinor,
            'fee' => $fee,
        ];
    }

    private function recordConnectPayment(\Stripe\StripeClient $stripe, Invoice $invoice, object $intent, string $stripeAccountId): void
    {
        $amountMinor = (int) ($intent->amount_received ?: ($intent->amount ?? 0));
        $bookingId = (int) ($intent->metadata->booking_id ?? $invoice->booking_id ?? 0);
        $chargeId = is_object($intent->latest_charge ?? null)
            ? (string) $intent->latest_charge->id
            : (string) ($intent->latest_charge ?? $intent->id);

        \Illuminate\Support\Facades\DB::transaction(function () use ($invoice, $intent, $amountMinor, $bookingId, $chargeId) {
            $locked = Invoice::with('payments')->lockForUpdate()->find($invoice->id);
            if (!$locked) {
                return;
            }

            if (!BookingTransaction::where('payment_ref', $intent->id)->exists()) {
                $latestPay = BookingTransaction::orderBy('id', 'DESC')->first();
                BookingTransaction::create([
                    'vender_id' => $locked->vender_id,
                    'pay_no' => 'PAY-SVP' . str_pad($locked->vender_id, 5, '0', STR_PAD_LEFT)
                        . '-' . str_pad($latestPay ? $latestPay->id + 1 : 1, 5, '0', STR_PAD_LEFT),
                    'invoice_id' => $locked->id,
                    'payment_date' => \Carbon\Carbon::now(),
                    'payment_type' => 'Invoice Received',
                    'payment_method' => 'Electronic',
                    'amount' => round($amountMinor / 100, 2),
                    'payment_ref' => $intent->id,
                ]);
            }

            $newPaid = (float) BookingTransaction::where('invoice_id', $locked->id)->sum('amount');
            $locked->status = ($locked->total - $newPaid) <= 0 ? 'PAID' : 'DUE';
            $locked->save();

            if ($bookingId > 0) {
                $hubFees = app(\App\Services\Commercial\HubBookingFeeService::class);
                $hubFees->reserve($bookingId, 'stripe_connect', $intent->id);
                $hubFees->confirmElectronicCollection($bookingId, $intent->id, $chargeId);
            }
        });

        app(\App\Services\Commercial\ConnectSettlementService::class)->project($stripe, (object) [
            'type' => 'payment_intent.succeeded',
            'account' => $stripeAccountId,
            'data' => (object) ['object' => (object) ['id' => $intent->id]],
        ]);
    }

    private function clientOwnsInvoice($client, Invoice $invoice): bool
    {
        if (!$client) {
            return false;
        }

        if ((int) ($invoice->booking?->contact_detail?->hub_id ?? 0) === (int) $client->id) {
            return true;
        }

        if ($invoice->contact_id) {
            return \Modules\Vender\Entities\ContactDetail::query()
                ->where('id', (int) $invoice->contact_id)
                ->where('hub_id', (int) $client->id)
                ->exists();
        }

        return false;
    }

}
