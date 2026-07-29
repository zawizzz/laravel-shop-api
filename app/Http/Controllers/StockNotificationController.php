<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Resources\StockNotificationRequestResource;
use App\Models\Product;
use App\Models\StockNotificationRequest;
use App\Support\ApiResponse;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\ValidationException;

/**
 * Lets a user ask to be told when an out-of-stock product returns.
 *
 * Subscriptions are per (user, product) and the database enforces that with a
 * unique index, so no amount of repeated tapping produces a second request —
 * and therefore no amount of it produces a second notification.
 */
class StockNotificationController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $subscriptions = $request->user()
            ->stockNotificationRequests()
            ->with('product')
            ->latest('id')
            ->paginate(15);

        return StockNotificationRequestResource::collection($subscriptions);
    }

    public function store(Request $request, Product $product): JsonResponse
    {
        if ($product->isInStock()) {
            // Nothing to wait for. Reported as a validation failure so the
            // client gets a specific reason rather than a bare 400.
            throw ValidationException::withMessages([
                'product' => ['This product is already in stock.'],
            ]);
        }

        $subscription = StockNotificationRequest::firstOrNew([
            'user_id' => $request->user()->id,
            'product_id' => $product->id,
        ]);

        if ($subscription->exists && $subscription->isPending()) {
            // Already waiting. Answered as success rather than as a conflict:
            // the caller wanted to be notified, and they will be.
            return ApiResponse::success(
                new StockNotificationRequestResource($subscription),
                'You are already on the list for this product.',
            );
        }

        if ($subscription->exists) {
            // Subscribed before and already notified. Reopening the request
            // starts a new cycle, which is what stops the fresh notification
            // from being mistaken for a retry of the old one.
            $subscription->forceFill([
                'notified_at' => null,
                'cycle' => $subscription->cycle + 1,
            ]);
        }

        try {
            $subscription->save();
        } catch (UniqueConstraintViolationException) {
            // Two identical requests arrived at once and the other one won.
            // The user is on the list either way, which is all they asked for.
            $subscription = StockNotificationRequest::query()
                ->where('user_id', $request->user()->id)
                ->where('product_id', $product->id)
                ->sole();
        }

        return ApiResponse::created(
            new StockNotificationRequestResource($subscription),
            'We will let you know when this product is back in stock.',
        );
    }

    public function destroy(Request $request, Product $product): JsonResponse
    {
        $subscription = StockNotificationRequest::query()
            ->where('user_id', $request->user()->id)
            ->where('product_id', $product->id)
            ->first();

        if ($subscription === null) {
            return ApiResponse::error('You are not on the list for this product.', 404);
        }

        $subscription->delete();

        return ApiResponse::message('You will no longer be notified about this product.');
    }
}
