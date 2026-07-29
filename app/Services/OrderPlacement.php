<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Order;

/**
 * The outcome of a place-order attempt.
 *
 * `wasCreated` is false when an idempotency key matched an order that already
 * existed, which is how the controller knows to answer 200 rather than 201.
 */
final class OrderPlacement
{
    public function __construct(
        public readonly Order $order,
        public readonly bool $wasCreated,
    ) {}
}
