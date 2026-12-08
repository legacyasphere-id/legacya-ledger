<?php

namespace App\Services\Ledger;

use App\Exceptions\DomainValidationException;
use App\Models\Account;
use Illuminate\Support\Facades\DB;

class FinancialReportService
{
    /**
     * Laba Rugi (Profit & Loss) over date range.
     *
     * @return array<string, mixed>
     */
    public function profitLoss(string $tenantId, string $from, string $to): array
    {
        $rows = DB::table('accounts as a')
            ->leftJoin('journal_lines as jl', function ($join) use ($tenantId): void {
                $join->on('jl.account_id', '=', 'a.id')
                    ->where('jl.tenant_id', '=', $tenantId);
            })
            ->leftJoin('journal_entries as je', function ($join) use ($tenantId, $from, $to): void {
                $join->on('je.id', '=', 'jl.journal_entry_id')
                    ->where('je.tenant_id', '=', $tenantId)
                    ->whereNotNull('je.posted_at')
                    ->whereBetween('je.entry_date', [$from, $to]);
            })
            ->where('a.tenant_id', $tenantId)
            ->whereIn('a.type', ['revenue', 'cogs', 'expense'])
            ->groupBy('a.id', 'a.code', 'a.name', 'a.type', 'a.normal_balance')
            ->orderBy('a.code')
            ->select([
                'a.id',
                'a.code',
                'a.name',
                'a.type',
                'a.normal_balance',
                DB::raw('COALESCE(SUM(CASE WHEN je.id IS NOT NULL THEN jl.debit ELSE 0 END), 0) as sum_debit'),
                DB::raw('COALESCE(SUM(CASE WHEN je.id IS NOT NULL THEN jl.credit ELSE 0 END), 0) as sum_credit'),
            ])
            ->get();

        $revenueAccounts = [];
        $cogsAccounts = [];
        $expenseAccounts = [];
        $totalRevenue = 0;
        $totalCogs = 0;
        $totalExpenses = 0;

        foreach ($rows as $row) {
            $debit = (int) $row->sum_debit;
            $credit = (int) $row->sum_credit;

            if ($row->type === 'revenue') {
                $amount = $credit - $debit;
                $totalRevenue += $amount;
                if ($amount !== 0 || $debit !== 0 || $credit !== 0) {
                    $revenueAccounts[] = [
                        'account_id' => $row->id,
                        'code' => $row->code,
                        'name' => $row->name,
                        'amount' => $amount,
                    ];
                }
            } elseif ($row->type === 'cogs') {
                $amount = $debit - $credit;
                $totalCogs += $amount;
                if ($amount !== 0 || $debit !== 0 || $credit !== 0) {
                    $cogsAccounts[] = [
                        'account_id' => $row->id,
                        'code' => $row->code,
                        'name' => $row->name,
                        'amount' => $amount,
                    ];
                }
            } else {
                $amount = $debit - $credit;
                $totalExpenses += $amount;
                if ($amount !== 0 || $debit !== 0 || $credit !== 0) {
                    $expenseAccounts[] = [
                        'account_id' => $row->id,
                        'code' => $row->code,
                        'name' => $row->name,
                        'amount' => $amount,
                    ];
                }
            }
        }

        $grossProfit = $totalRevenue - $totalCogs;
        $netIncome = $grossProfit - $totalExpenses;

        return [
            'period' => ['from' => $from, 'to' => $to],
            'revenue' => ['accounts' => $revenueAccounts, 'total' => $totalRevenue],
            'cogs' => ['accounts' => $cogsAccounts, 'total' => $totalCogs],
            'expenses' => ['accounts' => $expenseAccounts, 'total' => $totalExpenses],
            'total_revenue' => $totalRevenue,
            'total_cogs' => $totalCogs,
            'gross_profit' => $grossProfit,
            'total_expenses' => $totalExpenses,
            'net_income' => $netIncome,
        ];
    }

