<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\ProductController as WebProductController;
use App\Http\Resources\ProductResource;
use App\Models\Category;
use App\Models\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Products on the phone: view and add, with the website's rules. */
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
