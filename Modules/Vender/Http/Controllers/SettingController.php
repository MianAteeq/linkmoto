<?php

namespace Modules\Vender\Http\Controllers;

use File;
use Carbon\Carbon;
use App\Models\User;
use App\Models\Commercial\SubscriptionPlan;
use Stripe\StripeClient;
use Illuminate\Http\Request;
use Laravel\Cashier\Cashier;
use Illuminate\Validation\Rule;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Auth;
use Modules\Admin\Entities\Packages;
use Modules\Admin\Entities\Services;
use Illuminate\Support\Facades\Session;
use Modules\Admin\Entities\WarrantyJob;
use Modules\Vender\Entities\TradingName;
use Modules\Vender\Entities\Transaction;
use Illuminate\Support\Facades\Validator;
use Modules\Admin\Entities\PaymentMethod;
use Modules\Vender\Entities\VenderAddress;
use Modules\Vender\Entities\VenderInvoice;
use Modules\Vender\Entities\VenderService;
use Modules\Vender\Entities\VendorProfile;
use Illuminate\Contracts\Support\Renderable;
use Modules\Admin\Entities\VehicleSpecialist;
use Modules\Vender\Entities\VenderWarrantyJob;
use Modules\Admin\Entities\AccreditationScheme;
use Modules\Vender\Entities\PackageSubscription;
use Modules\Vender\Entities\VenderPaymentMethod;
use Intervention\Image\ImageManagerStatic as Image;
use Modules\Vender\Entities\VenderVehicleSpecialist;
use Modules\Vender\Entities\VenderAccreditationScheme;


use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Stripe\Exception\ApiConnectionException;
use Stripe\Exception\ApiErrorException;

class SettingController extends Controller
{

    public function __construct()
    {
        $this->middleware('is_vender');
    }



    public function vendorProfile()
    {

        $user = User::find(auth()->user()->id);

        $types = Services::where('parent_id', 0)->get();

        if ($user['profile'] == null) {
            $user->profile = User::find($user['vender_id'])['profile'];
        }

        if ((int) $user->vender_id === 0 && $user->profile?->requested_commercial_plan_id
            && !$user->profile->commercial_card_verified_at && (float) $user->profile->step >= 9
            && !in_array($user->application_status, ['ACCEPTED', 'IN_REVIEW', 'DECLINE'], true)
            && (int) $user->profile->edit_step === 0) {
            return redirect()->route('vender.commercial.card.show');
        }

        // return $user['profile']['step'];

        if ($user['profile']['step'] == 0) {

            return view('frontend::register-portal.dashboard', get_defined_vars());
        }
        if ($user['profile']['step'] == 1 || $user['profile']['edit_step'] == 1) {

            return view('frontend::register-portal.business-info', get_defined_vars());
        }
        if ($user['profile']['step'] == 2 || $user['profile']['edit_step'] == 2) {

            return view('frontend::register-portal.trading_name', get_defined_vars());
            // return view('frontend::register-portal.vat',get_defined_vars());

        }
        if ($user['profile']['step'] == 3 || $user['profile']['edit_step'] == 3) {

            $now = now();
            $commercialPlans = SubscriptionPlan::query()->where('active', true)->where('public', true)
                ->with([
                    'products' => fn ($query) => $query->where('commercial_products.active', true)
                        ->with(['features' => fn ($features) => $features->where('commercial_features.active', true)]),
                    'prices' => fn ($query) => $query->where('status', 'active')->where('phase', 'beta')
                        ->where('effective_from', '<=', $now)
                        ->where(fn ($dates) => $dates->whereNull('effective_until')->orWhere('effective_until', '>', $now))
                        ->orderByDesc('effective_from'),
                ])->orderBy('display_order')->orderBy('id')->get();

            // Founding 50 context so businesses can see the programme status while choosing a plan.
            $founding50 = null;
            if (\Illuminate\Support\Facades\Schema::hasTable('discount_programmes')) {
                $founding50Programme = DB::table('discount_programmes')
                    ->where('code', \App\Services\Commercial\Founding50EligibilityService::CODE)->first();
                if ($founding50Programme) {
                    $founding50 = [
                        'programme' => $founding50Programme,
                        'policy' => DB::table('discount_programme_versions')
                            ->where('programme_id', $founding50Programme->id)->latest('version')->first(),
                        'membership' => DB::table('business_discounts')
                            ->where('programme_id', $founding50Programme->id)->where('business_id', $user['id'])->first(),
                    ];
                }
            }

            // Authoritative standard (post-beta) prices so cards can label beta vs standard pricing and
            // quote the Founding 50 discount strictly from the standard recurring base price.
            $standardPrices = collect();
            if ($founding50) {
                $standardPrices = \App\Models\Commercial\PlanPrice::query()
                    ->where('status', 'active')->where('phase', 'standard')
                    ->whereIn('price_type', ['base', 'additional_trade_unit'])
                    ->whereIn('plan_id', $commercialPlans->pluck('id'))
                    ->where('effective_from', '<=', $now)
                    ->where(fn ($dates) => $dates->whereNull('effective_until')->orWhere('effective_until', '>', $now))
                    ->orderByDesc('effective_from')->get()
                    ->groupBy('plan_id')->map(fn ($rows) => $rows->keyBy('price_type'));
            }
            return view('frontend::register-portal.subscription', get_defined_vars());
            // return view('frontend::register-portal.trading_name', get_defined_vars());
        }
        if ($user['profile']['step'] == 4 || $user['profile']['edit_step'] == 4) {

            return view('frontend::register-portal.main-account', get_defined_vars());
            // return view('frontend::register-portal.business-activities', get_defined_vars());
        }
        if ($user['profile']['step'] == 5 || $user['profile']['edit_step'] == 5) {

            return view('frontend::register-portal.trading-unit', get_defined_vars());
        }
        if ($user['profile']['step'] == 6 ||  $user['profile']['edit_step'] == 6) {

            return view('frontend::register-portal.main-account', get_defined_vars());
        }
        if ($user['profile']['step'] == 7 ||  $user['profile']['edit_step'] == 7) {

            $packages = Packages::where('status', 0)->get();
            return view('frontend::register-portal.vat', get_defined_vars());
            // return view('frontend::register-portal.subscription', get_defined_vars());
        }
        if ($user['profile']['step'] == 8) {

            $packages = Packages::where('status', 0)->get();
            $package = Packages::find($user['profile']['package_id']);
            $stripe = new \Stripe\StripeClient(env('STRIPE_SECRET'));
            if (isset($user['profile']['customer_id'])) {
                $payment_method = $stripe->paymentMethods->all([
                    'type' => 'bacs_debit',
                    'limit' => 1,
                    'customer' => $user['profile']['customer_id'],
                ]);
            } else {
                $payment_method = [];
            }

            return view('frontend::register-portal.bank', get_defined_vars());
        }
        if ($user['profile']['step'] == 9 ||  $user['profile']['edit_step'] == 9) {

            $packages = Packages::where('status', 0)->get();

            return view('frontend::register-portal.term', get_defined_vars());
            // return view('frontend::register-portal.bank_info', get_defined_vars());
        }
        if ($user['profile']['step'] == 9.1 ||  $user['profile']['edit_step'] == 9.1) {

            $packages = Packages::where('status', 0)->get();

            return view('frontend::register-portal.term_beta', get_defined_vars());
            // return view('frontend::register-portal.bank_info', get_defined_vars());
        }
        if ($user['profile']['step'] == 9.2 ||  $user['profile']['edit_step'] == 9.2) {

            $packages = Packages::where('status', 0)->get();
            $billingTerms = $user->profile?->requested_commercial_plan_id
                ? app(\App\Services\Commercial\StripeBilling::class)->agreementTerms($user) : null;

            // Founding 50 context so the agreement states the amount the Business will actually be charged.
            // The accepted terms record keeps the undiscounted list price as its authorization ceiling.
            $founding50 = null;
            if ($billingTerms && \Illuminate\Support\Facades\Schema::hasTable('discount_programmes')) {
                $founding50Programme = DB::table('discount_programmes')
                    ->where('code', \App\Services\Commercial\Founding50EligibilityService::CODE)->first();
                if ($founding50Programme) {
                    $founding50RateBps = app(\App\Services\Commercial\Founding50EligibilityService::class)
                        ->rateBps((int) $user->id, (int) $billingTerms['plan_id']);
                    $founding50 = [
                        'programme' => $founding50Programme,
                        'rate_bps' => $founding50RateBps,
                        'quoted' => $founding50RateBps > 0,
                    ];
                }
            }

            return view('frontend::register-portal.sub_term', get_defined_vars());
            // return view('frontend::register-portal.bank_info', get_defined_vars());
        }

        if ($user['profile']['step'] == 10) {

            $packages = Packages::where('status', 0)->get();
            return view('frontend::register-portal.term', get_defined_vars());
        }
        if ($user['profile']['step'] == 11) {

            $packages = Packages::where('status', 0)->get();
            return view('frontend::register-portal.review', get_defined_vars());
        }
    }


