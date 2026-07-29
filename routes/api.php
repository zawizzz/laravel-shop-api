<?php

declare(strict_types=1);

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
