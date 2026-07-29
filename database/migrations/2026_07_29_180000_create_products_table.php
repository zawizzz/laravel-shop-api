<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->text('description');

            // decimal, not float: money compared or summed as a float drifts.
            // Totals are still computed in integer minor units — see Money.
            $table->decimal('price', 10, 2);

            // Unsigned, so a bug that oversells cannot quietly park the row at
            // a negative number; the database rejects it instead.
            $table->unsignedInteger('stock')->default(0);

            $table->string('image_path')->nullable();

            $table->timestamps();

            // Soft deleted because orders reference products. A hard delete
            // would either break historical orders or cascade them away.
            $table->softDeletes();

            // Product lists are filtered by availability and sorted by price
            // or recency far more often than anything else.
            $table->index(['deleted_at', 'stock']);
            $table->index('price');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('products');
    }
};
