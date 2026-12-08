<?php

namespace App\Http\Middleware;

use App\Models\Tenant;
use App\Models\TenantMembership;
use App\Services\Ledger\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureTenantAccess
{
    private const INTERACTIVE_ROLES = ['owner', 'accountant', 'staff'];

    public function handle(Request $request, Closure $next): Response
    {
        app(TenantContext::class)->clear();

        $user = $request->user();
        if (! $user) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $tenantId = trim((string) $request->header('X-Tenant-Id', ''));
        if ($tenantId === '') {
            return response()->json([
                'message' => 'Header X-Tenant-Id wajib dikirim pada setiap request workspace.',
            ], 403);
        }

        $membership = TenantMembership::query()
            ->where('tenant_id', $tenantId)
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->first();

        if (! $membership || ! in_array((string) $membership->role, self::INTERACTIVE_ROLES, true)) {
            return response()->json([
                'message' => 'Forbidden: Anda tidak memiliki akses interaktif ke tenant ini.',
            ], 403);
        }

        $tenant = Tenant::query()->find($tenantId);
        if (! $tenant) {
            return response()->json([
                'message' => 'Tenant tidak ditemukan.',
            ], 404);
        }

        app(TenantContext::class)->set($tenant, $membership);

        return $next($request);
    }
}