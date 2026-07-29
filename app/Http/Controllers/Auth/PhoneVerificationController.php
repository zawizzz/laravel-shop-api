<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Enums\OtpPurpose;
use App\Http\Controllers\Auth\Concerns\ExposesOtpCode;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\PhoneRequest;
use App\Http\Requests\Auth\VerifyPhoneRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Services\OtpService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;

class PhoneVerificationController extends Controller
{
    use ExposesOtpCode;

    /**
     * Sends (or re-sends) a verification code.
     */
    public function send(PhoneRequest $request, OtpService $otp): JsonResponse
    {
        $phone = $request->string('phone')->value();
        $user = User::query()->where('phone', $phone)->first();

        // Same body whether the number is unknown or already verified: this
        // endpoint is unauthenticated, and a distinguishable response would
        // let anyone test which numbers hold accounts.
        $generic = ApiResponse::message('If that number belongs to an unverified account, a code has been sent.');

        if ($user === null || $user->hasVerifiedPhone()) {
            return $generic;
        }

        $code = $otp->issue($phone, OtpPurpose::PhoneVerification);

        if (config('shop.otp.expose_in_response')) {
            return ApiResponse::success($this->withOtpCode([], $code), 'Verification code sent.');
        }

        return $generic;
    }

    public function verify(VerifyPhoneRequest $request, OtpService $otp): JsonResponse
    {
        $phone = $request->string('phone')->value();
        $user = User::query()->where('phone', $phone)->first();

        // The code is consumed before the account is looked at, so a wrong
        // guess is spent whether or not the number exists.
        $valid = $otp->consume($phone, OtpPurpose::PhoneVerification, $request->string('code')->value());

        if (! $valid || $user === null) {
            throw ValidationException::withMessages([
                'code' => ['This verification code is invalid or has expired.'],
            ]);
        }

        if (! $user->hasVerifiedPhone()) {
            $user->markPhoneAsVerified();
        }

        return ApiResponse::success(
            ['user' => new UserResource($user->fresh())],
            'Phone number verified.',
        );
    }
}
