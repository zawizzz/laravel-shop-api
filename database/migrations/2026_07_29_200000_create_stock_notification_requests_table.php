<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_notification_requests', function (Blueprint $table) {
            $table->id();

            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();

            // Null while the user is still waiting; set once the restock
            // notification has gone out. A row is never deleted on
            // fulfilment, so re-subscribing later reuses it.
            $table->timestamp('notified_at')->nullable();

            /*
             * Incremented every time the user subscribes again after being
             * notified. It is what distinguishes "told about the restock in
             * March" from "told about the restock in June" — without it the
             * de-duplication key would be identical across cycles and the
             * second notification would be suppressed as a retry.
             */
            $table->unsignedInteger('cycle')->default(1);

            $table->timestamps();

            /*
             * One row per user per product, enforced by the database rather
             * than by a check-then-insert in PHP. Two identical requests
             * arriving at once cannot both create a subscription, which is
             * what keeps a double-tap from producing two notifications.
             */
            $table->unique(['user_id', 'product_id']);

            // The restock listener asks for "everyone still waiting on this
            // product", which this index answers directly.
            $table->index(['product_id', 'notified_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_notification_requests');
    }
};
