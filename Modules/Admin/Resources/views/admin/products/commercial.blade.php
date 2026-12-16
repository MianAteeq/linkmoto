@extends('admin::admin.commercial.layout')
@section('commercial_title', isset($editing) ? ($product->exists ? 'Edit product' : 'Add product') : ($product->name ?? 'Products'))

@section('commercial_content')
@if (isset($editing))
    <form method="POST" action="{{ $product->exists ? route('admin.products.update', $product) : route('admin.products.store') }}">
        @csrf
        @if ($product->exists)
            @method('PUT')
        @endif
        @foreach (['name' => 'Product name', 'code' => 'Code', 'description' => 'Description', 'icon' => 'Icon', 'display_order' => 'Display order'] as $field => $label)
            <div class="form-group row">
                <label for="{{ $field }}" class="col-md-4 label-control">{{ $label }}</label>
                <div class="col-md-8">
                    @if ($field === 'description')
                        <textarea name="{{ $field }}" id="{{ $field }}" class="form-control">{{ old($field, $product->$field) }}</textarea>
                    @else
                        <input name="{{ $field }}" id="{{ $field }}" class="form-control"
                            value="{{ old($field, $product->$field ?? ($field === 'display_order' ? 0 : '')) }}"
                            type="{{ $field === 'display_order' ? 'number' : 'text' }}"
                            @if ($field !== 'icon') required @endif>
                    @endif
                    @error($field)<p class="text-danger">{{ $message }}</p>@enderror
                </div>
            </div>
        @endforeach
        <a class="btn btn-outline-secondary" href="{{ route('admin.products') }}">Cancel</a>
        <button class="btn btn-dark round" type="submit">Save product</button>
    </form>
@elseif (isset($product))
    <dl>
        <dt>Code</dt><dd>{{ $product->code }}</dd>
        <dt>Description</dt><dd>{{ $product->description ?: 'No description' }}</dd>
        <dt>Status</dt><dd>{{ $product->active ? 'Active' : 'Inactive' }}</dd>
        <dt>Display order</dt><dd>{{ $product->display_order }}</dd>
        <dt>Plans</dt><dd>{{ $product->plans->pluck('name')->join(', ') ?: 'None' }}</dd>
        <dt>Features</dt><dd>{{ $product->features->pluck('name')->join(', ') ?: 'None' }}</dd>
    </dl>
    <a class="btn btn-dark round" href="{{ route('admin.products.edit', $product) }}">Edit product</a>
@else
    <div class="table-responsive">
        <table class="table table-striped table-bordered">
            <thead><tr><th>Product name</th><th>Code</th><th>Features</th><th>Plans</th><th>Status</th><th>Actions</th></tr></thead>
            <tbody>
                @forelse ($products as $item)
                    <tr>
                        <th scope="row">{{ $item->name }}</th>
                        <td>{{ $item->code }}</td>
                        <td>{{ $item->features_count }}</td>
                        <td>{{ $item->plans_count }}</td>
                        <td>{{ $item->active ? 'Active' : 'Inactive' }}</td>
                        <td>
                            <a href="{{ route('admin.products.show', $item) }}">View</a>
                            <a href="{{ route('admin.products.edit', $item) }}">Edit</a>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="6">No products configured.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <a class="btn btn-dark round" href="{{ route('admin.products.create') }}">Add product</a>
@endif
@endsection
