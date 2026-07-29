<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_items', function (Blueprint $table) {
            $table->id();

            $table->foreignId('order_id')->constrained()->cascadeOnDelete();

            // Restricted, not cascading: deleting a product must never quietly
            // erase the lines of orders that already contain it. Products are
            // soft deleted anyway, so this should not fire in practice.
            $table->foreignId('product_id')->constrained()->restrictOnDelete();

            /*
             * The title and price are copied, not looked up. An admin editing
             * a product tomorrow must not rewrite what a customer was charged
             * today, and a receipt has to keep making sense after the product
             * is renamed or removed from the catalogue.
             */
            $table->string('product_title');
            $table->decimal('unit_price', 10, 2);

            $table->unsignedInteger('quantity');
            $table->decimal('line_total', 12, 2);

            $table->timestamps();

            // One line per product per order; quantities are merged, not
            // repeated.
            $table->unique(['order_id', 'product_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_items');
    }
};
