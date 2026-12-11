<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

class RouteServiceProvider extends ServiceProvider
{
    /**
     * The path to your application's "home" route.
     *
     * Typically, users are redirected here after authentication.
     *
     * @var string
     */
    public const HOME = '/projects';

    /**
     * Define your route model bindings, pattern filters, and other route configuration.
     */
    public function boot(): void
    {
        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(60)->by($request->user()?->id ?: $request->ip());
        });

        RateLimiter::for('ai_chat', function (Request $request) {
            return Limit::perMinute((int) config('ai.security.per_minute_requests_per_user', 60))
                ->by($request->user()?->id ?: $request->ip());
        });

        // The public Solar Quote tool (docs/solar-quote.md). The Solar API is
        // billed per call, so building lookups get a daily cap per visitor.
        RateLimiter::for('solar_quote', function (Request $request) {
            return Limit::perMinute((int) config('solar_quote.limits.per_minute', 60))->by($request->ip());
        });

        RateLimiter::for('solar_quote_insights', function (Request $request) {
            return [
                Limit::perMinute(10)->by('m'.$request->ip()),
                Limit::perDay((int) config('solar_quote.limits.insights_per_day', 40))->by('d'.$request->ip()),
            ];
        });

        // Reading a bill is a paid Claude call: per visitor and site-wide caps.
        RateLimiter::for('solar_quote_bill', function (Request $request) {
            return [
                Limit::perMinute(3)->by('bm'.$request->ip()),
                Limit::perDay((int) config('solar_quote.bill.per_day', 6))->by('bd'.$request->ip()),
                Limit::perDay((int) config('solar_quote.bill.site_per_day', 150))->by('solar-quote-bill-site'),
            ];
        });

        RateLimiter::for('solar_quote_save', function (Request $request) {
            return Limit::perHour((int) config('solar_quote.limits.saves_per_hour', 20))->by($request->ip());
        });

        $this->routes(function () {
            // Before web.php: on its own subdomain the tool owns "/".
            Route::middleware('web')
                ->group(base_path('routes/solar-quote.php'));

            Route::middleware('api')
                ->prefix('api')
                ->group(base_path('routes/api.php'));

            Route::middleware('web')
                ->group(base_path('routes/web.php'));
        });
    }
}
