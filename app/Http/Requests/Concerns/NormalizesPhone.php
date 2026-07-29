<?php

declare(strict_types=1);

namespace App\Http\Requests\Concerns;

use App\Support\PhoneNumber;

/**
 * Rewrites the `phone` field into E.164 before validation runs, so both the
 * format rule and the unique/exists lookups see the same canonical value the
 * database stores.
 */
trait NormalizesPhone
{
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('phone'))) {
            $this->merge(['phone' => PhoneNumber::normalize($this->input('phone'))]);
        }
    }
}