    public function vendorProfileVAT(Request $request)
    {

        $user = auth()->user();
        if ($request['is_save_later'] == 0) {

            $step = $user['profile']['edit_step'] == 7 ? $user['profile']['step'] : 3;
        } else {
            $step = 7;
        }
        vendorProfile::where('vender_id', $user['id'])->update([
            'step' => $step,
            'is_vat' => 1,
            'vat_register' => $request['vat_register'],
            'uk_vat_no' => $request['uk_vat_no'],
            'edit_step' => 0
        ]);

        if ($request['is_save_later'] == 1) {
            auth()->guard('web')->logout();

            return redirect('login')->with('message', ' Information Save for later');
        }


        return redirect()->back()->with('message', 'VAT info Saved Successfully ');
    }
    public function paymentIntent(Request $request)
    {

        $user = auth()->user();
        $stripe = new StripeClient(env('STRIPE_SECRET'));

        $package = Packages::find($user['profile']['package_id']);


        $payment = $stripe->subscriptions->create([
            'customer' => $user['profile']['customer_id'],
            'items' => [['price' => $package['stripe_price_id']]],
            'payment_behavior' => 'default_incomplete',
            'payment_settings' => [
                'save_default_payment_method' => 'on_subscription',
                'payment_method_types' => ['bacs_debit'], // include here
            ],
            'expand' => ['latest_invoice.payment_intent', 'pending_setup_intent'],
        ]);






        return response()->json([
            'subscriptionId' => $payment->id,
            'clientSecret' => $payment->latest_invoice->payment_intent->client_secret,
        ], 200);
    }

