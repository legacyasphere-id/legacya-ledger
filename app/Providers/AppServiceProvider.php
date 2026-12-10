<?php

namespace App\Providers;

use App\Services\Ledger\TenantContext;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(TenantContext::class, static fn () => new TenantContext());
    }

    public function boot(): void
    {
        $trustedProxies = trim((string) config('ledger.trusted_proxies', ''));
        if ($trustedProxies !== '') {
            $proxies = $trustedProxies === '*'
                ? '*'
                : array_values(array_filter(array_map('trim', explode(',', $trustedProxies))));
            TrustProxies::at($proxies);
        }

        if ($this->app->environment('production') || config('ledger.force_https', false)) {
            URL::forceScheme('https');
        }

        RateLimiter::for('ledger-auth', static function (Request $request): Limit {
            return Limit::perMinute(10)->by((string) $request->ip());
        });

        RateLimiter::for('ledger-stream', static function (Request $request): Limit {
            $source = strtolower(trim((string) $request->header('X-Legacya-Source', 'unknown')));

            return Limit::perMinute(120)->by($source.'|'.$request->ip());
        });

        RateLimiter::for('ledger-ai', static function (Request $request): Limit {
            return Limit::perMinute(30)->by((string) ($request->user()?->id ?: $request->ip()));
        });
    }
}
