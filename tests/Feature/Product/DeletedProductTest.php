<?php

declare(strict_types=1);

namespace Tests\Feature\Product;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\Product;
use App\Models\StockNotificationRequest;
use App\Models\User;
use App\Services\OrderStatusService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * What happens to a product that is deleted while orders for it are still in
 * flight.
 *
 * Deleting is a soft delete precisely so this case has an answer: the product
 * leaves the catalogue, but the orders that contain it carry on working.
 */
class DeletedProductTest extends TestCase
{
    use RefreshDatabase;

    private function orderThenDelete(int $stock = 10, int $quantity = 4): array
    {
        $customer = User::factory()->create();
        $product = Product::factory()->withStock($stock)->priced(25)->createQuietly();

        Sanctum::actingAs($customer);
        $this->postJson('/api/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => $quantity]],
        ])->assertCreated();

        $product->delete();

        return [$customer, $product->fresh(), Order::sole()];
    }

    // -- The order keeps working --------------------------------------------

    public function test_the_order_is_still_readable(): void
    {
        [$customer, $product, $order] = $this->orderThenDelete();

        Sanctum::actingAs($customer);

        $this->getJson("/api/orders/{$order->id}")
            ->assertOk()
            ->assertJsonPath('data.items.0.product_id', $product->id)
            // The snapshot on the order line is what makes this possible; the
            // catalogue row is no longer reachable.
            ->assertJsonPath('data.items.0.product_title', $product->title)
            ->assertJsonPath('data.items.0.quantity', 4);
    }

    public function test_the_line_reports_that_the_product_is_no_longer_available(): void
    {
        [$customer, $product, $order] = $this->orderThenDelete();

        Sanctum::actingAs($customer);

        // Without this a client would render the title as a link to a product
        // that 404s, with no way to have known. The snapshot stays intact
        // either way — only the reference has died.
        $this->getJson("/api/orders/{$order->id}")
            ->assertOk()
            ->assertJsonPath('data.items.0.product_available', false)
            ->assertJsonPath('data.items.0.product_title', $product->title);
    }

    public function test_a_line_for_a_live_product_reports_it_as_available(): void
    {
        $customer = User::factory()->create();
        $product = Product::factory()->withStock(10)->createQuietly();

        Sanctum::actingAs($customer);
        $this->postJson('/api/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ])
            ->assertCreated()
            ->assertJsonPath('data.items.0.product_available', true);

        $this->getJson('/api/orders/'.Order::sole()->id)
            ->assertOk()
            ->assertJsonPath('data.items.0.product_available', true);
    }

    public function test_the_flag_is_present_in_the_order_list_too(): void
    {
        [$customer] = $this->orderThenDelete();

        Sanctum::actingAs($customer);

        $this->getJson('/api/orders')
            ->assertOk()
            ->assertJsonPath('data.0.items.0.product_available', false);
    }

    public function test_the_order_history_is_still_readable(): void
    {
        [$customer, , $order] = $this->orderThenDelete();

        Sanctum::actingAs($customer);

        $this->getJson("/api/orders/{$order->id}/history")
            ->assertOk()
            ->assertJsonPath('data.0.to_status', 'pending');
    }

    public function test_the_order_can_still_be_advanced(): void
    {
        [, , $order] = $this->orderThenDelete();

        Sanctum::actingAs(User::factory()->admin()->create());

        $this->patchJson("/api/orders/{$order->id}/status", ['status' => 'confirmed'])
            ->assertOk()
            ->assertJsonPath('data.status', 'confirmed');
    }

    public function test_the_order_row_is_not_removed_with_the_product(): void
    {
        [, $product, $order] = $this->orderThenDelete();

        // The product row survives as a soft delete, and the order line's
        // restrict-on-delete foreign key means it could not have been taken
        // away even by a hard delete.
        $this->assertSoftDeleted('products', ['id' => $product->id]);
        $this->assertDatabaseHas('orders', ['id' => $order->id]);
        $this->assertDatabaseHas('order_items', ['order_id' => $order->id, 'product_id' => $product->id]);
    }

    // -- It leaves the catalogue --------------------------------------------

    public function test_it_disappears_from_browsing(): void
    {
        [$customer, $product] = $this->orderThenDelete();

        Sanctum::actingAs($customer);

        $this->getJson('/api/products')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/products/{$product->id}")->assertNotFound();
    }

    public function test_it_cannot_be_ordered_again(): void
    {
        [$customer, $product] = $this->orderThenDelete();

        Sanctum::actingAs($customer);

        $this->postJson('/api/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('items.0.product_id');
    }

    public function test_nobody_can_join_its_waiting_list(): void
    {
        [$customer, $product] = $this->orderThenDelete();

        Sanctum::actingAs($customer);

        $this->postJson("/api/products/{$product->id}/stock-notification")->assertNotFound();
    }

    // -- Cancelling an order that holds a deleted product --------------------

    public function test_cancelling_returns_stock_to_a_deleted_product(): void
    {
        [, $product, $order] = $this->orderThenDelete(stock: 10, quantity: 4);

        $this->assertSame(6, Product::withTrashed()->find($product->id)->stock);

        app(OrderStatusService::class)->change($order, OrderStatus::Cancelled);

        /*
         * The units are physically back regardless of whether the product is
         * still for sale. Dropping them would leave a delisted product
         * understating its own inventory, and it would start selling short the
         * moment an admin restored it.
         */
        $this->assertSame(10, Product::withTrashed()->find($product->id)->stock);
    }

    public function test_the_cancellation_itself_succeeds(): void
    {
        [, , $order] = $this->orderThenDelete();

        app(OrderStatusService::class)->change($order, OrderStatus::Cancelled);

        $this->assertSame(OrderStatus::Cancelled, $order->fresh()->status);
        $this->assertDatabaseHas('order_status_histories', [
            'order_id' => $order->id,
            'to_status' => 'cancelled',
        ]);
    }

    public function test_returning_stock_to_a_deleted_product_notifies_nobody(): void
    {
        $product = Product::factory()->withStock(1)->createQuietly();

        Sanctum::actingAs(User::factory()->create());
        $this->postJson('/api/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ])->assertCreated();

        $waiter = User::factory()->create();
        StockNotificationRequest::factory()->create([
            'user_id' => $waiter->id,
            'product_id' => $product->id,
        ]);

        $product->delete();

        app(OrderStatusService::class)->change(Order::sole(), OrderStatus::Cancelled);

        // Stock did go from zero to one, but the product is delisted: viewing
        // it 404s and ordering it fails validation, so "back in stock" would
        // send the waiting list nowhere.
        $this->assertSame(1, Product::withTrashed()->find($product->id)->stock);
        $this->assertSame(0, $waiter->notifications()->count());
    }

    public function test_restocking_a_deleted_product_notifies_nobody(): void
    {
        $product = Product::factory()->outOfStock()->createQuietly();
        StockNotificationRequest::factory()->create(['product_id' => $product->id]);

        $product->delete();

        Notification::fake();

        $product->forceFill(['stock' => 25])->save();

        Notification::assertNothingSent();
    }

    public function test_a_live_product_still_announces_its_restock(): void
    {
        $waiter = User::factory()->create();
        $product = Product::factory()->outOfStock()->createQuietly();

        StockNotificationRequest::factory()->create([
            'user_id' => $waiter->id,
            'product_id' => $product->id,
        ]);

        // The guard above must not have switched restock notifications off in
        // general.
        $product->forceFill(['stock' => 25])->save();

        $this->assertSame(1, $waiter->notifications()->count());
    }
}