    public function termCondition(Request $request)
    {


        if ($request['payment_intent']) {


            $stripe = new \Stripe\StripeClient(env('STRIPE_SECRET'));


            $charge = $stripe->paymentIntents->retrieve($request['payment_intent'], []);



            $invoice = $stripe->invoices->retrieve($charge->invoice, []);
            $subscription_id = $invoice->subscription;

            $latest_invoice = $subscription = $stripe->subscriptions->retrieve($subscription_id, [])->latest_invoice;


            $invoice = $stripe->invoices->retrieve($latest_invoice, []);



            $user = auth()->user();

            if ($request['is_save_later'] == 1) {
                auth()->guard('web')->logout();

                return redirect('login')->with('message', ' Information Save for later');
            }

            if ($request['payment_intent_client_secret']) {
                $sub = PackageSubscription::create([
                    'vender_id' => $user['id'],
                    'payment_intent_client_secret' => $request['payment_intent_client_secret'],
                    'payment_intent' => $request['payment_intent'],
                    'subscription_id' => $subscription_id,
                    'plan_id' => $user['profile']['package_id'],
                    'start_at' => Carbon::now(),
                    'end_at' => Carbon::now()->addDays(30)
                ]);
                VenderInvoice::create([
                    'vender_id' => $user['id'],
                    'subscription_id' => $sub['id'],
                    'invoice_id' => $invoice['id'],
                    'number' => $invoice['number'],
                    'amount_due' => $invoice['amount_due'],
                    'amount_paid' => $invoice['amount_paid'],
                    'customer' => $invoice['customer'],
                    'status' => $invoice['status'],
                    'pdf' => $invoice['invoice_pdf'],
                    'plan' => $user['profile']['package_id'],
                ]);
                vendorProfile::where('vender_id', $user['id'])->update([
                    'step' => 9,
                    'is_direct_debit' => 1


                ]);
            } else {

                vendorProfile::where('vender_id', $user['id'])->update([
                    'step' => 9,
                    'is_direct_debit' => 1


                ]);
            }


            return redirect()->route('vender.profiles')->with('message', 'Payment Done Successfully');
        } else {
            $user = auth()->user();

            if ($request['is_save_later'] == 1) {
                auth()->guard('web')->logout();

                return redirect('login')->with('message', ' Information Save for later');
            }
            vendorProfile::where('vender_id', $user['id'])->update([
                'step' => 9,
                'is_direct_debit' => 1

            ]);


            return redirect()->route('vender.profiles')->with('message', 'Payment Done Successfully');
        }
    }
    public function saveBankForTurbo(Request $request)
    {

        return $request;
        $user = auth()->user();
        $sub = PackageSubscription::create([
            'vender_id' => $user['id'],
            'payment_intent_client_secret' => 'N/A',
            'payment_intent' => 'N/A',
            'subscription_id' => 'N/A',
            'plan_id' => $user['profile']['package_id'],
            'start_at' => Carbon::now(),
            'end_at' => Carbon::now()->addDays(30),
            'session_id' => $request['session_id']
        ]);

        vendorProfile::where('vender_id', $user['id'])->update([
            'step' => 9,
            'is_direct_debit' => 1


        ]);

        $stripe = new \Stripe\StripeClient(env('STRIPE_SECRET'));
        $charge = $stripe->paymentIntents->retrieve('pi_3P8fkEBv6oafSIoJ1hJspPVA', []);



        $invoice = $stripe->invoices->retrieve($charge->invoice, []);
        $subscription_id = $invoice->subscription;

        $latest_invoice = $subscription = $stripe->subscriptions->retrieve($subscription_id, [])->latest_invoice;


        $invoice = $stripe->invoices->retrieve($latest_invoice, []);



        $user = auth()->user();

        if ($request['is_save_later'] == 1) {
            auth()->guard('web')->logout();

            return redirect('login')->with('message', ' Information Save for later');
        }

        if ($request['payment_intent_client_secret']) {
            $sub = PackageSubscription::create([
                'vender_id' => $user['id'],
                'payment_intent_client_secret' => $request['payment_intent_client_secret'],
                'payment_intent' => $request['payment_intent'],
                'subscription_id' => $subscription_id,
                'plan_id' => $user['profile']['package_id'],
                'start_at' => Carbon::now(),
                'end_at' => Carbon::now()->addDays(30)
            ]);
            VenderInvoice::create([
                'vender_id' => $user['id'],
                'subscription_id' => $sub['id'],
                'invoice_id' => $invoice['id'],
                'number' => $invoice['number'],
                'amount_due' => $invoice['amount_due'],
                'amount_paid' => $invoice['amount_paid'],
                'customer' => $invoice['customer'],
                'status' => $invoice['status'],
                'pdf' => $invoice['invoice_pdf'],
                'plan' => $user['profile']['package_id'],
            ]);
            vendorProfile::where('vender_id', $user['id'])->update([
                'step' => 9,
                'is_direct_debit' => 1


            ]);


            return redirect()->route('vender.profiles')->with('message', 'Payment Done Successfully');
        } else {
            vendorProfile::where('vender_id', $user['id'])->update([
                'step' => 9,
                'is_direct_debit' => 1

            ]);


            return redirect()->route('vender.profiles')->with('message', 'Payment Done Successfully');
        }
    }
    public function termConditionUpdate(Request $request)
    {
        $profile = $request->user()->profile;
        abort_if($profile?->requested_commercial_plan_id && !$profile->commercial_card_verified_at,
            403, 'Verify your card before completing the agreements.');
        // return $request;
        if ($request['requestType'] == 'term') {
            $user = auth()->user();
            if ($request['is_save_later'] == 0) {

                $step = 9.2;
            } else {
                $step = 9.1;
            }
            vendorProfile::where('vender_id', $user['id'])->update([
                'step' => $step,
                'is_term' => $request['is_term'] ?? 0,
                'edit_step' => 0


            ]);

            if ($request['is_save_later'] == 1) {
                auth()->guard('web')->logout();

                return redirect('login')->with('message', ' Information Save for later');
            }
        } else if ($request['requestType'] == 'sub_term') {
            $user = auth()->user();
            if ($profile?->requested_commercial_plan_id) {
                abort_unless((int) $user->vender_id === 0 && ((float) $profile->step === 9.2 || (float) $profile->edit_step === 9.2), 403);
                $request->validate(['is_sub' => 'accepted', 'billing_terms_hash' => 'required|string']);
                $terms = app(\App\Services\Commercial\StripeBilling::class)->agreementTerms($user);
                if (empty($terms['terms_document_hash'])) {
                    return back()->with('error', 'Subscription terms are unavailable. Contact Motonos before continuing.');
                }
                if (!$terms || !hash_equals(hash('sha256', json_encode($terms)), $request->input('billing_terms_hash'))) {
                    return back()->with('error', 'The plan terms changed. Review the current price before accepting.');
                }
                \Illuminate\Support\Facades\DB::table('commercial_billing_agreements')->insert([
                    'business_id' => $user->id, 'terms' => json_encode($terms), 'accepted_at' => now(),
                ]);
            }
            if ($request['is_save_later'] == 0) {

                $step = 11;
            } else {
                $step = 9.2;
            }
            vendorProfile::where('vender_id', $user['id'])->update([
                'step' => $step,
                'is_sub' => $request['is_sub'] ?? 0,
                'edit_step' => 0


            ]);

            if ($request['is_save_later'] == 1) {
                auth()->guard('web')->logout();

                return redirect('login')->with('message', ' Information Save for later');
            }
        } else {
            $user = auth()->user();
            if ($request['is_save_later'] == 0) {

                $step = 9.1;
            } else {
                $step = 9;
            }
            vendorProfile::where('vender_id', $user['id'])->update([
                'step' => $step,
                'is_privacy_policy' => $request['is_privacy_policy'] ?? 0,
                'edit_step' => 0


            ]);

            if ($request['is_save_later'] == 1) {
                auth()->guard('web')->logout();

                return redirect('login')->with('message', ' Information Save for later');
            }
        }

        return redirect()->route('vender.profiles')->with('message', 'Term and Condition Agree Successfully');
    }


