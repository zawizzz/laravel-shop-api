<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\Order;
use App\Models\OrderStatusHistory;
use Illuminate\Notifications\Notification;

class OrderStatusUpdated extends Notification
{
    public function __construct(
        private readonly Order $order,
        private readonly OrderStatusHistory $history,
    ) {}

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
            'type' => 'order.status_changed',
            'order_id' => $this->order->id,
            'from_status' => $this->history->from_status?->value,
            'to_status' => $this->history->to_status->value,
            'message' => $this->sentence(),
        ];
    }

    public function toSms(object $notifiable): string
    {
        return $this->sentence();
    }

    private function sentence(): string
    {
        return match ($this->history->to_status->value) {
            'confirmed' => "Order #{$this->order->id} has been confirmed.",
            'processing' => "Order #{$this->order->id} is being prepared.",
            'shipped' => "Order #{$this->order->id} is on its way.",
            'delivered' => "Order #{$this->order->id} has been delivered.",
            'cancelled' => "Order #{$this->order->id} has been cancelled.",
            default => "Order #{$this->order->id} is now {$this->history->to_status->value}.",
        };
    }
}
