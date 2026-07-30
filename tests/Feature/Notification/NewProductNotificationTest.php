<?php

declare(strict_types=1);

namespace Tests\Feature\Notification;

use App\Events\ProductCreated;
use App\Listeners\NotifyUsersOfNewProduct;
use App\Models\NotificationDelivery;
use App\Models\Product;
use App\Models\User;
use App\Notifications\NewProductAvailable;
use App\Services\NotificationDispatcher;
use Illuminate\Events\CallQueuedListener;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\TestCase;

class NewProductNotificationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(): array
    {
        return [
            'title' => 'Electric Kettle',
            'description' => 'A 1.7 litre stainless steel kettle.',
            'price' => '349.99',
            'stock' => 12,
            'image' => UploadedFile::fake()->image('kettle.jpg'),
        ];
    }

    public function test_creating_a_product_raises_a_domain_event(): void
    {
        Event::fake([ProductCreated::class]);
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->postJson('/api/products', $this->payload())->assertCreated();

        Event::assertDispatched(
            ProductCreated::class,
            fn (ProductCreated $event) => $event->product->title === 'Electric Kettle',
        );
    }

    public function test_the_event_is_raised_by_the_observer_not_the_controller(): void
    {
        Event::fake([ProductCreated::class]);

        // No HTTP request at all. A product created by a seeder or a console
        // command has to announce itself the same way one created over the API
        // does, which is the reason this lives in an observer.
        Product::factory()->create();

        Event::assertDispatched(ProductCreated::class);
    }

    public function test_the_fan_out_listener_is_queued(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());
        User::factory()->count(3)->create();

        Queue::fake();

        $this->postJson('/api/products', $this->payload())->assertCreated();

        // The admin's 201 must not wait on notifying every customer in the
        // store, so the work has to leave the request as a queued job.
        Queue::assertPushed(
            CallQueuedListener::class,
            fn (CallQueuedListener $job) => $job->class === NotifyUsersOfNewProduct::class,
        );
    }

    public function test_every_user_is_notified_when_a_product_is_added(): void
    {
        $customers = User::factory()->count(3)->create();
        Sanctum::actingAs(User::factory()->admin()->create());

        Notification::fake();

        $this->postJson('/api/products', $this->payload())->assertCreated();

        foreach ($customers as $customer) {
            Notification::assertSentTo($customer, NewProductAvailable::class);
        }
    }

    public function test_the_admin_who_added_the_product_is_not_told_about_it(): void
    {
        $admin = User::factory()->admin()->create();
        $customer = User::factory()->create();
        Sanctum::actingAs($admin);

        $this->postJson('/api/products', $this->payload())->assertCreated();

        // They just did it. Announcing their own action back to them is noise.
        $this->assertSame(0, $admin->notifications()->count());
        $this->assertSame(1, $customer->notifications()->count());
    }

    public function test_a_second_admin_is_still_told(): void
    {
        $acting = User::factory()->admin()->create();
        $colleague = User::factory()->admin()->create();
        Sanctum::actingAs($acting);

        $this->postJson('/api/products', $this->payload())->assertCreated();

        // Only the person who performed the action is skipped, not staff as a
        // class.
        $this->assertSame(1, $colleague->notifications()->count());
    }

    public function test_a_product_created_without_an_actor_reaches_everyone(): void
    {
        $users = User::factory()->count(3)->create();

        // A seeder or console command has nobody signed in, so there is nobody
        // to leave out.
        Product::factory()->create();

        foreach ($users as $user) {
            $this->assertSame(1, $user->notifications()->count());
        }
    }

    public function test_the_notification_goes_to_the_database_and_over_sms(): void
    {
        $customer = User::factory()->create();
        Sanctum::actingAs(User::factory()->admin()->create());

        Notification::fake();

        $this->postJson('/api/products', $this->payload())->assertCreated();

        Notification::assertSentTo(
            $customer,
            NewProductAvailable::class,
            fn (NewProductAvailable $n, array $channels) => $channels === ['database', 'sms'],
        );
    }

    public function test_the_notification_is_readable_through_the_api(): void
    {
        $customer = User::factory()->create();
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->postJson('/api/products', $this->payload())->assertCreated();

        Sanctum::actingAs($customer);

        $this->getJson('/api/notifications')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.type', 'product.created')
            ->assertJsonPath('data.0.data.title', 'Electric Kettle')
            ->assertJsonPath('data.0.read', false);
    }

    public function test_the_product_survives_a_notification_failure(): void
    {
        User::factory()->create();
        $product = Product::factory()->createQuietly();

        $this->mock(NotificationDispatcher::class)
            ->shouldReceive('sendOnce')
            ->andThrow(new RuntimeException('the sms gateway is down'));

        // The listener lets the failure reach the queue worker, which is what
        // schedules the retry. What it must not do is take the product with it.
        try {
            app(NotifyUsersOfNewProduct::class)->handle(new ProductCreated($product));
            $this->fail('The listener swallowed the failure instead of letting the queue retry it.');
        } catch (RuntimeException) {
            // Expected: this is the signal the worker acts on.
        }

        $this->assertDatabaseHas('products', ['id' => $product->id, 'deleted_at' => null]);
    }

    public function test_the_api_responds_before_any_notification_is_attempted(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());
        User::factory()->count(3)->create();

        // Nothing on the queue has run yet at the point the response is
        // returned, so no notification failure can reach the caller.
        Queue::fake();

        $this->postJson('/api/products', $this->payload())->assertCreated();

        $this->assertDatabaseCount('notification_deliveries', 0);
        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_retrying_the_listener_does_not_notify_anyone_twice(): void
    {
        $users = User::factory()->count(3)->create();
        $product = Product::factory()->createQuietly();

        $listener = app(NotifyUsersOfNewProduct::class);
        $event = new ProductCreated($product);

        $listener->handle($event);

        // A retry after a partial failure re-runs the whole handler. Nobody
        // should hear about the same product twice because of it.
        $listener->handle($event);
        $listener->handle($event);

        foreach ($users as $user) {
            $this->assertSame(
                1,
                $user->notifications()->count(),
                "User {$user->id} was notified more than once.",
            );
        }

        $this->assertSame(3, NotificationDelivery::count());
    }

    public function test_a_retry_notifies_the_users_the_first_attempt_never_reached(): void
    {
        $users = User::factory()->count(3)->create();
        $product = Product::factory()->createQuietly();

        // Stand in for a first attempt that died after the first user.
        app(NotificationDispatcher::class)->sendOnce(
            $users[0],
            new NewProductAvailable($product),
            "product.created:{$product->id}:user:{$users[0]->id}",
        );

        app(NotifyUsersOfNewProduct::class)->handle(new ProductCreated($product));

        foreach ($users as $user) {
            $this->assertSame(1, $user->notifications()->count());
        }
    }

    public function test_seeding_does_not_fan_notifications_out(): void
    {
        User::factory()->count(3)->create();

        Notification::fake();

        // createQuietly is what the seeder relies on. Building fixture data
        // must not spray notifications at everyone.
        Product::factory()->createQuietly();

        Notification::assertNothingSent();
    }

    public function test_deliveries_are_recorded_per_product_and_user(): void
    {
        $user = User::factory()->create();
        $first = Product::factory()->createQuietly();
        $second = Product::factory()->createQuietly();

        app(NotifyUsersOfNewProduct::class)->handle(new ProductCreated($first));
        app(NotifyUsersOfNewProduct::class)->handle(new ProductCreated($second));

        // Different products are different notifications; the guard must not
        // swallow the second one.
        $this->assertSame(2, $user->notifications()->count());

        $this->assertDatabaseHas('notification_deliveries', [
            'dedupe_key' => "product.created:{$first->id}:user:{$user->id}",
        ]);
        $this->assertDatabaseHas('notification_deliveries', [
            'dedupe_key' => "product.created:{$second->id}:user:{$user->id}",
        ]);
    }

    public function test_updating_a_product_does_not_notify_anyone(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());
        $product = Product::factory()->createQuietly();

        Notification::fake();

        $this->putJson("/api/products/{$product->id}", ['title' => 'Renamed'])->assertOk();

        Notification::assertNothingSent();
    }

    public function test_no_notifications_are_sent_when_creation_fails_validation(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());

        Bus::fake();
        Notification::fake();

        $this->postJson('/api/products', ['title' => 'x'])->assertStatus(422);

        Notification::assertNothingSent();
        $this->assertDatabaseCount('notification_deliveries', 0);
    }
}
