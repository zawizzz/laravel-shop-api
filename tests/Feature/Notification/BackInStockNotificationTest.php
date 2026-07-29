<?php

declare(strict_types=1);

namespace Tests\Feature\Notification;

use App\Events\ProductRestocked;
use App\Listeners\NotifySubscribersOfRestock;
use App\Models\Product;
use App\Models\StockNotificationRequest;
use App\Models\User;
use App\Notifications\ProductBackInStock;
use Illuminate\Events\CallQueuedListener;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BackInStockNotificationTest extends TestCase
{
    use RefreshDatabase;

    private function restock(Product $product, int $stock = 10): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->putJson("/api/products/{$product->id}", ['stock' => $stock])->assertOk();
    }

    // -- Subscribing ---------------------------------------------------------

    public function test_a_user_can_ask_to_be_told_when_a_product_returns(): void
    {
        $user = User::factory()->create();
        $product = Product::factory()->outOfStock()->createQuietly();

        Sanctum::actingAs($user);

        $this->postJson("/api/products/{$product->id}/stock-notification")
            ->assertCreated()
            ->assertJsonPath('data.product_id', $product->id)
            ->assertJsonPath('data.pending', true);

        $this->assertDatabaseHas('stock_notification_requests', [
            'user_id' => $user->id,
            'product_id' => $product->id,
            'notified_at' => null,
        ]);
    }

    public function test_subscribing_requires_authentication(): void
    {
        $product = Product::factory()->outOfStock()->createQuietly();

        $this->postJson("/api/products/{$product->id}/stock-notification")->assertUnauthorized();
        $this->getJson('/api/stock-notifications')->assertUnauthorized();
    }

    public function test_a_product_that_is_in_stock_cannot_be_subscribed_to(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $product = Product::factory()->withStock(5)->createQuietly();

        $this->postJson("/api/products/{$product->id}/stock-notification")
            ->assertStatus(422)
            ->assertJsonPath('errors.product.0', 'This product is already in stock.');

        $this->assertDatabaseCount('stock_notification_requests', 0);
    }

    public function test_subscribing_twice_does_not_create_a_second_request(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $product = Product::factory()->outOfStock()->createQuietly();

        $this->postJson("/api/products/{$product->id}/stock-notification")->assertCreated();

        $this->postJson("/api/products/{$product->id}/stock-notification")
            ->assertOk()
            ->assertJsonPath('message', 'You are already on the list for this product.');

        // This is what stops a double-tap turning into two notifications.
        $this->assertDatabaseCount('stock_notification_requests', 1);
    }

    public function test_subscribing_to_an_unknown_product_returns_404(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/products/999/stock-notification')->assertNotFound();
    }

    public function test_a_user_can_unsubscribe(): void
    {
        $user = User::factory()->create();
        $product = Product::factory()->outOfStock()->createQuietly();

        Sanctum::actingAs($user);
        $this->postJson("/api/products/{$product->id}/stock-notification")->assertCreated();

        $this->deleteJson("/api/products/{$product->id}/stock-notification")->assertOk();

        $this->assertDatabaseCount('stock_notification_requests', 0);
    }

    public function test_unsubscribing_when_not_subscribed_returns_404(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $product = Product::factory()->outOfStock()->createQuietly();

        $this->deleteJson("/api/products/{$product->id}/stock-notification")->assertNotFound();
    }

    public function test_a_user_sees_only_their_own_subscriptions(): void
    {
        $mine = User::factory()->create();
        $theirs = User::factory()->create();
        $product = Product::factory()->outOfStock()->createQuietly();

        StockNotificationRequest::factory()->create(['user_id' => $mine->id, 'product_id' => $product->id]);
        StockNotificationRequest::factory()->create(['user_id' => $theirs->id, 'product_id' => $product->id]);

        Sanctum::actingAs($mine);

        $this->getJson('/api/stock-notifications')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.product_id', $product->id);
    }

    // -- Being notified ------------------------------------------------------

    public function test_restocking_notifies_a_waiting_subscriber(): void
    {
        $subscriber = User::factory()->create();
        $product = Product::factory()->outOfStock()->createQuietly();

        StockNotificationRequest::factory()->create([
            'user_id' => $subscriber->id,
            'product_id' => $product->id,
        ]);

        $this->restock($product);

        $this->assertSame(1, $subscriber->notifications()->count());
        $this->assertSame(
            'product.back_in_stock',
            $subscriber->notifications()->sole()->data['type'],
        );
    }

    public function test_only_subscribers_are_notified(): void
    {
        $subscriber = User::factory()->create();
        $bystander = User::factory()->create();
        $product = Product::factory()->outOfStock()->createQuietly();

        StockNotificationRequest::factory()->create([
            'user_id' => $subscriber->id,
            'product_id' => $product->id,
        ]);

        $this->restock($product);

        $this->assertSame(1, $subscriber->notifications()->count());

        // The whole point of the feature: someone who never asked hears nothing.
        $this->assertSame(0, $bystander->notifications()->count());
    }

    public function test_subscribers_to_a_different_product_are_not_notified(): void
    {
        $subscriber = User::factory()->create();
        $wanted = Product::factory()->outOfStock()->createQuietly();
        $other = Product::factory()->outOfStock()->createQuietly();

        StockNotificationRequest::factory()->create([
            'user_id' => $subscriber->id,
            'product_id' => $other->id,
        ]);

        $this->restock($wanted);

        $this->assertSame(0, $subscriber->notifications()->count());
    }

    public function test_the_restock_fan_out_is_queued(): void
    {
        $product = Product::factory()->outOfStock()->createQuietly();
        StockNotificationRequest::factory()->create(['product_id' => $product->id]);

        Sanctum::actingAs(User::factory()->admin()->create());
        Queue::fake();

        $this->putJson("/api/products/{$product->id}", ['stock' => 10])->assertOk();

        Queue::assertPushed(
            CallQueuedListener::class,
            fn (CallQueuedListener $job) => $job->class === NotifySubscribersOfRestock::class,
        );
    }

    public function test_a_fulfilled_request_is_marked_as_notified(): void
    {
        $product = Product::factory()->outOfStock()->createQuietly();
        $subscription = StockNotificationRequest::factory()->create(['product_id' => $product->id]);

        $this->restock($product);

        $this->assertNotNull($subscription->fresh()->notified_at);
    }

    public function test_a_second_restock_does_not_notify_an_already_fulfilled_request(): void
    {
        $subscriber = User::factory()->create();
        $product = Product::factory()->outOfStock()->createQuietly();

        StockNotificationRequest::factory()->create([
            'user_id' => $subscriber->id,
            'product_id' => $product->id,
        ]);

        $this->restock($product);
        $this->assertSame(1, $subscriber->notifications()->count());

        // Sell out and restock again. The old request is spent, so silence.
        $product->fresh()->update(['stock' => 0]);
        $this->restock($product->fresh());

        $this->assertSame(1, $subscriber->notifications()->count());
    }

    public function test_retrying_the_listener_does_not_notify_a_subscriber_twice(): void
    {
        $subscriber = User::factory()->create();
        $product = Product::factory()->outOfStock()->createQuietly();

        StockNotificationRequest::factory()->create([
            'user_id' => $subscriber->id,
            'product_id' => $product->id,
        ]);

        $product->forceFill(['stock' => 10])->save();
        $event = new ProductRestocked($product);

        app(NotifySubscribersOfRestock::class)->handle($event);
        app(NotifySubscribersOfRestock::class)->handle($event);

        $this->assertSame(1, $subscriber->notifications()->count());
    }

    public function test_resubscribing_after_being_notified_earns_a_fresh_notification(): void
    {
        $subscriber = User::factory()->create();
        $product = Product::factory()->outOfStock()->createQuietly();

        Sanctum::actingAs($subscriber);
        $this->postJson("/api/products/{$product->id}/stock-notification")->assertCreated();

        $this->restock($product);
        $this->assertSame(1, $subscriber->notifications()->count());

        $product->fresh()->update(['stock' => 0]);

        Sanctum::actingAs($subscriber);
        $this->postJson("/api/products/{$product->id}/stock-notification")->assertCreated();

        $this->restock($product->fresh());

        // A new request is a new promise, and the de-duplication key carries a
        // cycle number so this is not mistaken for a retry of the first one.
        $this->assertSame(2, $subscriber->notifications()->count());
        $this->assertSame(2, StockNotificationRequest::sole()->cycle);
        $this->assertDatabaseCount('stock_notification_requests', 1);
    }

    public function test_topping_up_stock_that_never_ran_out_notifies_nobody(): void
    {
        $product = Product::factory()->withStock(3)->createQuietly();
        StockNotificationRequest::factory()->create(['product_id' => $product->id]);

        Event::fake([ProductRestocked::class]);

        $this->restock($product, 30);

        // 3 -> 30 is not a restock. Nobody was ever unable to buy it.
        Event::assertNotDispatched(ProductRestocked::class);
    }

    public function test_a_price_change_alone_notifies_nobody(): void
    {
        $product = Product::factory()->outOfStock()->createQuietly();
        StockNotificationRequest::factory()->create(['product_id' => $product->id]);

        Sanctum::actingAs(User::factory()->admin()->create());
        Notification::fake();

        $this->putJson("/api/products/{$product->id}", ['price' => '99.99'])->assertOk();

        Notification::assertNothingSent();
    }

    public function test_an_unsubscribed_user_is_not_notified(): void
    {
        $user = User::factory()->create();
        $product = Product::factory()->outOfStock()->createQuietly();

        Sanctum::actingAs($user);
        $this->postJson("/api/products/{$product->id}/stock-notification")->assertCreated();
        $this->deleteJson("/api/products/{$product->id}/stock-notification")->assertOk();

        $this->restock($product);

        $this->assertSame(0, $user->notifications()->count());
    }

    public function test_the_notification_goes_to_the_database_and_over_sms(): void
    {
        $subscriber = User::factory()->create();
        $product = Product::factory()->outOfStock()->createQuietly();

        StockNotificationRequest::factory()->create([
            'user_id' => $subscriber->id,
            'product_id' => $product->id,
        ]);

        Notification::fake();

        $this->restock($product);

        Notification::assertSentTo(
            $subscriber,
            ProductBackInStock::class,
            fn (ProductBackInStock $n, array $channels) => $channels === ['database', 'sms'],
        );
    }
}
