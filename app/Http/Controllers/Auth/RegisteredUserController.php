<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Enums\OtpPurpose;
use App\Http\Controllers\Auth\Concerns\ExposesOtpCode;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\RegisterRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Services\OtpService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;

class RegisteredUserController extends Controller
{
    use ExposesOtpCode;

    public function __invoke(RegisterRequest $request, OtpService $otp): JsonResponse
    {
        $user = User::create($request->safe()->only(['name', 'phone', 'password']));

        // The account is usable immediately; verification is a separate step
        // the user can complete whenever. Withholding the token until then
        // would leave a freshly registered user with no way to call anything.
        $token = $user->createToken('registration')->plainTextToken;

        $code = $otp->issue($user->phone, OtpPurpose::PhoneVerification);

        return ApiResponse::created(
            $this->withOtpCode([
                'user' => new UserResource($user),
                'token' => $token,
            ], $code),
            'Account created. A verification code has been sent to your phone.',
        );
    }
}
