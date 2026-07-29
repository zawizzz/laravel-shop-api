<?php

declare(strict_types=1);

namespace App\Notifications\Channels;

use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Stands in for a real SMS gateway.
 *
 * Everything a provider would need is assembled here and written to the log
 * instead of sent. Swapping in Twilio, Vonage or a local aggregator means
 * replacing the body of `send()` — the notifications themselves, and the
 * `toSms()` contract they implement, do not change.
 */
class SmsChannel
{
    public function send(mixed $notifiable, Notification $notification): void
    {
        if (! method_exists($notification, 'toSms')) {
            throw new RuntimeException(sprintf(
                '%s is routed over the sms channel but does not define toSms().',
                $notification::class,
            ));
        }

        $to = $notifiable->routeNotificationFor('sms', $notification);

        if (blank($to)) {
            return;
        }

        Log::channel('sms')->info('SMS dispatched', [
            'to' => $to,
            'message' => (string) $notification->toSms($notifiable),
            'notification' => class_basename($notification),
        ]);
    }
}
