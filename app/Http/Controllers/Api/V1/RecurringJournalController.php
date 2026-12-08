<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\RecurringJournalTemplate;
use App\Services\Ledger\RecurringJournalService;
use App\Services\Ledger\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RecurringJournalController
{
    public function index(): JsonResponse
    {
        return response()->json([
            'data' => RecurringJournalTemplate::query()
                ->orderBy('next_run_date')
                ->orderByDesc('created_at')
                ->get(),
        ]);
    }

    public function store(Request $request, TenantContext $ctx, RecurringJournalService $service): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:140'],
            'frequency' => ['required', 'in:daily,weekly,monthly,quarterly,yearly'],
            'next_run_date' => ['required', 'date'],
            'memo' => ['nullable', 'string', 'max:250'],
            'is_active' => ['nullable', 'boolean'],
            'lines' => ['required', 'array', 'min:2'],
            'lines.*.account_id' => ['required', 'string'],
            'lines.*.contact_id' => ['nullable', 'string'],
            'lines.*.description' => ['nullable', 'string', 'max:250'],
            'lines.*.debit' => ['nullable', 'integer', 'min:0'],
            'lines.*.credit' => ['nullable', 'integer', 'min:0'],
        ]);

        $actorId = (string) ($request->user()?->id ?? 'system');
        $template = $service->createTemplate($ctx->tenantId(), $validated, $actorId);

        return response()->json(['data' => $template], 201);
    }

    public function update(string $id, Request $request, RecurringJournalService $service): JsonResponse
    {
        $template = RecurringJournalTemplate::query()->findOrFail($id);

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:140'],
            'frequency' => ['sometimes', 'in:daily,weekly,monthly,quarterly,yearly'],
            'next_run_date' => ['sometimes', 'date'],
            'memo' => ['nullable', 'string', 'max:250'],
            'is_active' => ['sometimes', 'boolean'],
            'lines' => ['sometimes', 'array', 'min:2'],
        ]);

        return response()->json([
            'data' => $service->updateTemplate($template, $validated),
        ]);
    }

    public function destroy(string $id): JsonResponse
    {
        $template = RecurringJournalTemplate::query()->findOrFail($id);
        $template->delete();

        return response()->json(['data' => ['deleted' => true]]);
    }

    public function run(string $id, Request $request, RecurringJournalService $service): JsonResponse
    {
        $template = RecurringJournalTemplate::query()->findOrFail($id);

        $validated = $request->validate([
            'entry_date' => ['nullable', 'date'],
        ]);

        $actorId = (string) ($request->user()?->id ?? 'system');
        $entry = $service->runTemplate($template, $validated['entry_date'] ?? null, $actorId);

        return response()->json([
            'data' => [
                'journal_entry' => $entry,
                'template' => $template->fresh(),
            ],
        ], 201);
    }
}
