<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Account;
use App\Services\Ledger\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class AccountController
{
    public function index(Request $request, TenantContext $ctx): JsonResponse
    {
        $tenantId = $ctx->tenantId();
        $type = trim((string) $request->query('type', ''));

        $query = DB::table('accounts as a')
            ->leftJoin('journal_lines as jl', function ($join) use ($tenantId): void {
                $join->on('jl.account_id', '=', 'a.id')
                    ->where('jl.tenant_id', '=', $tenantId);
            })
            ->leftJoin('journal_entries as je', function ($join) use ($tenantId): void {
                $join->on('je.id', '=', 'jl.journal_entry_id')
                    ->where('je.tenant_id', '=', $tenantId)
                    ->whereNotNull('je.posted_at');
            })
            ->where('a.tenant_id', $tenantId)
            ->when($type !== '', static fn ($q) => $q->where('a.type', $type))
            ->groupBy('a.id', 'a.tenant_id', 'a.code', 'a.name', 'a.type', 'a.normal_balance', 'a.is_system', 'a.is_active')
            ->orderBy('a.code')
            ->select([
                'a.id',
                'a.tenant_id',
                'a.code',
                'a.name',
                'a.type',
                'a.normal_balance',
                'a.is_system',
                'a.is_active',
                DB::raw('COALESCE(SUM(CASE WHEN je.id IS NOT NULL THEN jl.debit ELSE 0 END), 0) as total_debit'),
                DB::raw('COALESCE(SUM(CASE WHEN je.id IS NOT NULL THEN jl.credit ELSE 0 END), 0) as total_credit'),
            ])
            ->get()
            ->map(static function ($row): array {
                $debit = (int) $row->total_debit;
                $credit = (int) $row->total_credit;
                $balance = $row->normal_balance === 'debit' ? ($debit - $credit) : ($credit - $debit);

                return [
                    'id' => $row->id,
                    'code' => $row->code,
                    'name' => $row->name,
                    'type' => $row->type,
                    'normal_balance' => $row->normal_balance,
                    'is_system' => (bool) $row->is_system,
                    'is_active' => (bool) $row->is_active,
                    'total_debit' => $debit,
                    'total_credit' => $credit,
                    'balance' => $balance,
                ];
            });

        return response()->json(['data' => $query]);
    }

    public function store(Request $request, TenantContext $ctx): JsonResponse
    {
        $tenantId = $ctx->tenantId();
        $validated = $request->validate([
            'code' => [
                'required',
                'string',
                'max:20',
                Rule::unique('accounts', 'code')->where('tenant_id', $tenantId),
            ],
            'name' => ['required', 'string', 'max:120'],
            'type' => ['required', Rule::in(['asset', 'liability', 'equity', 'revenue', 'cogs', 'expense'])],
            'normal_balance' => ['nullable', Rule::in(['debit', 'credit'])],
        ]);

        $defaultNormal = in_array($validated['type'], ['asset', 'cogs', 'expense'], true) ? 'debit' : 'credit';

        $account = Account::query()->create([
            'tenant_id' => $tenantId,
            'code' => trim($validated['code']),
            'name' => trim($validated['name']),
            'type' => $validated['type'],
            'normal_balance' => $validated['normal_balance'] ?? $defaultNormal,
            'is_system' => false,
            'is_active' => true,
        ]);

        return response()->json(['data' => $account], 201);
    }
}
