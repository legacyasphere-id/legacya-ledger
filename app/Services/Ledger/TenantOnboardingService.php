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
     * @param array{
     *   name: string,
     *   slug?: string|null,
     *   npwp?: string|null,
     *   base_currency?: string|null,
     *   fiscal_year_start_month?: int|null,
     *   accounting_standard?: string|null,
     *   locale?: string|null,
     *   plan?: string|null,
     *   subscription_status?: string|null
     * } $attributes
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

            $standard = strtolower(trim((string) ($attributes['accounting_standard'] ?? 'psak')));
            if (! in_array($standard, ['psak', 'ifrs'], true)) {
                $standard = 'psak';
            }

            $defaultLocale = $standard === 'ifrs' ? 'en' : 'id';
            $locale = strtolower(trim((string) ($attributes['locale'] ?? $defaultLocale)));
            if (! in_array($locale, ['id', 'en'], true)) {
                $locale = $defaultLocale;
            }

            $plan = strtolower(trim((string) ($attributes['plan'] ?? 'starter')));
            if (! in_array($plan, ['starter', 'growth', 'enterprise'], true)) {
                $plan = 'starter';
            }

            $subscriptionStatus = strtolower(trim((string) ($attributes['subscription_status'] ?? 'trialing')));
            if (! in_array($subscriptionStatus, ['trialing', 'active', 'past_due', 'canceled'], true)) {
                $subscriptionStatus = 'trialing';
            }

            $tenant = Tenant::query()->create([
                'name' => trim($attributes['name']),
                'slug' => $slug,
                'npwp' => $attributes['npwp'] ?? null,
                'base_currency' => strtoupper((string) ($attributes['base_currency'] ?? 'IDR')),
                'fiscal_year_start_month' => (int) ($attributes['fiscal_year_start_month'] ?? 1),
                'accounting_standard' => $standard,
                'locale' => $locale,
                'plan' => $plan,
                'subscription_status' => $subscriptionStatus,
            ]);

            TenantMembership::query()->create([
                'tenant_id' => $tenant->id,
                'user_id' => $owner->id,
                'role' => 'owner',
                'is_active' => true,
            ]);

            $starterAccounts = $standard === 'ifrs'
                ? IfrsCoaCatalog::starterAccounts()
                : PsakCoaCatalog::starterAccounts();

            foreach ($starterAccounts as $acc) {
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

            $this->syncStarterStreamRules($tenant);

            return $tenant;
        });
    }

    /**
     * Idempotently backfills any missing starter stream mapping rules on an existing tenant
     * without overwriting user-customized rules.
     */
    public function syncStarterStreamRules(Tenant $tenant): int
    {
        $catalogRules = $tenant->accounting_standard === 'ifrs'
            ? IfrsCoaCatalog::starterStreamRules()
            : PsakCoaCatalog::starterStreamRules();

        $activeCodes = Account::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->where('is_active', true)
            ->pluck('code')
            ->flip()
            ->all();

        $existingEvents = StreamMappingRule::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->pluck('event_type')
            ->flip()
            ->all();

        $inserted = 0;

        foreach ($catalogRules as $rule) {
            $eventType = (string) $rule['event_type'];
            if (isset($existingEvents[$eventType])) {
                continue;
            }

            $requiredCodes = array_filter([
                $rule['debit_account_code'] ?? null,
                $rule['credit_account_code'] ?? null,
                $rule['tax_account_code'] ?? null,
                $rule['cogs_debit_account_code'] ?? null,
                $rule['cogs_credit_account_code'] ?? null,
            ]);

            $allExist = true;
            foreach ($requiredCodes as $code) {
                if (! isset($activeCodes[(string) $code])) {
                    $allExist = false;
                    break;
                }
            }

            if (! $allExist) {
                continue;
            }

            StreamMappingRule::withoutGlobalScopes()->create(array_merge($rule, [
                'tenant_id' => $tenant->id,
                'is_active' => true,
            ]));

            $existingEvents[$eventType] = true;
            $inserted++;
        }

        return $inserted;
    }

    /**
     * Syncs missing starter stream rules across all tenants (or one tenant by ID/slug).
     *
     * @return array{tenants_scanned: int, rules_inserted: int}
     */
    public function syncAllTenantsStarterRules(?string $tenantFilter = null): array
    {
        $tenants = Tenant::query()
            ->when(
                $tenantFilter !== null && trim($tenantFilter) !== '',
                static fn ($q) => $q->where('id', trim($tenantFilter))->orWhere('slug', trim($tenantFilter)),
            )
            ->get();

        $totalInserted = 0;
        foreach ($tenants as $tenant) {
            $totalInserted += $this->syncStarterStreamRules($tenant);
        }

        return [
            'tenants_scanned' => $tenants->count(),
            'rules_inserted' => $totalInserted,
        ];
    }
}
