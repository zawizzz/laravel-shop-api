<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Events\ProductRestocked;
use App\Models\StockNotificationRequest;
use App\Notifications\ProductBackInStock;
use App\Services\NotificationDispatcher;
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Tells the people who asked — and nobody else — that a product is available
 * again.
 *
 * Unlike NotifyUsersOfNewProduct this does not touch the users table at all.
 * It walks the outstanding requests for this one product, which is what keeps
 * the notification confined to users who actually subscribed.
 *
 * Held until the surrounding transaction commits: an order that is rolled back
 * after touching stock must not leave a "back in stock" message behind.
 */
class NotifySubscribersOfRestock implements ShouldHandleEventsAfterCommit, ShouldQueue
{
    use InteractsWithQueue;

    private const CHUNK_SIZE = 500;

    public int $tries = 3;

    public function __construct(private readonly NotificationDispatcher $dispatcher) {}

    public function handle(ProductRestocked $event): void
    {
        $product = $event->product;
        $notification = new ProductBackInStock($product);

        StockNotificationRequest::query()
            ->where('product_id', $product->id)
            ->pending()
            ->with('user')
            // chunkById walks by primary key, so rows dropping out of the
            // `pending` filter as they are marked below cannot make the cursor
            // skip anything.
            ->chunkById(self::CHUNK_SIZE, function ($requests) use ($notification) {
                foreach ($requests as $request) {
                    $this->dispatcher->sendOnce($request->user, $notification, $request->dedupeKey());

                    // Marked whether or not this attempt did the sending: a
                    // false return means an earlier attempt already sent it,
                    // and the request is fulfilled either way.
                    $request->forceFill(['notified_at' => now()])->save();
                }
            });
    }
}
