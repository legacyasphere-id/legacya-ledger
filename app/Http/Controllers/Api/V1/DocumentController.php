<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Document;
use App\Services\Ledger\DocumentPostingService;
use App\Services\Ledger\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DocumentController
{
    public function index(Request $request): JsonResponse
    {
        $kind = trim((string) $request->query('kind', ''));
        $status = trim((string) $request->query('status', ''));

        $paginator = Document::query()
            ->with(['contact', 'lines', 'payments'])
            ->when($kind !== '', static fn ($q) => $q->where('kind', $kind))
            ->when($status !== '', static fn ($q) => $q->where('status', $status))
            ->orderByDesc('issue_date')
            ->orderByDesc('doc_no')
            ->paginate(25);

        return response()->json([
            'data' => $paginator->items(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    public function store(Request $request, TenantContext $ctx, DocumentPostingService $service): JsonResponse
    {
        $doc = $service->createDraft($ctx->tenantId(), $request->all());

        return response()->json(['data' => $doc], 201);
    }

    public function post(string $id, Request $request, DocumentPostingService $service): JsonResponse
    {
        $doc = Document::query()->findOrFail($id);
        $posted = $service->postDocument($doc, (string) $request->user()?->id);

        return response()->json(['data' => $posted]);
    }

    public function recordPayment(string $id, Request $request, DocumentPostingService $service): JsonResponse
    {
        $doc = Document::query()->findOrFail($id);
        $updated = $service->recordPayment($doc, $request->all(), (string) $request->user()?->id);

        return response()->json(['data' => $updated]);
    }
}
