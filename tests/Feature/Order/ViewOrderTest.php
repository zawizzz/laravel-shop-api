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

class ViewOrderTest extends TestCase
{
    use RefreshDatabase;

    // -- Access control ------------------------------------------------------

    public function test_viewing_orders_requires_authentication(): void
    {
        $order = Order::factory()->create();

        $this->getJson('/api/orders')->assertUnauthorized();
        $this->getJson("/api/orders/{$order->id}")->assertUnauthorized();
    }

    public function test_a_user_sees_only_their_own_orders(): void
    {
        $mine = User::factory()->create();
        $theirs = User::factory()->create();

        Order::factory()->count(2)->create(['user_id' => $mine->id]);
        Order::factory()->count(3)->create(['user_id' => $theirs->id]);

        Sanctum::actingAs($mine);

        $response = $this->getJson('/api/orders')->assertOk();

        $this->assertCount(2, $response->json('data'));
        $this->assertSame(2, $response->json('meta.total'));
    }

    public function test_a_user_cannot_open_someone_elses_order(): void
    {
        $mine = User::factory()->create();
        $order = Order::factory()->create(['user_id' => User::factory()->create()->id]);

        Sanctum::actingAs($mine);

        // 404, not 403: a 403 would confirm the order exists, which is the one
        // thing a stranger walking the id space should not learn.
        $this->getJson("/api/orders/{$order->id}")
            ->assertNotFound()
            ->assertExactJson(['message' => 'Resource not found.']);
    }

    public function test_an_order_that_does_not_exist_looks_the_same_as_one_that_is_not_yours(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $theirs = Order::factory()->create();

        $missing = $this->getJson('/api/orders/99999')->assertNotFound();
        $forbidden = $this->getJson("/api/orders/{$theirs->id}")->assertNotFound();

        $this->assertSame($missing->json(), $forbidden->json());
    }

    public function test_a_user_can_open_their_own_order(): void
    {
        $user = User::factory()->create();
        $product = Product::factory()->withStock(5)->priced(20)->createQuietly();
        $order = Order::factory()->withItem($product, 2)->create(['user_id' => $user->id]);

        Sanctum::actingAs($user);

        $this->getJson("/api/orders/{$order->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $order->id)
            ->assertJsonPath('data.total', '40.00')
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.quantity', 2);
    }

    // -- Admin ---------------------------------------------------------------

    public function test_an_admin_sees_every_order(): void
    {
        Order::factory()->count(2)->create();
        Order::factory()->count(3)->create();

        Sanctum::actingAs(User::factory()->admin()->create());

        $this->getJson('/api/orders')
            ->assertOk()
            ->assertJsonPath('meta.total', 5);
    }

    public function test_an_admin_can_open_any_order(): void
    {
        $order = Order::factory()->create();

        Sanctum::actingAs(User::factory()->admin()->create());

        $this->getJson("/api/orders/{$order->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $order->id);
    }

    public function test_an_admin_sees_who_placed_an_order(): void
    {
        $customer = User::factory()->create(['name' => 'Sample Customer']);
        $order = Order::factory()->create(['user_id' => $customer->id]);

        Sanctum::actingAs(User::factory()->admin()->create());

        $this->getJson("/api/orders/{$order->id}")
            ->assertOk()
            ->assertJsonPath('data.user.name', 'Sample Customer');
    }

    public function test_a_customer_is_not_shown_user_details_on_their_own_order(): void
    {
        $user = User::factory()->create();
        $order = Order::factory()->create(['user_id' => $user->id]);

        Sanctum::actingAs($user);

        // They already know who they are. Leaving the relation unloaded keeps
        // the shape of a customer's payload free of account data.
        $this->getJson("/api/orders/{$order->id}")
            ->assertOk()
            ->assertJsonMissingPath('data.user');
    }

    public function test_an_admin_can_filter_by_customer(): void
    {
        $customer = User::factory()->create();
        Order::factory()->count(2)->create(['user_id' => $customer->id]);
        Order::factory()->count(3)->create();

        Sanctum::actingAs(User::factory()->admin()->create());

        $this->getJson("/api/orders?user_id={$customer->id}")
            ->assertOk()
            ->assertJsonPath('meta.total', 2);
    }

    public function test_a_customer_cannot_use_the_user_filter_to_see_other_orders(): void
    {
        $mine = User::factory()->create();
        $theirs = User::factory()->create();

        Order::factory()->create(['user_id' => $mine->id]);
        Order::factory()->count(4)->create(['user_id' => $theirs->id]);

        Sanctum::actingAs($mine);

        // The parameter is accepted and ignored; the query is already pinned
        // to the caller, so it cannot widen the result set.
        $this->getJson("/api/orders?user_id={$theirs->id}")
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', Order::where('user_id', $mine->id)->sole()->id);
    }

    // -- Filtering, sorting, pagination -------------------------------------

    public function test_orders_can_be_filtered_by_status(): void
    {
        $user = User::factory()->create();

        Order::factory()->count(2)->status(OrderStatus::Pending)->create(['user_id' => $user->id]);
        Order::factory()->status(OrderStatus::Shipped)->create(['user_id' => $user->id]);

        Sanctum::actingAs($user);

        $this->getJson('/api/orders?status=shipped')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.status', 'shipped');
    }

    public function test_orders_can_be_sorted(): void
    {
        $user = User::factory()->create();

        Order::factory()->create(['user_id' => $user->id, 'total' => '30.00']);
        Order::factory()->create(['user_id' => $user->id, 'total' => '10.00']);
        Order::factory()->create(['user_id' => $user->id, 'total' => '20.00']);

        Sanctum::actingAs($user);

        $this->assertSame(
            ['10.00', '20.00', '30.00'],
            $this->getJson('/api/orders?sort=total&direction=asc')->json('data.*.total'),
        );
    }

    public function test_orders_are_newest_first_by_default(): void
    {
        $user = User::factory()->create();

        $older = Order::factory()->create(['user_id' => $user->id, 'created_at' => now()->subDay()]);
        $newer = Order::factory()->create(['user_id' => $user->id, 'created_at' => now()]);

        Sanctum::actingAs($user);

        $this->assertSame(
            [$newer->id, $older->id],
            $this->getJson('/api/orders')->json('data.*.id'),
        );
    }

    public function test_orders_are_paginated(): void
    {
        $user = User::factory()->create();
        Order::factory()->count(12)->create(['user_id' => $user->id]);

        Sanctum::actingAs($user);

        $this->getJson('/api/orders?per_page=5')
            ->assertOk()
            ->assertJsonCount(5, 'data')
            ->assertJsonPath('meta.total', 12)
            ->assertJsonPath('meta.last_page', 3);
    }

    public function test_invalid_list_parameters_are_rejected(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/orders?status=refunded')
            ->assertStatus(422)
            ->assertJsonValidationErrors('status');

        $this->getJson('/api/orders?sort=user_id')
            ->assertStatus(422)
            ->assertJsonValidationErrors('sort');

        $this->getJson('/api/orders?per_page=99999')
            ->assertStatus(422)
            ->assertJsonValidationErrors('per_page');
    }
}
