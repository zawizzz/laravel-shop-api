<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\Product;
use Illuminate\Notifications\Notification;

/**
 * Sent only to users who asked to hear about this product. Like
 * NewProductAvailable, it is not ShouldQueue: the listener that sends it is
 * the queued unit, and NotificationDispatcher guards that job's retries.
 */
class ProductBackInStock extends Notification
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
            'type' => 'product.back_in_stock',
            'product_id' => $this->product->id,
            'title' => $this->product->title,
            'price' => (string) $this->product->price,
            'stock' => $this->product->stock,
            'message' => "{$this->product->title} is back in stock.",
        ];
    }

    public function toSms(object $notifiable): string
    {
        return "{$this->product->title} is back in stock. Order now before it sells out again.";
    }
}
