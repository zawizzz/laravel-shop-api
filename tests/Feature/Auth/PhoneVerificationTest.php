<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Enums\OtpPurpose;
use App\Models\OtpCode;
use App\Models\User;
use App\Services\OtpService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PhoneVerificationTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = '+201118218358';

    private function unverifiedUser(): User
    {
        return User::factory()->unverified()->create(['phone' => self::PHONE]);
    }

    private function issueCode(string $phone = self::PHONE, OtpPurpose $purpose = OtpPurpose::PhoneVerification): string
    {
        return app(OtpService::class)->issue($phone, $purpose);
    }

    public function test_a_user_can_verify_their_phone_number(): void
    {
        $user = $this->unverifiedUser();
        $code = $this->issueCode();

        $this->postJson('/api/auth/phone/verify', ['phone' => self::PHONE, 'code' => $code])
            ->assertOk()
            ->assertJsonPath('data.user.phone_verified', true);

        $this->assertNotNull($user->fresh()->phone_verified_at);
    }

    public function test_a_verification_code_can_be_requested(): void
    {
        $this->unverifiedUser();

        $code = $this->postJson('/api/auth/phone/send-code', ['phone' => self::PHONE])
            ->assertOk()
            ->json('data.otp_code');

        $this->assertNotNull($code);
        $this->assertDatabaseCount('otp_codes', 1);

        $this->postJson('/api/auth/phone/verify', ['phone' => self::PHONE, 'code' => $code])
            ->assertOk();
    }

    public function test_a_wrong_code_is_rejected(): void
    {
        $this->unverifiedUser();
        $code = $this->issueCode();

        $wrong = str_pad((string) (((int) $code + 1) % 1000000), 6, '0', STR_PAD_LEFT);

        $this->postJson('/api/auth/phone/verify', ['phone' => self::PHONE, 'code' => $wrong])
            ->assertStatus(422)
            ->assertJsonPath('errors.code.0', 'This verification code is invalid or has expired.');

        $this->assertNull(User::sole()->phone_verified_at);
    }

    public function test_a_code_cannot_be_used_twice(): void
    {
        $this->unverifiedUser();
        $code = $this->issueCode();

        $this->postJson('/api/auth/phone/verify', ['phone' => self::PHONE, 'code' => $code])->assertOk();

        $this->postJson('/api/auth/phone/verify', ['phone' => self::PHONE, 'code' => $code])
            ->assertStatus(422);
    }

    public function test_an_expired_code_is_rejected(): void
    {
        $this->unverifiedUser();
        $code = $this->issueCode();

        $this->travel(config('shop.otp.ttl_minutes') + 1)->minutes();

        $this->postJson('/api/auth/phone/verify', ['phone' => self::PHONE, 'code' => $code])
            ->assertStatus(422);

        $this->assertNull(User::sole()->phone_verified_at);
    }

    public function test_requesting_a_new_code_retires_the_previous_one(): void
    {
        $this->unverifiedUser();

        $first = $this->issueCode();
        $second = $this->issueCode();

        $this->assertNotSame($first, $second);

        // A resend must replace the old code, not add a second working one —
        // otherwise every resend widens the range an attacker can guess in.
        $this->postJson('/api/auth/phone/verify', ['phone' => self::PHONE, 'code' => $first])
            ->assertStatus(422);

        $this->postJson('/api/auth/phone/verify', ['phone' => self::PHONE, 'code' => $second])
            ->assertOk();
    }

    public function test_a_code_is_burned_after_repeated_wrong_guesses(): void
    {
        $this->unverifiedUser();
        $code = $this->issueCode();

        foreach (range(1, 5) as $ignored) {
            $this->postJson('/api/auth/phone/verify', ['phone' => self::PHONE, 'code' => '000000'])
                ->assertStatus(422);
        }

        // Even the genuine code no longer works: five wrong guesses spend it.
        $this->postJson('/api/auth/phone/verify', ['phone' => self::PHONE, 'code' => $code])
            ->assertStatus(422);
    }

    public function test_a_password_reset_code_cannot_be_used_to_verify_a_phone(): void
    {
        $this->unverifiedUser();

        $resetCode = $this->issueCode(purpose: OtpPurpose::PasswordReset);

        // Codes are scoped to what they were issued for. Without this, a reset
        // code obtained through the "forgot password" flow would double as a
        // phone-verification code.
        $this->postJson('/api/auth/phone/verify', ['phone' => self::PHONE, 'code' => $resetCode])
            ->assertStatus(422);

        $this->assertNull(User::sole()->phone_verified_at);
    }

    public function test_a_code_issued_for_one_number_does_not_work_for_another(): void
    {
        $this->unverifiedUser();
        $other = User::factory()->unverified()->create(['phone' => '+201230000000']);

        $code = $this->issueCode('+201230000000');

        $this->postJson('/api/auth/phone/verify', ['phone' => self::PHONE, 'code' => $code])
            ->assertStatus(422);

        $this->assertNull($other->fresh()->phone_verified_at);
    }

    public function test_requesting_a_code_for_an_unknown_number_reveals_nothing(): void
    {
        $this->postJson('/api/auth/phone/send-code', ['phone' => '+201230000000'])
            ->assertOk()
            ->assertExactJson([
                'message' => 'If that number belongs to an unverified account, a code has been sent.',
            ]);

        $this->assertDatabaseCount('otp_codes', 0);
    }

    public function test_requesting_a_code_for_an_already_verified_number_reveals_nothing(): void
    {
        User::factory()->create(['phone' => self::PHONE]);

        $this->postJson('/api/auth/phone/send-code', ['phone' => self::PHONE])
            ->assertOk()
            ->assertExactJson([
                'message' => 'If that number belongs to an unverified account, a code has been sent.',
            ]);

        $this->assertDatabaseCount('otp_codes', 0);
    }

    public function test_verification_validates_its_input(): void
    {
        $this->postJson('/api/auth/phone/verify', [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['phone', 'code']);

        $this->postJson('/api/auth/phone/verify', ['phone' => 'nope', 'code' => '12'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['phone', 'code']);
    }

    public function test_code_requests_are_capped_per_number(): void
    {
        $this->unverifiedUser();

        $allowed = (int) config('shop.otp.throttle_per_hour');

        foreach (range(1, $allowed) as $ignored) {
            $this->postJson('/api/auth/phone/send-code', ['phone' => self::PHONE])->assertOk();
        }

        // Each of these would be a paid SMS in production.
        $this->postJson('/api/auth/phone/send-code', ['phone' => self::PHONE])
            ->assertStatus(429);
    }

    public function test_verifying_an_already_verified_number_is_harmless(): void
    {
        $user = User::factory()->create(['phone' => self::PHONE]);
        $verifiedAt = $user->phone_verified_at;

        $code = $this->issueCode();

        $this->postJson('/api/auth/phone/verify', ['phone' => self::PHONE, 'code' => $code])
            ->assertOk()
            ->assertJsonPath('data.user.phone_verified', true);

        // The original timestamp stands; re-verifying does not rewrite history.
        $this->assertTrue($verifiedAt->equalTo($user->fresh()->phone_verified_at));
    }

    public function test_consumed_codes_are_marked_rather_than_deleted(): void
    {
        $this->unverifiedUser();
        $code = $this->issueCode();

        $this->postJson('/api/auth/phone/verify', ['phone' => self::PHONE, 'code' => $code])->assertOk();

        $this->assertNotNull(OtpCode::sole()->consumed_at);
    }
}