    /**
     * Neraca (Balance Sheet) as of date with automated balance identity verification.
     *
     * @return array<string, mixed>
     */
    public function balanceSheet(string $tenantId, string $asOf): array
    {
        $rows = DB::table('accounts as a')
            ->leftJoin('journal_lines as jl', function ($join) use ($tenantId): void {
                $join->on('jl.account_id', '=', 'a.id')
                    ->where('jl.tenant_id', '=', $tenantId);
            })
            ->leftJoin('journal_entries as je', function ($join) use ($tenantId, $asOf): void {
                $join->on('je.id', '=', 'jl.journal_entry_id')
                    ->where('je.tenant_id', '=', $tenantId)
                    ->whereNotNull('je.posted_at')
                    ->where('je.entry_date', '<=', $asOf);
            })
            ->where('a.tenant_id', $tenantId)
            ->groupBy('a.id', 'a.code', 'a.name', 'a.type', 'a.normal_balance')
            ->orderBy('a.code')
            ->select([
                'a.id',
                'a.code',
                'a.name',
                'a.type',
                'a.normal_balance',
                DB::raw('COALESCE(SUM(CASE WHEN je.id IS NOT NULL THEN jl.debit ELSE 0 END), 0) as sum_debit'),
                DB::raw('COALESCE(SUM(CASE WHEN je.id IS NOT NULL THEN jl.credit ELSE 0 END), 0) as sum_credit'),
            ])
            ->get();

        $assetAccounts = [];
        $liabilityAccounts = [];
        $equityAccounts = [];
        $totalAssets = 0;
        $totalLiabilities = 0;
        $postedEquity = 0;
        $currentEarnings = 0;

        foreach ($rows as $row) {
            $debit = (int) $row->sum_debit;
            $credit = (int) $row->sum_credit;

            if ($row->type === 'asset') {
                $amount = $debit - $credit;
                $totalAssets += $amount;
                if ($amount !== 0) {
                    $assetAccounts[] = [
                        'account_id' => $row->id,
                        'code' => $row->code,
                        'name' => $row->name,
                        'amount' => $amount,
                    ];
                }
            } elseif ($row->type === 'liability') {
                $amount = $credit - $debit;
                $totalLiabilities += $amount;
                if ($amount !== 0) {
                    $liabilityAccounts[] = [
                        'account_id' => $row->id,
                        'code' => $row->code,
                        'name' => $row->name,
                        'amount' => $amount,
                    ];
                }
            } elseif ($row->type === 'equity') {
                $amount = $credit - $debit;
                $postedEquity += $amount;
                if ($amount !== 0) {
                    $equityAccounts[] = [
                        'account_id' => $row->id,
                        'code' => $row->code,
                        'name' => $row->name,
                        'amount' => $amount,
                    ];
                }
            } else {
                // Revenue, COGS, Expenses fold into cumulative retained/current earnings up to $asOf
                $currentEarnings += ($credit - $debit);
            }
        }

        $totalEquity = $postedEquity + $currentEarnings;
        $liabilitiesAndEquity = $totalLiabilities + $totalEquity;
        $discrepancy = $totalAssets - $liabilitiesAndEquity;

        return [
            'as_of' => $asOf,
            'assets' => [
                'accounts' => $assetAccounts,
                'total' => $totalAssets,
            ],
            'liabilities' => [
                'accounts' => $liabilityAccounts,
                'total' => $totalLiabilities,
            ],
            'equity' => [
                'accounts' => $equityAccounts,
                'posted_equity' => $postedEquity,
                'current_earnings' => $currentEarnings,
                'total' => $totalEquity,
            ],
            'total_assets' => $totalAssets,
            'total_liabilities' => $totalLiabilities,
            'total_equity' => $totalEquity,
            'liabilities_and_equity' => $liabilitiesAndEquity,
            'is_balanced' => $discrepancy === 0,
            'discrepancy' => $discrepancy,
        ];
    }

    /**
     * Neraca Saldo (Trial Balance) as of date.
     *
     * @return array<string, mixed>
     */
    public function trialBalance(string $tenantId, string $asOf): array
    {
        $rows = DB::table('accounts as a')
            ->leftJoin('journal_lines as jl', function ($join) use ($tenantId): void {
                $join->on('jl.account_id', '=', 'a.id')
                    ->where('jl.tenant_id', '=', $tenantId);
            })
            ->leftJoin('journal_entries as je', function ($join) use ($tenantId, $asOf): void {
                $join->on('je.id', '=', 'jl.journal_entry_id')
                    ->where('je.tenant_id', '=', $tenantId)
                    ->whereNotNull('je.posted_at')
                    ->where('je.entry_date', '<=', $asOf);
            })
            ->where('a.tenant_id', $tenantId)
            ->groupBy('a.id', 'a.code', 'a.name', 'a.type', 'a.normal_balance')
            ->orderBy('a.code')
            ->select([
                'a.id',
                'a.code',
                'a.name',
                'a.type',
                'a.normal_balance',
                DB::raw('COALESCE(SUM(CASE WHEN je.id IS NOT NULL THEN jl.debit ELSE 0 END), 0) as sum_debit'),
                DB::raw('COALESCE(SUM(CASE WHEN je.id IS NOT NULL THEN jl.credit ELSE 0 END), 0) as sum_credit'),
            ])
            ->get();

        $accounts = [];
        $totalDebit = 0;
        $totalCredit = 0;
        $netBalanceSum = 0;

        foreach ($rows as $row) {
            $debit = (int) $row->sum_debit;
            $credit = (int) $row->sum_credit;
            $net = $debit - $credit;
            $totalDebit += $debit;
            $totalCredit += $credit;
            $netBalanceSum += $net;

            $accounts[] = [
                'account_id' => $row->id,
                'code' => $row->code,
                'name' => $row->name,
                'type' => $row->type,
                'debit' => $debit,
                'credit' => $credit,
                'net_balance' => $net,
            ];
        }

        return [
            'as_of' => $asOf,
            'accounts' => $accounts,
            'total_debit' => $totalDebit,
            'total_credit' => $totalCredit,
            'net_balance_sum' => $netBalanceSum,
            'is_balanced' => $totalDebit === $totalCredit,
        ];
    }

