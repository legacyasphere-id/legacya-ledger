<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\DomainValidationException;
use App\Models\AiExtractionJob;
use App\Services\Ledger\GeminiAccountingService;
use App\Services\Ledger\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AiController
{
    public function indexJobs(Request $request): JsonResponse
    {
        $status = trim((string) $request->query('status', ''));
        $jobs = AiExtractionJob::query()
            ->when($status !== '', static fn ($q) => $q->where('status', $status))
            ->orderByDesc('created_at')
            ->paginate(25);

        return response()->json([
            'data' => $jobs->items(),
            'meta' => [
                'current_page' => $jobs->currentPage(),
                'last_page' => $jobs->lastPage(),
                'total' => $jobs->total(),
            ],
        ]);
    }

    public function extractReceipt(Request $request, TenantContext $ctx, GeminiAccountingService $gemini): JsonResponse
    {
        $validated = $request->validate([
            'input_ref' => ['required', 'string', 'max:255'],
            'receipt_text' => ['nullable', 'string', 'max:5000'],
            'auto_post' => ['nullable', 'boolean'],
        ]);

        if ($ctx->role() === 'staff') {
            $validated['auto_post'] = false;
        }

        $result = $gemini->extractReceipt($ctx->tenantId(), $validated, (string) $request->user()?->id);

        if (! $result['ok']) {
            return response()->json([
                'message' => $result['error'] ?? 'Ekstraksi struk AI gagal divalidasi.',
                'data' => $result['job'],
            ], 422);
        }

        return response()->json(['data' => $result['job']], 201);
    }

    public function categorizeTransactions(Request $request, TenantContext $ctx, GeminiAccountingService $gemini): JsonResponse
    {
        $validated = $request->validate([
            'transactions' => ['required', 'array', 'min:1', 'max:25'],
            'transactions.*.date' => ['required', 'date'],
            'transactions.*.description' => ['required', 'string', 'max:250'],
            'transactions.*.amount' => ['required', 'integer', 'min:1'],
            'transactions.*.direction' => ['required', 'in:debit,credit'],
        ]);

        $result = $gemini->categorizeTransactions($ctx->tenantId(), $validated['transactions']);
        if (! $result['ok']) {
            return response()->json(['message' => $result['error'] ?? 'Kategorisasi AI gagal.'], 422);
        }

        return response()->json(['data' => $result['jobs']], 201);
    }

    public function askLedger(Request $request, TenantContext $ctx, GeminiAccountingService $gemini): JsonResponse
    {
        $validated = $request->validate([
            'question' => ['required', 'string', 'max:500'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);

        $from = (string) ($validated['from'] ?? now()->startOfMonth()->toDateString());
        $to = (string) ($validated['to'] ?? now()->endOfMonth()->toDateString());

        return response()->json([
            'data' => $gemini->askLedger($ctx->tenantId(), $validated['question'], $from, $to),
        ]);
    }

    public function approveJob(string $id, Request $request, GeminiAccountingService $gemini): JsonResponse
    {
        $job = AiExtractionJob::query()->findOrFail($id);
        $approved = $gemini->approveJob(
            $job,
            $request->only(['suggested_coa_code', 'payment_account_code']),
            (string) $request->user()?->id,
        );

        return response()->json(['data' => $approved]);
    }

    public function rejectJob(string $id): JsonResponse
    {
        $rejected = DB::transaction(static function () use ($id): AiExtractionJob {
            $job = AiExtractionJob::query()->lockForUpdate()->findOrFail($id);
            if ($job->status !== 'completed') {
                throw new DomainValidationException('Hanya job AI berstatus completed yang dapat ditolak.');
            }

            $job->update(['status' => 'rejected']);

            return $job->fresh();
        });

        return response()->json(['data' => $rejected]);
    }
}