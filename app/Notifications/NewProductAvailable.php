<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\Product;
use Illuminate\Notifications\Notification;

/**
 * Deliberately not ShouldQueue: the listener that fans this out is itself
 * queued, and it sends with notifyNow() so that delivery happens inside the
 * job whose retries NotificationDispatcher already de-duplicates. Queueing it
 * again would put a second, unguarded retry loop underneath the first.
 */
class NewProductAvailable extends Notification
{
    public function __construct(private readonly Product $product) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['database', 'sms'];
    }

    /**
     * @return array<string, mixed>
     */
    public function toDatabase(object $notifiable): array
    {
        return [
            'type' => 'product.created',
            'product_id' => $this->product->id,
            'title' => $this->product->title,
            'price' => (string) $this->product->price,
            'message' => "{$this->product->title} has just been added to the store.",
        ];
    }

    public function toSms(object $notifiable): string
    {
        return "New in store: {$this->product->title} for {$this->product->price}.";
    }
}
