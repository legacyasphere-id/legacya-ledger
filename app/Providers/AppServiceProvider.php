<?php

namespace App\Providers;

use App\Services\Ledger\TenantContext;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(TenantContext::class, static fn () => new TenantContext());
    }

    public function boot(): void
    {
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