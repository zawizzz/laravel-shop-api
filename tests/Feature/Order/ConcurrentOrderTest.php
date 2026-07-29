<?php

declare(strict_types=1);

namespace Tests\Feature\Order;

use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Puts genuinely simultaneous orders through the service, each in its own OS
 * process.
 *
 * DatabaseMigrations rather than RefreshDatabase: the usual transaction
 * wrapper would keep every row invisible to the other processes, and the whole
 * point here is that they contend over the same rows.
 *
 * These are the only tests that can fail if the `SELECT ... FOR UPDATE` in
 * OrderService::lockProducts() is removed. Inside one process, transactions
 * run one after another whatever the locking says.
 */
#[Group('concurrency')]
class ConcurrentOrderTest extends TestCase
{
    use DatabaseMigrations;

    public function test_simultaneous_orders_cannot_oversell_a_product(): void
    {
        $stock = 5;
        $buyers = 12;

        $product = Product::factory()->withStock($stock)->priced(100)->createQuietly();
        $users = User::factory()->count($buyers)->create();

        $results = $this->placeConcurrently($users, $product, quantity: 1);

        $this->assertNoProcessErrored($results);

        $placed = $this->countWhere($results, 'placed');
        $rejected = $this->countWhere($results, 'rejected');

        // Exactly as many orders as there were units, and every other buyer
        // was told no. Without row locking, several processes read "5 left"
        // at the same time and more than five get through.
        $this->assertSame($stock, $placed, 'Wrong number of orders succeeded.');
        $this->assertSame($buyers - $stock, $rejected);

        $this->assertSame(0, $product->fresh()->stock);
        $this->assertSame($stock, Order::count());
    }

    public function test_stock_never_goes_negative_under_contention(): void
    {
        $product = Product::factory()->withStock(7)->priced(50)->createQuietly();
        $users = User::factory()->count(8)->create();

        // Three units each against seven in stock: the quantities do not
        // divide evenly, so a partial deduction would show up as a negative
        // figure or as a total that does not match.
        $results = $this->placeConcurrently($users, $product, quantity: 3);

        $this->assertNoProcessErrored($results);

        $fresh = $product->fresh();

        $this->assertGreaterThanOrEqual(0, $fresh->stock);
        $this->assertSame(2, $this->countWhere($results, 'placed'));
        $this->assertSame(1, $fresh->stock);

        // The books balance: what was sold plus what is left is what there was.
        $sold = (int) Order::query()->join('order_items', 'orders.id', '=', 'order_items.order_id')
            ->sum('order_items.quantity');

        $this->assertSame(7, $sold + $fresh->stock);
    }

    public function test_simultaneous_replays_of_one_key_place_a_single_order(): void
    {
        $product = Product::factory()->withStock(50)->priced(10)->createQuietly();
        $user = User::factory()->create();

        // The same customer, the same key, six times at once — a double-tap on
        // a flaky connection. Only one order may come out of it.
        $results = $this->placeConcurrently(
            new Collection(array_fill(0, 6, $user)),
            $product,
            quantity: 2,
            idempotencyKey: 'basket-8f2a1c',
        );

        $this->assertNoProcessErrored($results);

        $this->assertSame(1, Order::count());
        $this->assertSame(1, $this->countWhere($results, 'placed'));
        $this->assertSame(5, $this->countWhere($results, 'replayed'));

        // Every process returned the same order, and the stock moved once.
        $this->assertCount(1, array_unique(array_column($results, 'order_id')));
        $this->assertSame(48, $product->fresh()->stock);
    }

    // -- Harness -------------------------------------------------------------

    /**
     * Boots one process per user and releases them all at the same moment.
     *
     * @param  Collection<int, User>|array<int, User>  $users
     * @return array<int, array{result: string, order_id?: int, message?: string}>
     */
    private function placeConcurrently(
        Collection|array $users,
        Product $product,
        int $quantity,
        ?string $idempotencyKey = null,
    ): array {
        $script = __DIR__.'/../../Support/place_concurrent_order.php';

        // Far enough ahead that every process has finished booting and is
        // sitting on the barrier before any of them starts work.
        $startAt = microtime(true) + 3.0;

        $processes = [];

        foreach ($users as $index => $user) {
            $command = array_filter([
                PHP_BINARY,
                $script,
                (string) $user->id,
                (string) $product->id,
                (string) $quantity,
                sprintf('%.6f', $startAt),
                $idempotencyKey,
            ]);

            $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];

            $process = proc_open($command, $descriptors, $pipes, base_path(), $this->childEnvironment());

            $this->assertIsResource($process, 'Could not start a concurrent order process.');

            $processes[$index] = ['process' => $process, 'pipes' => $pipes];
        }

        $results = [];

        foreach ($processes as $index => $handle) {
            $stdout = stream_get_contents($handle['pipes'][1]);
            $stderr = stream_get_contents($handle['pipes'][2]);

            fclose($handle['pipes'][1]);
            fclose($handle['pipes'][2]);
            proc_close($handle['process']);

            $decoded = json_decode(trim($stdout), true);

            $results[$index] = is_array($decoded)
                ? $decoded
                : ['result' => 'error', 'message' => trim($stdout.' '.$stderr)];
        }

        return $results;
    }

    /**
     * The child processes get the test database explicitly. Laravel's .env
     * loader leaves real environment variables alone, so these win over the
     * .env file and a stray run can never touch development data.
     *
     * @return array<string, string>
     */
    private function childEnvironment(): array
    {
        return array_merge(getenv(), [
            'APP_ENV' => 'testing',
            'DB_CONNECTION' => 'mysql',
            'DB_DATABASE' => 'shop_api_test',
            'QUEUE_CONNECTION' => 'sync',
            'CACHE_STORE' => 'array',
            'SESSION_DRIVER' => 'array',
        ]);
    }

    /**
     * @param  array<int, array{result: string, message?: string}>  $results
     */
    private function assertNoProcessErrored(array $results): void
    {
        $errors = array_filter($results, fn (array $r) => $r['result'] === 'error');

        $this->assertSame(
            [],
            $errors,
            "A concurrent process failed:\n".json_encode($errors, JSON_PRETTY_PRINT),
        );
    }

    /**
     * @param  array<int, array{result: string}>  $results
     */
    private function countWhere(array $results, string $result): int
    {
        return count(array_filter($results, fn (array $r) => $r['result'] === $result));
    }
}
