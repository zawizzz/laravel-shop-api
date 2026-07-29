<?php

declare(strict_types=1);

namespace Tests\Feature\Order;

use App\Enums\OrderStatus;
use App\Events\OrderStatusChanged;
use App\Listeners\NotifyCustomerOfOrderStatus;
use App\Models\Order;
use App\Models\OrderStatusHistory;
use App\Models\Product;
use App\Models\User;
use App\Notifications\OrderStatusUpdated;
use App\Services\NotificationDispatcher;
use App\Services\OrderStatusService;
use Illuminate\Events\CallQueuedListener;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class OrderStatusTest extends TestCase
{
    use RefreshDatabase;

    private function order(OrderStatus $status = OrderStatus::Pending): Order
    {
        return Order::factory()->status($status)->create();
    }

    private function actingAsAdmin(): User
    {
        $admin = User::factory()->admin()->create();
        Sanctum::actingAs($admin);

        return $admin;
    }

    private function patchStatus(Order $order, string $status)
    {
        return $this->patchJson("/api/orders/{$order->id}/status", ['status' => $status]);
    }

    // -- Access control ------------------------------------------------------

    public function test_changing_status_requires_authentication(): void
    {
        $order = $this->order();

        $this->patchStatus($order, 'confirmed')->assertUnauthorized();
        $this->assertSame(OrderStatus::Pending, $order->fresh()->status);
    }

    public function test_a_customer_cannot_change_the_status_of_their_own_order(): void
    {
        $user = User::factory()->create();
        $order = Order::factory()->create(['user_id' => $user->id]);

        Sanctum::actingAs($user);

        // 403 rather than 404: a customer is refused for every order in the
        // store, so the answer reveals nothing about this one.
        $this->patchStatus($order, 'confirmed')
            ->assertForbidden()
            ->assertJsonPath('message', 'This action is unauthorized.');

        $this->assertSame(OrderStatus::Pending, $order->fresh()->status);
        $this->assertDatabaseCount('order_status_histories', 0);
    }

    public function test_a_customer_cannot_change_someone_elses_order(): void
    {
        $order = $this->order();

        Sanctum::actingAs(User::factory()->create());

        $this->patchStatus($order, 'cancelled')->assertForbidden();
        $this->assertSame(OrderStatus::Pending, $order->fresh()->status);
    }

    // -- Valid transitions ---------------------------------------------------

    public function test_an_admin_can_advance_an_order(): void
    {
        $this->actingAsAdmin();
        $order = $this->order();

        $this->patchStatus($order, 'confirmed')
            ->assertOk()
            ->assertJsonPath('data.status', 'confirmed')
            ->assertJsonPath('message', 'Order status updated.');

        $this->assertSame(OrderStatus::Confirmed, $order->fresh()->status);
    }

    public function test_an_order_can_walk_the_whole_lifecycle(): void
    {
        $this->actingAsAdmin();
        $order = $this->order();

        foreach (['confirmed', 'processing', 'shipped', 'delivered'] as $status) {
            $this->patchStatus($order, $status)->assertOk()->assertJsonPath('data.status', $status);
        }

        $this->assertSame(OrderStatus::Delivered, $order->fresh()->status);
        $this->assertSame(4, $order->statusHistories()->whereNotNull('from_status')->count());
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function validTransitions(): array
    {
        return [
            'pending to confirmed' => ['pending', 'confirmed'],
            'pending to cancelled' => ['pending', 'cancelled'],
            'confirmed to processing' => ['confirmed', 'processing'],
            'confirmed to cancelled' => ['confirmed', 'cancelled'],
            'processing to shipped' => ['processing', 'shipped'],
            'processing to cancelled' => ['processing', 'cancelled'],
            'shipped to delivered' => ['shipped', 'delivered'],
        ];
    }

    #[DataProvider('validTransitions')]
    public function test_permitted_transitions_are_accepted(string $from, string $to): void
    {
        $this->actingAsAdmin();
        $order = $this->order(OrderStatus::from($from));

        $this->patchStatus($order, $to)->assertOk();

        $this->assertSame(OrderStatus::from($to), $order->fresh()->status);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function invalidTransitions(): array
    {
        return [
            'pending straight to shipped' => ['pending', 'shipped'],
            'pending straight to delivered' => ['pending', 'delivered'],
            'confirmed back to pending' => ['confirmed', 'pending'],
            'shipped back to processing' => ['shipped', 'processing'],
            'shipped to cancelled' => ['shipped', 'cancelled'],
            'delivered to anything' => ['delivered', 'shipped'],
            'delivered to cancelled' => ['delivered', 'cancelled'],
            'cancelled back to pending' => ['cancelled', 'pending'],
            'cancelled to confirmed' => ['cancelled', 'confirmed'],
        ];
    }

    #[DataProvider('invalidTransitions')]
    public function test_forbidden_transitions_are_refused(string $from, string $to): void
    {
        $this->actingAsAdmin();
        $order = $this->order(OrderStatus::from($from));

        $this->patchStatus($order, $to)
            ->assertStatus(422)
            ->assertJsonPath('message', "An order cannot go from {$from} to {$to}.");

        $this->assertSame(OrderStatus::from($from), $order->fresh()->status);
        $this->assertDatabaseCount('order_status_histories', 0);
    }

    public function test_a_refusal_explains_what_is_possible_instead(): void
    {
        $this->actingAsAdmin();
        $order = $this->order(OrderStatus::Pending);

        $this->patchStatus($order, 'delivered')
            ->assertStatus(422)
            ->assertJsonPath('errors.status.0', 'An order that is pending can only become: confirmed, cancelled.');
    }

    public function test_a_final_order_says_so(): void
    {
        $this->actingAsAdmin();
        $order = $this->order(OrderStatus::Delivered);

        $this->patchStatus($order, 'cancelled')
            ->assertStatus(422)
            ->assertJsonPath('errors.status.0', 'An order that is delivered is final and cannot change status.');
    }

    public function test_an_unknown_status_is_rejected(): void
    {
        $this->actingAsAdmin();
        $order = $this->order();

        $this->patchStatus($order, 'refunded')
            ->assertStatus(422)
            ->assertJsonValidationErrors('status');

        $this->patchJson("/api/orders/{$order->id}/status", [])
            ->assertStatus(422)
            ->assertJsonValidationErrors('status');
    }

    // -- Re-submitting the current status ------------------------------------

    public function test_resubmitting_the_current_status_records_nothing(): void
    {
        $this->actingAsAdmin();
        $order = $this->order();

        $this->patchStatus($order, 'confirmed')->assertOk();
        $this->assertSame(1, $order->statusHistories()->whereNotNull('from_status')->count());

        $this->patchStatus($order, 'confirmed')
            ->assertOk()
            ->assertJsonPath('message', 'The order is already in that status.')
            ->assertJsonPath('data.status', 'confirmed');

        // An admin double-clicking must not fabricate a confirmed-to-confirmed
        // step in the audit trail.
        $this->assertSame(1, $order->statusHistories()->whereNotNull('from_status')->count());
    }

    public function test_resubmitting_the_current_status_notifies_nobody(): void
    {
        $this->actingAsAdmin();
        $order = $this->order();

        $this->patchStatus($order, 'confirmed')->assertOk();
        $this->assertSame(1, $order->user->notifications()->count());

        $this->patchStatus($order, 'confirmed')->assertOk();

        $this->assertSame(1, $order->user->fresh()->notifications()->count());
    }

    public function test_resubmitting_pending_on_a_new_order_records_nothing(): void
    {
        $this->actingAsAdmin();
        $order = $this->order(OrderStatus::Pending);

        $this->patchStatus($order, 'pending')
            ->assertOk()
            ->assertJsonPath('message', 'The order is already in that status.');

        $this->assertDatabaseCount('order_status_histories', 0);
    }

    // -- History -------------------------------------------------------------

    public function test_a_change_records_where_it_came_from_who_made_it_and_when(): void
    {
        $admin = $this->actingAsAdmin();
        $order = $this->order();

        $this->patchStatus($order, 'confirmed')->assertOk();

        $history = OrderStatusHistory::query()->whereNotNull('from_status')->sole();

        $this->assertSame(OrderStatus::Pending, $history->from_status);
        $this->assertSame(OrderStatus::Confirmed, $history->to_status);
        $this->assertSame($admin->id, $history->changed_by_user_id);
        $this->assertNotNull($history->created_at);
    }

    public function test_placing_an_order_opens_its_history(): void
    {
        $user = User::factory()->create();
        $product = Product::factory()->withStock(5)->createQuietly();

        Sanctum::actingAs($user);

        $this->postJson('/api/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ])->assertCreated();

        $history = OrderStatusHistory::sole();

        // The opening row has no previous status: nothing came before it.
        $this->assertNull($history->from_status);
        $this->assertSame(OrderStatus::Pending, $history->to_status);
        $this->assertSame($user->id, $history->changed_by_user_id);
    }

    public function test_the_history_is_readable_by_the_owner(): void
    {
        $this->actingAsAdmin();
        $order = $this->order();

        $this->patchStatus($order, 'confirmed')->assertOk();
        $this->patchStatus($order, 'processing')->assertOk();

        Sanctum::actingAs($order->user);

        $response = $this->getJson("/api/orders/{$order->id}/history")->assertOk();

        $this->assertSame(
            [['pending', 'confirmed'], ['confirmed', 'processing']],
            array_map(
                fn (array $row) => [$row['from_status'], $row['to_status']],
                $response->json('data'),
            ),
        );
    }

    public function test_the_history_names_who_made_each_change(): void
    {
        $admin = $this->actingAsAdmin();
        $admin->forceFill(['name' => 'Store Admin'])->save();
        $order = $this->order();

        $this->patchStatus($order, 'confirmed')->assertOk();

        $this->getJson("/api/orders/{$order->id}/history")
            ->assertOk()
            ->assertJsonPath('data.0.changed_by.name', 'Store Admin');
    }

    public function test_a_stranger_cannot_read_an_order_history(): void
    {
        $order = $this->order();

        Sanctum::actingAs(User::factory()->create());

        $this->getJson("/api/orders/{$order->id}/history")->assertNotFound();
    }

    public function test_reading_a_history_requires_authentication(): void
    {
        $order = $this->order();

        $this->getJson("/api/orders/{$order->id}/history")->assertUnauthorized();
    }

    // -- Notification --------------------------------------------------------

    public function test_the_owner_is_notified_when_the_status_changes(): void
    {
        $this->actingAsAdmin();
        $order = $this->order();

        $this->patchStatus($order, 'confirmed')->assertOk();

        $notification = $order->user->notifications()->sole();

        $this->assertSame('order.status_changed', $notification->data['type']);
        $this->assertSame('confirmed', $notification->data['to_status']);
        $this->assertSame($order->id, $notification->data['order_id']);
    }

    public function test_nobody_else_is_notified(): void
    {
        $this->actingAsAdmin();
        $bystander = User::factory()->create();
        $order = $this->order();

        $this->patchStatus($order, 'confirmed')->assertOk();

        $this->assertSame(0, $bystander->notifications()->count());
    }

    public function test_the_notification_is_queued(): void
    {
        $this->actingAsAdmin();
        $order = $this->order();

        Queue::fake();

        $this->patchStatus($order, 'confirmed')->assertOk();

        // The admin's response must not wait on an SMS gateway.
        Queue::assertPushed(
            CallQueuedListener::class,
            fn (CallQueuedListener $job) => $job->class === NotifyCustomerOfOrderStatus::class,
        );
    }

    public function test_the_status_change_survives_a_notification_failure(): void
    {
        $this->actingAsAdmin();
        $order = $this->order();

        // Faked so the listener is deferred rather than run inline, which is
        // how it behaves in production: the transition commits, then a worker
        // picks the notification up separately.
        Queue::fake();

        $history = app(OrderStatusService::class)->change($order, OrderStatus::Confirmed);

        $this->assertSame(OrderStatus::Confirmed, $order->fresh()->status);

        $this->mock(NotificationDispatcher::class)
            ->shouldReceive('sendOnce')
            ->andThrow(new RuntimeException('the sms gateway is down'));

        try {
            app(NotifyCustomerOfOrderStatus::class)->handle(
                new OrderStatusChanged($order->fresh(), $history),
            );
            $this->fail('The listener swallowed the failure instead of letting the queue retry it.');
        } catch (RuntimeException) {
            // Expected: the worker retries on this.
        }

        // The transition itself stands. Notifying is a consequence of it, not
        // a condition of it.
        $this->assertSame(OrderStatus::Confirmed, $order->fresh()->status);
        $this->assertNotNull($history);
    }

    public function test_retrying_the_notification_does_not_send_it_twice(): void
    {
        $order = $this->order();

        $history = app(OrderStatusService::class)->change($order, OrderStatus::Confirmed);
        $event = new OrderStatusChanged($order->fresh(), $history);

        app(NotifyCustomerOfOrderStatus::class)->handle($event);
        app(NotifyCustomerOfOrderStatus::class)->handle($event);

        $this->assertSame(1, $order->user->notifications()->count());
    }

    public function test_the_notification_goes_to_the_database_and_over_sms(): void
    {
        $this->actingAsAdmin();
        $order = $this->order();

        Notification::fake();

        $this->patchStatus($order, 'confirmed')->assertOk();

        Notification::assertSentTo(
            $order->user,
            OrderStatusUpdated::class,
            fn (OrderStatusUpdated $n, array $channels) => $channels === ['database', 'sms'],
        );
    }

    // -- Cancellation and stock ---------------------------------------------

    public function test_cancelling_an_order_returns_its_stock(): void
    {
        $product = Product::factory()->withStock(10)->createQuietly();

        Sanctum::actingAs(User::factory()->create());
        $this->postJson('/api/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 4]],
        ])->assertCreated();

        $this->assertSame(6, $product->fresh()->stock);

        $this->actingAsAdmin();
        $this->patchStatus(Order::sole(), 'cancelled')->assertOk();

        // Not spelled out in the brief, but an order cancelled while still
        // holding its units leaves the store unable to sell goods it has.
        $this->assertSame(10, $product->fresh()->stock);
    }

    public function test_cancelling_a_sold_out_product_notifies_the_waiting_list(): void
    {
        $product = Product::factory()->withStock(1)->createQuietly();

        Sanctum::actingAs(User::factory()->create());
        $this->postJson('/api/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ])->assertCreated();

        $this->assertSame(0, $product->fresh()->stock);

        $waiting = User::factory()->create();
        Sanctum::actingAs($waiting);
        $this->postJson("/api/products/{$product->id}/stock-notification")->assertCreated();

        $this->actingAsAdmin();
        $this->patchStatus(Order::sole(), 'cancelled')->assertOk();

        // The returned unit is a real restock from a waiting customer's point
        // of view, and the product observer treats it as one.
        $this->assertSame(1, $waiting->notifications()->count());
        $this->assertSame('product.back_in_stock', $waiting->notifications()->sole()->data['type']);
    }

    public function test_advancing_an_order_does_not_touch_stock(): void
    {
        $product = Product::factory()->withStock(10)->createQuietly();

        Sanctum::actingAs(User::factory()->create());
        $this->postJson('/api/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 3]],
        ])->assertCreated();

        $this->actingAsAdmin();
        $this->patchStatus(Order::sole(), 'confirmed')->assertOk();
        $this->patchStatus(Order::sole(), 'processing')->assertOk();

        $this->assertSame(7, $product->fresh()->stock);
    }

    public function test_a_refused_cancellation_leaves_stock_alone(): void
    {
        $product = Product::factory()->withStock(10)->createQuietly();

        Sanctum::actingAs(User::factory()->create());
        $this->postJson('/api/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 3]],
        ])->assertCreated();

        $order = Order::sole();
        $this->actingAsAdmin();
        $this->patchStatus($order, 'confirmed')->assertOk();
        $this->patchStatus($order, 'processing')->assertOk();
        $this->patchStatus($order, 'shipped')->assertOk();

        // A shipped order cannot be cancelled, so nothing comes back.
        $this->patchStatus($order, 'cancelled')->assertStatus(422);

        $this->assertSame(7, $product->fresh()->stock);
    }

    public function test_the_status_of_an_unknown_order_cannot_be_changed(): void
    {
        $this->actingAsAdmin();

        $this->patchJson('/api/orders/9999/status', ['status' => 'confirmed'])->assertNotFound();
    }
}
