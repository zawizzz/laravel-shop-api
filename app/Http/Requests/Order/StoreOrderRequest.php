<?php

declare(strict_types=1);

namespace App\Http\Requests\Order;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreOrderRequest extends FormRequest
{
    /**
     * The Idempotency-Key header is folded into the payload so it goes through
     * the same validation as everything else rather than being trusted raw.
     */
    protected function prepareForValidation(): void
    {
        $this->merge([
            'idempotency_key' => $this->header('Idempotency-Key'),
        ]);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'items' => ['required', 'array', 'min:1', 'max:'.config('shop.orders.max_line_items')],

            'items.*.product_id' => [
                'required',
                'integer',
                // One line per product. Two lines for the same product would
                // have to be merged or rejected, and rejecting is the option
                // that cannot surprise the customer about what they bought.
                'distinct',
                // Scoped to live products: `exists:products,id` alone would
                // happily match a soft-deleted one.
                Rule::exists('products', 'id')->whereNull('deleted_at'),
            ],

            'items.*.quantity' => [
                'required',
                'integer',
                'min:1',
                'max:'.config('shop.orders.max_quantity_per_line'),
            ],

            'idempotency_key' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9._:-]+$/'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'items.required' => 'An order needs at least one product.',
            'items.*.product_id.distinct' => 'Each product may only appear once. Use the quantity field instead.',
            'items.*.product_id.exists' => 'This product does not exist or is no longer sold.',
            'idempotency_key.regex' => 'The Idempotency-Key header may only contain letters, digits, dots, colons, hyphens and underscores.',
            'idempotency_key.max' => 'The Idempotency-Key header may not be longer than 64 characters.',
        ];
    }

    /**
     * @return array<int, array{product_id: int, quantity: int}>
     */
    public function lines(): array
    {
        return $this->validated('items');
    }

    public function idempotencyKey(): ?string
    {
        return $this->validated('idempotency_key');
    }
}
