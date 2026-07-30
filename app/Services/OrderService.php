<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\InsufficientStockException;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Support\Money;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Places orders without ever letting the store sell stock it does not have.
 *
 * The whole method is one transaction, so an order either exists complete with
 * its lines and the matching stock deductions, or it does not exist at all.
 * There is no state in between for a failure to leave behind.
 */
class OrderService
{
    /**
     * MySQL aborts one side of a deadlock; Laravel retries the closure when it
     * does. Three attempts is enough for genuine lock contention without
     * hiding a real bug behind retries.
     */
    private const TRANSACTION_ATTEMPTS = 3;

    public function __construct(private readonly OrderStatusService $statuses) {}

    /**
     * @param  array<int, array{product_id: int|string, quantity: int|string}>  $lines
     */
    public function place(User $user, array $lines, ?string $idempotencyKey = null): OrderPlacement
    {
        try {
            return DB::transaction(
                fn () => $this->createOrder($user, $lines, $idempotencyKey),
                self::TRANSACTION_ATTEMPTS,
            );
        } catch (UniqueConstraintViolationException $e) {
            // Two requests carrying the same idempotency key raced each other
            // and this one lost the insert. The winner's order is the answer.
            $existing = $this->findByIdempotencyKey($user, $idempotencyKey);

            if ($existing !== null) {
                return new OrderPlacement($existing, wasCreated: false);
            }

            throw $e;
        }
    }

    /**
     * @param  array<int, array{product_id: int|string, quantity: int|string}>  $lines
     */
    private function createOrder(User $user, array $lines, ?string $idempotencyKey): OrderPlacement
    {
        $existing = $this->findByIdempotencyKey($user, $idempotencyKey);

        if ($existing !== null) {
            return new OrderPlacement($existing, wasCreated: false);
        }

        $quantities = $this->quantitiesByProduct($lines);
        $products = $this->lockProducts(array_keys($quantities));

        $this->guardAgainstMissingProducts($quantities, $products);
        $this->guardAgainstInsufficientStock($quantities, $products);

        $order = Order::create([
            'user_id' => $user->id,
            'total' => '0.00',
            'idempotency_key' => $idempotencyKey,
        ]);

        $totalMinorUnits = 0;

        foreach ($quantities as $productId => $quantity) {
            $product = $products[$productId];

            $lineTotal = Money::toMinorUnits($product->price) * $quantity;
            $totalMinorUnits += $lineTotal;

            $order->items()->create([
                'product_id' => $product->id,
                // Copied, so an admin repricing this product tomorrow cannot
                // change what the customer was charged today.
                'product_title' => $product->title,
                'unit_price' => $product->price,
                'quantity' => $quantity,
                'line_total' => Money::toDecimalString($lineTotal),
            ]);

            // Safe without a conditional check because the row is locked for
            // the life of this transaction — see lockProducts().
            $product->forceFill(['stock' => $product->stock - $quantity])->save();
        }

        $order->forceFill(['total' => Money::toDecimalString($totalMinorUnits)])->save();

        // Opens the audit trail at the point the order came into existence, so
        // the history reads from placement rather than from the first edit.
        $this->statuses->recordPlacement($order, $user);

        return new OrderPlacement($order->load('items.product'), wasCreated: true);
    }

    /**
     * Collapses the submitted lines into quantity-per-product, sorted by id.
     *
     * The sort is the important part. Two customers ordering products 7 and 9
     * at the same time must take those two row locks in the same order, or
     * each can end up holding the lock the other needs. Ordering every lock
     * acquisition by primary key makes that deadlock impossible.
     *
     * @param  array<int, array{product_id: int|string, quantity: int|string}>  $lines
     * @return array<int, int>
     */
    private function quantitiesByProduct(array $lines): array
    {
        $quantities = [];

        foreach ($lines as $line) {
            $productId = (int) $line['product_id'];

            // Validation rejects duplicate ids, but summing rather than
            // overwriting means a slip here cannot silently drop a quantity.
            $quantities[$productId] = ($quantities[$productId] ?? 0) + (int) $line['quantity'];
        }

        ksort($quantities);

        return $quantities;
    }

    /**
     * @param  array<int, int>  $productIds
     * @return Collection<int, Product>
     */
    private function lockProducts(array $productIds)
    {
        return Product::query()
            ->whereIn('id', $productIds)
            ->orderBy('id')
            // SELECT ... FOR UPDATE. Every concurrent order touching these
            // products queues behind this read until the transaction ends, so
            // the stock figures below cannot go stale between the check and
            // the deduction. This is the difference between "we looked and
            // there were two left" and "there are two left".
            ->lockForUpdate()
            ->get()
            ->keyBy('id');
    }

    /**
     * @param  array<int, int>  $quantities
     * @param  Collection<int, Product>  $products
     */
    private function guardAgainstMissingProducts(array $quantities, $products): void
    {
        // Validation already checked these exist, but a product can be deleted
        // between validating and locking.
        $missing = array_diff(array_keys($quantities), $products->keys()->all());

        if ($missing === []) {
            return;
        }

        throw ValidationException::withMessages([
            'items' => ['One or more of the selected products is no longer available.'],
        ]);
    }

    /**
     * @param  array<int, int>  $quantities
     * @param  Collection<int, Product>  $products
     */
    private function guardAgainstInsufficientStock(array $quantities, $products): void
    {
        $shortfalls = [];
        $position = 0;

        foreach ($quantities as $productId => $quantity) {
            $product = $products[$productId];

            if ($product->stock < $quantity) {
                $shortfalls[$position] = [
                    'product_id' => $product->id,
                    'title' => $product->title,
                    'requested' => $quantity,
                    'available' => $product->stock,
                ];
            }

            $position++;
        }

        // Checked for every line before anything is written. An order is all
        // of its lines or none of them — never the affordable half.
        if ($shortfalls !== []) {
            throw new InsufficientStockException($shortfalls);
        }
    }

    private function findByIdempotencyKey(User $user, ?string $key): ?Order
    {
        if ($key === null) {
            return null;
        }

        return Order::query()
            ->where('user_id', $user->id)
            ->where('idempotency_key', $key)
            ->with('items.product')
            ->first();
    }
}
