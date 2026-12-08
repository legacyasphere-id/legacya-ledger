<?php

namespace App\Http\Controllers\Api\V1;

use App\Services\Ledger\FinancialReportService;
use App\Services\Ledger\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReportController
{
    public function profitLoss(Request $request, TenantContext $ctx, FinancialReportService $reports): JsonResponse
    {
        $from = (string) $request->query('from', now()->startOfMonth()->toDateString());
        $to = (string) $request->query('to', now()->endOfMonth()->toDateString());

        return response()->json(['data' => $reports->profitLoss($ctx->tenantId(), $from, $to)]);
    }

    public function balanceSheet(Request $request, TenantContext $ctx, FinancialReportService $reports): JsonResponse
    {
        $asOf = (string) $request->query('as_of', now()->toDateString());

        return response()->json(['data' => $reports->balanceSheet($ctx->tenantId(), $asOf)]);
    }

    public function trialBalance(Request $request, TenantContext $ctx, FinancialReportService $reports): JsonResponse
    {
        $asOf = (string) $request->query('as_of', now()->toDateString());

        return response()->json(['data' => $reports->trialBalance($ctx->tenantId(), $asOf)]);
    }

    public function generalLedger(Request $request, TenantContext $ctx, FinancialReportService $reports): JsonResponse
    {
        $accountId = trim((string) $request->query('account_id', ''));
        $from = (string) $request->query('from', now()->startOfMonth()->toDateString());
        $to = (string) $request->query('to', now()->endOfMonth()->toDateString());

        return response()->json(['data' => $reports->generalLedger($ctx->tenantId(), $accountId, $from, $to)]);
    }

    public function cashFlow(Request $request, TenantContext $ctx, FinancialReportService $reports): JsonResponse
    {
        $from = (string) $request->query('from', now()->startOfMonth()->toDateString());
        $to = (string) $request->query('to', now()->endOfMonth()->toDateString());

        return response()->json(['data' => $reports->cashFlow($ctx->tenantId(), $from, $to)]);
    }
}
