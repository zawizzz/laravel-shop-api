<?php

declare(strict_types=1);

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        $this->configureModels();
        $this->configureRateLimiting();
        $this->guardOtpExposure();
    }

    private function configureModels(): void
    {
        // Turn silent mistakes into loud ones: accessing an unloaded relation
        // or assigning a non-fillable attribute should fail in development
        // rather than quietly produce an N+1 query or drop the value.
        Model::shouldBeStrict(! $this->app->isProduction());

        Model::unguard(false);
    }

    private function configureRateLimiting(): void
    {
        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(60)
            ->by($request->user()?->id ?: $request->ip()));

        // Auth endpoints are keyed by phone number as well as IP so that one
        // client cannot burn through another user's attempts, and so that a
        // single IP cannot spray guesses across many accounts.
        RateLimiter::for('auth', fn (Request $request) => [
            Limit::perMinute(10)->by((string) $request->input('phone')),
            Limit::perMinute(30)->by($request->ip()),
        ]);
    }

    /**
     * `shop.otp.expose_in_response` is a development affordance that stands in
     * for an SMS gateway. Force it off anywhere that is not local or testing,
     * so that shipping a stale .env cannot turn into an account-takeover hole.
     */
    private function guardOtpExposure(): void
    {
        if (! $this->app->environment(['local', 'testing'])) {
            config(['shop.otp.expose_in_response' => false]);
        }
    }
}
