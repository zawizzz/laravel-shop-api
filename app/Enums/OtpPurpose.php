<?php

declare(strict_types=1);

namespace App\Enums;

enum OtpPurpose: string
{
    case PhoneVerification = 'phone_verification';
    case PasswordReset = 'password_reset';

    public function smsMessage(string $code, int $minutes): string
    {
        return match ($this) {
            self::PhoneVerification => "Your verification code is {$code}. It expires in {$minutes} minutes.",
            self::PasswordReset => "Your password reset code is {$code}. It expires in {$minutes} minutes.",
        };
    }
}
