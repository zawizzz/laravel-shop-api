<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Enums\OtpPurpose;
use App\Models\OtpCode;
use App\Models\User;
use App\Notifications\SendOtpCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class RegistrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_user_can_register_with_a_phone_number(): void
    {
        Notification::fake();

        $response = $this->postJson('/api/auth/register', [
            'name' => 'Ahmed Adel',
            'phone' => '+201118218358',
            'password' => 'correct-horse-battery',
            'password_confirmation' => 'correct-horse-battery',
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.user.phone', '+201118218358')
            ->assertJsonPath('data.user.phone_verified', false)
            ->assertJsonPath('data.user.is_admin', false)
            ->assertJsonStructure(['message', 'data' => ['user' => ['id', 'name', 'phone'], 'token']]);

        $this->assertDatabaseHas('users', [
            'phone' => '+201118218358',
            'name' => 'Ahmed Adel',
            'is_admin' => false,
            'phone_verified_at' => null,
        ]);
    }

    public function test_the_token_returned_by_registration_authenticates_immediately(): void
    {
        $token = $this->postJson('/api/auth/register', [
            'name' => 'Ahmed Adel',
            'phone' => '+201118218358',
            'password' => 'correct-horse-battery',
            'password_confirmation' => 'correct-horse-battery',
        ])->json('data.token');

        $this->withToken($token)
            ->getJson('/api/auth/me')
            ->assertOk()
            ->assertJsonPath('data.phone', '+201118218358');
    }

    public function test_registration_sends_a_verification_code_over_sms(): void
    {
        Notification::fake();

        $this->postJson('/api/auth/register', [
            'name' => 'Ahmed Adel',
            'phone' => '01118218358',
            'password' => 'correct-horse-battery',
            'password_confirmation' => 'correct-horse-battery',
        ])->assertCreated();

        // Sent on demand to a number rather than to the User model, because the
        // same service issues password-reset codes for accounts we will not
        // confirm exist.
        Notification::assertSentOnDemand(
            SendOtpCode::class,
            fn (SendOtpCode $notification, array $channels, object $notifiable) => $channels === ['sms']
                && $notifiable->routes['sms'] === '+201118218358',
        );
    }

    public function test_the_code_is_stored_hashed_and_never_in_plaintext(): void
    {
        $code = $this->postJson('/api/auth/register', [
            'name' => 'Ahmed Adel',
            'phone' => '+201118218358',
            'password' => 'correct-horse-battery',
            'password_confirmation' => 'correct-horse-battery',
        ])->json('data.otp_code');

        $record = OtpCode::sole();

        $this->assertSame(OtpPurpose::PhoneVerification, $record->purpose);
        $this->assertNotSame($code, $record->code_hash);
        $this->assertTrue(Hash::check($code, $record->code_hash));
    }

    public function test_a_number_typed_in_national_form_is_stored_in_international_form(): void
    {
        $this->postJson('/api/auth/register', [
            'name' => 'Ahmed Adel',
            'phone' => '0111 821 8358',
            'password' => 'correct-horse-battery',
            'password_confirmation' => 'correct-horse-battery',
        ])->assertCreated()
            ->assertJsonPath('data.user.phone', '+201118218358');

        $this->assertDatabaseHas('users', ['phone' => '+201118218358']);
    }

    public function test_the_same_number_cannot_register_twice_even_in_a_different_format(): void
    {
        User::factory()->create(['phone' => '+201118218358']);

        $this->postJson('/api/auth/register', [
            'name' => 'Someone Else',
            'phone' => '01118218358',
            'password' => 'correct-horse-battery',
            'password_confirmation' => 'correct-horse-battery',
        ])
            ->assertStatus(422)
            ->assertJsonPath('errors.phone.0', 'An account with this phone number already exists.');

        $this->assertDatabaseCount('users', 1);
    }

    public function test_registration_rejects_invalid_input(): void
    {
        $this->postJson('/api/auth/register', [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['name', 'phone', 'password']);

        $this->postJson('/api/auth/register', [
            'name' => 'A',
            'phone' => 'not-a-number',
            'password' => 'short',
            'password_confirmation' => 'short',
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['name', 'phone', 'password']);

        $this->postJson('/api/auth/register', [
            'name' => 'Ahmed Adel',
            'phone' => '+201118218358',
            'password' => 'correct-horse-battery',
            'password_confirmation' => 'something-else',
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['password']);

        $this->assertDatabaseCount('users', 0);
    }

    public function test_the_password_is_hashed(): void
    {
        $this->postJson('/api/auth/register', [
            'name' => 'Ahmed Adel',
            'phone' => '+201118218358',
            'password' => 'correct-horse-battery',
            'password_confirmation' => 'correct-horse-battery',
        ])->assertCreated();

        $user = User::sole();

        $this->assertNotSame('correct-horse-battery', $user->password);
        $this->assertTrue(Hash::check('correct-horse-battery', $user->password));
    }

    public function test_the_response_never_contains_the_password_hash(): void
    {
        $response = $this->postJson('/api/auth/register', [
            'name' => 'Ahmed Adel',
            'phone' => '+201118218358',
            'password' => 'correct-horse-battery',
            'password_confirmation' => 'correct-horse-battery',
        ]);

        $this->assertArrayNotHasKey('password', $response->json('data.user'));
    }
}
