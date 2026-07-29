<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('otp_codes', function (Blueprint $table) {
            $table->id();

            // Keyed by phone rather than user_id: a password-reset code has to
            // be issuable before we are willing to say whether that phone
            // belongs to an account.
            $table->string('phone', 20);
            $table->string('purpose', 32);

            // Only the hash is stored. A leaked database row should not be
            // enough to take over an account.
            $table->string('code_hash');

            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('expires_at');
            $table->timestamp('consumed_at')->nullable();
            $table->timestamps();

            // Every lookup is "the newest live code for this phone and
            // purpose", which this index serves directly.
            $table->index(['phone', 'purpose', 'consumed_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('otp_codes');
    }
};
