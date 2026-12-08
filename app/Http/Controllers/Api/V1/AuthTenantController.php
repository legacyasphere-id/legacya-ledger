<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Tenant;
use App\Models\TenantMembership;
use App\Models\User;
use App\Services\Ledger\DemoWorkspaceSeederService;
use App\Services\Ledger\TenantContext;
use App\Services\Ledger\TenantOnboardingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class AuthTenantController
{
    public function login(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        $user = User::query()->where('email', $validated['email'])->first();
        if (! $user || ! Hash::check($validated['password'], $user->password)) {
            return response()->json(['message' => 'Email atau kata sandi tidak valid.'], 401);
        }

        $token = $user->createToken('web-spa')->plainTextToken;
        $tenants = $this->tenantsForUser($user);

        return response()->json([
            'data' => [
                'token' => $token,
                'user' => ['id' => $user->id, 'name' => $user->name, 'email' => $user->email],
                'tenants' => $tenants,
                'active_tenant_id' => $tenants[0]['id'] ?? null,
            ],
        ]);
    }

    public function demoSession(DemoWorkspaceSeederService $demoSeeder): JsonResponse
    {
        if (! config('ledger.demo_enabled') || app()->isProduction()) {
            return response()->json(['message' => 'Demo session dinonaktifkan pada environment ini.'], 403);
        }

        $seeded = $demoSeeder->ensureDemoWorkspaces();
        $user = $seeded['user'];
        $token = $user->createToken('demo-spa')->plainTextToken;
        $tenants = $this->tenantsForUser($user);

        return response()->json([
            'data' => [
                'token' => $token,
                'user' => ['id' => $user->id, 'name' => $user->name, 'email' => $user->email],
                'tenants' => $tenants,
                'active_tenant_id' => $seeded['primary_tenant']->id,
            ],
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $tenants = $this->tenantsForUser($user);

        return response()->json([
            'data' => [
                'user' => ['id' => $user->id, 'name' => $user->name, 'email' => $user->email],
                'tenants' => $tenants,
            ],
        ]);
    }

    public function indexTenants(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return response()->json([
            'data' => $this->tenantsForUser($user),
        ]);
    }

    public function storeTenant(Request $request, TenantOnboardingService $onboarding): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'slug' => ['nullable', 'string', 'max:80'],
            'npwp' => ['nullable', 'string', 'max:30'],
            'base_currency' => ['nullable', 'string', 'size:3'],
            'fiscal_year_start_month' => ['nullable', 'integer', 'min:1', 'max:12'],
            'accounting_standard' => ['nullable', 'in:psak,ifrs'],
            'locale' => ['nullable', 'in:id,en'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $tenant = $onboarding->provision($user, $validated);

        return response()->json(['data' => $tenant], 201);
    }

    public function updatePreferences(Request $request, TenantContext $ctx): JsonResponse
    {
        $validated = $request->validate([
            'locale' => ['required', 'in:id,en'],
        ]);

        $tenant = $ctx->tenant();
        $tenant->update([
            'locale' => $validated['locale'],
        ]);

        return response()->json(['data' => $tenant->fresh()]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function tenantsForUser(User $user): array
    {
        return TenantMembership::query()
            ->with('tenant')
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->get()
            ->filter(static fn (TenantMembership $m): bool => $m->tenant instanceof Tenant)
            ->map(static fn (TenantMembership $m): array => [
                'id' => $m->tenant->id,
                'name' => $m->tenant->name,
                'slug' => $m->tenant->slug,
                'npwp' => $m->tenant->npwp,
                'base_currency' => $m->tenant->base_currency,
                'accounting_standard' => $m->tenant->accounting_standard ?: 'psak',
                'locale' => $m->tenant->locale ?: 'id',
                'plan' => $m->tenant->plan ?: 'starter',
                'subscription_status' => $m->tenant->subscription_status ?: 'trialing',
                'role' => $m->role,
            ])
            ->values()
            ->all();
    }
}
