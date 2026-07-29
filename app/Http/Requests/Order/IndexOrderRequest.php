<?php

declare(strict_types=1);

namespace App\Http\Requests\Order;

use App\Enums\OrderStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class IndexOrderRequest extends FormRequest
{
    public const SORTABLE = ['created_at', 'total', 'status'];

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'status' => ['sometimes', Rule::in(OrderStatus::values())],
            'placed_after' => ['sometimes', 'date'],
            'placed_before' => ['sometimes', 'date', 'after_or_equal:placed_after'],

            // Admin-only in effect: the controller ignores it for everyone
            // else, whose list is already restricted to their own orders.
            'user_id' => ['sometimes', 'integer', 'min:1'],

            'sort' => ['sometimes', Rule::in(self::SORTABLE)],
            'direction' => ['sometimes', Rule::in(['asc', 'desc'])],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:'.config('shop.orders.max_per_page')],
            'page' => ['sometimes', 'integer', 'min:1'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'status.in' => 'Status must be one of: '.implode(', ', OrderStatus::values()).'.',
            'sort.in' => 'Orders can be sorted by: '.implode(', ', self::SORTABLE).'.',
        ];
    }
}
