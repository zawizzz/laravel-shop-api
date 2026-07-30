<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\OrderStatus;
use App\Events\OrderStatusChanged;
use App\Exceptions\InvalidStatusTransitionException;
use App\Models\Order;
use App\Models\OrderStatusHistory;
use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Moves an order through its lifecycle, recording every step.
 */
class OrderStatusService
{
    /**
     * @return OrderStatusHistory|null null when the order was already in the
     *                                 requested status and nothing happened
     */
    public function change(Order $order, OrderStatus $target, ?User $actor = null): ?OrderStatusHistory
    {
        $history = DB::transaction(function () use ($order, $target, $actor) {
            /*
             * Re-read under a row lock rather than trusting the model the
             * controller resolved. Two admins clicking at the same moment
             * would otherwise both see "pending", both consider their
             * transition legal, and both write a history row claiming to have
             * started from it.
             */
            $locked = Order::query()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();
            $current = $locked->status;

            /*
             * Setting the status it already has is not a change. No history
             * row, no event, and therefore no notification — an admin
             * double-clicking "confirmed" must not text the customer twice.
             */
            if ($current === $target) {
                return null;
            }

            if (! $current->canTransitionTo($target)) {
                throw new InvalidStatusTransitionException($current, $target);
            }

            // Before the status is written, so a failure to return stock takes
            // the whole cancellation with it rather than leaving an order
            // marked cancelled with its stock still held.
            if ($target->releasesStock()) {
                $this->returnStockToShelf($locked);
            }

            $locked->forceFill(['status' => $target])->save();

            $history = $locked->statusHistories()->create([
                'from_status' => $current,
                'to_status' => $target,
                'changed_by_user_id' => $actor?->id,
            ]);

            OrderStatusChanged::dispatch($locked, $history);

            return $history;
        });

        $order->refresh();

        return $history;
    }

    /**
     * Records the order being placed, so the trail starts where the order did.
     *
     * Not a transition — there is no previous status — which is why
     * `from_status` is null and no OrderStatusChanged event is raised.
     */
    public function recordPlacement(Order $order, User $actor): OrderStatusHistory
    {
        return $order->statusHistories()->create([
            'from_status' => null,
            'to_status' => $order->status,
            'changed_by_user_id' => $actor->id,
        ]);
    }

    /**
     * Puts a cancelled order's units back on the shelf.
     *
     * The task does not spell this out, but an order that is cancelled while
     * still holding its stock leaves the store unable to sell goods it has.
     * Row locks are taken in primary-key order, matching OrderService, so a
     * cancellation and a purchase touching the same products cannot deadlock.
     */
    private function returnStockToShelf(Order $order): void
    {
        $items = $order->items()->get();

        if ($items->isEmpty()) {
            return;
        }

        /*
         * withTrashed, because an admin may have delisted a product while
         * orders for it were still in flight. Those units are physically
         * coming back whether or not the product is still for sale, and a
         * delisted product whose stock understates what is in the warehouse
         * would start selling short the moment it was restored.
         *
         * Without this, the soft-delete scope quietly drops the row and the
         * cancellation loses the stock.
         */
        $products = Product::withTrashed()
            ->whereIn('id', $items->pluck('product_id'))
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        foreach ($items as $item) {
            $product = $products->get($item->product_id);

            if ($product === null) {
                // Only reachable if the row were hard-deleted, which the
                // restrict-on-delete foreign key prevents while order lines
                // reference it.
                continue;
            }

            // Going from zero to positive here is a genuine restock, and the
            // product observer will announce it to anyone waiting.
            $product->forceFill(['stock' => $product->stock + $item->quantity])->save();
        }
    }
}
