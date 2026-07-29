<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\Order\StoreOrderRequest;
use App\Http\Resources\OrderResource;
use App\Services\OrderService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;

class OrderController extends Controller
{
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
