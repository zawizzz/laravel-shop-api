<?php

use App\Support\ApiResponse;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Rate limiter definition lives in AppServiceProvider::boot().
        $middleware->throttleApi();

        /*
         * There is no login page to send anyone to.
         *
         * Laravel's auth middleware resolves a redirect target for guests
         * whose request does not announce that it wants JSON, and the default
         * target is route('login'). In an API-only app that route does not
         * exist, so a caller who simply forgot the Accept header got a 500
         * about an undefined route instead of a 401. Returning null keeps the
         * exception redirect-free, and it renders as 401 JSON like every other
         * failure here.
         */
        $middleware->redirectGuestsTo(fn () => null);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // This project serves JSON and nothing else, so every failure renders
        // as JSON regardless of the Accept header a client happened to send.
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => true);

        $exceptions->render(fn (AuthenticationException $e) => ApiResponse::error(
            'Unauthenticated.', 401
        ));

        /*
         * Everything else is matched on the prepared exception rather than on
         * the original one. Laravel normalises failures before render
         * callbacks run: a ModelNotFoundException, a missed route and a policy
         * that denied as not-found all arrive here as an HTTP exception
         * carrying a status. Matching the status covers all three, and cannot
         * silently stop working if the framework changes which concrete class
         * it picks.
         */
        $exceptions->render(function (HttpExceptionInterface $e) {
            return match ($e->getStatusCode()) {
                403 => ApiResponse::error('This action is unauthorized.', 403),

                // Deliberately vague, and deliberately identical for "does not
                // exist" and "exists but is not yours". Telling a stranger that
                // order 42 is real is itself a leak.
                404 => ApiResponse::error('Resource not found.', 404),

                405 => ApiResponse::error('The requested method is not supported for this endpoint.', 405),

                // Returning null hands the exception back to Laravel, so
                // throttling (429), maintenance mode (503) and the rest keep
                // their standard treatment.
                default => null,
            };
        });
    })->create();
