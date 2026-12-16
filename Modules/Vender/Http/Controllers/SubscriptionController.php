<?php

namespace Modules\Vender\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Http;
use Modules\Vender\Entities\VenderInvoice;
use Illuminate\Contracts\Support\Renderable;
use Modules\Vender\Entities\PackageSubscription;
use App\Models\Commercial\BusinessSubscription;

class SubscriptionController extends Controller
{
    /**
     * Display a listing of the resource.
     * @return Renderable
     */
    public function index()
    {

        $user = auth()->user();
        $subscriptions = PackageSubscription::with('plan')->where('vender_id', $user->id)->get();
        $commercialSubscriptions = collect();
        $requestedPlan = null;
        $cardVerified = false;
        $canManageCommercialBilling = (int) $user->vender_id === 0 && $user->application_status === 'ACCEPTED';
        if ((int) $user->vender_id === 0) {
            $commercialSubscriptions = BusinessSubscription::with('plan.products')
                ->where('business_id', $user->id)->where('product_area', 'motonos')->latest('id')->get();
            $requestedPlan = $user->profile?->requestedCommercialPlan;
            $cardVerified = (bool) $user->profile?->commercial_card_verified_at;
            $requestedPlan?->load('products');
        }
        return view('vender::subscription.index', compact(
            'subscriptions', 'commercialSubscriptions', 'requestedPlan', 'canManageCommercialBilling', 'cardVerified'
        ));
    }

    public function invoice()
    {
        $user = auth()->user();
        $commercialInvoices = collect();
        if ((int) $user->vender_id === 0) {
            $commercialInvoices = $this->commercialInvoicesFor($user->id)
                ->join('commercial_subscription_plans as plan', 'plan.id', '=', 'subscription.plan_id')
                ->select('invoice.*', 'plan.name as plan_name')->latest('invoice.period_start')->get();
        }
        $subscriptions=VenderInvoice::with('inv_plan')->where('vender_id',auth()->user()->id)->get();







        return view('vender::subscription.invoice',get_defined_vars());
    }

    public function commercialInvoiceDetail(int $id, \App\Services\Commercial\StripeBilling $billing)
    {
        $user = auth()->user();
        abort_unless((int) $user->vender_id === 0, 404);

        $invoice = $this->commercialInvoicesFor($user->id)->where('invoice.id', $id)->first();
        abort_if(!$invoice, 404);

        $scheduledCollection = \Illuminate\Support\Facades\Schema::hasTable('commercial_scheduled_collections')
            ? \Illuminate\Support\Facades\DB::table('commercial_scheduled_collections')
                ->where('business_subscription_id', $invoice->business_subscription_id)
                ->where('stripe_invoice_id', $invoice->stripe_invoice_id)
                ->first(['collect_at', 'status'])
            : null;

        $stripeInvoice = null;
        $items = null;
        try {
            $stripe = $billing->client();
            $stripeInvoice = $stripe->invoices->retrieve($invoice->stripe_invoice_id, [
                'expand' => ['total_tax_amounts.tax_rate', 'default_payment_method'],
            ]);
            $lines = $stripe->invoices->allLines($invoice->stripe_invoice_id, ['limit' => 100]);
            $items = iterator_to_array($lines->autoPagingIterator(), false);
        } catch (\Stripe\Exception\ApiErrorException $exception) {
            report($exception);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            if ($exception->getStatusCode() !== 503) {
                throw $exception;
            }
        }

        $priceIds = collect($items)->map(fn ($item) => $item->price?->id)->filter()->unique()->values();
        $planIds = \App\Models\Commercial\PlanPrice::query()
            ->whereIn('stripe_price_id', $priceIds)->distinct()->pluck('plan_id');
        $invoicePlan = $planIds->count() === 1
            ? \App\Models\Commercial\SubscriptionPlan::with('products')->find($planIds->first())
            : null;

        $forPdf = request()->routeIs('vender.commercial.invoice.pdf');
        $data = compact('invoice', 'stripeInvoice', 'items', 'invoicePlan', 'forPdf', 'scheduledCollection');
        if ($forPdf) {
            if (!$stripeInvoice || $items === null) {
                abort_unless($invoice->invoice_pdf, 503, 'Invoice PDF is temporarily unavailable.');

                return redirect()->away($invoice->invoice_pdf);
            }

            $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('vender::subscription.commercial-invoice', $data)->setPaper('a4');
            $pdf->render();
            $canvas = $pdf->getDomPDF()->getCanvas();
            $font = $pdf->getDomPDF()->getFontMetrics()->getFont('Helvetica');
            $canvas->page_text(265, 816, 'Page {PAGE_NUM} of {PAGE_COUNT}', $font, 9, [0, 0, 0]);
            $reference = preg_replace('/[^A-Za-z0-9_-]/', '-', $invoice->number ?: (string) $invoice->id);

            return $pdf->download('Motonos-Invoice-' . $reference . '.pdf');
        }

        return view('vender::subscription.commercial-invoice', $data);
    }

