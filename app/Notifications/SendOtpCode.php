<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Enums\OtpPurpose;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/**
 * Delivers a one-time code over SMS only — never over the database channel,
 * which is readable through the API and would defeat the point of the code.
 */
class SendOtpCode extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        private readonly string $code,
        private readonly OtpPurpose $purpose,
        private readonly int $expiresInMinutes,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['sms'];
    }

    public function toSms(object $notifiable): string
    {
        return $this->purpose->smsMessage($this->code, $this->expiresInMinutes);
    }
}
