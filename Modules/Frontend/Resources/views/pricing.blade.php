@extends('frontend::layout.app')

@section('css')
<style>
/* Responsive padding adjustments for mobile devices */
@media (max-width: 768px) {
  .pricing-area {
    padding-top: 50px !important;
    padding-bottom: 20px !important;
  }
}
</style>
@endsection

@section('content')
<div class="page-title-area">
  <img
    src="@if(!empty($setting['pricingBanner'])) {{$setting['pricingBanner']}} @else {{asset('modules/website/assets/img/home-one/footer-car.png')}} @endif"
    class="img-fluid w-100" alt="Title">
  <div class="container">
    <div class="page-title-content">
      <h2>Pricing</h2>
      <ul>
        <li>
          <a href="<?php echo route('website.index'); ?>">Home</a>
        </li>
        <li>
          <i class='bx bx-chevron-right'></i>
        </li>
        <li>Pricing</li>
      </ul>
    </div>
  </div>
</div>
<section class="pricing-area pt-100 pb-70">
  <div class="container">
    <div class="row">
      @forelse($plans as $plan)
      @php
        $price = $plan->prices->where('phase', 'beta')->where('currency', $plan->currency)
            ->where('billing_interval', $plan->billing_interval)->firstWhere('price_type', 'base');
      @endphp
      <div class="col-12 col-sm-6 col-lg-4 mb-4">
        <div class="pricing-item h-100">
          <div class="pricing-top">
            <h3>{{ $plan->name }}</h3>
            @if ($price)
              <p><span class="dollar">{{ $price->currency === 'GBP' ? '£' : $price->currency . ' ' }}</span>{{ sprintf('%d.%02d', intdiv($price->amount_minor, 100), $price->amount_minor % 100) }} <span class="month">/ {{ $price->billing_interval }} during beta</span></p>
            @else
              <p>Beta price to be confirmed</p>
            @endif
            @if ($plan->free_period_months > 0)
              <p>{{ $plan->free_period_months }} {{ \Illuminate\Support\Str::plural('month', $plan->free_period_months) }} free from activation</p>
            @endif
          </div>
          <div class="pricing-middle">
            <i class='bx bx-rocket'></i>
          </div>
          <div class="pricing-bottom">
            @if ($plan->description)<p>{{ $plan->description }}</p>@endif
            <ul>
              @foreach($plan->products as $product)
              <li>
                <i class='bx bx-check-circle'></i>
                {{ $product->name }}
              </li>
              @endforeach
              <li><i class="bx bx-check-circle" aria-hidden="true"></i>{{ $plan->included_trade_units }} included {{ \Illuminate\Support\Str::plural('Trade Unit', $plan->included_trade_units) }}</li>
            </ul>
            <div class="cmn-btn">
              <a class="banner-btn-left" href="{{ route('website.contact') }}" style="background: #000; color: #fff;">
                Enquire about {{ $plan->name }}
              </a>
            </div>
          </div>
        </div>
      </div>
      @empty
      <div class="col-12 text-center">
        <p>Plans are not currently published.</p>
        <a class="btn btn-dark" href="{{ route('website.contact') }}">Contact Motonos</a>
      </div>
      @endforelse
    </div>
  </div>
</section>
@endsection
