<?php

declare(strict_types=1);

use App\Enums\OrderStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();

            $table->string('status', 20)->default(OrderStatus::Pending->value);
            $table->decimal('total', 12, 2);

            /*
             * Optional client-supplied key from the Idempotency-Key header. A
             * retried POST — the customer tapped twice, or the network dropped
             * the response — returns the original order instead of placing a
             * second one.
             *
             * Unique per user rather than globally: one customer's key must
             * never be able to collide with, or reveal, another's.
             */
            $table->string('idempotency_key', 64)->nullable();

            $table->timestamps();

            $table->unique(['user_id', 'idempotency_key']);

            // "My orders, newest first" and the admin's status filter.
            $table->index(['user_id', 'created_at']);
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('orders');
    }
};
