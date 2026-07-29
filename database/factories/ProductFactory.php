<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Product;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Product>
 */
class ProductFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'title' => ucfirst(fake()->unique()->words(3, true)),
            'description' => fake()->paragraph(),
            'price' => fake()->randomFloat(2, 5, 5000),
            'stock' => fake()->numberBetween(1, 50),
            'image_path' => 'products/'.fake()->uuid().'.jpg',
        ];
    }

    public function outOfStock(): static
    {
        return $this->state(fn (array $attributes) => ['stock' => 0]);
    }

    public function withStock(int $stock): static
    {
        return $this->state(fn (array $attributes) => ['stock' => $stock]);
    }

    public function priced(float $price): static
    {
        return $this->state(fn (array $attributes) => ['price' => $price]);
    }
}
