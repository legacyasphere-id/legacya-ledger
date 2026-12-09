<?php

namespace App\Http\Controllers\Api\V1;

use App\Services\Ledger\BillingPlanService;
use App\Services\Ledger\BillingWebhookService;
use App\Services\Ledger\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BillingController
{
    public function status(TenantContext $ctx, BillingPlanService $plans): JsonResponse
    {
        return response()->json([
            'data' => $plans->getPlanSummary($ctx->tenant()),
        ]);
    }

    public function webhook(Request $request, BillingWebhookService $webhooks): JsonResponse
    {
        $result = $webhooks->handleRequest($request);

        return response()->json($result['body'], $result['http_status']);
    }
}
