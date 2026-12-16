<?php

namespace Modules\Vender\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Commercial\Founding50EligibilityService;
use App\Services\Commercial\StripeBilling;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Modules\Vender\Entities\VendorProfile;

class CommercialCardController extends Controller
{
    public function show(Request $request, StripeBilling $billing)
    {
        [$business, $profile] = $this->application($request);
        $plan = $billing->selectedPlan($business);
        $price = $plan ? $billing->eligiblePrice($plan) : null;
        $mode = config('commercial_billing.mode');
        $ready = config('commercial_billing.enabled') && in_array($mode, ['test', 'live'], true)
            && preg_match('/^(sk|rk)_' . $mode . '_/', (string) config('commercial_billing.secret'))
            && str_starts_with((string) config('commercial_billing.key'), 'pk_' . $mode . '_');

        // Founding 50 context so the pricing summary can quote the discounted beta and post-beta prices.
        // The rate comes from the same gate the activation charge uses, so the screen cannot promise a
        // discount the billing path would not apply.
        $founding50 = null;
        if (Schema::hasTable('discount_programmes')) {
            $programme = DB::table('discount_programmes')->where('code', Founding50EligibilityService::CODE)->first();
            if ($programme) {
                $policy = DB::table('discount_programme_versions')
                    ->where('programme_id', $programme->id)->latest('version')->first();
                $membership = DB::table('business_discounts')->where('programme_id', $programme->id)
                    ->where('business_id', $business->id)->first();
                $rateBps = $plan ? app(Founding50EligibilityService::class)->rateBps((int) $business->id, (int) $plan->id) : 0;
                $founding50 = [
                    'programme' => $programme,
                    'rate_bps' => $rateBps,
                    'effective_at' => $policy->discount_effective_at ?? null,
                    'quoted' => $rateBps > 0,
                    'secured' => (bool) ($membership && $membership->status !== 'permanently_forfeited'),
                    'standard' => $plan ? DB::table('commercial_plan_prices')->where('plan_id', $plan->id)
                        ->where('phase', 'standard')->where('price_type', 'base')->where('status', 'active')
                        ->where('currency', $plan->currency)->where('billing_interval', $plan->billing_interval)
                        ->where('effective_from', '<=', now())
                        ->where(fn ($d) => $d->whereNull('effective_until')->orWhere('effective_until', '>', now()))
                        ->latest('effective_from')->first() : null,
                ];
            }
        }

        return view('frontend::register-portal.commercial-card', compact('plan', 'price', 'ready', 'profile', 'founding50'));
    }

    public function start(Request $request, StripeBilling $billing)
    {
        [$business, $profile] = $this->application($request);
        $plan = $billing->selectedPlan($business);
        abort_unless($plan && $billing->eligiblePrice($plan), 409, 'Select a plan with an available price.');
        if ($profile->commercial_card_verified_at) {
            $this->advance($profile);
            return redirect()->route('vender.profiles');
        }

        $stripe = $billing->client();
        $customerId = DB::transaction(function () use ($business, $stripe) {
            $owner = User::lockForUpdate()->findOrFail($business->id);
            if (!$owner->stripe_id) {
                $customer = $stripe->customers->create([
                    'name' => $owner->profile?->company_name ?: $owner->name,
                    'email' => $owner->email,
                    'metadata' => ['business_id' => (string) $owner->id],
                ], ['idempotency_key' => 'motonos-business-customer-' . $owner->id]);
                $owner->stripe_id = $customer->id;
                $owner->save();
            }
            return $owner->stripe_id;
        });

        $reference = (string) Str::uuid();
        $metadata = [
            'business_id' => (string) $business->id,
            'plan_id' => (string) $plan->id,
            'setup_reference' => $reference,
        ];
        $intent = $stripe->setupIntents->create([
            'customer' => $customerId, 'usage' => 'off_session',
            'payment_method_types' => ['card'], 'metadata' => $metadata,
        ], ['idempotency_key' => 'motonos-card-setup-' . $reference]);
        $request->session()->put('commercial_card_intent', $intent->id);

        return response()->json(['client_secret' => $intent->client_secret])->header('Cache-Control', 'no-store');
    }

    public function complete(Request $request, StripeBilling $billing)
    {
        [$business, $profile] = $this->application($request);
        $id = $request->query('setup_intent');
        abort_unless(is_string($id) && str_starts_with($id, 'seti_') && $id === $request->session()->get('commercial_card_intent'), 403);
        $stripe = $billing->client();
        $intent = $stripe->setupIntents->retrieve($id, ['expand' => ['payment_method']]);
        $paymentMethod = $intent->payment_method;
        abort_unless($intent->status === 'succeeded' && $intent->usage === 'off_session'
            && $intent->customer === $business->stripe_id && $paymentMethod instanceof \Stripe\PaymentMethod
            && $paymentMethod->customer === $business->stripe_id
            && $paymentMethod->type === 'card'
            && (string) ($intent->metadata->business_id ?? '') === (string) $business->id, 409,
            'Stripe has not verified a card for this Business.');

        DB::transaction(function () use ($profile, $intent) {
            $profile = VendorProfile::lockForUpdate()->findOrFail($profile->id);
            abort_unless($this->isCardStep($profile)
                && (string) $intent->metadata->plan_id === (string) $profile->requested_commercial_plan_id, 409,
                'The selected plan changed. Start verification again.');
            $profile->commercial_setup_intent_id = $intent->id;
            $profile->commercial_payment_method_id = $intent->payment_method->id;
            $profile->commercial_card_verified_at = now();
            $this->advance($profile);
        });
        $request->session()->forget('commercial_card_intent');

        return redirect()->route('vender.profiles')->with('message', 'Card verified. Continue with the agreements.');
    }

    private function application(Request $request): array
    {
        $business = $request->user();
        abort_unless($business instanceof User && (int) $business->vender_id === 0, 403);
        $profile = $business->profile()->firstOrFail();
        abort_unless($profile->requested_commercial_plan_id && $this->isCardStep($profile), 403);
        if ((float) $profile->step >= 9 && (int) $profile->edit_step === 0) {
            abort_if(in_array($business->application_status, ['ACCEPTED', 'IN_REVIEW', 'DECLINE'], true), 403);
        }
        return [$business, $profile];
    }

    private function isCardStep(VendorProfile $profile): bool
    {
        return (float) $profile->step === 3.0 || (float) $profile->edit_step === 3.0
            || ((float) $profile->step >= 9 && (int) $profile->edit_step === 0 && !$profile->commercial_card_verified_at);
    }

    private function advance(VendorProfile $profile): void
    {
        if ((float) $profile->edit_step === 3.0) {
            $profile->edit_step = 0;
        } else {
            $profile->step = 9;
        }
        $profile->save();
    }
}