    private function commercialInvoicesFor(int $userId): \Illuminate\Database\Query\Builder
    {
        return \Illuminate\Support\Facades\DB::table('commercial_subscription_invoices as invoice')
            ->join('business_subscriptions as subscription', 'subscription.id', '=', 'invoice.business_subscription_id')
            ->where('subscription.business_id', $userId)
            ->where('subscription.product_area', 'motonos')
            ->select('invoice.*');
    }

    public function invoiceDetail($id)
    {





        $invoice=VenderInvoice::find($id);

        if($invoice['status']=="paid"){



        $str=$invoice['pdf'];
        $pdf= explode("/",$str);

        $str="https://invoicedata.stripe.com/invoice_receipt_file_url/acct_1MM85pBv6oafSIoJ/".$pdf[5];

        $response = Http::get($str);

        $pdf=json_decode($response)->file_url??$invoice['pdf'];
        }else{
            $pdf=$invoice['pdf'];
        }


        // return $invoice;



        return view('vender::subscription.invoice_detail',get_defined_vars());
    }
    public function subscriptionDetail($id)
    {
        $invoice=PackageSubscription::find($id);






        return view('vender::subscription.subscription_detail',get_defined_vars());
    }


    public function invoicePay($id)

    {

        $stripe = new \Stripe\StripeClient(env('STRIPE_SECRET'));
        $invoice=VenderInvoice::find($id);
        $payment_method= $stripe->paymentMethods->all([
            'type' => 'bacs_debit',
            'limit' => 1,
            'customer' =>auth()->user()->profile['customer_id'],
        ]);

        $stripe->invoices->pay($invoice['invoice_id'],
        ['payment_method' => $payment_method['data'][0]]);





        VenderInvoice::find($id)->update([

            'amount_paid' => $invoice['amount_due'],
            'status' =>'paid',
        ]);



        return redirect()->route('vender.invoice.index')->with('message', 'Invoice Pay Successfully');
    }


    /**
     * Show the form for creating a new resource.
     * @return Renderable
     */
    public function create()
    {
        return view('vender::create');
    }

    /**
     * Store a newly created resource in storage.
     * @param Request $request
     * @return Renderable
     */
    public function store(Request $request)
    {
        //
    }

    /**
     * Show the specified resource.
     * @param int $id
     * @return Renderable
     */
    public function show($id)
    {
        return view('vender::show');
    }

    /**
     * Show the form for editing the specified resource.
     * @param int $id
     * @return Renderable
     */
    public function edit($id)
    {
        return view('vender::edit');
    }

    /**
     * Update the specified resource in storage.
     * @param Request $request
     * @param int $id
     * @return Renderable
     */
    public function update(Request $request, $id)
    {
        //
    }

    /**
     * Remove the specified resource from storage.
     * @param int $id
     * @return Renderable
     */
    public function destroy($id)
    {
        //
    }
}
