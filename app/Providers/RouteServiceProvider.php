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
     * Define your route model bindings, pattern filters, and other route configuration.
     */
    public function boot(): void
    {
        RateLimiter::for('api', function (Request $request) {
            // Photo uploads carry their own 10/min bucket on the route. Do not
            // also count them against the shared 60/min bucket: one expensive
            // burst must not starve unrelated API calls (ship review #30).
            if ($request->is('api/profile/photo') && $request->isMethod('POST')) {
                return Limit::none();
            }
            // Signature uploads carry their own 10/min bucket on the route.
            // Do not also count them against the shared 60/min bucket (same
            // rule as photo uploads, ship review #30 / #40).
            if ($request->is('api/profile/signature') && $request->isMethod('POST')) {
                return Limit::none();
            }

            return Limit::perMinute(60)->by($request->user()?->id ?: $request->ip());
        });

        // Profile photos are CPU- and storage-expensive; keep them off the
        // shared 60/min API bucket so uploads cannot starve ordinary calls.
        RateLimiter::for('profile-photo-upload', function (Request $request) {
            return Limit::perMinute(10)->by($request->user()?->id ?: $request->ip());
        });

        // Reminders queue up to 100 emails per request; without a dedicated
        // bucket one actor could replay the endpoint ~60×/min and mail-bomb
        // a colleague through legitimate authority (ship closeout B5).
        RateLimiter::for('wfh-remind', function (Request $request) {
            return Limit::perMinute(6)->by($request->user()?->id ?: $request->ip());
        });

        // Signature uploads run the same Intervention image decode as photo
        // uploads (CPU-heavy); give them their own bucket instead of letting
        // them drain the shared 60/min API bucket (ship review #40).
        RateLimiter::for('profile-signature-upload', function (Request $request) {
            return Limit::perMinute(10)->by($request->user()?->id ?: $request->ip());
        });

        RateLimiter::for('auth', function (Request $request) {
            return Limit::perMinute(5)->by($request->input('email').'|'.$request->ip());
        });

        // Bound route params are numeric keys. Constrain them at the router so a
        // non-numeric segment misses the route (404) instead of reaching the
        // database and raising a QueryException (500).
        //
        // `{team}` is bounded to 10 digits (ship review #50): `[0-9]+` admitted a
        // 20-digit segment, which overflowed the controller's `int $team`
        // parameter and answered 500. No team id approaches 10 digits, so
        // anything longer is a malformed id and belongs with the 404s.
        Route::pattern('user', '[0-9]+');
        Route::pattern('report', '[0-9]+');
        Route::pattern('role', '[0-9]+');
        Route::pattern('id', '[0-9]+');
        Route::pattern('team', '[0-9]{1,10}');
        Route::pattern('activity', '[0-9]+');
        Route::pattern('attendance', '[0-9]+');
        Route::pattern('attachment', '[0-9]+');

        $this->routes(function () {
            Route::middleware('api')
                ->prefix('api')
                ->group(base_path('routes/api.php'));

            Route::middleware('web')
                ->group(base_path('routes/web.php'));
        });
    }
}
