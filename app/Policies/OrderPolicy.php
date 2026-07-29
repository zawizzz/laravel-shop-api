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

    /**
     * Admin-only, and a plain 403.
     *
     * Unlike `view`, this denial leaks nothing: a customer is refused for
     * every order in the store, including their own, so the response says
     * nothing about whether this particular order exists.
     */
    public function updateStatus(User $user, Order $order): bool
    {
        return $user->is_admin;
    }

    /**
     * The trail is visible to whoever can see the order itself.
     */
    public function viewHistory(User $user, Order $order): Response
    {
        return $this->view($user, $order);
    }
}
