<?php

namespace App\Http\Controllers;

use App\Models\Brand;
use App\Services\ActivityLogger;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Brands — /brands/manage (spec Section 9). */
class BrandController extends Controller
{
    public function index(Request $request)
    {
        $brands = Brand::withCount('products')
            ->when($request->filled('q'), fn ($q) => $q->where('name', 'like', '%'.$request->input('q').'%'))
            ->orderBy('name')->get();

        return view('brands.manage', ['brands' => $brands]);
    }

    public function store(Request $request)
    {
        $brand = Brand::create($this->validated($request, null));
        ActivityLogger::log('create', 'Brands', "Added brand {$brand->name}");

        return back()->with('success', "Brand “{$brand->name}” added.");
    }

    public function update(Request $request, Brand $brand)
    {
        $brand->update($this->validated($request, $brand));
        ActivityLogger::log('update', 'Brands', "Updated brand {$brand->name}");

        return back()->with('success', 'Brand updated.');
    }

    public function destroy(Brand $brand)
    {
        if ($brand->products()->exists()) {
            return back()->withErrors(['brand' => 'Cannot delete a brand that still has products.']);
        }
        $name = $brand->name;
        $brand->delete();
        ActivityLogger::log('delete', 'Brands', "Deleted brand {$name}");

        return back()->with('success', 'Brand removed.');
    }

    private function validated(Request $request, ?Brand $editing): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:150', Rule::unique('brands', 'name')
                ->where('business_id', $request->user()->business_id)
                ->ignore($editing?->id)],
        ]);
    }
}
