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
         * A queued job that fails half way through will be retried, and the
         * retry starts from the top. Without a record of what already went
         * out, every retry would re-notify the users the first attempt had
         * already reached.
         *
         * Each intended delivery is claimed here first. The unique index is
         * what actually enforces it — two workers racing on the same job both
         * try to insert, and exactly one wins.
         */
        Schema::create('notification_deliveries', function (Blueprint $table) {
            $table->id();

            // e.g. "product.created:17:user:42"
            $table->string('dedupe_key', 191)->unique();

            $table->string('notification');
            $table->morphs('notifiable');
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notification_deliveries');
    }
};
