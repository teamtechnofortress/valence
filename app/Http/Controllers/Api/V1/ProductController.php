<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\ProductController as WebProductController;
use App\Http\Resources\ProductResource;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/** Products on the phone: view, add and edit, with the website's rules. */
class ProductController extends WebProductController
{
    public function list(Request $request): JsonResponse
    {
        $products = Product::with(['category', 'variants'])->search($request->string('q')->value())
            ->when($request->integer('category'), fn ($query, $category) => $query->where('category_id', $category))
            ->when($request->query('status') === 'low', fn ($query) => $query->lowStock())
            ->orderBy('name')->orderBy('id')->paginate(25);

        return ProductResource::collection($products)->additional([
            'categories' => Category::where('type', 'product')->orderBy('name')->get(['id', 'name']),
            'units' => config('wholesale.product_units'),
            'bulk_units' => config('wholesale.bulk_units'),
        ])->response();
    }

    public function add(Request $request): JsonResponse
    {
        return (new ProductResource($this->createFrom($request)))->response()->setStatusCode(201);
    }

    public function detail(Request $request, Product $product): JsonResponse
    {
        $product->load(['category', 'variants']);

        return response()->json(['data' => (new ProductResource($product))->resolve($request) + [
            'description' => $product->description,
            'category_id' => $product->category_id,
            'status' => $product->status,
            'has_variants' => (bool) $product->has_variants,
            'cost_input' => Money::toInput($product->cost),
            'price_input' => Money::toInput($product->selling_price),
            'stock_input' => (string) (float) $product->stock,
            'minimum_input' => (string) (float) $product->min_stock_level,
            'expiry_date' => $product->expiry_date ? Carbon::parse($product->expiry_date)->toDateString() : '',
            'can_set_stock' => $this->maySetStock($request),
            'variants' => $product->variants->map(fn (ProductVariant $variant) => [
                'id' => $variant->id,
                'label' => $variant->label(),
                'barcode' => $variant->barcode,
                'cost_input' => Money::toInput($variant->cost),
                'price_input' => Money::toInput($variant->selling_price),
                'stock_input' => (string) (float) $variant->stock,
            ])->values(),
        ]]);
    }

    /**
     * The phone sends only what was changed. Everything else is filled in from the product as it
     * is now, so bulk prices are not wiped and stock sold meanwhile is not typed back over.
     */
    public function change(Request $request, Product $product): JsonResponse
    {
        $product->load(['variants', 'bulkPrices']);

        $request->merge($request->all() + [
            'name' => $product->name,
            'sku' => $product->sku,
            'barcode' => $product->barcode,
            'description' => $product->description,
            'unit' => $product->unit,
            'cost' => Money::toInput($product->cost),
            'selling_price' => Money::toInput($product->selling_price),
            'stock' => (string) (float) $product->stock,
            'min_stock_level' => (string) (float) $product->min_stock_level,
            'status' => $product->status,
            'category_id' => $product->category_id,
            'crate_type_id' => $product->crate_type_id,
            'allow_bulk_sale' => (bool) $product->allow_bulk_sale,
            'expiry_date' => $product->expiry_date ? Carbon::parse($product->expiry_date)->toDateString() : null,
            'bulk_unit' => $product->bulkPrices->pluck('bulk_unit')->all(),
            'units_per_bulk' => $product->bulkPrices->pluck('units_per_bulk')->all(),
            'bulk_price' => $product->bulkPrices->map(fn ($tier) => Money::toInput($tier->price))->all(),
        ]);

        $sent = (array) $request->input('variants', []);
        $request->merge(['variants' => $product->variants->mapWithKeys(fn (ProductVariant $variant) => [
            $variant->id => (array) ($sent[$variant->id] ?? []) + [
                'cost' => Money::toInput($variant->cost),
                'selling_price' => Money::toInput($variant->selling_price),
                'barcode' => $variant->barcode,
                'stock' => (string) (float) $variant->stock,
            ],
        ])->all()]);

        $this->updateFrom($request, $product);

        return (new ProductResource($product->load('category')))->response();
    }

    /** A picture taken or chosen on the phone. It is the same file the website shows. */
    public function picture(Request $request, Product $product): JsonResponse
    {
        $request->validate(['image' => ['required', 'file', 'mimes:jpg,jpeg,png,gif,webp', 'max:5120']], [
            'image.uploaded' => 'The picture could not be uploaded. It may be larger than the server allows.',
            'image.mimes' => 'The picture must be a JPEG, PNG, GIF or WebP file.',
            'image.max' => 'The picture must be 5MB or smaller.',
        ]);
        $product->update(['image_url' => $this->storeImage($request->file('image'), $request->user()->business_id)]);

        return (new ProductResource($product->load('category')))->response();
    }
}
