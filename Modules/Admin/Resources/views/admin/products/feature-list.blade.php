@extends('admin::admin.commercial.layout')
@section('commercial_title', 'Features')

@section('commercial_content')
<div class="table-responsive">
    <table class="table table-striped table-bordered">
        <thead>
            <tr>
                <th scope="col">Feature</th>
                <th scope="col">Category</th>
                <th scope="col">Application</th>
                <th scope="col">Products</th>
                <th scope="col">Status</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($features as $feature)
                <tr>
                    <th scope="row">{{ $feature->name }}<small class="d-block text-muted">{{ $feature->code }}</small></th>
                    <td>{{ \Illuminate\Support\Str::headline($feature->category) }}</td>
                    <td>{{ match ($feature->application) { 'svp' => 'SVP', 'hub' => 'Hub', 'both' => 'SVP and Hub', default => $feature->application } }}</td>
                    <td>
                        @forelse ($feature->products as $product)
                            <a class="d-block" href="{{ route('admin.products.show', $product) }}">{{ $product->name }}</a>
                        @empty
                            Unassigned
                        @endforelse
                    </td>
                    <td><span class="badge badge-{{ $feature->active ? 'success' : 'secondary' }}">{{ $feature->active ? 'Active' : 'Inactive' }}</span></td>
                </tr>
            @empty
                <tr><td colspan="5">No features configured.</td></tr>
            @endforelse
        </tbody>
    </table>
</div>
@endsection
