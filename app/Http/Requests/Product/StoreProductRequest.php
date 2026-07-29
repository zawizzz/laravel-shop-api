<?php

declare(strict_types=1);

namespace App\Http\Requests\Product;

use Illuminate\Foundation\Http\FormRequest;

class StoreProductRequest extends FormRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'min:2', 'max:255'],
            'description' => ['required', 'string', 'max:5000'],

            // decimal:0,2 keeps the value inside what the decimal(10,2) column
            // can hold exactly, rather than letting MySQL round it silently.
            'price' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:99999999.99'],

            'stock' => ['required', 'integer', 'min:0', 'max:1000000'],

            'image' => [
                'required',
                'image',
                'mimes:jpeg,jpg,png,webp',
                'max:'.config('shop.products.image_max_kilobytes'),
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'image.required' => 'A product image is required.',
            'price.decimal' => 'The price may have at most two decimal places.',
        ];
    }
}