    public function vendorProfileStart(Request $request)
    {

        $user = auth()->user();
        vendorProfile::where('vender_id', $user['id'])->update([
            'step' => $request['is_save_later'] == 0 ? 1 : 0,
            'is_overview' => 1
        ]);

        if ($request['is_save_later'] == 1) {
            auth()->guard('web')->logout();

            return redirect('login')->with('message', ' Information Save for later');
        }


        return redirect()->back()->with('message', 'Business Registration Start  Successfully ');
    }
    public function vendorProfileBack($id)
    {
        // return $id;
        if ($id == 10) {
            $id = 9.2;
        } elseif ($id == 9.2) {
            $id = 9.1;
        } elseif ($id == 9.1) {
            $id = 9;
        } elseif ($id == 11) {
            $id = 9.2;
        } elseif ($id == 9) {
            $id = 3;
        } else {
            $id = $id - 1;
        }

        // return $id;

        $user = auth()->user();
        vendorProfile::where('vender_id', $user['id'])->update([
            'step' => $id,

        ]);


        return redirect()->back();
    }
    public function vendorProfileStep($id)
    {

        // return $id;
        $user = auth()->user();
        vendorProfile::where('vender_id', $user['id'])->update([
            'edit_step' => $id,

        ]);

        return redirect()->route('vender.profiles');
    }
    public function submitApplication()
    {

        $user = auth()->user();
        abort_if($user->profile?->requested_commercial_plan_id
            && ((int) $user->vender_id !== 0 || in_array($user->application_status, ['ACCEPTED', 'IN_REVIEW'], true)),
            409, 'This application has already been submitted.');
        abort_if($user->profile?->requested_commercial_plan_id &&
            (!$user->profile->commercial_card_verified_at || (float) $user->profile->step !== 11.0
                || !$user->profile->is_term || !$user->profile->is_sub || !$user->profile->is_privacy_policy),
            403, 'Verify your card and complete the agreements before submitting.');
        if ($user->profile?->requested_commercial_plan_id
            && !app(\App\Services\Commercial\StripeBilling::class)->hasAcceptedTerms($user)) {
            $user->profile->forceFill(['step' => 9.2, 'is_sub' => 0])->save();
            return redirect()->route('vender.profiles')->with('error', 'Review and accept the current billing terms before submitting.');
        }
        User::find($user['id'])->update([
            'application_status' => 'IN_REVIEW'
        ]);
        vendorProfile::where('vender_id', $user['id'])->update([
            'step' => 11,
            'business_status' => $user['profile']['business_status'] == 3 ? 0 : $user['profile']['business_status'],
            'trading_name_status' => $user['profile']['trading_name_status'] == 3 ? 0 : $user['profile']['trading_name_status'],
            'vat_status' => $user['profile']['vat_status'] == 3 ? 0 : $user['profile']['vat_status'],
            'business_activities_status' => $user['profile']['business_activities_status'] == 3 ? 0 : $user['profile']['business_activities_status'],
            'main_account_status' => $user['profile']['main_account_status'] == 3 ? 0 : $user['profile']['main_account_status'],
            'subscription_status' => $user['profile']['subscription_status'] == 3 ? 0 : $user['profile']['subscription_status'],
            'trade_unit_status' => $user['profile']['trade_unit_status'] == 3 ? 0 : $user['profile']['trade_unit_status'],
            'bank_status' => $user['profile']['bank_status'] == 3 ? 0 : $user['profile']['bank_status'],
            'is_finish' => 1,
        ]);

        Mail::send('email.profile_submit', [
            'user' => $user,
            'vendor' => $user->profile
        ], function ($message) use ($user) {
            $message->to($user->email)
                ->subject('Your Motonos application is under review');
        });


        return redirect()->back()->with('message', 'Profile has been Submit for Review');
    }

    public function vendorProfileBusinessInfo(Request $request)
    {

 $user = auth()->user();
$request->validate([
    'organization_status' => 'required',

    'registration_no' => [
        Rule::requiredIf(in_array($request->organization_status, [
            'Limited Company (Ltd)',
            'Limited Liability Partnership (LLP)',
        ])),

        Rule::unique('vendor_profiles', 'registration_no')
            ->ignore($user->id, 'vender_id')
            ->when(
                in_array($request->organization_status, [
                    'Limited Company (Ltd)',
                    'Limited Liability Partnership (LLP)',
                ]),
                fn ($query) => $query
            ),
    ],
]);

       
        $filePath = $user['profile']['document_proof'];
        $fileName = $user['profile']['document_proof_name'];;
        if ($request->hasFile('document_proof')) {
            $file = $request->file('document_proof');
            $fileName = $file->getClientOriginalName();
            $fileNames = time() . '_' . $file->getClientOriginalName();
            $filePath = $request->file('document_proof')->move('uploads', $fileNames);

            // return 1;
        }

        if ($request['is_save_later'] == 0) {

            $step = $user['profile']['edit_step'] == 1 ? $user['profile']['step'] : 2;
        } else {
            $step = $user['profile']['edit_step'] == 1 ? $user['profile']['step'] : 1;
        }

        // return $step;

        vendorProfile::where('vender_id', $user['id'])->update([
            'step' => $step,
            'organization_status' => $request['organization_status'],
            'company_name' => $request['company_name'],
            'registration_no' => $request['registration_no'],
            'address_line_1' => $request['address_line_1'],
            'address_line_2' => $request['address_line_2'],
            'address_line_3' => $request['address_line_3'],
            'address_line_4' => $request['address_line_4'],
            'city' => $request['city'],
            'company_jurisdiction' => $request['company_jurisdiction'],
            'postcode' => $request['postcode'],
            'document_proof' => $filePath,
            'document_proof_name' => $fileName,
            'edit_step' => 0,
            'is_business_info' => 1
        ]);
        app(\App\Services\Commercial\Founding50AllocationService::class)->afterVerification((int) $user['id']);

        if ($request['is_save_later'] == 1) {
            auth()->guard('web')->logout();

            return redirect('login')->with('message', ' Information Save for later');
        }

        return redirect()->back()->with('message', 'Business Info Save  Successfully ');
    }


