<?php

declare(strict_types=1);

namespace App\Observers;

use App\Events\ProductCreated;
use App\Events\ProductRestocked;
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
    /*
     * Deliberately NOT $afterCommit.
     *
     * Deferring the observer itself would run `updated` after Eloquent has
     * called syncOriginal(), by which point getOriginal('stock') returns the
     * new value and the zero-to-positive edge below is undetectable.
     *
     * The guarantee that nothing is announced until the transaction commits is
     * still there — it lives on the listeners, which implement
     * ShouldHandleEventsAfterCommit. The observer notices the change
     * immediately; the notification job is only queued once the change is
     * real.
     */

    public function created(Product $product): void
    {
        // The acting user is captured here rather than in the listener,
        // because by the time a queued job runs there is no authenticated
        // request left to ask. Null when nobody is signed in, which is the
        // case for a seeder, a console command or a test.
        ProductCreated::dispatch($product, auth()->id());
    }

    public function updated(Product $product): void
    {
        if ($this->cameBackIntoStock($product)) {
            ProductRestocked::dispatch($product);
        }
    }

    /**
     * Specifically the zero-to-positive edge, not any stock increase. Topping
     * a product up from 3 to 30 is not news to anyone who was waiting for it,
     * because it never became unavailable.
     *
     * Catching it here rather than in the controller means it also fires when
     * a cancelled order returns the last unit, which is just as much a restock
     * from a waiting customer's point of view.
     */
    private function cameBackIntoStock(Product $product): bool
    {
        return $product->wasChanged('stock')
            && (int) $product->getOriginal('stock') === 0
            && $product->stock > 0
            // A delisted product is not news. Its stock can still move — a
            // cancelled order returns units to it — but nobody can view or
            // order it, so telling the waiting list to hurry would send them
            // to a 404.
            && ! $product->trashed();
    }
}
