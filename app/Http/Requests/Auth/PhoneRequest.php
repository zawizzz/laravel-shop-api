<?php

declare(strict_types=1);

namespace App\Http\Requests\Auth;

use App\Http\Requests\Concerns\NormalizesPhone;
use App\Support\PhoneNumber;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Shared by the two endpoints that only take a phone number: requesting a
 * verification code and requesting a password-reset code.
 *
 * There is no `exists` rule on purpose. Both endpoints answer identically
 * whether or not an account exists, so validating existence here would turn
 * the error body into an account-enumeration oracle.
 */
class PhoneRequest extends FormRequest
{
    use NormalizesPhone;

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'phone' => ['required', 'string', 'regex:'.PhoneNumber::PATTERN],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'phone.regex' => 'The phone number must be a valid number, for example 01118218358 or +201118218358.',
        ];
    }
}