    public function vendorProfileMainAccount(Request $request)
    {
        $user = auth()->user();

        // ✅ Single validation
        $request->validate([
            'email' => ['required', 'email', 'max:255', Rule::unique('users')->ignore($user->id)],
            'name' => ['required', 'string', 'max:255'],
            'phone_no' => ['nullable', 'string'],
        ]);

        // ✅ Determine step
        $isSaveLater = $request->input('is_save_later', 0);

        // $step = $isSaveLater == 0
        //     ? ($user->profile->edit_step == 4 ? $user->profile->step : 7)
        //     : 4;

        //  $user['profile']['edit_step'];

                if ($request['is_save_later'] == 0) {

            $step = $user['profile']['edit_step'] == 4 ? $user['profile']['step'] : 7;
        } else {
            $step = 7;
        }

        // return $step;

        // ✅ Handle file upload safely
        $filePath = $user->profile->proof_of_main_contact;
        $fileName = $user->profile->proof_of_main_contact_name;

        if ($request->hasFile('proof_of_main_contact')) {
            $file = $request->file('proof_of_main_contact');

            $safeName = time() . '_' . preg_replace('/\s+/', '_', $file->getClientOriginalName());
            $filePath = $file->move(public_path('uploads'), $safeName);

            $fileName = $safeName;
        }

        DB::beginTransaction();

        try {
            $customerId = $user->profile->customer_id;


            // ✅ Create Stripe customer only if not exists
            // if (!$customerId) {

            
            //     try {
            //         $stripe = new StripeClient(env('STRIPE_SECRET'));

            //         $customer = $stripe->customers->create([
            //             'name' => $request->name,
            //             'email' => $request->email,
            //         ]);

            //         $customerId = $customer->id;
            //     } catch (ApiConnectionException $e) {
            //         DB::rollBack();
            //         return back()->withErrors([
            //             'stripe' => 'Payment service is currently unreachable. Please try again.'
            //         ]);
            //     } catch (ApiErrorException $e) {
            //         DB::rollBack();
            //         return back()->withErrors([
            //             'stripe' => $e->getMessage()
            //         ]);
            //     }
            // }

            // return 1;

            // ✅ Update vendor profile
            vendorProfile::where('vender_id', $user->id)->update([
                'step' => $step,
                'is_main_account' => 1,
                'person_authorised' => $request->person_authorised,
                'confirm_authorised' => $request->confirm_authorised,
                'job_title' => $request->job_title,
                'proof_of_main_contact' => $filePath,
                'proof_of_main_contact_name' => $fileName,
                'customer_id' => $customerId,
                'edit_step' => 0,
                'phone_no' => $request->phone_no,
            ]);

            // ✅ Update user
            $user->update([
                'name' => $request->name,
                'last_name' => $request->last_name,
                'middle_name' => $request->middle_name,
                'email' => $request->email,
                'phone_no' => $request->phone_no,
            ]);

            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            report($e);

            return back()->withErrors([
                'error' => 'Failed to save data. Please try again.'
            ]);
        }

        // ✅ Handle save for later
        if ($isSaveLater == 1) {
            auth()->logout();
            return redirect('login')->with('message', 'Information saved for later');
        }

        return back()->with('message', 'Main Account Info Saved Successfully');
    }
    public function vendorProfileBankAccount(Request $request)
    {

        $user = auth()->user();

        // return $request;


        if ($request['is_save_later'] == 0) {

            $step = $user['profile']['edit_step'] == 9 ? $user['profile']['step'] : 10;
        } else {
            $step = 10;
        }

        // return $step;

        $filePath = $user['profile']['bank_proof'];
        $fileName = $user['profile']['bank_proof_name'];;
        if ($request->hasFile('bank_proof')) {
            $file = $request->file('bank_proof');
            $fileName = $file->getClientOriginalName();
            $fileNames = time() . '_' . $file->getClientOriginalName();
            $filePath = $request->file('bank_proof')->move('uploads', $fileNames);
        }


        vendorProfile::where('vender_id', $user['id'])->update([
            'step' => $step,
            'account_name' => $request['account_name'],
            'sort_code' => $request['sort_code'],
            'account_number' => $request['account_number'],
            'bank_proof' => $filePath,
            'bank_proof_name' => $fileName,

            'edit_step' => 0,
            'is_bank' => 1
        ]);



        if ($request['is_save_later'] == 1) {
            auth()->guard('web')->logout();

            return redirect('login')->with('message', ' Information Save for later');
        }




        return redirect()->back()->with('message', 'Bank Info Save Successfully ');
    }

    public function vendorProfileBusinessActivities(Request $request)
    {

        // return $request;

        $user = auth()->user();

        if ($request['is_save_later'] == 0) {

            $step = $user['profile']['edit_step'] == 4 ? $user['profile']['step'] : 5;
        } else {
            $step = 4;
        }


        $filePath = $user['profile']['business_proof'];
        $fileName = $user['profile']['business_proof_name'];;
        if ($request->hasFile('business_proof')) {
            $file = $request->file('business_proof');
            $fileName = $file->getClientOriginalName();
            $fileNames = time() . '_' . $file->getClientOriginalName();
            $filePath = $request->file('business_proof')->move('uploads', $fileNames);
        }
        vendorProfile::where('vender_id', $user['id'])->update([
            'step' => $user['profile']['edit_step'] == 4 ? $user['profile']['step'] : 5,
            'is_business_activity' => 1,

            'business_proof' => $filePath,
            'business_proof_name' => $fileName,
            'edit_step' => 0
        ]);

        VenderService::where('vender_id', $user['id'])->delete();

        if (isset($request['service_id'])) {
            foreach ($request['service_id'] as $key => $service_id) {
                VenderService::create([
                    'service_id' => $service_id,
                    'vender_id' => $user['id']
                ]);
            }
        }


        if ($request['is_save_later'] == 1) {
            auth()->guard('web')->logout();

            return redirect('login')->with('message', ' Information Save for later');
        }


        return redirect()->back()->with('message', 'Business Activities Save  Successfully ');
    }
    public function vendorProfileTradingUnit(Request $request)
    {
        $user = auth()->user();


        if ($request['is_save_later'] == 0) {

            $step = $user['profile']['edit_step'] == 5 ? $user['profile']['step'] : 6;
        } else {
            $step = 5;
        }


        if ($request['operation_type'] == "Mobile") {
            vendorProfile::where('vender_id', $user['id'])->update([
                'step' => $step,
                'operation_type' => $request['operation_type'],
                'is_trading_unit' => 1,
                'edit_step' => 0
            ]);
        } else {



            $filePath = $user['profile']['proof'];
            $fileName = $user['profile']['proof_name'];;
            if ($request->hasFile('proof')) {
                $file = $request->file('proof');
                $fileName = $file->getClientOriginalName();
                $fileNames = time() . '_' . $file->getClientOriginalName();
                $filePath = $request->file('proof')->move('uploads', $fileNames);
            }
            vendorProfile::where('vender_id', $user['id'])->update([
                'step' => $step,
                'is_trading_unit' => 1,
                'operation_type' => $request['operation_type'],
                'edit_step' => 0
            ]);
            $vender_address = VenderAddress::where('vender_id', $user['id'])->first();

            if ($vender_address) {
                VenderAddress::find($vender_address['id'])->update([
                    'vender_id' => $user['id'],
                    'address_line_1' => $request['address_line_1'],
                    'address_line_2' => $request['address_line_2'],
                    'address_line_3' => $request['address_line_3'],
                    'address_line_4' => $request['address_line_4'],
                    'city' => $request['city'],
                    'postcode' => $request['postcode'],
                    'type' => 'Site',
                    'proof' => $filePath,
                    'proof_name' => $fileName
                ]);
            } else {
                VenderAddress::create([
                    'vender_id' => $user['id'],
                    'address_line_1' => $request['address_line_1'],
                    'address_line_2' => $request['address_line_2'],
                    'address_line_3' => $request['address_line_3'],
                    'address_line_4' => $request['address_line_4'],
                    'city' => $request['city'],
                    'postcode' => $request['postcode'],
                    'type' => 'Site',
                    'proof' => $filePath,
                    'proof_name' => $fileName
                ]);
            }
        }

        if ($request['is_save_later'] == 1) {
            auth()->guard('web')->logout();

            return redirect('login')->with('message', ' Information Save for later');
        }

        return redirect()->back()->with('message', 'Trading Unit  Save  Successfully ');
    }
    public function vendorProfileTradingName(Request $request)
    {

        // return $request;
        $user = auth()->user();
        if ($request['is_save_later'] == 0) {

            $step = $user['profile']['edit_step'] == 2 ? $user['profile']['step'] : 4;
        } else {
            $step = 2;
        }


        vendorProfile::where('vender_id', $user['id'])->update([
            'step' => $step,
            'is_trading_names' => 1,
            'is_trading_name' => $request['is_trading_name'] ?? 'NO',
            'edit_step' => 0

        ]);

        if ($request['is_save_later'] == 1) {
            auth()->guard('web')->logout();
        }


        return response()->json([

            'status' => true
        ]);
    }
    public function requestCommercialPlan(Request $request)
    {
        $user = $request->user();
        abort_unless($user && (int) $user->vender_id === 0, 403);
        $profile = $user->profile()->firstOrFail();
        abort_unless((int) $profile->step === 3 || (int) $profile->edit_step === 3, 403);

        $data = $request->validate([
            'commercial_plan_id' => ['required', 'integer', Rule::exists('commercial_subscription_plans', 'id')
                ->where('active', true)->where('public', true)],
            'is_save_later' => 'nullable|boolean',
        ]);
        if ((int) $profile->requested_commercial_plan_id !== (int) $data['commercial_plan_id']) {
            $profile->commercial_setup_intent_id = null;
            $profile->commercial_card_verified_at = null;
            $profile->commercial_payment_method_id = null;
        }
        $profile->requested_commercial_plan_id = $data['commercial_plan_id'];
        $profile->save();

        if (!empty($data['is_save_later'])) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            return redirect('login')->with('message', 'Plan preference saved.');
        }

