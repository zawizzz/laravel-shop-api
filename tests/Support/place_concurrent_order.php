<?php

declare(strict_types=1);

/*
 * Places one order, in its own process, against the test database.
 *
 * ConcurrentOrderTest spawns several of these at once to put real simultaneous
 * requests through OrderService. Nothing else can prove that the row locking
 * works: inside a single PHP process the transactions are serial by
 * construction, so a same-process "concurrency" test would pass even with the
 * locking removed.
 *
 * Usage: php place_concurrent_order.php <userId> <productId> <quantity> <startAt> [idempotencyKey]
 *
 * `startAt` is a unix timestamp with microseconds. Every process busy-waits
 * until it passes, so they all reach the transaction together instead of
 * queueing up behind each other's boot time.
 */

use App\Exceptions\InsufficientStockException;
use App\Models\User;
use App\Services\OrderService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;

require __DIR__.'/../../vendor/autoload.php';

/** @var Application $app */
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$userId = (int) ($argv[1] ?? 0);
$productId = (int) ($argv[2] ?? 0);
$quantity = (int) ($argv[3] ?? 1);
$startAt = (float) ($argv[4] ?? 0);
$idempotencyKey = $argv[5] ?? null;

// Warm the connection before the barrier, so the handshake is not part of what
// the processes are racing on.
$app->make('db')->connection()->getPdo();

while (microtime(true) < $startAt) {
    usleep(100);
}

try {
    $placement = $app->make(OrderService::class)->place(
        User::findOrFail($userId),
        [['product_id' => $productId, 'quantity' => $quantity]],
        $idempotencyKey,
    );

    echo json_encode([
        'result' => $placement->wasCreated ? 'placed' : 'replayed',
        'order_id' => $placement->order->id,
    ]);
} catch (InsufficientStockException) {
    echo json_encode(['result' => 'rejected']);
} catch (Throwable $e) {
    echo json_encode([
        'result' => 'error',
        'message' => $e::class.': '.$e->getMessage(),
    ]);
}
