<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Enums\OtpPurpose;
use App\Services\OtpService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * The sms channel stands in for a real gateway. These tests pin down the
 * contract a real driver would have to honour when it replaces the log write.
 */
class SmsChannelTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_otp_is_delivered_to_the_number_it_was_issued_for(): void
    {
        $recorded = [];

        Log::shouldReceive('channel')->with('sms')->andReturnSelf();
        Log::shouldReceive('info')->andReturnUsing(function (string $message, array $context) use (&$recorded) {
            $recorded[] = $context;
        });

        $code = app(OtpService::class)->issue('+201118218358', OtpPurpose::PhoneVerification);

        $this->assertCount(1, $recorded);
        $this->assertSame('+201118218358', $recorded[0]['to']);
        $this->assertSame('SendOtpCode', $recorded[0]['notification']);
        $this->assertStringContainsString($code, $recorded[0]['message']);
    }

    public function test_the_message_states_how_long_the_code_lasts(): void
    {
        $recorded = [];

        Log::shouldReceive('channel')->with('sms')->andReturnSelf();
        Log::shouldReceive('info')->andReturnUsing(function (string $message, array $context) use (&$recorded) {
            $recorded[] = $context;
        });

        app(OtpService::class)->issue('+201118218358', OtpPurpose::PasswordReset);

        $this->assertStringContainsString('password reset code', $recorded[0]['message']);
        $this->assertStringContainsString(
            (string) config('shop.otp.ttl_minutes').' minutes',
            $recorded[0]['message'],
        );
    }
}
