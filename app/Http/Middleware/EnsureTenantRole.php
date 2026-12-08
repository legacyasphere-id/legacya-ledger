<?php

namespace App\Http\Middleware;

use App\Services\Ledger\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureTenantRole
{
    public function handle(Request $request, Closure $next, string ...$allowedRoles): Response
    {
        $role = app(TenantContext::class)->role();
        if (! in_array($role, $allowedRoles, true)) {
            return response()->json([
                'message' => 'Forbidden: Peran workspace Anda tidak memiliki izin untuk aksi ini.',
            ], 403);
        }

        return $next($request);
    }
}