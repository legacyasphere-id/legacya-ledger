<?php

namespace App\Services\Ledger;

use App\Models\Account;
use App\Models\FiscalPeriod;
use App\Models\StreamMappingRule;
use App\Models\Tenant;
use App\Models\TenantMembership;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class TenantOnboardingService
{
    /**
     * @param array{name: string, slug?: string, npwp?: string|null, base_currency?: string, fiscal_year_start_month?: int} $attributes
     */
    public function provision(User $owner, array $attributes): Tenant
    {
        return DB::transaction(function () use ($owner, $attributes): Tenant {
            $baseSlug = Str::slug($attributes['slug'] ?? $attributes['name']);
            if ($baseSlug === '') {
                $baseSlug = 'workspace-'.strtolower(Str::random(6));
            }
            $slug = $baseSlug;
            $suffix = 1;
            while (Tenant::query()->where('slug', $slug)->exists()) {
                $slug = $baseSlug.'-'.$suffix++;
            }

            $tenant = Tenant::query()->create([
                'name' => trim($attributes['name']),
                'slug' => $slug,
                'npwp' => $attributes['npwp'] ?? null,
                'base_currency' => strtoupper((string) ($attributes['base_currency'] ?? 'IDR')),
                'fiscal_year_start_month' => (int) ($attributes['fiscal_year_start_month'] ?? 1),
            ]);

            TenantMembership::query()->create([
                'tenant_id' => $tenant->id,
                'user_id' => $owner->id,
                'role' => 'owner',
                'is_active' => true,
            ]);

            foreach (PsakCoaCatalog::starterAccounts() as $acc) {
                Account::withoutGlobalScopes()->create([
                    'tenant_id' => $tenant->id,
                    'code' => $acc['code'],
                    'name' => $acc['name'],
                    'type' => $acc['type'],
                    'normal_balance' => $acc['normal_balance'],
                    'is_system' => $acc['is_system'],
                    'is_active' => true,
                ]);
            }

            FiscalPeriod::withoutGlobalScopes()->create([
                'tenant_id' => $tenant->id,
                'period_ym' => now()->format('Y-m'),
                'status' => 'open',
            ]);

            foreach (PsakCoaCatalog::starterStreamRules() as $rule) {
                StreamMappingRule::withoutGlobalScopes()->create(array_merge($rule, [
                    'tenant_id' => $tenant->id,
                    'is_active' => true,
                ]));
            }

            return $tenant;
        });
    }
}
