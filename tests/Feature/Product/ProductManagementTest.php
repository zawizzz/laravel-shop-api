<?php

declare(strict_types=1);

namespace Tests\Feature\Product;

use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProductManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
    }

    /**
     * @return array<string, mixed>
     */
    private function validPayload(array $overrides = []): array
    {
        return array_merge([
            'title' => 'Electric Kettle',
            'description' => 'A 1.7 litre stainless steel kettle.',
            'price' => '349.99',
            'stock' => 12,
            'image' => UploadedFile::fake()->image('kettle.jpg'),
        ], $overrides);
    }

    public function test_an_admin_can_create_a_product(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->postJson('/api/products', $this->validPayload())
            ->assertCreated()
            ->assertJsonPath('data.title', 'Electric Kettle')
            ->assertJsonPath('data.price', '349.99')
            ->assertJsonPath('data.stock', 12)
            ->assertJsonPath('message', 'Product created.');

        $this->assertDatabaseHas('products', [
            'title' => 'Electric Kettle',
            'price' => '349.99',
            'stock' => 12,
        ]);
    }

    public function test_the_uploaded_image_is_stored_and_exposed_as_a_url(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());

        $response = $this->postJson('/api/products', $this->validPayload())->assertCreated();

        $product = Product::sole();

        Storage::disk('public')->assertExists($product->image_path);
        $this->assertStringStartsWith('products/', $product->image_path);
        $this->assertNotNull($response->json('data.image_url'));
    }

    public function test_a_regular_user_cannot_create_a_product(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/products', $this->validPayload())
            ->assertForbidden()
            ->assertJsonPath('message', 'This action is unauthorized.');

        $this->assertDatabaseCount('products', 0);
    }

    public function test_an_anonymous_request_cannot_create_a_product(): void
    {
        $this->postJson('/api/products', $this->validPayload())->assertUnauthorized();

        $this->assertDatabaseCount('products', 0);
    }

    public function test_creating_a_product_validates_its_input(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->postJson('/api/products', [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['title', 'description', 'price', 'stock', 'image']);

        $this->assertDatabaseCount('products', 0);
    }

    public function test_creating_a_product_rejects_impossible_values(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->postJson('/api/products', $this->validPayload(['price' => -1]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('price');

        $this->postJson('/api/products', $this->validPayload(['stock' => -5]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('stock');

        // Three decimal places would be silently rounded by the column.
        $this->postJson('/api/products', $this->validPayload(['price' => '10.999']))
            ->assertStatus(422)
            ->assertJsonValidationErrors('price');

        $this->postJson('/api/products', $this->validPayload(['price' => 'free']))
            ->assertStatus(422)
            ->assertJsonValidationErrors('price');

        $this->assertDatabaseCount('products', 0);
    }

    public function test_the_image_must_actually_be_an_image(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->postJson('/api/products', $this->validPayload([
            'image' => UploadedFile::fake()->create('invoice.pdf', 100, 'application/pdf'),
        ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('image');

        $this->postJson('/api/products', $this->validPayload([
            'image' => UploadedFile::fake()->image('huge.jpg')->size(
                (int) config('shop.products.image_max_kilobytes') + 1
            ),
        ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('image');

        $this->assertDatabaseCount('products', 0);
    }

    public function test_an_admin_can_update_a_product(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());
        $product = Product::factory()->create(['title' => 'Old title', 'stock' => 3]);

        $this->putJson("/api/products/{$product->id}", [
            'title' => 'New title',
            'stock' => 9,
        ])
            ->assertOk()
            ->assertJsonPath('data.title', 'New title')
            ->assertJsonPath('data.stock', 9);

        $this->assertDatabaseHas('products', ['id' => $product->id, 'title' => 'New title', 'stock' => 9]);
    }

    public function test_updating_one_field_leaves_the_others_alone(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());
        $product = Product::factory()->priced(50)->create([
            'title' => 'Kettle',
            'description' => 'Original description',
        ]);

        $this->putJson("/api/products/{$product->id}", ['price' => '75.50'])->assertOk();

        $product->refresh();

        $this->assertSame('75.50', (string) $product->price);
        $this->assertSame('Kettle', $product->title);
        $this->assertSame('Original description', $product->description);
        $this->assertNotNull($product->image_path);
    }

    public function test_replacing_the_image_removes_the_old_file(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->postJson('/api/products', $this->validPayload())->assertCreated();
        $product = Product::sole();
        $originalPath = $product->image_path;

        $this->putJson("/api/products/{$product->id}", [
            'image' => UploadedFile::fake()->image('replacement.jpg'),
        ])->assertOk();

        $product->refresh();

        $this->assertNotSame($originalPath, $product->image_path);
        Storage::disk('public')->assertExists($product->image_path);

        // Otherwise every edit leaves an orphaned file behind forever.
        Storage::disk('public')->assertMissing($originalPath);
    }

    public function test_a_regular_user_cannot_update_a_product(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $product = Product::factory()->create(['title' => 'Untouched']);

        $this->putJson("/api/products/{$product->id}", ['title' => 'Hacked'])
            ->assertForbidden();

        $this->assertSame('Untouched', $product->fresh()->title);
    }

    public function test_updating_a_product_validates_its_input(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());
        $product = Product::factory()->create();

        $this->putJson("/api/products/{$product->id}", ['price' => -10, 'stock' => -1, 'title' => ''])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['price', 'stock', 'title']);
    }

    public function test_an_admin_can_delete_a_product(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());
        $product = Product::factory()->create();

        $this->deleteJson("/api/products/{$product->id}")
            ->assertOk()
            ->assertJsonPath('message', 'Product deleted.');

        // Soft deleted: orders that reference this product must keep working.
        $this->assertSoftDeleted('products', ['id' => $product->id]);

        $this->getJson("/api/products/{$product->id}")->assertNotFound();
    }

    public function test_a_regular_user_cannot_delete_a_product(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $product = Product::factory()->create();

        $this->deleteJson("/api/products/{$product->id}")->assertForbidden();

        $this->assertDatabaseHas('products', ['id' => $product->id, 'deleted_at' => null]);
    }

    public function test_writing_to_an_unknown_product_returns_404(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->putJson('/api/products/999', ['title' => 'Ghost'])->assertNotFound();
        $this->deleteJson('/api/products/999')->assertNotFound();
    }
}
