<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Events\ProductCreated;
use App\Models\User;
use App\Notifications\NewProductAvailable;
use App\Services\NotificationDispatcher;
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Announces a new product to every user.
 *
 * Queued, because the admin creating the product should get their 201 back
 * before this runs — and because a store with ten thousand customers must not
 * turn one INSERT into ten thousand synchronous sends.
 *
 * If this fails, the product still exists. Notifying is a consequence of
 * creating a product, not a condition of it.
 *
 * ShouldHandleEventsAfterCommit holds the job back until the surrounding
 * transaction commits, so a rollback cannot leave customers told about a
 * product that no longer exists.
 */
class NotifyUsersOfNewProduct implements ShouldHandleEventsAfterCommit, ShouldQueue
{
    use InteractsWithQueue;

    /**
     * Users are walked in chunks so the whole table is never held in memory.
     */
    private const CHUNK_SIZE = 500;

    public int $tries = 3;

    public function __construct(private readonly NotificationDispatcher $dispatcher) {}

    public function handle(ProductCreated $event): void
    {
        $product = $event->product;
        $notification = new NewProductAvailable($product);

        User::query()
            // Whoever added the product already knows. Announcing their own
            // action back to them is noise, not news.
            ->when($event->actorId !== null, fn ($query) => $query->whereKeyNot($event->actorId))
            ->orderBy('id')
            ->chunkById(self::CHUNK_SIZE, function ($users) use ($product, $notification) {
                foreach ($users as $user) {
                    // Keyed by product and user, so a retry after a failure
                    // part way through picks up where it left off instead of
                    // notifying the earlier chunks all over again.
                    $this->dispatcher->sendOnce(
                        $user,
                        $notification,
                        "product.created:{$product->id}:user:{$user->id}",
                    );
                }
            });
    }
}
