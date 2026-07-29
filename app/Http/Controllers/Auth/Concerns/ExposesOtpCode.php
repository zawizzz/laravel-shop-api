<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth\Concerns;

trait ExposesOtpCode
{
    /**
     * Attaches the plaintext OTP to a response body in local and testing
     * environments only, standing in for the SMS a real gateway would send.
     * Outside those environments AppServiceProvider forces the flag off, so
     * this always returns the payload untouched.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    protected function withOtpCode(array $payload, string $code): array
    {
        if (! config('shop.otp.expose_in_response')) {
            return $payload;
        }

        return $payload + ['otp_code' => $code];
    }
}
