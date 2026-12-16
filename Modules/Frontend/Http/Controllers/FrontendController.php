<?php

namespace Modules\Frontend\Http\Controllers;

use Illuminate\Contracts\Support\Renderable;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use App\Models\Commercial\SubscriptionPlan;
use Modules\Admin\Entities\PackagesFeature;
use Modules\Admin\Entities\Services;

class FrontendController extends Controller
{
    /**
     * Display a listing of the resource.
     * @return Renderable
     */
    public function index()
    {
        $services = Services::orderBy('id', 'desc')->paginate(6);
        return view('frontend::index', get_defined_vars());
    }

    public function about()
    {
        return view('frontend::about');
    }

    public function service()
    {
        $services = Services::orderBy('id', 'desc')->get();
        return view('frontend::service', get_defined_vars());
    }

    public function pricing()
    {
        $now = now();
        $plans = SubscriptionPlan::query()->where('active', true)->where('public', true)
            ->with([
                'products' => fn ($query) => $query->where('commercial_products.active', true),
                'prices' => fn ($query) => $query->where('status', 'active')
                    ->where('effective_from', '<=', $now)
                    ->where(fn ($dates) => $dates->whereNull('effective_until')->orWhere('effective_until', '>', $now))
                    ->orderByDesc('effective_from'),
            ])->orderBy('display_order')->orderBy('id')->get();
        return view('frontend::pricing', compact('plans'));
    }

    public function contact()
    {
        return view('frontend::contact');
    }

    public function sign_in()
    {
        return view('frontend::sign-in');
    }

    public function service_details()
    {
        return view('frontend::service-details');
    }

    public function terms_condition()
    {
        return view('frontend::terms-and-conditions');
    }

    public function privacy_policy()
    {
        return view('frontend::privacy-policy');
    }
    public function subscriptionAcknowledgment()
    {
        return view('frontend::subscription_acknowledgment');
    }

    public function sign_up()
    {
        return view('frontend::sign-up');
    }
}
