<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Events\OrderStatusChanged;
use App\Notifications\OrderStatusUpdated;
use App\Services\NotificationDispatcher;
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Tells the order's owner — and only the owner — that its status moved.
 *
 * Queued, so the admin's response is not waiting on an SMS gateway, and held
 * until the transaction commits, so a rollback cannot leave a customer told
 * their order shipped when it did not.
 */
class NotifyCustomerOfOrderStatus implements ShouldHandleEventsAfterCommit, ShouldQueue
{
    use InteractsWithQueue;

    public int $tries = 3;

    public function __construct(private readonly NotificationDispatcher $dispatcher) {}

    public function handle(OrderStatusChanged $event): void
    {
        $owner = $event->order->user;

        if ($owner === null) {
            return;
        }

        /*
         * Keyed by the history row, which exists once per change that actually
         * happened. A retried job finds the key already claimed and sends
         * nothing; a genuine second transition writes a new history row and so
         * gets a new key.
         */
        $this->dispatcher->sendOnce(
            $owner,
            new OrderStatusUpdated($event->order, $event->history),
            "order.status_changed:history:{$event->history->id}",
        );
    }
}
