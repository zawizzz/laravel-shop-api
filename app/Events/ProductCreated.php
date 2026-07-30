<?php

declare(strict_types=1);

namespace App\Events;

use App\Models\Product;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class ProductCreated
{
    use Dispatchable, SerializesModels;

    /**
     * @param  int|null  $actorId  who created the product, when a person did.
     *                             Null for a seeder, a console command or a
     *                             test, where there is nobody to exclude from
     *                             the announcement.
     */
    public function __construct(
        public readonly Product $product,
        public readonly ?int $actorId = null,
    ) {}
}
