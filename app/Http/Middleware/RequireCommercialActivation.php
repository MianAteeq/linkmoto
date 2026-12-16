<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\Commercial\EntitlementService;
use Closure;
use Illuminate\Http\Request;
use Modules\Vender\Entities\PackageSubscription;

class RequireCommercialActivation
{
    public function handle(Request $request, Closure $next)
    {
        $actor = $request->user();
        $route = $request->route();
        $controller = $route?->getControllerClass();
        $isProviderApi = $route && in_array('auth:sanctum', $route->middleware(), true)
            && str_starts_with((string) $controller, 'Modules\\Vender\\Http\\Controllers\\')
            && !in_array(class_basename((string) $controller), ['LoginController', 'ProfileController'], true);
        if (!$actor instanceof User || !($request->routeIs('vender.service.provider.*') || $isProviderApi)) {
            return $next($request);
        }

        $business = (int) $actor->vender_id === 0 ? $actor : $actor->parent_vendor;
        if ($business && $business->profile?->requested_commercial_plan_id
            && !app(EntitlementService::class)->currentSubscription($business->id)
            && !PackageSubscription::where('vender_id', $business->id)->where('is_active', 1)->exists()) {
            abort(403, 'Activate your subscription before accessing this feature.');
        }
        return $next($request);
    }
}
