<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Support\ApiResponse;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Raised when an order asks for more of something than the store has.
 *
 * Carries every shortfall rather than the first one, so a customer with three
 * unavailable lines is told about all three instead of discovering them one
 * failed request at a time.
 */
class InsufficientStockException extends Exception
{
    /**
     * @param  array<int, array{product_id: int, title: string, requested: int, available: int}>  $shortfalls
     */
    public function __construct(public readonly array $shortfalls)
    {
        parent::__construct('One or more products do not have enough stock.');
    }

    public function render(Request $request): JsonResponse
    {
        $errors = [];

        foreach ($this->shortfalls as $index => $shortfall) {
            // Keyed by the position in the submitted `items` array, so a client
            // can attach the message to the right row of its basket.
            $errors["items.{$index}.quantity"] = [sprintf(
                '%s only has %d left, but %d were requested.',
                $shortfall['title'],
                $shortfall['available'],
                $shortfall['requested'],
            )];
        }

        return ApiResponse::error($this->getMessage(), 422, $errors)
            ->withHeaders(['X-Order-Failure' => 'insufficient-stock']);
    }

    /**
     * @return array<int, array{product_id: int, title: string, requested: int, available: int}>
     */
    public function context(): array
    {
        return ['shortfalls' => $this->shortfalls];
    }
}
