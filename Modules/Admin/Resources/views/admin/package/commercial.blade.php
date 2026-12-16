@extends('admin::admin.commercial.layout')
@section('commercial_title', 'Plans')

@section('commercial_content')
@if (session('error'))
    <div class="alert alert-danger" role="alert">{{ session('error') }}</div>
@endif

<div class="d-flex flex-wrap align-items-end justify-content-end mb-2">
    <div class="mr-2 mb-1">
        <label for="commercial-plan-search">Search plans</label>
        <input id="commercial-plan-search" type="search" class="form-control"
            placeholder="Plan or product name" aria-controls="commercial-plan-table">
    </div>
</div>

@php
    $formatPrice = static function ($price) {
        if (!$price) {
            return 'Unconfigured';
        }
        $amount = (int) $price->amount_minor;
        return ($price->currency === 'GBP' ? '£' : $price->currency . ' ')
            . intdiv($amount, 100) . '.' . str_pad((string) ($amount % 100), 2, '0', STR_PAD_LEFT)
            . ' / ' . $price->billing_interval;
    };
@endphp

<div class="table-responsive">
    <table id="commercial-plan-table" class="table table-striped table-bordered mb-0">
        <thead>
            <tr>
                <th scope="col">Plan</th>
                <th scope="col">Included products</th>
                <th scope="col" class="text-right">Beta price</th>
                <th scope="col" class="text-right">Post-beta price</th>
                <th scope="col">Availability</th>
                <th scope="col" class="text-center" style="width: 1%;">Actions</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($plans as $plan)
                @php
                    $prices = $plan->prices->where('currency', $plan->currency)
                        ->where('billing_interval', $plan->billing_interval);
                    $priceFor = fn ($phase) => $formatPrice(
                        $prices->where('phase', $phase)->firstWhere('price_type', 'base')
                    );
                @endphp
                <tr data-plan-row data-search="{{ $plan->name }} {{ $plan->code }} {{ $plan->products->pluck('name')->join(' ') }}">
                    <th scope="row">
                        <a href="{{ route('admin.package.show', $plan) }}">{{ $plan->name }}</a>
                    </th>
                    <td>{{ $plan->products->pluck('name')->join(', ') ?: 'None assigned' }}</td>
                    <td class="text-right">
                        <span class="text-nowrap">{{ $priceFor('beta') }}</span>
                        @if ($plan->free_period_months)
                            <small class="d-block">{{ $plan->free_period_months }} {{ \Illuminate\Support\Str::plural('month', $plan->free_period_months) }} free</small>
                        @endif
                    </td>
                    <td class="text-right text-nowrap">{{ $priceFor('standard') }}</td>
                    <td>
                        <span class="badge badge-{{ $plan->active ? 'success' : 'secondary' }}">{{ $plan->active ? 'Active' : 'Archived' }}</span>
                        <small class="d-block">{{ $plan->public ? 'Public' : 'Private' }}</small>
                    </td>
                    <td class="align-middle text-center py-1">
                        <div class="d-inline-flex align-items-center">
                        <a class="btn btn-sm btn-link px-50 py-50" href="{{ route('admin.package.show', $plan) }}" aria-label="View {{ $plan->name }}" title="View">
                            <i class="la la-eye" aria-hidden="true"></i>
                        </a>
                        @if ($plan->active)
                            <a class="btn btn-sm btn-link px-50 py-50" href="{{ route('admin.package.edit', $plan) }}" aria-label="Edit {{ $plan->name }}" title="Edit">
                                <i class="la la-pencil" aria-hidden="true"></i>
                            </a>
                            <form class="d-inline" method="POST" action="{{ route('admin.package.destroy', $plan) }}"
                                data-archive-plan="{{ $plan->name }}">
                                @csrf
                                @method('DELETE')
                                <button class="btn btn-sm btn-link text-danger px-50 py-50" type="submit" aria-label="Archive {{ $plan->name }}" title="Archive">
                                        <i class="la la-trash-o" aria-hidden="true"></i>
                                    </button>
                            </form>
                        @endif
                        </div>
                    </td>
                </tr>
            @empty
                <tr><td colspan="6">No plans yet. Select Add plan to create one.</td></tr>
            @endforelse
            <tr id="commercial-no-matches" hidden><td colspan="6">No plans match your search.</td></tr>
        </tbody>
    </table>
</div>
<p id="commercial-plan-count" class="mt-1 mb-0" role="status">{{ $plans->count() }} {{ \Illuminate\Support\Str::plural('plan', $plans->count()) }}</p>
<div class="d-flex justify-content-end mt-2 pt-1" style="border-top: 2px solid black;">
    <a class="btn text-white d-inline-flex align-items-center justify-content-center"
        style="background: #000; min-width: 148px; min-height: 50px; border-radius: 9px;"
        href="{{ route('admin.package.add') }}">ADD</a>
</div>
@endsection

@section('script')
<script>
    const search = document.getElementById('commercial-plan-search');
    const rows = [...document.querySelectorAll('[data-plan-row]')];
    search.addEventListener('input', () => {
        const term = search.value.trim().toLowerCase();
        let matches = 0;
        rows.forEach(row => {
            row.hidden = !row.dataset.search.toLowerCase().includes(term);
            if (!row.hidden) matches++;
        });
        document.getElementById('commercial-no-matches').hidden = !rows.length || matches > 0;
        document.getElementById('commercial-plan-count').textContent = matches + (matches === 1 ? ' plan' : ' plans');
    });
    document.querySelectorAll('[data-archive-plan]').forEach(form => {
        form.addEventListener('submit', event => {
            if (!window.confirm('Archive ' + form.dataset.archivePlan + ' and its linked Stripe catalog entries?')) {
                event.preventDefault();
            }
        });
    });
</script>
@endsection
