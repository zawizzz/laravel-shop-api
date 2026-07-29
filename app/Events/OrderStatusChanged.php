<?php

declare(strict_types=1);

namespace App\Events;

use App\Models\Order;
use App\Models\OrderStatusHistory;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Raised only for changes that actually happened. Re-submitting an order's
 * current status records nothing and raises nothing, so listeners never have
 * to work out whether a change was real.
 */
class OrderStatusChanged
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public readonly Order $order,
        public readonly OrderStatusHistory $history,
    ) {}
}
