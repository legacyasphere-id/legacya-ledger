<?php

namespace App\Models\Concerns;

use App\Models\Tenant;
use App\Services\Ledger\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

trait BelongsToTenant
{
    public static function bootBelongsToTenant(): void
    {
        static::addGlobalScope('tenant', function (Builder $builder): void {
            $ctx = app(TenantContext::class);
            if ($ctx->hasTenant()) {
                $builder->where($builder->getModel()->getTable().'.tenant_id', $ctx->tenantId());
            }
        });

        static::creating(function ($model): void {
            if (empty($model->tenant_id)) {
                $ctx = app(TenantContext::class);
                if ($ctx->hasTenant()) {
                    $model->tenant_id = $ctx->tenantId();
                }
            }
        });
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }
}
