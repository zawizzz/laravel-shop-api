<?php

declare(strict_types=1);

namespace App\Events;

use App\Models\Product;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Raised when a product's stock rises from zero, whether an admin restocked it
 * or a cancelled order returned the last unit.
 */
class ProductRestocked
{
    use Dispatchable, SerializesModels;

    public function __construct(public readonly Product $product) {}
}
