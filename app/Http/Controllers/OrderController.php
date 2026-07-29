<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\Order\IndexOrderRequest;
use App\Http\Requests\Order\StoreOrderRequest;
use App\Http\Resources\OrderResource;
use App\Models\Order;
use App\Services\OrderService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class OrderController extends Controller
{
    /**
     * A customer's own orders, or every order for an admin.
     *
     * The scoping happens in the query rather than by filtering results after
     * the fact, so a customer's pagination counts and totals describe their
     * own orders and nobody else's.
     */
    public function index(IndexOrderRequest $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', Order::class);

        $user = $request->user();

        $orders = Order::query()
            ->unless($user->is_admin, fn ($query) => $query->where('user_id', $user->id))
            ->when(
                $user->is_admin && $request->filled('user_id'),
                fn ($query) => $query->where('user_id', $request->integer('user_id')),
            )
            ->when($request->filled('status'), fn ($query) => $query->where('status', $request->string('status')))
            ->when($request->filled('placed_after'), fn ($query) => $query->where('created_at', '>=', $request->date('placed_after')))
            ->when($request->filled('placed_before'), fn ($query) => $query->where('created_at', '<=', $request->date('placed_before')))
            ->with('items')
            // Only an admin is shown who placed an order; a customer already
            // knows, and loading it would put another user's details on the
            // wire for no reason.
            ->when($user->is_admin, fn ($query) => $query->with('user'))
            ->orderBy(
                $request->string('sort')->toString() ?: 'created_at',
                $request->string('direction')->toString() ?: 'desc',
            )
            ->orderBy('id', 'desc')
            ->paginate($request->integer('per_page') ?: config('shop.orders.per_page'))
            ->withQueryString();

        return OrderResource::collection($orders);
    }

    public function show(Request $request, Order $order): JsonResponse
    {
        // OrderPolicy denies as not-found, so someone probing ids cannot tell
        // an order that is not theirs from one that does not exist.
        $this->authorize('view', $order);

        $order->load('items');

        if ($request->user()->is_admin) {
            $order->load('user');
        }

        return ApiResponse::success(new OrderResource($order));
    }

    public function store(StoreOrderRequest $request, OrderService $orders): JsonResponse
    {
        $placement = $orders->place(
            $request->user(),
            $request->lines(),
            $request->idempotencyKey(),
        );

        // A replayed Idempotency-Key returns the original order with 200
        // rather than 201: nothing was created this time round.
        return $placement->wasCreated
            ? ApiResponse::created(new OrderResource($placement->order), 'Order placed.')
            : ApiResponse::success(
                new OrderResource($placement->order),
                'This order has already been placed.',
            );
    }
}
