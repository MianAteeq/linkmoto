<?php

namespace Modules\Admin\Http\Controllers\Admin;

use App\Models\Commercial\Product;
use App\Models\Commercial\Feature;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

class CommercialProductController
{
    public function features()
    {
        return view('admin::admin.products.feature-list', [
            'features' => Feature::with('products')->orderBy('category')->orderBy('name')->get(),
        ]);
    }

    public function index()
    {
        return view('admin::admin.products.commercial', [
            'products' => Product::withCount(['features', 'plans'])->orderBy('display_order')->orderBy('id')->get(),
        ]);
    }

    public function create()
    {
        return $this->edit(new Product());
    }

    public function show(Product $product)
    {
        return view('admin::admin.products.commercial', ['product' => $product->load(['features', 'plans'])]);
    }

    public function edit(Product $product)
    {
        return view('admin::admin.products.commercial', ['product' => $product, 'editing' => true]);
    }

    public function store(Request $request)
    {
        return $this->update($request, new Product());
    }

    public function update(Request $request, Product $product)
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:100', 'regex:/^[a-z][a-z0-9_]*$/',
                Rule::unique('commercial_products')->ignore($product->id)],
            'name' => 'required|string|max:255',
            'description' => 'nullable|string|max:5000',
            'icon' => 'nullable|string|max:255',
            'display_order' => 'required|integer|min:0|max:100000',
        ]);

        if ($product->exists && $product->code !== $data['code'] && $product->plans()->exists()) {
            return back()->withInput()->withErrors(['code' => 'The product code is in use by a plan.']);
        }

        $product->fill($data)->save();
        Log::info('Commercial product saved', ['product_id' => $product->id, 'admin_id' => auth('admin')->id()]);

        return redirect()->route('admin.products.show', $product)->with('success', 'Product saved.');
    }
}
