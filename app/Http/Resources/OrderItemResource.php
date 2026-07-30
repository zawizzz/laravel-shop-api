<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\OrderItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin OrderItem
 */
class OrderItemResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'product_id' => $this->product_id,

            // The snapshot taken when the order was placed, not the product's
            // current title and price.
            'product_title' => $this->product_title,
            'unit_price' => (string) $this->unit_price,

            // False once the product has been delisted. The line above still
            // reads correctly; this says whether `product_id` can be followed.
            'product_available' => $this->productIsAvailable(),

            'quantity' => $this->quantity,
            'line_total' => (string) $this->line_total,
        ];
    }
}
