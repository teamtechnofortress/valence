<?php

namespace App\Http\Resources;

use App\Models\Product;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Product */
class ProductResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'sku' => $this->sku,
            'barcode' => $this->barcode,
            'category' => $this->category?->name,
            'unit' => $this->unit,
            'stock' => $this->displayStock(),
            'cost' => money($this->cost),
            'price' => money($this->selling_price),
            'status' => $this->status,
            'image' => $this->image_url ? url($this->image_url) : null,
        ];
    }
}
