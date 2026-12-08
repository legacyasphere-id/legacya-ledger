<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\FiscalPeriod;
use App\Models\StreamOutbox;
use App\Services\Ledger\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class FiscalPeriodController
{
    public function index(): JsonResponse
    {
        return response()->json([
            'data' => FiscalPeriod::query()->orderByDesc('period_ym')->get(),
        ]);
    }

    public function close(string $periodYm, Request $request, TenantContext $ctx): JsonResponse
    {
        if (! preg_match('/^\d{4}-\d{2}$/', $periodYm)) {
            return response()->json(['message' => 'Format periode harus YYYY-MM.'], 422);
        }

        $period = FiscalPeriod::query()->updateOrCreate(
            ['tenant_id' => $ctx->tenantId(), 'period_ym' => $periodYm],
            [
                'status' => 'closed',
                'closed_at' => now(),
                'closed_by' => (string) $request->user()?->id,
            ],
        );

        StreamOutbox::withoutGlobalScopes()->create([
            'tenant_id' => $ctx->tenantId(),
            'event_type' => 'period.closed',
            'aggregate_id' => $period->id,
            'payload_json' => ['period_ym' => $periodYm, 'closed_at' => now()->toIso8601String()],
            'status' => 'pending',
            'attempts' => 0,
            'next_attempt_at' => now(),
        ]);

        return response()->json(['data' => $period]);
    }

    public function reopen(string $periodYm, TenantContext $ctx): JsonResponse
    {
        $period = FiscalPeriod::query()
            ->where('period_ym', $periodYm)
            ->firstOrFail();

        $period->update([
            'status' => 'open',
            'closed_at' => null,
            'closed_by' => null,
        ]);

        return response()->json(['data' => $period]);
    }
}
