<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        /*
         * An append-only record of every status change an order actually
         * went through. Rows are never updated or deleted: the point of an
         * audit trail is that it cannot be tidied up afterwards.
         */
        Schema::create('order_status_histories', function (Blueprint $table) {
            $table->id();

            $table->foreignId('order_id')->constrained()->cascadeOnDelete();

            // Null for the very first row, which records the order being
            // placed and therefore has nothing before it.
            $table->string('from_status', 20)->nullable();
            $table->string('to_status', 20);

            // Nullable so a change made by the system rather than a person —
            // an automated cancellation, say — is still recorded rather than
            // being attributed to whoever happened to be logged in. Kept on
            // delete so the trail survives the account being removed.
            $table->foreignId('changed_by_user_id')->nullable()->constrained('users')->nullOnDelete();

            $table->timestamp('created_at')->useCurrent();

            $table->index(['order_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_status_histories');
    }
};
