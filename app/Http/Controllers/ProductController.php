<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\Product\IndexProductRequest;
use App\Http\Requests\Product\StoreProductRequest;
use App\Http\Requests\Product\UpdateProductRequest;
use App\Http\Resources\ProductResource;
use App\Models\Product;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class ProductController extends Controller
{
    /*
     * Every action defers its access decision to ProductPolicy: browsing is
     * open to any signed-in user, writing is admin-only. The checks are called
     * explicitly rather than through authorizeResource(), which needs the
     * controller-middleware API Laravel 11 removed.
     */

    public function index(IndexProductRequest $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', Product::class);

        $products = Product::query()
            ->when($request->filled('search'), function ($query) use ($request) {
                $term = '%'.$request->string('search').'%';

                $query->where(fn ($q) => $q
                    ->where('title', 'like', $term)
                    ->orWhere('description', 'like', $term));
            })
            ->when($request->filled('min_price'), fn ($q) => $q->where('price', '>=', $request->float('min_price')))
            ->when($request->filled('max_price'), fn ($q) => $q->where('price', '<=', $request->float('max_price')))
            ->when($request->has('in_stock'), fn ($q) => $request->boolean('in_stock')
                ? $q->where('stock', '>', 0)
                : $q->where('stock', '=', 0))
            ->orderBy(
                $request->string('sort')->toString() ?: 'created_at',
                $request->string('direction')->toString() ?: 'desc',
            )
            // Ties on a non-unique sort column would otherwise order
            // differently from page to page and drop or repeat rows.
            ->orderBy('id', 'desc')
            ->paginate($request->integer('per_page') ?: config('shop.products.per_page'))
            ->withQueryString();

        return ProductResource::collection($products);
    }

    public function show(Product $product): JsonResponse
    {
        $this->authorize('view', $product);

        return ApiResponse::success(new ProductResource($product));
    }

    public function store(StoreProductRequest $request): JsonResponse
    {
        $this->authorize('create', Product::class);

        $product = Product::create([
            ...$request->safe()->only(['title', 'description', 'price', 'stock']),
            'image_path' => $this->storeImage($request->file('image')),
        ]);

        return ApiResponse::created(new ProductResource($product), 'Product created.');
    }

    public function update(UpdateProductRequest $request, Product $product): JsonResponse
    {
        $this->authorize('update', $product);

        $previousImage = $product->image_path;

        DB::transaction(function () use ($request, $product) {
            $attributes = $request->safe()->only(['title', 'description', 'price', 'stock']);

            if ($request->hasFile('image')) {
                $attributes['image_path'] = $this->storeImage($request->file('image'));
            }

            $product->update($attributes);
        });

        // Only after the row is safely committed, and only if it actually
        // changed — deleting first would lose the image if the update failed.
        if ($request->hasFile('image') && $previousImage !== null) {
            $this->deleteImage($previousImage);
        }

        return ApiResponse::success(new ProductResource($product->fresh()), 'Product updated.');
    }

    public function destroy(Product $product): JsonResponse
    {
        $this->authorize('delete', $product);

        // Soft delete, and the image file stays: existing orders still refer to
        // this product and should keep rendering.
        $product->delete();

        return ApiResponse::message('Product deleted.');
    }

    private function storeImage(UploadedFile $image): string
    {
        return $image->store(
            config('shop.products.image_directory'),
            config('shop.products.image_disk'),
        );
    }

    private function deleteImage(string $path): void
    {
        Storage::disk(config('shop.products.image_disk'))->delete($path);
    }
}
