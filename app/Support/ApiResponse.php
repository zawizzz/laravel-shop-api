<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

/**
 * Every endpoint answers with the same envelope so clients only ever have to
 * parse one shape:
 *
 *   success -> {"message": "...", "data": {...}}
 *   failure -> {"message": "...", "errors": {"field": ["..."]}}
 *
 * `errors` is omitted when there is nothing field-specific to report, which
 * matches the body Laravel's own ValidationException produces.
 */
final class ApiResponse
{
    /**
     * @param  array<string, mixed>  $meta  merged into the top level, used for pagination
     */
    public static function success(
        mixed $data = null,
        ?string $message = null,
        int $status = Response::HTTP_OK,
        array $meta = [],
    ): JsonResponse {
        $payload = [];

        if ($message !== null) {
            $payload['message'] = $message;
        }

        $payload['data'] = $data;

        return response()->json($payload + $meta, $status);
    }

    public static function created(mixed $data = null, ?string $message = null): JsonResponse
    {
        return self::success($data, $message, Response::HTTP_CREATED);
    }

    /**
     * A successful call with nothing meaningful to return.
     */
    public static function message(string $message, int $status = Response::HTTP_OK): JsonResponse
    {
        return response()->json(['message' => $message], $status);
    }

    /**
     * @param  array<string, array<int, string>>  $errors
     */
    public static function error(
        string $message,
        int $status = Response::HTTP_BAD_REQUEST,
        array $errors = [],
    ): JsonResponse {
        $payload = ['message' => $message];

        if ($errors !== []) {
            $payload['errors'] = $errors;
        }

        return response()->json($payload, $status);
    }
}
