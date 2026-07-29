<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class SessionController extends Controller
{
    public function store(LoginRequest $request): JsonResponse
    {
        $user = User::query()->where('phone', $request->string('phone'))->first();

        // Hash::check runs even when no user matched, against a throwaway hash,
        // so a request for an unknown number costs the same time as one for a
        // known number. Without it, response timing leaks which numbers are
        // registered.
        $passwordMatches = $user !== null
            ? Hash::check($request->string('password')->value(), $user->password)
            : Hash::check($request->string('password')->value(), Hash::make('timing-equaliser'));

        if ($user === null || ! $passwordMatches) {
            throw ValidationException::withMessages([
                'phone' => ['These credentials do not match our records.'],
            ]);
        }

        $token = $user->createToken(
            $request->string('device_name')->whenEmpty(fn () => str('api'))->value(),
        )->plainTextToken;

        return ApiResponse::success([
            'user' => new UserResource($user),
            'token' => $token,
        ], 'Signed in.');
    }

    /**
     * Revokes only the token that made this request, leaving the user's other
     * devices signed in.
     */
    public function destroy(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        return ApiResponse::message('Signed out.');
    }

    public function me(Request $request): JsonResponse
    {
        return ApiResponse::success(new UserResource($request->user()));
    }
}
