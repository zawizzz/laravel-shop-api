<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\OtpPurpose;
use App\Models\OtpCode;
use App\Notifications\SendOtpCode;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;

/**
 * Issues and checks the one-time codes behind phone verification and password
 * resets.
 *
 * Rules enforced here rather than in the controllers, so both flows get them:
 *
 *  - only the hash of a code is stored;
 *  - issuing a new code invalidates any earlier live code for the same phone
 *    and purpose, so a resend cannot leave two working codes behind;
 *  - a code is single-use and expires;
 *  - guesses against a single code are capped.
 */
class OtpService
{
    /** A code is burned after this many wrong guesses. */
    private const MAX_ATTEMPTS = 5;

    /**
     * Generate, store and send a code. Returns the plaintext so the caller can
     * echo it back in local/testing environments — see shop.otp.expose_in_response.
     */
    public function issue(string $phone, OtpPurpose $purpose): string
    {
        // Any code still outstanding for this phone and purpose is retired
        // first. Otherwise "resend" would widen the guessing surface instead
        // of replacing the old code.
        OtpCode::query()
            ->where('phone', $phone)
            ->where('purpose', $purpose)
            ->whereNull('consumed_at')
            ->update(['consumed_at' => now()]);

        $code = $this->generateCode();
        $ttl = (int) config('shop.otp.ttl_minutes');

        OtpCode::create([
            'phone' => $phone,
            'purpose' => $purpose,
            'code_hash' => Hash::make($code),
            'expires_at' => now()->addMinutes($ttl),
        ]);

        // Sent on demand rather than to a User: password-reset codes are issued
        // for a phone number before we know, or admit, whether an account exists.
        Notification::route('sms', $phone)
            ->notify(new SendOtpCode($code, $purpose, $ttl));

        return $code;
    }

    /**
     * Check a submitted code and, on success, consume it so it cannot be reused.
     */
    public function consume(string $phone, OtpPurpose $purpose, string $code): bool
    {
        $record = OtpCode::query()
            ->where('phone', $phone)
            ->where('purpose', $purpose)
            ->usable()
            ->latest('id')
            ->first();

        if ($record === null) {
            return false;
        }

        if ($record->attempts >= self::MAX_ATTEMPTS) {
            // Burn it rather than leaving a permanently-locked row that a
            // resend would have to work around.
            $record->consume();

            return false;
        }

        if (! Hash::check($code, $record->code_hash)) {
            $record->increment('attempts');

            return false;
        }

        $record->consume();

        return true;
    }

    private function generateCode(): string
    {
        $length = (int) config('shop.otp.length');

        // random_int, not rand: these codes guard account access.
        return str_pad(
            (string) random_int(0, (10 ** $length) - 1),
            $length,
            '0',
            STR_PAD_LEFT,
        );
    }
}
