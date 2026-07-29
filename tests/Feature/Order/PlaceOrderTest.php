<?php

declare(strict_types=1);

namespace Tests\Feature\Order;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PlaceOrderTest extends TestCase
{
    use RefreshDatabase;

    private function product(int $stock = 10, float $price = 100.00): Product
    {
        return Product::factory()->withStock($stock)->priced($price)->createQuietly();
    }

    // -- Placing an order ----------------------------------------------------

    public function test_a_user_can_place_an_order(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $product = $this->product(stock: 10, price: 25.50);

        $this->postJson('/api/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
        ])
            ->assertCreated()
            ->assertJsonPath('message', 'Order placed.')
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.total', '51.00')
            ->assertJsonPath('data.items.0.quantity', 2)
            ->assertJsonPath('data.items.0.unit_price', '25.50')
            ->assertJsonPath('data.items.0.line_total', '51.00');
    }

    public function test_placing_an_order_deducts_stock(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $product = $this->product(stock: 10);

        $this->postJson('/api/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 3]],
        ])->assertCreated();

        $this->assertSame(7, $product->fresh()->stock);
    }

    public function test_an_order_can_contain_several_products(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $kettle = $this->product(stock: 5, price: 300.00);
        $toaster = $this->product(stock: 5, price: 150.50);

        $this->postJson('/api/orders', [
            'items' => [
                ['product_id' => $kettle->id, 'quantity' => 2],
                ['product_id' => $toaster->id, 'quantity' => 1],
            ],
        ])
            ->assertCreated()
            ->assertJsonCount(2, 'data.items')
            ->assertJsonPath('data.total', '750.50');

        $this->assertSame(3, $kettle->fresh()->stock);
        $this->assertSame(4, $toaster->fresh()->stock);
    }

    public function test_an_order_belongs_to_the_user_who_placed_it(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $product = $this->product();

        $this->postJson('/api/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ])->assertCreated();

        $this->assertSame($user->id, Order::sole()->user_id);
    }

    public function test_a_new_order_starts_as_pending(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $product = $this->product();

        $this->postJson('/api/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ])->assertCreated();

        $this->assertSame(OrderStatus::Pending, Order::sole()->status);
    }

    public function test_the_line_records_the_price_at_the_time_of_ordering(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $product = $this->product(stock: 10, price: 100.00);

        $this->postJson('/api/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ])->assertCreated();

        $product->forceFill(['price' => '999.00', 'title' => 'Renamed'])->save();

        $item = Order::sole()->items()->sole();

        // Repricing a product must not rewrite what a customer already paid.
        $this->assertSame('100.00', (string) $item->unit_price);
        $this->assertNotSame('Renamed', $item->product_title);
        $this->assertSame('100.00', (string) Order::sole()->total);
    }

    public function test_an_order_can_still_be_read_after_its_product_is_deleted(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $product = $this->product();

        $this->postJson('/api/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ])->assertCreated();

        $product->delete();

        $item = Order::sole()->items()->sole();

        $this->assertSame($product->title, $item->product_title);
    }

    public function test_placing_an_order_requires_authentication(): void
    {
        $product = $this->product();

        $this->postJson('/api/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ])->assertUnauthorized();

        $this->assertDatabaseCount('orders', 0);
    }

    // -- Stock refusals ------------------------------------------------------

    public function test_an_order_for_more_than_is_available_is_refused(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $product = $this->product(stock: 2);

        $response = $this->postJson('/api/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 5]],
        ])
            ->assertStatus(422)
            ->assertJsonPath('message', 'One or more products do not have enough stock.');

        // The error is keyed by the line's position in the submitted basket,
        // so the client can point at the right row.
        $this->assertSame(
            ["{$product->title} only has 2 left, but 5 were requested."],
            $response->json('errors')['items.0.quantity'],
        );
    }

    public function test_a_refused_order_changes_nothing_at_all(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $available = $this->product(stock: 10);
        $scarce = $this->product(stock: 1);

        $this->postJson('/api/orders', [
            'items' => [
                ['product_id' => $available->id, 'quantity' => 5],
                ['product_id' => $scarce->id, 'quantity' => 3],
            ],
        ])->assertStatus(422);

        // All or nothing: the affordable line must not have been taken.
        $this->assertSame(10, $available->fresh()->stock);
        $this->assertSame(1, $scarce->fresh()->stock);
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('order_items', 0);
    }

    public function test_every_unavailable_line_is_reported_at_once(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $first = $this->product(stock: 1);
        $second = $this->product(stock: 0);

        $this->postJson('/api/orders', [
            'items' => [
                ['product_id' => $first->id, 'quantity' => 4],
                ['product_id' => $second->id, 'quantity' => 1],
            ],
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['items.0.quantity', 'items.1.quantity']);
    }

    public function test_an_out_of_stock_product_cannot_be_ordered(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $product = Product::factory()->outOfStock()->createQuietly();

        $this->postJson('/api/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ])->assertStatus(422);

        $this->assertDatabaseCount('orders', 0);
    }

    public function test_the_last_unit_can_be_ordered(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $product = $this->product(stock: 3);

        $this->postJson('/api/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 3]],
        ])->assertCreated();

        $this->assertSame(0, $product->fresh()->stock);
    }

    // -- Validation ----------------------------------------------------------

    public function test_an_order_needs_at_least_one_line(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/orders', [])
            ->assertStatus(422)
            ->assertJsonValidationErrors('items');

        $this->postJson('/api/orders', ['items' => []])
            ->assertStatus(422)
            ->assertJsonValidationErrors('items');
    }

    public function test_quantities_must_be_positive_whole_numbers(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $product = $this->product();

        foreach ([0, -1, 'two', 1.5] as $quantity) {
            $this->postJson('/api/orders', [
                'items' => [['product_id' => $product->id, 'quantity' => $quantity]],
            ])
                ->assertStatus(422)
                ->assertJsonValidationErrors('items.0.quantity');
        }

        $this->assertDatabaseCount('orders', 0);
    }

    public function test_an_unknown_product_is_rejected(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/orders', [
            'items' => [['product_id' => 999, 'quantity' => 1]],
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('items.0.product_id');
    }

    public function test_a_deleted_product_cannot_be_ordered(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $product = $this->product();
        $product->delete();

        // `exists:products,id` on its own would happily match this row.
        $this->postJson('/api/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('items.0.product_id');
    }

    public function test_the_same_product_cannot_appear_on_two_lines(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $product = $this->product(stock: 10);

        $this->postJson('/api/orders', [
            'items' => [
                ['product_id' => $product->id, 'quantity' => 1],
                ['product_id' => $product->id, 'quantity' => 2],
            ],
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('items.0.product_id');

        $this->assertSame(10, $product->fresh()->stock);
    }

    // -- Idempotency ---------------------------------------------------------

    public function test_replaying_a_request_with_the_same_key_returns_the_original_order(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $product = $this->product(stock: 10);

        $payload = ['items' => [['product_id' => $product->id, 'quantity' => 2]]];
        $headers = ['Idempotency-Key' => 'basket-8f2a1c'];

        $first = $this->postJson('/api/orders', $payload, $headers)->assertCreated();

        $second = $this->postJson('/api/orders', $payload, $headers)
            ->assertOk()
            ->assertJsonPath('message', 'This order has already been placed.');

        $this->assertSame($first->json('data.id'), $second->json('data.id'));
        $this->assertDatabaseCount('orders', 1);

        // Crucially, the stock was only taken once.
        $this->assertSame(8, $product->fresh()->stock);
    }

    public function test_different_keys_place_different_orders(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $product = $this->product(stock: 10);

        $payload = ['items' => [['product_id' => $product->id, 'quantity' => 1]]];

        $this->postJson('/api/orders', $payload, ['Idempotency-Key' => 'one'])->assertCreated();
        $this->postJson('/api/orders', $payload, ['Idempotency-Key' => 'two'])->assertCreated();

        $this->assertDatabaseCount('orders', 2);
        $this->assertSame(8, $product->fresh()->stock);
    }

    public function test_two_users_may_use_the_same_key(): void
    {
        $product = $this->product(stock: 10);
        $payload = ['items' => [['product_id' => $product->id, 'quantity' => 1]]];

        Sanctum::actingAs(User::factory()->create());
        $this->postJson('/api/orders', $payload, ['Idempotency-Key' => 'basket-1'])->assertCreated();

        Sanctum::actingAs(User::factory()->create());
        $this->postJson('/api/orders', $payload, ['Idempotency-Key' => 'basket-1'])->assertCreated();

        // Keys are scoped per user; one customer's key must never block or
        // expose another's order.
        $this->assertDatabaseCount('orders', 2);
    }

    public function test_omitting_the_key_places_a_new_order_every_time(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $product = $this->product(stock: 10);

        $payload = ['items' => [['product_id' => $product->id, 'quantity' => 1]]];

        $this->postJson('/api/orders', $payload)->assertCreated();
        $this->postJson('/api/orders', $payload)->assertCreated();

        $this->assertDatabaseCount('orders', 2);
    }

    public function test_a_malformed_idempotency_key_is_rejected(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $product = $this->product();

        $payload = ['items' => [['product_id' => $product->id, 'quantity' => 1]]];

        $this->postJson('/api/orders', $payload, ['Idempotency-Key' => str_repeat('a', 65)])
            ->assertStatus(422)
            ->assertJsonValidationErrors('idempotency_key');

        $this->postJson('/api/orders', $payload, ['Idempotency-Key' => 'has spaces'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('idempotency_key');
    }

    public function test_a_failed_order_does_not_burn_its_idempotency_key(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $product = $this->product(stock: 1);
        $headers = ['Idempotency-Key' => 'retry-me'];

        $this->postJson('/api/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 5]],
        ], $headers)->assertStatus(422);

        // The first attempt rolled back entirely, so the key is still free and
        // the customer can retry with a quantity that fits.
        $this->postJson('/api/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ], $headers)->assertCreated();

        $this->assertDatabaseCount('orders', 1);
    }
}
