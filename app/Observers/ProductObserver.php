<?php

declare(strict_types=1);

namespace App\Observers;

use App\Events\ProductCreated;
use App\Models\Product;

/**
 * Watches the catalogue and turns model changes into domain events.
 *
 * The observer deliberately does no work itself. Its job is to notice that
 * something happened and say so; deciding who cares is the listeners' problem.
 * That keeps ProductController free of notification code and means a product
 * created by a seeder, a console command or a test goes through exactly the
 * same path as one created over HTTP.
 */
class ProductObserver
{
    /**
     * Events are held until the surrounding transaction commits. A listener
     * that fired mid-transaction could read — or notify about — a product that
     * a later rollback erases.
     */
    public bool $afterCommit = true;

    public function created(Product $product): void
    {
        ProductCreated::dispatch($product);
    }
}
