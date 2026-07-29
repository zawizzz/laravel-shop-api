<?php

declare(strict_types=1);

namespace Tests\Feature\Notification;

use App\Events\ProductCreated;
use App\Listeners\NotifyUsersOfNewProduct;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class NotificationInboxTest extends TestCase
{
    use RefreshDatabase;

    private function notifyEveryone(): Product
    {
        $product = Product::factory()->createQuietly();

        app(NotifyUsersOfNewProduct::class)->handle(new ProductCreated($product));

        return $product;
    }

    public function test_the_inbox_requires_authentication(): void
    {
        $this->getJson('/api/notifications')->assertUnauthorized();
        $this->getJson('/api/notifications/unread-count')->assertUnauthorized();
        $this->postJson('/api/notifications/read-all')->assertUnauthorized();
    }

    public function test_a_user_sees_only_their_own_notifications(): void
    {
        $mine = User::factory()->create();
        User::factory()->create();

        $this->notifyEveryone();

        Sanctum::actingAs($mine);

        $response = $this->getJson('/api/notifications')->assertOk();

        $this->assertCount(1, $response->json('data'));
    }

    public function test_a_notification_belonging_to_someone_else_cannot_be_marked_read(): void
    {
        $mine = User::factory()->create();
        $theirs = User::factory()->create();

        $this->notifyEveryone();

        $theirNotification = $theirs->notifications()->sole();

        Sanctum::actingAs($mine);

        // Not 403: confirming the id exists would already be a leak.
        $this->postJson("/api/notifications/{$theirNotification->id}/read")
            ->assertNotFound();

        $this->assertNull($theirs->notifications()->sole()->read_at);
    }

    public function test_a_user_can_mark_a_notification_as_read(): void
    {
        $user = User::factory()->create();
        $this->notifyEveryone();

        Sanctum::actingAs($user);
        $id = $user->notifications()->sole()->id;

        $this->postJson("/api/notifications/{$id}/read")
            ->assertOk()
            ->assertJsonPath('data.read', true);

        $this->assertNotNull($user->notifications()->sole()->read_at);
    }

    public function test_a_user_can_mark_everything_as_read(): void
    {
        $user = User::factory()->create();
        $this->notifyEveryone();
        $this->notifyEveryone();

        Sanctum::actingAs($user);

        $this->postJson('/api/notifications/read-all')
            ->assertOk()
            ->assertJsonPath('data.marked_as_read', 2);

        $this->getJson('/api/notifications/unread-count')
            ->assertOk()
            ->assertJsonPath('data.unread', 0);
    }

    public function test_the_inbox_can_be_filtered_to_unread(): void
    {
        $user = User::factory()->create();
        $this->notifyEveryone();
        $this->notifyEveryone();

        Sanctum::actingAs($user);
        $user->notifications()->first()->markAsRead();

        $this->getJson('/api/notifications?unread=1')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->getJson('/api/notifications')
            ->assertOk()
            ->assertJsonCount(2, 'data');
    }

    public function test_the_unread_count_reflects_what_is_unread(): void
    {
        $user = User::factory()->create();
        $this->notifyEveryone();
        $this->notifyEveryone();
        $this->notifyEveryone();

        Sanctum::actingAs($user);

        $this->getJson('/api/notifications/unread-count')
            ->assertOk()
            ->assertJsonPath('data.unread', 3);

        $user->notifications()->first()->markAsRead();

        $this->getJson('/api/notifications/unread-count')
            ->assertJsonPath('data.unread', 2);
    }

    public function test_the_inbox_is_paginated(): void
    {
        $user = User::factory()->create();

        foreach (range(1, 5) as $ignored) {
            $this->notifyEveryone();
        }

        Sanctum::actingAs($user);

        $this->getJson('/api/notifications?per_page=2')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.total', 5);
    }
}
