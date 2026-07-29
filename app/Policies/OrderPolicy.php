<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Order;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class OrderPolicy
{
    /**
     * Everyone signed in may list orders. Which orders they actually see is
     * decided by the query in OrderController::index, not here — a policy
     * cannot scope a collection.
     */
    public function viewAny(User $user): bool
    {
        return true;
    }

    /**
     * Denied as not-found rather than forbidden.
     *
     * A 403 on someone else's order confirms that the order exists, which is
     * exactly the fact a stranger should not be able to establish by walking
     * the id space. To an unauthorised caller, an order that is not theirs is
     * indistinguishable from one that was never placed.
     */
    public function view(User $user, Order $order): Response
    {
        return $user->is_admin || $order->user_id === $user->id
            ? Response::allow()
            : Response::denyAsNotFound();
    }
}
