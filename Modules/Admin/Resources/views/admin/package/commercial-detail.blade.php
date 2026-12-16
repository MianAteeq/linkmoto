@extends('admin::admin.commercial.layout')
@section('commercial_title', $plan->name)

@section('css_custom')
<style>
.plan-detail-grid { display: grid; grid-template-columns: minmax(0, 2fr) minmax(0, 1fr); gap: 16px; align-items: start; }
.plan-detail-panel { min-width: 0; background: #fff; border: 1px solid #ddd; border-radius: 10px; padding: 16px; margin-bottom: 14px; overflow-wrap: anywhere; }
.plan-detail-panel h4 { font-size: 1.05rem; font-weight: 600; border-bottom: 1px solid #e4e4e4; padding-bottom: 12px; margin-bottom: 14px; }
.plan-detail-product { border-radius: 8px; border: 1px solid #087039; background: #f1faf4; padding: 12px; }
.plan-detail-product.inactive { border-color: #ddd; background: #f8f8f8; }
.plan-detail-beta { font-size: 1.5rem; font-weight: 600; color: #171717; }
.plan-detail-green { color: #087039; }
.plan-detail-footer { padding: 12px 0; border-top: 1px solid #ddd; }
.plan-detail-footer .btn { background: #000; color: #fff; border-color: #000; }
.plan-detail-footer .btn:hover { background: #252525; border-color: #252525; color: #fff; }
@media (max-width: 1050px) { .plan-detail-grid { grid-template-columns: minmax(0, 1fr); } }
</style>
@endsection

@section('commercial_content')
@php
    $formatPrice = static function ($price, $fallback = 'Unconfigured') {
        if (!$price) {
            return $fallback;
        }
        $currency = $price->currency === 'GBP' ? '£' : $price->currency . ' ';
        return $currency . sprintf('%d.%02d', intdiv($price->amount_minor, 100), $price->amount_minor % 100);
    };
    $now = now()->toDateTimeString();
    $current = $plan->prices->filter(fn ($price) => $price->status === 'active'
        && $price->effective_from <= $now && (!$price->effective_until || $price->effective_until > $now)
        && $price->currency === $plan->currency && $price->billing_interval === $plan->billing_interval)->sortByDesc('effective_from');
    $priceFor = fn ($phase, $type) => $current->where('phase', $phase)->firstWhere('price_type', $type);
    $includedFeatures = $plan->products->where('active', true)->flatMap(fn ($product) => $product->features->where('active', true))->unique('id');
@endphp

<div class="plan-detail-grid">
    <div>
        <section class="plan-detail-panel">
            <h4><i class="la la-sliders mr-50" aria-hidden="true"></i>Plan information</h4>
            <dl class="mb-0">
                <dt>Plan name</dt><dd>{{ $plan->name }}</dd>
                <dt>Plan code</dt><dd>{{ $plan->code }}</dd>
                <dt>Description</dt><dd>{{ $plan->description ?: 'No description' }}</dd>
                <dt>Display order</dt><dd class="mb-0">{{ $plan->display_order }}</dd>
            </dl>
        </section>

        <section class="plan-detail-panel">
            <h4><i class="la la-cubes mr-50" aria-hidden="true"></i>Included products</h4>
            @forelse ($plan->products as $product)
                <div class="plan-detail-product {{ $product->active ? '' : 'inactive' }} mb-1">
                    <i class="la {{ $product->active ? 'la-check-circle plan-detail-green' : 'la-minus-circle' }} mr-50" aria-hidden="true"></i>
                    <a href="{{ route('admin.products.show', $product) }}">{{ $product->name }}</a>
                    @unless ($product->active)<small class="text-muted">Inactive</small>@endunless
                    @if ($product->description)<small class="d-block">{{ $product->description }}</small>@endif
                </div>
            @empty
                <p class="mb-0">No products assigned.</p>
            @endforelse
        </section>

        <section class="plan-detail-panel">
            <h4><i class="la la-credit-card mr-50" aria-hidden="true"></i>Pricing configuration</h4>
            <p class="text-muted">{{ $plan->currency }} · {{ ucfirst($plan->billing_interval) }} billing</p>
            @foreach (['beta' => 'Beta pricing', 'standard' => 'Post-beta pricing'] as $phase => $heading)
                <h5>{{ $heading }}</h5>
                <dl>
                    <dt>Base price / month</dt><dd>{{ $formatPrice($priceFor($phase, 'base'), $phase === 'standard' ? 'To be confirmed' : 'Unconfigured') }}</dd>
                    <dt>Additional Trade Unit / month</dt><dd>{{ $formatPrice($priceFor($phase, 'additional_trade_unit'), $phase === 'standard' ? 'To be confirmed' : 'Unconfigured') }}</dd>
                </dl>
            @endforeach
            <details>
                <summary>Pricing history</summary>
                <div class="table-responsive mt-1">
                    <table class="table table-bordered mb-0">
                        <thead><tr><th scope="col">Phase</th><th scope="col">Type</th><th scope="col">Amount</th><th scope="col">Effective from</th><th scope="col">Effective until</th></tr></thead>
                        <tbody>
                        @forelse ($plan->prices->sortByDesc('effective_from') as $price)
                            <tr>
                                <td>{{ $price->phase === 'standard' ? 'Post-beta' : 'Beta' }}</td>
                                <td>{{ $price->price_type === 'base' ? 'Base' : 'Additional Trade Unit' }}</td>
                                <td class="text-nowrap">{{ $formatPrice($price) }} / {{ $price->billing_interval }}</td>
                                <td>{{ $price->effective_from }}</td>
                                <td>{{ $price->effective_until ?: 'Open-ended' }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="5">No configured prices.</td></tr>
                        @endforelse
                        </tbody>
                    </table>
                </div>
            </details>
        </section>
    </div>

    <aside aria-label="Plan summary">
        <section class="plan-detail-panel">
            <h4><i class="la la-eye mr-50" aria-hidden="true"></i>Plan summary</h4>
            <h3>{{ $plan->name }}</h3>
            <p><span class="plan-detail-beta">{{ $formatPrice($priceFor('beta', 'base')) }}</span> <small>/ month during beta</small></p>
            @if ($plan->free_period_months)
                <p class="plan-detail-green">{{ $plan->free_period_months }} {{ \Illuminate\Support\Str::plural('month', $plan->free_period_months) }} free from activation</p>
            @endif
            <dl class="mb-0">
                <dt>Included Trade Units</dt><dd>{{ $plan->included_trade_units }}</dd>
                <dt>Status</dt><dd>{{ $plan->active ? 'Active' : 'Inactive' }}</dd>
                <dt>Visibility</dt><dd>{{ $plan->public ? 'Public' : 'Private' }}</dd>
                <dt>Stripe Product</dt><dd class="mb-0">{{ $plan->stripe_product_id ?: 'Pending sync' }}</dd>
            </dl>
        </section>
        <section class="plan-detail-panel">
            <h4>Included features</h4>
            @if ($includedFeatures->isEmpty())
                <p class="mb-0">No active features in this plan.</p>
            @else
                <p class="text-muted">{{ $includedFeatures->count() }} unique active {{ \Illuminate\Support\Str::plural('feature', $includedFeatures->count()) }}</p>
                @foreach ($plan->products->where('active', true) as $product)
                    <h6>{{ $product->name }}</h6>
                    <ul class="list-unstyled">
                        @foreach ($product->features->where('active', true) as $feature)
                            <li><span class="plan-detail-green mr-50" aria-hidden="true">✓</span>{{ $feature->name }}</li>
                        @endforeach
                    </ul>
                @endforeach
            @endif
        </section>
    </aside>
</div>

@if ($changeRequests->isNotEmpty())
    <section class="plan-detail-panel">
        <h4>Pending plan change requests</h4>
        <div class="table-responsive">
            <table class="table table-bordered mb-0">
                <thead><tr><th scope="col">Business</th><th scope="col">Requested at</th></tr></thead>
                <tbody>
                    @foreach ($changeRequests as $change)
                        <tr><td>{{ $change->business_name }} (#{{ $change->business_id }})</td><td>{{ $change->plan_change_requested_at }}</td></tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>
@endif

<div class="plan-detail-footer d-flex justify-content-end">
    <a class="btn btn-outline-secondary mr-1" href="{{ route('admin.packages') }}">Back to plans</a>
    @if ($plan->active)
        <a class="btn btn-dark round" href="{{ route('admin.package.edit', $plan) }}">Edit plan</a>
    @endif
</div>
@endsection