        return redirect()->route('vender.commercial.card.show');
    }

    public function vendorProfilePlanSelect(Request $request)
    {

        // return $request;

        $user = auth()->user();

        if ($request['is_save_later'] == 0) {

            $step = $user['profile']['edit_step'] == 3 ? $user['profile']['step'] : 9;
        } else {
            $step = 3;
        }
        if ($user['profile']['package_id'] == $request['package_id']) {



            vendorProfile::where('vender_id', $user['id'])->update([
                'step' => $step,
                'package_id' => $request['package_id'],
                'product_name' => $request['product_name'],
                'edit_step' => 0,
                'is_subscription' => 1,

            ]);
        } else {
            if ($request['is_save_later'] == 0) {

                $step = 9;
            } else {
                $step = 7;
            }
            vendorProfile::where('vender_id', $user['id'])->update([
                'step' => $step,
                'package_id' => $request['package_id'],
                'product_name' => $request['product_name'],
                'edit_step' => 0,
                'is_subscription' => 1,

            ]);

            $sub = PackageSubscription::create([
                'vender_id' => $user['id'],
                'payment_intent_client_secret' => null,
                'payment_intent' => null,
                'subscription_id' => 0,
                'plan_id' => $user['profile']['package_id'],
                'start_at' => Carbon::now(),
                'end_at' => Carbon::now()->addDays(90)
            ]);
            VenderInvoice::create([
                'vender_id' => $user['id'],
                'subscription_id' => $sub['id'],
                'invoice_id' => 0,
                'number' => 0,
                'amount_due' => 0,
                'amount_paid' => 0,
                'customer' => '0',
                'status' => 'active',
                'pdf' => null,
                'plan' => $user['profile']['package_id'],
            ]);
            vendorProfile::where('vender_id', $user['id'])->update([
                'step' => 9,
                'is_direct_debit' => 1


            ]);

            // PackageSubscription::where('vender_id', $user['id'])->update([
            //     'is_active' => 0
            // ]);
        }
        if ($request['is_save_later'] == 1) {
            auth()->guard('web')->logout();

            return redirect('login')->with('message', ' Information Save for later');
        }


        return redirect()->back()->with('message', 'Subscription Select  Successfully ');
    }
    public function addTradingName(Request $request)
    {


        $validator = Validator::make($request->all(), [
            'name' => ['required', 'string', 'max:255'],

        ]);

        if ($validator->fails()) {
            return response()->json([
                'error' => $validator->errors()->first(),
                'status' => false
            ]);
        }

        $user = auth()->user();
        $filePath = null;
        $fileName = null;;
        if ($request->hasFile('proof')) {
            $file = $request->file('proof');
            $fileName = $file->getClientOriginalName();
            $fileNames = time() . '_' . $file->getClientOriginalName();
            $filePath = $request->file('proof')->move('uploads', $fileNames);
        }
        $trading_name = TradingName::create([
            'vender_id' => $user['id'],
            'proof' => $filePath,
            'proof_name' => $fileName,
            'name' => $request['name'],
        ]);


        return  response()->json([
            'message' => 'Trading Name Added Successfully',
            'status' => true,
            'name' => TradingName::find($trading_name['id'])
        ]);
    }


    public function TradingNameDel($id)
    {
        $trading_name = TradingName::find($id)->delete();


        return  response()->json([
            'message' => 'Trading Name Delete Successfully',
            'status' => true,

        ]);
    }


    // /**
    //  * Get Setting View

    //  */

    // public function index(Request $request)
    // {

    //     try{
    //         $sub = auth()->user()->subscriptions()->first()['name']??null;
    //         if($sub!=null){
    //             $subcription = Auth::user()->subscription($sub)->asStripeSubscription();
    //             $end_date = Carbon::createFromTimeStamp($subcription->current_period_end)->format('F jS, Y');
    //             $start_date = Carbon::createFromTimeStamp($subcription->current_period_start)->format('F jS, Y');
    //             $transactions = Transaction::where('user_id', auth()->user()->id)->get();

    //             $intent = auth()->user()->createSetupIntent();

    //         }



    //         $warranty_jobs = WarrantyJob::all();
    //         $vehicle_specialists = VehicleSpecialist::all();
    //         $accredictions = AccreditationScheme::all();
    //         $payment_methods = PaymentMethod::all();
    //         $services = Services::all();
    //         $transactions=[];



    //         $user=User::with('payment_methods', 'vehicle_specialists', 'warranty_jobs', 'accreditation_schemes', 'vender_services')->find(auth()->user()->id);

    //         // return $user['vender_services'];
    //         $all_services=Services::where('parent_id',0)->get();




    //         return view('vender::setting.index', get_defined_vars());

    //     } catch (\Exception $e) {

    //         return redirect()->route('website.index');
    //     }

    // }
    // public function service(Request $request)
    // {

    //     try{
    //         // $sub = auth()->user()->subscriptions()->first()['name']??null;
    //         // if($sub!=null){
    //         //     $subcription = Auth::user()->subscription($sub)->asStripeSubscription();
    //         //     $end_date = Carbon::createFromTimeStamp($subcription->current_period_end)->format('F jS, Y');
    //         //     $start_date = Carbon::createFromTimeStamp($subcription->current_period_start)->format('F jS, Y');
    //         //     $transactions = Transaction::where('user_id', auth()->user()->id)->get();

    //         //     $intent = auth()->user()->createSetupIntent();

    //         // }



    //         // $warranty_jobs = WarrantyJob::all();
    //         // $vehicle_specialists = VehicleSpecialist::all();
    //         // $accredictions = AccreditationScheme::all();
    //         // $payment_methods = PaymentMethod::all();
    //         // $services = Services::all();
    //         // $transactions=[];



    //         $user=User::with('payment_methods', 'vehicle_specialists', 'warranty_jobs', 'accreditation_schemes', 'vender_services')->find(auth()->user()->id);

    //      $all_services=Services::where('parent_id',0)->get();

    //         return view('vender::setting.services', get_defined_vars());

    //     } catch (\Exception $e) {

    //         return redirect()->route('website.index');
    //     }

    // }

    // /**
    //  * Update Setting

    //  */


    //  public function profileUpdate(Request $request)
    //  {

    //     // return $request;

    //     $id=0;
    //     if(auth()->user()->profile!=null){

    //         $id=auth()->user()->profile['id'];
    //     }

    //     if(auth()->user()->profile == null){
    //         $request->validate([
    //             'company_name' => ['required', 'unique:vendor_profiles', 'max:255'],
    //             'registration_no' => ['required', 'unique:vendor_profiles', 'max:255'],
    //             'email' => 'required|unique:users,email,' . auth()->user()->id,

    //         ]);
    //         if ($request->image) {
    //             $filename = time() . '.' . $request->image->extension();
    //             $path = public_path('profile/image/');
    //             $upload_image = $path . $filename;
    //             if (!File::exists($path)) {
    //                 File::makeDirectory($path, $mode = 0777, true, true);
    //             }
    //             $img = Image::make($request->image)->resize(200, 200);
    //             $img->save($upload_image);

    //             $image_name = 'profile/image/' . $filename;
    //         } else {
    //             $image_name = "";
    //         }

    //         User::find(auth()->user()->id)->update([

    //             'name' => $request['name'],
    //             'last_name' => $request['last_name'],
    //             'email' => $request['email'],
    //             'profile_pic'=> $image_name
    //         ]);

    //         $setting = $request->except('_token', 'name', 'email', 'last_name','image', 'warranty_job_id', 'vehicle_specialist_id', 'payment_method_id', 'accrediction_id', 'service_id');

    //         VendorProfile::create([
    //             "vender_id" => auth()->user()->id,
    //             ...$setting,
    //         ]);
    //         VenderWarrantyJob::where('vender_id', auth()->user()->id)->delete();
    //         // VenderService::where('vender_id', auth()->user()->id)->delete();
    //         VenderVehicleSpecialist::where('vender_id', auth()->user()->id)->delete();
    //         VenderPaymentMethod::where('vender_id', auth()->user()->id)->delete();
    //         VenderAccreditationScheme::where('vender_id', auth()->user()->id)->delete();
    //         if (isset($request['service_id'])) {
    //             foreach ($request['service_id'] as $key => $value) {
    //                 VenderService::create([
    //                     'vender_id' => auth()->user()->id,
    //                     'service_id' => $value,
    //                 ]);
    //             }
    //         }
    //         if (isset($request['warranty_job_id'])) {
    //             foreach ($request['warranty_job_id'] as $key => $value) {
    //                 VenderWarrantyJob::create([
    //                     'vender_id' => auth()->user()->id,
    //                     'warranty_job_id' => $value,
    //                 ]);
    //             }
    //         }
    //         if (isset($request['vehicle_specialist_id'])) {
    //             foreach ($request['vehicle_specialist_id'] as $key => $value) {
    //                 VenderVehicleSpecialist::create([
    //                     'vender_id' => auth()->user()->id,
    //                     'vehicle_specialist_id' => $value,
    //                 ]);
    //             }
    //         }
    //         if (isset($request['payment_method_id'])) {
    //             foreach ($request['payment_method_id'] as $key => $value) {
    //                 VenderPaymentMethod::create([
    //                     'vender_id' => auth()->user()->id,
    //                     'payment_method_id' => $value,
    //                 ]);
    //             }
    //         }
    //         if (isset($request['accrediction_id'])) {
    //             foreach ($request['accrediction_id'] as $key => $value) {
    //                 VenderAccreditationScheme::create([
    //                     'vender_id' => auth()->user()->id,
    //                     'accreditation_id' => $value,
    //                 ]);
    //             }
    //         }
    //         Session::flash('settingValue', 'PROFILE');

    //         return redirect()->back()->with('message', 'Profile Has Been Updated Successfully 1');

    //     }else{



    //         $request->validate([
    //             'company_name' => 'required|unique:vendor_profiles,company_name,' . $id,
    //             'registration_no' =>  'required|unique:vendor_profiles,registration_no,' . $id,
    //             'email' => 'required|unique:users,email,' . auth()->user()->id,


    //         ]);

    //         if ($request->address_proff) {
    //             $file = $request->file('address_proff');
    //             $filename = time() . '.' . $request->address_proff->extension();
    //             $path = public_path('profile/image/');
    //             $upload_image = $path . $filename;
    //             if (!File::exists($path)) {
    //                 File::makeDirectory($path, $mode = 0777, true, true);
    //             }

    //             $file->move(public_path('profile/image'), $filename);


    //             $address_proff ='profile/image/'. $filename ;
    //         } else {
    //             $address_proff = $request['old_address_proff'];
    //         }
    //         if ($request->mechanic_docs) {
    //             $file = $request->file('mechanic_docs');
    //             $filename = time() . '.' . $request->mechanic_docs->extension();
    //             $path = public_path('profile/image/');
    //             $upload_image = $path . $filename;
    //             if (!File::exists($path)) {
    //                 File::makeDirectory($path, $mode = 0777, true, true);
    //             }
    //             $file->move(public_path('profile/image'), $filename);


    //             $mechanic_docs ='profile/image/'. $filename ;

    //         } else {
    //             $mechanic_docs = $request['old_mechanic_docs'];
    //         }






    //         if ($request->image) {
    //             $filename = time() . '.' . $request->image->extension();
    //             $path = public_path('profile/image/');
    //             $upload_image = $path . $filename;
    //             if (!File::exists($path)) {
    //                 File::makeDirectory($path, $mode = 0777, true, true);
    //             }
    //             $img = Image::make($request->image)->resize(200, 200);
    //             $img->save($upload_image);

    //             $image_name = 'profile/image/' . $filename;
    //         } else {
    //             $image_name = "";
    //         }

    //         User::find(auth()->user()->id)->update([

    //             'name' => $request['name'],
    //             'last_name' => $request['last_name'],
    //             'email' => $request['email'],
    //             'profile_pic' => $image_name
    //         ]);

    //         $setting = $request->except('_token', 'name', 'email', 'last_name', 'image', 'address_proff', 'mechanic_docs', 'old_address_proff', 'old_mechanic_docs', 'service_id','warranty_job_id', 'vehicle_specialist_id', 'payment_method_id', 'accrediction_id');



    //         VendorProfile::find($id)->update([
    //             "vender_id" => auth()->user()->id,
    //             'address_proff'=> $address_proff,
    //             'mechanic_docs'=> $mechanic_docs,
    //             'owner_middle_name'=> $request->owner_middle_name,
    //             'phone_no'=> $request->phone_no,
    //             'company_name'=> $request->company_name,
    //             'trading_name'=> $request->trading_name,
    //             'registration_no'=> $request->registration_no,
    //             'operation_type'=> $request->operation_type,
    //             'area'=> $request->area,
    //             'website'=> $request->website,
    //             // var_dump(...$setting),
    //         ]);
    //         VenderWarrantyJob::where('vender_id', auth()->user()->id)->delete();
    //         VenderVehicleSpecialist::where('vender_id', auth()->user()->id)->delete();
    //         VenderPaymentMethod::where('vender_id', auth()->user()->id)->delete();
    //         VenderAccreditationScheme::where('vender_id', auth()->user()->id)->delete();
    //         // VenderService::where('vender_id', auth()->user()->id)->delete();

    //         if (isset($request['service_id'])) {
    //             foreach ($request['service_id'] as $key => $value) {
    //                 VenderService::create([
    //                     'vender_id' => auth()->user()->id,
    //                     'service_id' => $value,
    //                 ]);
    //             }
    //         }

    //         if(isset($request['warranty_job_id'])){
    //             foreach ($request['warranty_job_id'] as $key => $value) {
    //                 VenderWarrantyJob::create([
    //                     'vender_id'=>auth()->user()->id,
    //                     'warranty_job_id'=>$value,
    //                 ]);
    //             }
    //         }
    //         if(isset($request['vehicle_specialist_id'])){
    //             foreach ($request['vehicle_specialist_id'] as $key => $value) {
    //                 VenderVehicleSpecialist::create([
    //                     'vender_id'=>auth()->user()->id,
    //                     'vehicle_specialist_id'=>$value,
    //                 ]);
    //             }
    //         }
    //         if(isset($request['payment_method_id'])){
    //             foreach ($request['payment_method_id'] as $key => $value) {
    //                 VenderPaymentMethod::create([
    //                     'vender_id'=>auth()->user()->id,
    //                     'payment_method_id'=>$value,
    //                 ]);
    //             }
    //         }
    //         if(isset($request['accrediction_id'])){
    //             foreach ($request['accrediction_id'] as $key => $value) {
    //                 VenderAccreditationScheme::create([
    //                     'vender_id'=>auth()->user()->id,
    //                     'accreditation_id'=>$value,
    //                 ]);
    //             }
    //         }

    //         Session::flash('settingValue', 'PROFILE');
    //         return redirect()->back()->with('message', 'Profile Has Been Updated Successfully 2');


    //     }





    //  }
    //  public function serviceUpdate(Request $request)
    //  {

    //     // return $request;

    //     VenderService::where('vender_id', auth()->user()->id)->delete();

    //     if (isset($request['service_id'])) {
    //             foreach ($request['service_id'] as $key => $value) {
    //                 VenderService::create([
    //                     'vender_id' => auth()->user()->id,
    //                     'service_id' => $value,
    //                 ]);
    //             }
    //         }
    //     Session::flash('settingValue', 'PROFILE');
    //     return redirect()->back()->with('message', 'Services Has Been Updated Successfully 2');




    //  }

    // //  f
    // public function socialUpdate(Request $request)
    // {
    //     # code...

    //     $setting = $request->except('_token');
    //     VendorProfile::where('vender_id',auth()->user()->id)->update([
    //         "vender_id" => auth()->user()->id,
    //         ...$setting,
    //     ]);

    //     Session::flash('settingValue', 'SOCIAL');

    //     return redirect()->back()->with('message', 'Social Link Has Been Updated Successfully');
    // }

    //  public function endSubscription(Request $request)
    //  {
    //     $user=auth()->user();
    //     $sub = auth()->user()->subscriptions()->first()['name'];

    //     $user->subscription($sub)->cancel();

    //     Session::flash('settingValue', 'SUBSCRIPTION');

    //     return redirect()->back()->with('message', 'Subscription Cancel Successfully');

    //  }
    //  public function resumeSubscription(Request $request)
    //  {
    //     $user=auth()->user();
    //     $sub = auth()->user()->subscriptions()->first()['name'];

    //     $user->subscription($sub)->resume();
    //     Session::flash('settingValue', 'SUBSCRIPTION');

    //     return redirect()->back()->with('message', 'Subscription Resume Successfully');

    //  }

    //  public function paymentMethodUpdate(Request $request)
    //  {
    // //    return $request;
    //     $user = auth()->user();
    //     $user->updateDefaultPaymentMethodFromStripe($request['paymentMethod']);

    //     Session::flash('message', 'Card Update Successfully');

    //     Session::flash('settingValue', 'PAYMENT');


    //     return true;


    //  }

    // public function comming_soon(Request $request)
    // {
    //     return view('vender::comming_soon.index');
    // }


}
