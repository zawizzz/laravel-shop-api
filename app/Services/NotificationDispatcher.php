<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\NotificationDelivery;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sends a notification at most once per (event, recipient) pair.
 *
 * Queued jobs are retried, and a retry re-runs the whole handler. A listener
 * that notifies two hundred users and dies on the last one would, on retry,
 * notify the first hundred and ninety-nine a second time. Claiming each
 * delivery in the database first makes the retry skip whatever already went
 * out.
 *
 * The claim is written *before* the send, which makes this at-most-once: if
 * the process dies between claiming and sending, that one notification is
 * lost rather than duplicated. That is the trade this project wants — a user
 * receiving "your order shipped" twice is worse than receiving it late
 * through some other channel.
 */
class NotificationDispatcher
{
    /**
     * @return bool true if the notification was sent, false if an earlier
     *              attempt had already sent it
     */
    public function sendOnce(Model $notifiable, Notification $notification, string $dedupeKey): bool
    {
        if (! $this->claim($notifiable, $notification, $dedupeKey)) {
            return false;
        }

        $notifiable->notifyNow($notification);

        return true;
    }

    private function claim(Model $notifiable, Notification $notification, string $dedupeKey): bool
    {
        try {
            NotificationDelivery::create([
                'dedupe_key' => $dedupeKey,
                'notification' => $notification::class,
                'notifiable_type' => $notifiable->getMorphClass(),
                'notifiable_id' => $notifiable->getKey(),
            ]);

            return true;
        } catch (UniqueConstraintViolationException) {
            // Someone got there first: an earlier attempt at this job, or a
            // second worker running it concurrently.
            return false;
        } catch (Throwable $e) {
            // Losing the ability to record a claim should not stop the store
            // from working, but it must be visible.
            Log::error('Could not claim a notification delivery.', [
                'dedupe_key' => $dedupeKey,
                'exception' => $e->getMessage(),
            ]);

            return false;
        }
    }
}
