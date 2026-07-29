<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');

            // The phone number is the login identifier, so it is unique and
            // stored in one normalised form (E.164, e.g. +201118218358).
            // Normalisation happens before validation — see NormalizesPhone.
            $table->string('phone', 20)->unique();
            $table->timestamp('phone_verified_at')->nullable();

            $table->string('password');

            // A single boolean is enough for the two roles this store has.
            // A full roles table would be scaffolding without a second use.
            $table->boolean('is_admin')->default(false);

            $table->rememberToken();
            $table->timestamps();
        });

        // Laravel's stock password_reset_tokens table is keyed by email and is
        // not created here: resets go through phone OTP codes instead.

        Schema::create('sessions', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->foreignId('user_id')->nullable()->index();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('users');
        Schema::dropIfExists('sessions');
    }
};
