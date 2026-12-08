<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\AiExtractionJob;
use App\Models\Document;
use App\Models\FiscalPeriod;
use App\Models\JournalEntry;
use App\Models\StreamInbox;
use App\Services\Ledger\FinancialReportService;
use App\Services\Ledger\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DashboardController
{
    public function show(Request $request, TenantContext $ctx, FinancialReportService $reports): JsonResponse
    {
        $tenantId = $ctx->tenantId();
        $from = (string) $request->query('from', now()->startOfMonth()->toDateString());
        $to = (string) $request->query('to', now()->endOfMonth()->toDateString());

        $pl = $reports->profitLoss($tenantId, $from, $to);
        $bs = $reports->balanceSheet($tenantId, $to);
        $cf = $reports->cashFlow($tenantId, $from, $to);

        $openReceivables = (int) Document::query()
            ->where('kind', 'sales_invoice')
            ->whereIn('status', ['posted', 'partial'])
            ->selectRaw('COALESCE(SUM(total - paid_amount), 0) as open_amt')
            ->value('open_amt');

        $openPayables = (int) Document::query()
            ->where('kind', 'purchase_bill')
            ->whereIn('status', ['posted', 'partial'])
            ->selectRaw('COALESCE(SUM(total - paid_amount), 0) as open_amt')
            ->value('open_amt');

        $pendingAiJobs = AiExtractionJob::query()->where('status', 'completed')->count();
        $needsReviewStreams = StreamInbox::query()->where('status', 'needs_review')->count();

        $recentJournals = JournalEntry::query()
            ->with('lines.account')
            ->orderByDesc('entry_date')
            ->orderByDesc('created_at')
            ->limit(6)
            ->get()
            ->map(static fn (JournalEntry $j): array => [
                'id' => $j->id,
                'entry_no' => $j->entry_no,
                'entry_date' => $j->entry_date,
                'source_type' => $j->source_type,
                'memo' => $j->memo,
                'status' => $j->status,
                'total_debit' => (int) $j->lines->sum('debit'),
                'total_credit' => (int) $j->lines->sum('credit'),
            ]);

        $recentStreams = StreamInbox::query()
            ->orderByDesc('received_at')
            ->limit(6)
            ->get();

        $periods = FiscalPeriod::query()
            ->orderByDesc('period_ym')
            ->limit(6)
            ->get();

        return response()->json([
            'data' => [
                'tenant' => $ctx->tenant(),
                'period' => ['from' => $from, 'to' => $to],
                'kpis' => [
                    'total_revenue' => $pl['total_revenue'],
                    'gross_profit' => $pl['gross_profit'],
                    'total_expenses' => $pl['total_expenses'],
                    'net_income' => $pl['net_income'],
                    'closing_cash' => $cf['closing_cash'],
                    'total_assets' => $bs['total_assets'],
                    'total_liabilities' => $bs['total_liabilities'],
                    'total_equity' => $bs['total_equity'],
                    'is_balanced' => $bs['is_balanced'],
                    'open_receivables' => $openReceivables,
                    'open_payables' => $openPayables,
                    'pending_ai_jobs' => $pendingAiJobs,
                    'needs_review_streams' => $needsReviewStreams,
                ],
                'recent_journals' => $recentJournals,
                'recent_streams' => $recentStreams,
                'fiscal_periods' => $periods,
            ],
        ]);
    }
}
