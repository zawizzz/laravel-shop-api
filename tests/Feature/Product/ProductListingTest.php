<?php

declare(strict_types=1);

namespace Tests\Feature\Product;

use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProductListingTest extends TestCase
{
    use RefreshDatabase;

    public function test_browsing_products_requires_authentication(): void
    {
        Product::factory()->create();

        $this->getJson('/api/products')->assertUnauthorized();
        $this->getJson('/api/products/1')->assertUnauthorized();
    }

    public function test_a_signed_in_user_can_browse_products(): void
    {
        Sanctum::actingAs(User::factory()->create());
        Product::factory()->count(3)->create();

        $this->getJson('/api/products')
            ->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonStructure([
                'data' => [['id', 'title', 'description', 'price', 'stock', 'in_stock', 'image_url']],
                'links',
                'meta' => ['current_page', 'per_page', 'total'],
            ]);
    }

    public function test_a_user_can_view_a_single_product(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $product = Product::factory()->priced(19.99)->withStock(4)->create(['title' => 'Kettle']);

        $this->getJson("/api/products/{$product->id}")
            ->assertOk()
            ->assertJsonPath('data.title', 'Kettle')
            ->assertJsonPath('data.price', '19.99')
            ->assertJsonPath('data.stock', 4)
            ->assertJsonPath('data.in_stock', true);
    }

    public function test_an_unknown_product_returns_404(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/products/999')
            ->assertNotFound()
            ->assertJsonPath('message', 'Resource not found.');
    }

    public function test_a_deleted_product_is_hidden_from_browsing(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $product = Product::factory()->create();
        $product->delete();

        $this->getJson('/api/products')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/products/{$product->id}")->assertNotFound();
    }

    public function test_prices_are_returned_as_strings_with_two_decimals(): void
    {
        Sanctum::actingAs(User::factory()->create());
        Product::factory()->priced(20)->create();

        // Serialising money as a JSON number invites clients to parse it as a
        // float, which is where rounding errors start.
        $this->getJson('/api/products')
            ->assertOk()
            ->assertJsonPath('data.0.price', '20.00');
    }

    public function test_products_can_be_searched_by_title_and_description(): void
    {
        Sanctum::actingAs(User::factory()->create());

        Product::factory()->create(['title' => 'Electric Kettle', 'description' => 'Boils water']);
        Product::factory()->create(['title' => 'Toaster', 'description' => 'Warms a kettle-adjacent bread']);
        Product::factory()->create(['title' => 'Lamp', 'description' => 'Lights a room']);

        $this->getJson('/api/products?search=kettle')
            ->assertOk()
            ->assertJsonCount(2, 'data');
    }

    public function test_products_can_be_filtered_by_price_range(): void
    {
        Sanctum::actingAs(User::factory()->create());

        Product::factory()->priced(10)->create();
        Product::factory()->priced(50)->create();
        Product::factory()->priced(100)->create();

        $this->getJson('/api/products?min_price=20&max_price=80')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.price', '50.00');
    }

    public function test_products_can_be_filtered_by_availability(): void
    {
        Sanctum::actingAs(User::factory()->create());

        Product::factory()->withStock(5)->create();
        Product::factory()->outOfStock()->create();

        $this->getJson('/api/products?in_stock=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.in_stock', true);

        $this->getJson('/api/products?in_stock=0')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.in_stock', false);
    }

    public function test_products_can_be_sorted(): void
    {
        Sanctum::actingAs(User::factory()->create());

        Product::factory()->priced(30)->create(['title' => 'C']);
        Product::factory()->priced(10)->create(['title' => 'A']);
        Product::factory()->priced(20)->create(['title' => 'B']);

        $this->assertSame(
            ['10.00', '20.00', '30.00'],
            $this->getJson('/api/products?sort=price&direction=asc')->json('data.*.price'),
        );

        $this->assertSame(
            ['C', 'B', 'A'],
            $this->getJson('/api/products?sort=title&direction=desc')->json('data.*.title'),
        );
    }

    public function test_results_are_paginated(): void
    {
        Sanctum::actingAs(User::factory()->create());
        Product::factory()->count(25)->create();

        $first = $this->getJson('/api/products?per_page=10')->assertOk();
        $first->assertJsonCount(10, 'data')
            ->assertJsonPath('meta.total', 25)
            ->assertJsonPath('meta.current_page', 1);

        $second = $this->getJson('/api/products?per_page=10&page=2')->assertOk();
        $second->assertJsonCount(10, 'data')->assertJsonPath('meta.current_page', 2);

        // Pages must not overlap, or a client walking the list sees duplicates.
        $this->assertSame(
            [],
            array_intersect($first->json('data.*.id'), $second->json('data.*.id')),
        );
    }

    public function test_pagination_is_stable_when_the_sort_column_has_ties(): void
    {
        Sanctum::actingAs(User::factory()->create());
        Product::factory()->count(20)->priced(10)->create();

        $ids = array_merge(
            $this->getJson('/api/products?sort=price&per_page=10')->json('data.*.id'),
            $this->getJson('/api/products?sort=price&per_page=10&page=2')->json('data.*.id'),
        );

        // Twenty identically priced products still have to come back as twenty
        // distinct rows across two pages.
        $this->assertCount(20, array_unique($ids));
    }

    public function test_invalid_list_parameters_are_rejected(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/products?sort=password')
            ->assertStatus(422)
            ->assertJsonValidationErrors('sort');

        $this->getJson('/api/products?direction=sideways')
            ->assertStatus(422)
            ->assertJsonValidationErrors('direction');

        $this->getJson('/api/products?min_price=100&max_price=10')
            ->assertStatus(422)
            ->assertJsonValidationErrors('max_price');

        $this->getJson('/api/products?per_page=5000')
            ->assertStatus(422)
            ->assertJsonValidationErrors('per_page');
    }
}
