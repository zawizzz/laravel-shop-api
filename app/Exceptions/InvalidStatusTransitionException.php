<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Enums\OrderStatus;
use App\Support\ApiResponse;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Raised when an admin asks for a status the order cannot legally reach from
 * where it is — rewinding a shipped order, or cancelling a delivered one.
 */
class InvalidStatusTransitionException extends Exception
{
    public function __construct(
        public readonly OrderStatus $from,
        public readonly OrderStatus $to,
    ) {
        parent::__construct(sprintf(
            'An order cannot go from %s to %s.',
            $from->value,
            $to->value,
        ));
    }

    public function render(Request $request): JsonResponse
    {
        $allowed = array_map(
            fn (OrderStatus $status) => $status->value,
            $this->from->allowedTransitions(),
        );

        // Telling the client what *is* possible turns a dead end into
        // something its UI can act on.
        $detail = $allowed === []
            ? sprintf('An order that is %s is final and cannot change status.', $this->from->value)
            : sprintf(
                'An order that is %s can only become: %s.',
                $this->from->value,
                implode(', ', $allowed),
            );

        return ApiResponse::error($this->getMessage(), 422, [
            'status' => [$detail],
        ]);
    }
}
