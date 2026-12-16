<?php

namespace Modules\Vender\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Commercial\StripeConnect;
use Illuminate\Http\Request;
use Stripe\Exception\ApiErrorException;

class CommercialConnectController extends Controller
{
    public function show(Request $request, StripeConnect $connect)
    {
        $owner = $this->owner($request);
        $eligibilityIssue = $connect->eligibilityIssue($owner);
        $account = $connect->account($owner);
        $enabled = config('commercial_connect.enabled') && config('commercial_connect.mode') === 'test'
            && preg_match('/^(sk|rk)_test_/', (string) config('commercial_billing.secret'));
        if ($enabled && $request->boolean('returned') && $account?->stripe_account_id) {
            try {
                $connect->refresh($account);
                $account->refresh();
            } catch (ApiErrorException $exception) {
                report($exception);
                $request->session()->flash('connect_error', 'Stripe could not confirm your account status. Try refreshing.');
            }
        }

        return view('vender::subscription.payment-setup', compact('account', 'eligibilityIssue', 'enabled'));
    }

    public function onboard(Request $request, StripeConnect $connect)
    {
        try {
            return redirect()->away($connect->onboardingUrl($this->owner($request)));
        } catch (ApiErrorException $exception) {
            report($exception);
            return back()->with('connect_error', 'Stripe onboarding is currently unavailable. Try again later.');
        }
    }

    public function refresh(Request $request, StripeConnect $connect)
    {
        $account = $connect->account($this->owner($request));
        abort_unless($account?->stripe_account_id, 404);
        try {
            $connect->refresh($account);
        } catch (ApiErrorException $exception) {
            report($exception);
            return back()->with('connect_error', 'Stripe could not confirm your account status. Try refreshing again.');
        }
        return redirect()->route('vender.commercial.connect.show');
    }

    private function owner(Request $request): User
    {
        $owner = $request->user();
        abort_unless($owner instanceof User && (int) $owner->vender_id === 0, 403);
        return $owner;
    }
}
