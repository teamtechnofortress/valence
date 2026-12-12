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
}
