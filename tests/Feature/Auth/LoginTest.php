<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class LoginTest extends TestCase
{
    use RefreshDatabase;

    private function user(): User
    {
        return User::factory()->create([
            'phone' => '+201118218358',
            'password' => Hash::make('correct-horse-battery'),
        ]);
    }

    public function test_a_user_can_sign_in_with_their_phone_number(): void
    {
        $user = $this->user();

        $this->postJson('/api/auth/login', [
            'phone' => '+201118218358',
            'password' => 'correct-horse-battery',
        ])
            ->assertOk()
            ->assertJsonPath('data.user.id', $user->id)
            ->assertJsonStructure(['message', 'data' => ['user', 'token']]);
    }

    public function test_sign_in_accepts_the_number_in_national_form(): void
    {
        $this->user();

        $this->postJson('/api/auth/login', [
            'phone' => '0111 821 8358',
            'password' => 'correct-horse-battery',
        ])->assertOk();
    }

    public function test_the_returned_token_works_and_is_recorded(): void
    {
        $user = $this->user();

        $token = $this->postJson('/api/auth/login', [
            'phone' => '+201118218358',
            'password' => 'correct-horse-battery',
            'device_name' => 'iphone-15',
        ])->json('data.token');

        $this->withToken($token)->getJson('/api/auth/me')->assertOk();

        $this->assertDatabaseHas('personal_access_tokens', [
            'tokenable_id' => $user->id,
            'name' => 'iphone-15',
        ]);
    }

    public function test_a_wrong_password_and_an_unknown_number_fail_identically(): void
    {
        $this->user();

        $wrongPassword = $this->postJson('/api/auth/login', [
            'phone' => '+201118218358',
            'password' => 'not-the-password',
        ])->assertStatus(422);

        $unknownNumber = $this->postJson('/api/auth/login', [
            'phone' => '+201230000000',
            'password' => 'correct-horse-battery',
        ])->assertStatus(422);

        // Identical bodies: the API must not let an attacker discover which
        // phone numbers have accounts by comparing responses.
        $this->assertSame($wrongPassword->json(), $unknownNumber->json());
        $this->assertSame(
            'These credentials do not match our records.',
            $wrongPassword->json('errors.phone.0'),
        );
    }

    public function test_login_requires_both_fields(): void
    {
        $this->postJson('/api/auth/login', [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['phone', 'password']);
    }

    public function test_protected_routes_reject_requests_without_a_token(): void
    {
        $this->getJson('/api/auth/me')
            ->assertUnauthorized()
            ->assertExactJson(['message' => 'Unauthenticated.']);
    }

    public function test_protected_routes_reject_a_garbage_token(): void
    {
        $this->withToken('not-a-real-token')
            ->getJson('/api/auth/me')
            ->assertUnauthorized();
    }

    public function test_signing_out_revokes_only_the_token_that_was_used(): void
    {
        $user = $this->user();

        $phone = $this->postJson('/api/auth/login', [
            'phone' => '+201118218358',
            'password' => 'correct-horse-battery',
            'device_name' => 'phone',
        ])->json('data.token');

        $laptop = $this->postJson('/api/auth/login', [
            'phone' => '+201118218358',
            'password' => 'correct-horse-battery',
            'device_name' => 'laptop',
        ])->json('data.token');

        $this->withToken($phone)->postJson('/api/auth/logout')->assertOk();

        $this->forgetResolvedUser()
            ->withToken($phone)->getJson('/api/auth/me')->assertUnauthorized();

        $this->forgetResolvedUser()
            ->withToken($laptop)->getJson('/api/auth/me')->assertOk();

        $this->assertSame(1, $user->tokens()->count());
    }

    public function test_repeated_failed_sign_ins_are_throttled(): void
    {
        $this->user();

        // The limiter allows ten attempts a minute against one number.
        foreach (range(1, 10) as $ignored) {
            $this->postJson('/api/auth/login', [
                'phone' => '+201118218358',
                'password' => 'wrong',
            ])->assertStatus(422);
        }

        $this->postJson('/api/auth/login', [
            'phone' => '+201118218358',
            'password' => 'wrong',
        ])->assertStatus(429);
    }

    public function test_throttling_follows_the_number_not_its_formatting(): void
    {
        $this->user();

        foreach (range(1, 10) as $ignored) {
            $this->postJson('/api/auth/login', [
                'phone' => '+201118218358',
                'password' => 'wrong',
            ])->assertStatus(422);
        }

        // Rewriting the same number in national form must not hand the
        // attacker a fresh budget.
        $this->postJson('/api/auth/login', [
            'phone' => '01118218358',
            'password' => 'wrong',
        ])->assertStatus(429);
    }
}
