<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\DomainValidationException;
use App\Models\Account;
use App\Models\StreamInbox;
use App\Models\StreamMappingRule;
use App\Models\StreamOutbox;
use App\Models\StreamSource;
use App\Models\StreamSubscription;
use App\Services\Ledger\StreamIngestionService;
use App\Services\Ledger\StreamOutboxDispatcherService;
use App\Services\Ledger\TenantContext;
use App\Services\Ledger\TenantOnboardingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class StreamController
{
    public function ingest(Request $request, TenantContext $ctx, StreamIngestionService $service): JsonResponse
    {
        /** @var StreamSource $source */
        $source = $request->attributes->get('verified_stream_source');
        /** @var array<string, mixed> $envelope */
        $envelope = $request->attributes->get('verified_stream_envelope');

        $result = $service->ingest($ctx->tenantId(), $source, $envelope);

        return response()->json($result['body'], $result['http_status']);
    }

    public function feed(Request $request): Response
    {
        $limit = min(50, max(5, (int) $request->query('limit', 25)));
        $afterId = trim((string) $request->query('after_id', ''));

        $inbox = StreamInbox::query()
            ->when($afterId !== '', static fn ($q) => $q->where('id', '>', $afterId))
            ->orderByDesc('received_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get();

        $outbox = StreamOutbox::query()
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get();

        $payload = [
            'inbox' => $inbox,
            'outbox' => $outbox,
            'next_cursor' => $inbox->first()?->id,
        ];

        if ($request->query('mode') === 'sse' || str_contains((string) $request->header('Accept'), 'text/event-stream')) {
            $sseBody = "event: stream.snapshot\ndata: ".json_encode($payload, JSON_UNESCAPED_SLASHES)."\n\n";

            return response($sseBody, 200, [
                'Content-Type' => 'text/event-stream',
                'Cache-Control' => 'no-cache',
                'X-Accel-Buffering' => 'no',
            ]);
        }

        return response()->json(['data' => $payload]);
    }

    public function listSources(): JsonResponse
    {
        return response()->json([
            'data' => StreamSource::query()->orderBy('source_app')->get(),
        ]);
    }

    public function storeSource(Request $request, TenantContext $ctx, StreamIngestionService $service): JsonResponse
    {
        $validated = $request->validate([
            'source_app' => ['required', 'string', 'max:50'],
            'label' => ['required', 'string', 'max:120'],
        ]);

        $created = $service->createOrRotateSource(
            $ctx->tenantId(),
            $validated['source_app'],
            $validated['label'],
        );

        return response()->json([
            'data' => [
                'source' => $created['source'],
                'signing_secret' => $created['signing_secret'],
            ],
        ], 201);
    }

    public function listRules(): JsonResponse
    {
        return response()->json([
            'data' => StreamMappingRule::query()->orderBy('event_type')->get(),
        ]);
    }

    public function storeRule(Request $request, TenantContext $ctx): JsonResponse
    {
        $validated = $request->validate([
            'event_type' => ['required', 'string', 'max:80'],
            'description' => ['nullable', 'string', 'max:160'],
            'debit_account_code' => ['required', 'string', 'max:20'],
            'credit_account_code' => ['required', 'string', 'max:20'],
            'tax_account_code' => ['nullable', 'string', 'max:20'],
            'tax_side' => ['nullable', 'in:debit,credit'],
            'cogs_debit_account_code' => ['nullable', 'string', 'max:20'],
            'cogs_credit_account_code' => ['nullable', 'string', 'max:20'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $tenantId = $ctx->tenantId();
        $codesToCheck = array_values(array_unique(array_filter([
            trim((string) $validated['debit_account_code']),
            trim((string) $validated['credit_account_code']),
            ! empty($validated['tax_account_code']) ? trim((string) $validated['tax_account_code']) : null,
            ! empty($validated['cogs_debit_account_code']) ? trim((string) $validated['cogs_debit_account_code']) : null,
            ! empty($validated['cogs_credit_account_code']) ? trim((string) $validated['cogs_credit_account_code']) : null,
        ])));

        $validCodeCount = Account::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->whereIn('code', $codesToCheck)
            ->count();

        if ($validCodeCount !== count($codesToCheck)) {
            throw new DomainValidationException('Satu atau lebih kode akun COA pada mapping rule tidak ditemukan atau tidak aktif di workspace ini.');
        }

        $rule = StreamMappingRule::query()->updateOrCreate(
            [
                'tenant_id' => $tenantId,
                'event_type' => trim($validated['event_type']),
            ],
            array_merge($validated, [
                'is_active' => (bool) ($validated['is_active'] ?? true),
            ]),
        );

        return response()->json(['data' => $rule], 201);
    }

    public function syncStarterRules(TenantContext $ctx, TenantOnboardingService $onboarding): JsonResponse
    {
        $synced = $onboarding->syncStarterStreamRules($ctx->tenant());

        return response()->json([
            'data' => [
                'synced_count' => $synced,
                'rules' => StreamMappingRule::query()->orderBy('event_type')->get(),
            ],
        ]);
    }

    public function listSubscriptions(): JsonResponse
    {
        return response()->json([
            'data' => StreamSubscription::query()->orderByDesc('created_at')->get(),
        ]);
    }

    public function storeSubscription(Request $request, TenantContext $ctx, StreamOutboxDispatcherService $dispatcher): JsonResponse
    {
        $validated = $request->validate([
            'label' => ['required', 'string', 'max:120'],
            'target_url' => ['required', 'string', 'max:500'],
            'subscribed_events' => ['nullable', 'array'],
            'subscribed_events.*' => ['string', 'max:80'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $created = $dispatcher->createSubscription($ctx->tenantId(), $validated);

        return response()->json([
            'data' => [
                'subscription' => $created['subscription'],
                'signing_secret' => $created['signing_secret'],
            ],
        ], 201);
    }

    public function updateSubscription(string $id, Request $request, StreamOutboxDispatcherService $dispatcher): JsonResponse
    {
        $subscription = StreamSubscription::query()->findOrFail($id);

        $validated = $request->validate([
            'label' => ['sometimes', 'string', 'max:120'],
            'target_url' => ['sometimes', 'string', 'max:500'],
            'subscribed_events' => ['sometimes', 'array'],
            'subscribed_events.*' => ['string', 'max:80'],
            'is_active' => ['sometimes', 'boolean'],
            'rotate_secret' => ['sometimes', 'boolean'],
        ]);

        $updated = $dispatcher->updateSubscription($subscription, $validated);

        return response()->json([
            'data' => [
                'subscription' => $updated['subscription'],
                'signing_secret' => $updated['signing_secret'],
            ],
        ]);
    }

    public function destroySubscription(string $id): JsonResponse
    {
        $subscription = StreamSubscription::query()->findOrFail($id);
        $subscription->delete();

        return response()->json(['data' => ['deleted' => true]]);
    }

    public function dispatchOutbox(Request $request, TenantContext $ctx, StreamOutboxDispatcherService $dispatcher): JsonResponse
    {
        $limit = max(1, min(100, (int) $request->input('limit', 25)));
        $stats = $dispatcher->dispatchDue($ctx->tenantId(), $limit);

        return response()->json(['data' => $stats]);
    }

    public function retryOutbox(string $id, TenantContext $ctx, StreamOutboxDispatcherService $dispatcher): JsonResponse
    {
        $outbox = $dispatcher->retryItem($ctx->tenantId(), $id);

        return response()->json(['data' => $outbox]);
    }

    public function simulateEvent(Request $request, TenantContext $ctx, StreamIngestionService $service): JsonResponse
    {
        $tenantId = $ctx->tenantId();
        $source = StreamSource::query()->where('source_app', 'legacya-pos')->first();
        if (! $source) {
            $created = $service->createOrRotateSource($tenantId, 'legacya-pos', 'Legacya POS Simulator');
            $source = $created['source'];
        }

        $ref = 'POS-'.now()->format('Ymd-His').'-'.strtoupper(Str::random(3));
        $subtotal = max(10000, (int) ($request->input('subtotal') ?: 350000));
        $ppn = (int) round($subtotal * 0.11);
        $total = $subtotal + $ppn;

        $envelope = [
            'event_id' => (string) Str::ulid(),
            'event_type' => (string) ($request->input('event_type') ?: 'pos.sale.completed'),
            'schema_version' => '1.0',
            'tenant_id' => $tenantId,
            'source_app' => $source->source_app,
            'occurred_at' => now()->toIso8601String(),
            'idempotency_key' => 'sim:'.$ref,
            'payload' => [
                'external_ref' => $ref,
                'currency' => 'IDR',
                'subtotal' => $subtotal,
                'tax_ppn' => $ppn,
                'total' => $total,
                'payment_method' => 'qris',
                'lines' => [
                    ['sku' => 'SIGNATURE-01', 'name' => 'Paket Kopi Literan', 'qty' => 5, 'unit_price' => (int) ($subtotal / 5), 'cogs_amount' => (int) round($subtotal * 0.35)],
                ],
            ],
        ];

        $result = $service->ingest($tenantId, $source, $envelope);

        return response()->json(['data' => $result['body']], $result['http_status']);
    }
}
