<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Enums\OtpPurpose;
use App\Http\Controllers\Auth\Concerns\ExposesOtpCode;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\PhoneRequest;
use App\Http\Requests\Auth\ResetPasswordRequest;
use App\Models\User;
use App\Services\OtpService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;

class PasswordResetController extends Controller
{
    use ExposesOtpCode;

    public function forgot(PhoneRequest $request, OtpService $otp): JsonResponse
    {
        $phone = $request->string('phone')->value();
        $exists = User::query()->where('phone', $phone)->exists();

        $generic = ApiResponse::message('If that number belongs to an account, a reset code has been sent.');

        if (! $exists) {
            return $generic;
        }

        $code = $otp->issue($phone, OtpPurpose::PasswordReset);

        if (config('shop.otp.expose_in_response')) {
            return ApiResponse::success($this->withOtpCode([], $code), 'Reset code sent.');
        }

        return $generic;
    }

    public function reset(ResetPasswordRequest $request, OtpService $otp): JsonResponse
    {
        $phone = $request->string('phone')->value();
        $user = User::query()->where('phone', $phone)->first();

        $valid = $otp->consume($phone, OtpPurpose::PasswordReset, $request->string('code')->value());

        if (! $valid || $user === null) {
            throw ValidationException::withMessages([
                'code' => ['This reset code is invalid or has expired.'],
            ]);
        }

        $user->forceFill(['password' => $request->string('password')->value()])->save();

        // Whoever triggered the reset may have done so because the account was
        // compromised, so every existing session is cut. The user signs in
        // again with the new password.
        $user->tokens()->delete();

        return ApiResponse::message('Password updated. Please sign in again.');
    }
}
