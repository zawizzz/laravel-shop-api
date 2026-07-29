<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\PhoneNumber;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PhoneNumberTest extends TestCase
{
    #[DataProvider('numbers')]
    public function test_it_normalizes_numbers_to_e164(string $input, string $expected): void
    {
        $this->assertSame($expected, PhoneNumber::normalize($input));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function numbers(): array
    {
        return [
            'already normalized' => ['+201118218358', '+201118218358'],
            'national with leading zero' => ['01118218358', '+201118218358'],
            'spaces' => ['0111 821 8358', '+201118218358'],
            'dashes and brackets' => ['(0111) 821-8358', '+201118218358'],
            'double zero prefix' => ['00201118218358', '+201118218358'],
            'international without plus' => ['201118218358', '+201118218358'],
            'surrounding whitespace' => ['  +201118218358 ', '+201118218358'],
            'empty' => ['', ''],
            'only symbols' => ['+', ''],
        ];
    }

    public function test_all_writings_of_the_same_number_collapse_to_one_value(): void
    {
        // This is what makes the phone number usable as a login identifier:
        // however a user types it, the lookup hits the same row.
        $variants = ['01118218358', '+201118218358', '0111 821 8358', '00201118218358'];

        $normalized = array_unique(array_map(PhoneNumber::normalize(...), $variants));

        $this->assertCount(1, $normalized);
    }

    public function test_the_pattern_rejects_numbers_that_are_not_e164(): void
    {
        $this->assertMatchesRegularExpression(PhoneNumber::PATTERN, '+201118218358');

        $this->assertDoesNotMatchRegularExpression(PhoneNumber::PATTERN, '+0201118218358');
        $this->assertDoesNotMatchRegularExpression(PhoneNumber::PATTERN, '+2011');
        $this->assertDoesNotMatchRegularExpression(PhoneNumber::PATTERN, '201118218358');
        $this->assertDoesNotMatchRegularExpression(PhoneNumber::PATTERN, '');
    }
}
