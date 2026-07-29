<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Phone numbers are the login identifier, so "01118218358", "0111 821 8358"
 * and "+201118218358" have to resolve to the same account. Everything is
 * normalised to E.164 on the way in, and only E.164 is ever stored.
 */
final class PhoneNumber
{
    /**
     * Matches a normalised number: a plus, a non-zero country digit, then 7 to
     * 14 more digits.
     */
    public const PATTERN = '/^\+[1-9]\d{7,14}$/';

    public static function normalize(string $phone): string
    {
        // Keep only digits and a leading plus; drop the spaces, dashes,
        // brackets and dots people actually type.
        $phone = preg_replace('/[^\d+]/', '', trim($phone)) ?? '';
        $phone = substr($phone, 0, 1) === '+'
            ? '+'.str_replace('+', '', $phone)
            : str_replace('+', '', $phone);

        if ($phone === '' || $phone === '+') {
            return '';
        }

        // 00 is the other common way to write an international prefix.
        if (str_starts_with($phone, '00')) {
            return '+'.substr($phone, 2);
        }

        if (str_starts_with($phone, '+')) {
            return $phone;
        }

        // A leading zero means a national number: swap it for the country code
        // this store operates in.
        if (str_starts_with($phone, '0')) {
            return '+'.config('shop.phone.default_country_code').substr($phone, 1);
        }

        return '+'.$phone;
    }
}
