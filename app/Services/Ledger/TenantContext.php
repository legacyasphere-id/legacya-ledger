<?php

namespace App\Services\Ledger;

use App\Models\Tenant;
use App\Models\TenantMembership;
use RuntimeException;

class TenantContext
{
    private ?Tenant $tenant = null;

    private ?TenantMembership $membership = null;

    public function set(Tenant $tenant, ?TenantMembership $membership = null): void
    {
        $this->tenant = $tenant;
        $this->membership = $membership;
    }

    public function clear(): void
    {
        $this->tenant = null;
        $this->membership = null;
    }

    public function hasTenant(): bool
    {
        return $this->tenant !== null;
    }

    public function tenant(): Tenant
    {
        if (! $this->tenant) {
            throw new RuntimeException('Active tenant context has not been resolved.');
        }

        return $this->tenant;
    }

    public function tenantId(): string
    {
        return (string) $this->tenant()->id;
    }

    public function membership(): ?TenantMembership
    {
        return $this->membership;
    }

    public function role(): string
    {
        $role = trim((string) ($this->membership?->role ?? ''));

        return $role !== '' ? $role : 'api_stream';
    }
}