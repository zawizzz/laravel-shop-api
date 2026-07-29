<?php

declare(strict_types=1);

namespace App\Http\Requests\Product;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Query parameters are validated rather than quietly ignored: a client that
 * misspells `sort` should be told, not served an arbitrary ordering it will
 * mistake for the one it asked for.
 */
class IndexProductRequest extends FormRequest
{
    public const SORTABLE = ['title', 'price', 'stock', 'created_at'];

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'search' => ['sometimes', 'string', 'max:255'],
            'min_price' => ['sometimes', 'numeric', 'min:0'],
            'max_price' => ['sometimes', 'numeric', 'min:0', 'gte:min_price'],
            'in_stock' => ['sometimes', 'boolean'],
            'sort' => ['sometimes', Rule::in(self::SORTABLE)],
            'direction' => ['sometimes', Rule::in(['asc', 'desc'])],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:'.config('shop.products.max_per_page')],
            'page' => ['sometimes', 'integer', 'min:1'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'sort.in' => 'Products can be sorted by: '.implode(', ', self::SORTABLE).'.',
            'max_price.gte' => 'The maximum price must be greater than or equal to the minimum price.',
        ];
    }
}
