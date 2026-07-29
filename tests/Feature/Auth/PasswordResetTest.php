<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Enums\OtpPurpose;
use App\Models\User;
use App\Services\OtpService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class PasswordResetTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = '+201118218358';

    private function user(): User
    {
        return User::factory()->create([
            'phone' => self::PHONE,
            'password' => Hash::make('the-old-password'),
        ]);
    }

    public function test_a_user_can_reset_a_forgotten_password(): void
    {
        $this->user();

        $code = $this->postJson('/api/auth/password/forgot', ['phone' => self::PHONE])
            ->assertOk()
            ->json('data.otp_code');

        $this->postJson('/api/auth/password/reset', [
            'phone' => self::PHONE,
            'code' => $code,
            'password' => 'a-brand-new-password',
            'password_confirmation' => 'a-brand-new-password',
        ])
            ->assertOk()
            ->assertJsonPath('message', 'Password updated. Please sign in again.');

        $this->assertTrue(Hash::check('a-brand-new-password', User::sole()->password));

        $this->postJson('/api/auth/login', [
            'phone' => self::PHONE,
            'password' => 'a-brand-new-password',
        ])->assertOk();
    }

    public function test_the_old_password_stops_working(): void
    {
        $this->user();
        $code = app(OtpService::class)->issue(self::PHONE, OtpPurpose::PasswordReset);

        $this->postJson('/api/auth/password/reset', [
            'phone' => self::PHONE,
            'code' => $code,
            'password' => 'a-brand-new-password',
            'password_confirmation' => 'a-brand-new-password',
        ])->assertOk();

        $this->postJson('/api/auth/login', [
            'phone' => self::PHONE,
            'password' => 'the-old-password',
        ])->assertStatus(422);
    }

    public function test_resetting_the_password_signs_every_device_out(): void
    {
        $user = $this->user();
        $existingToken = $user->createToken('laptop')->plainTextToken;

        $this->withToken($existingToken)->getJson('/api/auth/me')->assertOk();

        $code = app(OtpService::class)->issue(self::PHONE, OtpPurpose::PasswordReset);

        $this->postJson('/api/auth/password/reset', [
            'phone' => self::PHONE,
            'code' => $code,
            'password' => 'a-brand-new-password',
            'password_confirmation' => 'a-brand-new-password',
        ])->assertOk();

        // A reset is the response to a possibly-compromised account, so any
        // session an attacker already holds has to die with it.
        $this->forgetResolvedUser()
            ->withToken($existingToken)->getJson('/api/auth/me')->assertUnauthorized();
        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_a_wrong_code_does_not_change_the_password(): void
    {
        $this->user();
        $code = app(OtpService::class)->issue(self::PHONE, OtpPurpose::PasswordReset);

        $wrong = str_pad((string) (((int) $code + 1) % 1000000), 6, '0', STR_PAD_LEFT);

        $this->postJson('/api/auth/password/reset', [
            'phone' => self::PHONE,
            'code' => $wrong,
            'password' => 'a-brand-new-password',
            'password_confirmation' => 'a-brand-new-password',
        ])
            ->assertStatus(422)
            ->assertJsonPath('errors.code.0', 'This reset code is invalid or has expired.');

        $this->assertTrue(Hash::check('the-old-password', User::sole()->password));
    }

    public function test_a_reset_code_cannot_be_replayed(): void
    {
        $this->user();
        $code = app(OtpService::class)->issue(self::PHONE, OtpPurpose::PasswordReset);

        $payload = [
            'phone' => self::PHONE,
            'code' => $code,
            'password' => 'a-brand-new-password',
            'password_confirmation' => 'a-brand-new-password',
        ];

        $this->postJson('/api/auth/password/reset', $payload)->assertOk();

        $this->postJson('/api/auth/password/reset', [
            ...$payload,
            'password' => 'yet-another-password',
            'password_confirmation' => 'yet-another-password',
        ])->assertStatus(422);

        $this->assertTrue(Hash::check('a-brand-new-password', User::sole()->password));
    }

    public function test_an_expired_reset_code_is_rejected(): void
    {
        $this->user();
        $code = app(OtpService::class)->issue(self::PHONE, OtpPurpose::PasswordReset);

        $this->travel(config('shop.otp.ttl_minutes') + 1)->minutes();

        $this->postJson('/api/auth/password/reset', [
            'phone' => self::PHONE,
            'code' => $code,
            'password' => 'a-brand-new-password',
            'password_confirmation' => 'a-brand-new-password',
        ])->assertStatus(422);

        $this->assertTrue(Hash::check('the-old-password', User::sole()->password));
    }

    public function test_a_phone_verification_code_cannot_reset_a_password(): void
    {
        $this->user();

        $verificationCode = app(OtpService::class)->issue(self::PHONE, OtpPurpose::PhoneVerification);

        $this->postJson('/api/auth/password/reset', [
            'phone' => self::PHONE,
            'code' => $verificationCode,
            'password' => 'a-brand-new-password',
            'password_confirmation' => 'a-brand-new-password',
        ])->assertStatus(422);

        $this->assertTrue(Hash::check('the-old-password', User::sole()->password));
    }

    public function test_asking_to_reset_an_unknown_number_reveals_nothing(): void
    {
        $this->postJson('/api/auth/password/forgot', ['phone' => '+201230000000'])
            ->assertOk()
            ->assertExactJson([
                'message' => 'If that number belongs to an account, a reset code has been sent.',
            ]);

        $this->assertDatabaseCount('otp_codes', 0);
    }

    public function test_reset_validates_its_input(): void
    {
        $this->postJson('/api/auth/password/reset', [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['phone', 'code', 'password']);

        $this->user();
        $code = app(OtpService::class)->issue(self::PHONE, OtpPurpose::PasswordReset);

        $this->postJson('/api/auth/password/reset', [
            'phone' => self::PHONE,
            'code' => $code,
            'password' => 'short',
            'password_confirmation' => 'nomatch',
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['password']);

        $this->assertTrue(Hash::check('the-old-password', User::sole()->password));
    }

    public function test_reset_code_requests_are_capped_per_number(): void
    {
        $this->user();

        foreach (range(1, (int) config('shop.otp.throttle_per_hour')) as $ignored) {
            $this->postJson('/api/auth/password/forgot', ['phone' => self::PHONE])->assertOk();
        }

        $this->postJson('/api/auth/password/forgot', ['phone' => self::PHONE])
            ->assertStatus(429);
    }
}
