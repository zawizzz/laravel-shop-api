<?php

use App\Support\ApiResponse;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Rate limiter definition lives in AppServiceProvider::boot().
        $middleware->throttleApi();
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // This project serves JSON and nothing else, so every failure renders
        // as JSON regardless of the Accept header a client happened to send.
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => true);

        $exceptions->render(fn (AuthenticationException $e) => ApiResponse::error(
            'Unauthenticated.', 401
        ));

        $exceptions->render(fn (AuthorizationException $e) => ApiResponse::error(
            // Policies raise this with their own message; fall back to a
            // generic one so we never echo an internal explanation.
            $e->getMessage() !== '' && $e->getMessage() !== 'This action is unauthorized.'
                ? $e->getMessage()
                : 'This action is unauthorized.',
            403
        ));

        $exceptions->render(fn (AccessDeniedHttpException $e) => ApiResponse::error(
            'This action is unauthorized.', 403
        ));

        // Both explicit `findOrFail` calls and failed route-model binding land
        // here. Deliberately vague: telling a user that order 42 exists but is
        // not theirs is itself a leak, so missing and forbidden look identical.
        $exceptions->render(fn (ModelNotFoundException $e) => ApiResponse::error(
            'Resource not found.', 404
        ));

        $exceptions->render(fn (NotFoundHttpException $e) => ApiResponse::error(
            'Resource not found.', 404
        ));

        $exceptions->render(fn (MethodNotAllowedHttpException $e) => ApiResponse::error(
            'The requested method is not supported for this endpoint.', 405
        ));
    })->create();
