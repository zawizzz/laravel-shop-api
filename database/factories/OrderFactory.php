<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Order>
 */
class OrderFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'status' => OrderStatus::Pending,
            'total' => '0.00',
            'idempotency_key' => null,
        ];
    }

    public function status(OrderStatus $status): static
    {
        return $this->state(fn (array $attributes) => ['status' => $status]);
    }

    /**
     * Attaches a line and keeps the order total consistent with it, so tests
     * do not have to hand-maintain arithmetic that the service normally owns.
     */
    public function withItem(?Product $product = null, int $quantity = 1): static
    {
        return $this->afterCreating(function (Order $order) use ($product, $quantity) {
            $product ??= Product::factory()->createQuietly();

            $order->items()->create([
                'product_id' => $product->id,
                'product_title' => $product->title,
                'unit_price' => $product->price,
                'quantity' => $quantity,
                'line_total' => number_format((float) $product->price * $quantity, 2, '.', ''),
            ]);

            $order->forceFill([
                'total' => number_format((float) $order->items()->sum('line_total'), 2, '.', ''),
            ])->save();
        });
    }
}
