<?php

namespace App\Http\Resources;

use App\Models\Sale;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Sale */
class SaleResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'number' => $this->number,
            'date' => fmt_datetime($this->sold_at),
            'customer' => $this->customer?->name ?? 'Walk-in Customer',
            'staff' => $this->user->name,
            'total' => money($this->total),
            'methods' => $this->payments->pluck('method')->unique()->implode(', '),
            'status' => $this->status === 'completed' ? $this->payment_status : $this->status,
        ];
    }
}
