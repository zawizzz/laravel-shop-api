<?php

declare(strict_types=1);

namespace App\Providers;

use App\Notifications\Channels\SmsChannel;
use App\Support\PhoneNumber;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Notification;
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
        $this->configureNotificationChannels();
        $this->guardOtpExposure();
    }

    /**
     * Registers `sms` as a notification channel name, so notifications can say
     * `via: ['sms']` and models can answer with routeNotificationForSms().
     */
    private function configureNotificationChannels(): void
    {
        Notification::extend('sms', fn ($app) => $app->make(SmsChannel::class));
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
        // Limiters run before the FormRequest normalises the input, so the key
        // is normalised here too — otherwise "0111..." and "+20111..." would
        // get a separate budget each.
        RateLimiter::for('auth', fn (Request $request) => [
            Limit::perMinute(10)->by('auth:'.$this->phoneKey($request)),
            Limit::perMinute(30)->by($request->ip()),
        ]);

        // Sending a code is the expensive half — in a real deployment every
        // request here costs money at an SMS gateway — so it is capped per
        // hour and per number rather than per minute.
        RateLimiter::for('otp', fn (Request $request) => [
            Limit::perHour((int) config('shop.otp.throttle_per_hour'))
                ->by('otp:'.$this->phoneKey($request)),
            Limit::perHour((int) config('shop.otp.throttle_per_hour') * 5)
                ->by('otp-ip:'.$request->ip()),
        ]);
    }

    private function phoneKey(Request $request): string
    {
        $phone = $request->input('phone');

        return is_string($phone) ? PhoneNumber::normalize($phone) : '';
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
