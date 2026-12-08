<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\JournalEntry;
use App\Services\Ledger\JournalPostingService;
use App\Services\Ledger\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class JournalController
{
    public function index(Request $request): JsonResponse
    {
        $perPage = min(100, max(10, (int) $request->query('per_page', 25)));
        $paginator = JournalEntry::query()
            ->with(['lines.account'])
            ->orderByDesc('entry_date')
            ->orderByDesc('entry_no')
            ->paginate($perPage);

        $items = collect($paginator->items())->map(fn (JournalEntry $j): array => $this->serialize($j))->all();

        return response()->json([
            'data' => $items,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    public function show(string $id): JsonResponse
    {
        $entry = JournalEntry::query()->with(['lines.account'])->findOrFail($id);

        return response()->json(['data' => $this->serialize($entry)]);
    }

    public function store(Request $request, TenantContext $ctx, JournalPostingService $service): JsonResponse
    {
        $manualPayload = [
            'entry_date' => (string) $request->input('entry_date', ''),
            'memo' => $request->input('memo'),
            'lines' => $request->input('lines', []),
            'source_type' => 'manual',
            'source_id' => null,
            'stream_event_id' => null,
            'reversal_of_id' => null,
        ];

        $entry = $service->post(
            $ctx->tenantId(),
            $manualPayload,
            (string) $request->user()?->id,
        );

        return response()->json(['data' => $this->serialize($entry)], 201);
    }

    public function update(string $id, Request $request): JsonResponse
    {
        $entry = JournalEntry::query()->findOrFail($id);
        $entry->update($request->only(['memo', 'entry_date']));

        return response()->json(['data' => $this->serialize($entry->fresh(['lines.account']))]);
    }

    public function destroy(string $id): JsonResponse
    {
        $entry = JournalEntry::query()->findOrFail($id);
        $entry->delete();

        return response()->json(['status' => 'deleted']);
    }

    public function reverse(string $id, Request $request, JournalPostingService $service): JsonResponse
    {
        $entry = JournalEntry::query()->with('lines')->findOrFail($id);
        $reversalDate = (string) ($request->input('reversal_date') ?: now()->toDateString());
        $reason = trim((string) $request->input('reason', ''));

        $reversal = $service->reverse($entry, $reversalDate, $reason, (string) $request->user()?->id);

        return response()->json(['data' => $this->serialize($reversal)], 201);
    }

    /**
     * @return array<string, mixed>
     */
    private function serialize(JournalEntry $entry): array
    {
        $lines = $entry->lines->map(static fn ($l): array => [
            'id' => $l->id,
            'account_id' => $l->account_id,
            'account_code' => $l->account?->code,
            'account_name' => $l->account?->name,
            'description' => $l->description,
            'debit' => (int) $l->debit,
            'credit' => (int) $l->credit,
        ])->all();

        return [
            'id' => $entry->id,
            'entry_no' => $entry->entry_no,
            'entry_date' => $entry->entry_date,
            'source_type' => $entry->source_type,
            'source_id' => $entry->source_id,
            'stream_event_id' => $entry->stream_event_id,
            'memo' => $entry->memo,
            'status' => $entry->status,
            'reversal_of_id' => $entry->reversal_of_id,
            'reversed_by_id' => $entry->reversed_by_id,
            'posted_at' => $entry->posted_at?->toIso8601String(),
            'total_debit' => (int) $entry->lines->sum('debit'),
            'total_credit' => (int) $entry->lines->sum('credit'),
            'lines' => $lines,
        ];
    }
}