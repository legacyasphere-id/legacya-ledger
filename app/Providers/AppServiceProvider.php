<?php

namespace App\Providers;

use App\Services\Ledger\TenantContext;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(TenantContext::class, static fn () => new TenantContext());
    }

    public function boot(): void
    {
        //
    }
}
