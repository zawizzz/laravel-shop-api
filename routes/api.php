<?php

declare(strict_types=1);

use App\Http\Controllers\Auth\PasswordResetController;
use App\Http\Controllers\Auth\PhoneVerificationController;
use App\Http\Controllers\Auth\RegisteredUserController;
use App\Http\Controllers\Auth\SessionController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\StockNotificationController;
use Illuminate\Support\Facades\Route;

/*
|------------------------------------------------------------------------------
| API routes
|------------------------------------------------------------------------------
|
| Everything here is prefixed with /api by the framework. This project exposes
| no web routes at all — see bootstrap/app.php.
|
*/

Route::get('/health', fn () => response()->json([
    'data' => ['status' => 'ok'],
]))->name('health');

/*
 * Authentication
 *
 * `auth` throttles credential guessing; `otp` additionally caps how often a
 * code can be requested for one number, since each one costs an SMS.
 */
Route::prefix('auth')->name('auth.')->group(function () {
    Route::post('/register', RegisteredUserController::class)
        ->middleware('throttle:otp')
        ->name('register');

    Route::post('/login', [SessionController::class, 'store'])
        ->middleware('throttle:auth')
        ->name('login');

    Route::post('/phone/send-code', [PhoneVerificationController::class, 'send'])
        ->middleware('throttle:otp')
        ->name('phone.send-code');

    Route::post('/phone/verify', [PhoneVerificationController::class, 'verify'])
        ->middleware('throttle:auth')
        ->name('phone.verify');

    Route::post('/password/forgot', [PasswordResetController::class, 'forgot'])
        ->middleware('throttle:otp')
        ->name('password.forgot');

    Route::post('/password/reset', [PasswordResetController::class, 'reset'])
        ->middleware('throttle:auth')
        ->name('password.reset');

    Route::middleware('auth:sanctum')->group(function () {
        Route::get('/me', [SessionController::class, 'me'])->name('me');
        Route::post('/logout', [SessionController::class, 'destroy'])->name('logout');
    });
});

Route::middleware('auth:sanctum')->group(function () {
    /*
     * One resource rather than separate public and admin routes. Who may do
     * what is decided by ProductPolicy: any signed-in user can browse, only an
     * admin can write.
     */
    Route::apiResource('products', ProductController::class);

    /*
     * "Tell me when this is back." One subscription per user per product, so
     * these are singular routes hanging off the product rather than a
     * collection.
     */
    Route::get('/stock-notifications', [StockNotificationController::class, 'index'])
        ->name('stock-notifications.index');
    Route::post('/products/{product}/stock-notification', [StockNotificationController::class, 'store'])
        ->name('products.stock-notification.store');
    Route::delete('/products/{product}/stock-notification', [StockNotificationController::class, 'destroy'])
        ->name('products.stock-notification.destroy');

    /*
     * Orders. Placing one deducts stock inside a single transaction — see
     * App\Services\OrderService.
     */
    Route::get('/orders', [OrderController::class, 'index'])->name('orders.index');
    Route::post('/orders', [OrderController::class, 'store'])->name('orders.store');
    Route::get('/orders/{order}', [OrderController::class, 'show'])->name('orders.show');
    Route::get('/orders/{order}/history', [OrderController::class, 'history'])->name('orders.history');

    // Admin-only; enforced by OrderPolicy::updateStatus.
    Route::patch('/orders/{order}/status', [OrderController::class, 'updateStatus'])
        ->name('orders.status.update');

    /*
     * The `database` notification channel, read back over HTTP. Always scoped
     * to the caller — there is no route that can address another user's
     * notifications.
     */
    Route::prefix('notifications')->name('notifications.')->group(function () {
        Route::get('/', [NotificationController::class, 'index'])->name('index');
        Route::get('/unread-count', [NotificationController::class, 'unreadCount'])->name('unread-count');
        Route::post('/read-all', [NotificationController::class, 'markAllAsRead'])->name('read-all');
        Route::post('/{notification}/read', [NotificationController::class, 'markAsRead'])->name('read');
    });
});