    /**
     * Buku Besar (General Ledger) per account with drill-down metadata.
     *
     * @return array<string, mixed>
     */
    public function generalLedger(string $tenantId, string $accountId, string $from, string $to): array
    {
        $account = Account::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->find($accountId);

        if (! $account) {
            throw new DomainValidationException('Akun COA tidak ditemukan di workspace ini.');
        }

        $isDebitNormal = $account->normal_balance === 'debit';

        $openingAgg = DB::table('journal_lines as jl')
            ->join('journal_entries as je', 'je.id', '=', 'jl.journal_entry_id')
            ->where('jl.tenant_id', $tenantId)
            ->where('jl.account_id', $account->id)
            ->whereNotNull('je.posted_at')
            ->where('je.entry_date', '<', $from)
            ->select([
                DB::raw('COALESCE(SUM(jl.debit), 0) as sum_debit'),
                DB::raw('COALESCE(SUM(jl.credit), 0) as sum_credit'),
            ])
            ->first();

        $openDebit = (int) ($openingAgg->sum_debit ?? 0);
        $openCredit = (int) ($openingAgg->sum_credit ?? 0);
        $running = $isDebitNormal ? ($openDebit - $openCredit) : ($openCredit - $openDebit);
        $openingBalance = $running;

        $movements = DB::table('journal_lines as jl')
            ->join('journal_entries as je', 'je.id', '=', 'jl.journal_entry_id')
            ->where('jl.tenant_id', $tenantId)
            ->where('jl.account_id', $account->id)
            ->whereNotNull('je.posted_at')
            ->whereBetween('je.entry_date', [$from, $to])
            ->orderBy('je.entry_date')
            ->orderBy('je.entry_no')
            ->select([
                'jl.id as line_id',
                'je.id as journal_entry_id',
                'je.entry_no',
                'je.entry_date',
                'je.source_type',
                'je.source_id',
                'je.status as journal_status',
                'je.memo',
                'jl.description',
                'jl.debit',
                'jl.credit',
            ])
            ->get();

        $lines = [];
        foreach ($movements as $m) {
            $debit = (int) $m->debit;
            $credit = (int) $m->credit;
            $delta = $isDebitNormal ? ($debit - $credit) : ($credit - $debit);
            $running += $delta;

            $lines[] = [
                'line_id' => $m->line_id,
                'journal_entry_id' => $m->journal_entry_id,
                'entry_no' => $m->entry_no,
                'entry_date' => $m->entry_date,
                'source_type' => $m->source_type,
                'source_id' => $m->source_id,
                'journal_status' => $m->journal_status,
                'memo' => $m->memo,
                'description' => $m->description,
                'debit' => $debit,
                'credit' => $credit,
                'running_balance' => $running,
            ];
        }

        return [
            'account' => [
                'id' => $account->id,
                'code' => $account->code,
                'name' => $account->name,
                'type' => $account->type,
                'normal_balance' => $account->normal_balance,
            ],
            'period' => ['from' => $from, 'to' => $to],
            'opening_balance' => $openingBalance,
            'closing_balance' => $running,
            'lines' => $lines,
        ];
    }

    /**
     * Arus Kas (Cash Flow Summary) across cash & bank accounts (1101, 1102).
     *
     * @return array<string, mixed>
     */
    public function cashFlow(string $tenantId, string $from, string $to): array
    {
        $cashAccountIds = Account::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->whereIn('code', ['1101', '1102'])
            ->pluck('id')
            ->all();

        if ($cashAccountIds === []) {
            return [
                'period' => ['from' => $from, 'to' => $to],
                'opening_cash' => 0,
                'inflows' => 0,
                'outflows' => 0,
                'net_cash_change' => 0,
                'closing_cash' => 0,
            ];
        }

        $openAgg = DB::table('journal_lines as jl')
            ->join('journal_entries as je', 'je.id', '=', 'jl.journal_entry_id')
            ->where('jl.tenant_id', $tenantId)
            ->whereIn('jl.account_id', $cashAccountIds)
            ->whereNotNull('je.posted_at')
            ->where('je.entry_date', '<', $from)
            ->selectRaw('COALESCE(SUM(jl.debit - jl.credit), 0) as net_open')
            ->first();

        $periodAgg = DB::table('journal_lines as jl')
            ->join('journal_entries as je', 'je.id', '=', 'jl.journal_entry_id')
            ->where('jl.tenant_id', $tenantId)
            ->whereIn('jl.account_id', $cashAccountIds)
            ->whereNotNull('je.posted_at')
            ->whereBetween('je.entry_date', [$from, $to])
            ->selectRaw('COALESCE(SUM(jl.debit), 0) as inflows, COALESCE(SUM(jl.credit), 0) as outflows')
            ->first();

        $openingCash = (int) ($openAgg->net_open ?? 0);
        $inflows = (int) ($periodAgg->inflows ?? 0);
        $outflows = (int) ($periodAgg->outflows ?? 0);
        $netChange = $inflows - $outflows;

        return [
            'period' => ['from' => $from, 'to' => $to],
            'opening_cash' => $openingCash,
            'inflows' => $inflows,
            'outflows' => $outflows,
            'net_cash_change' => $netChange,
            'closing_cash' => $openingCash + $netChange,
        ];
    }
}
