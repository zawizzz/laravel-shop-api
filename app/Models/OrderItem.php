<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['product_id', 'product_title', 'unit_price', 'quantity', 'line_total'])]
class OrderItem extends Model
{
    protected function casts(): array
    {
        return [
            'unit_price' => 'decimal:2',
            'line_total' => 'decimal:2',
            'quantity' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Order, self>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * The live product, which may since have been renamed, repriced or
     * deleted. Use the snapshot columns on this row for anything the customer
     * should see about what they bought.
     *
     * @return BelongsTo<Product, self>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    /**
     * Whether `product_id` still points at something a client can open.
     *
     * The snapshot columns keep this line readable forever, but the reference
     * dies when an admin delists the product — and without being told, a
     * client would render the title as a link straight to a 404.
     *
     * Requires the `product` relation to be loaded; strict mode turns a
     * missing eager-load into an exception rather than a silent N+1.
     */
    public function productIsAvailable(): bool
    {
        return $this->product !== null && ! $this->product->trashed();
    }
}
