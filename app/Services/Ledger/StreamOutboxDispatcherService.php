<?php

namespace App\Services\Ledger;

use App\Exceptions\DomainValidationException;
use App\Models\StreamOutbox;
use App\Models\StreamSubscription;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

class StreamOutboxDispatcherService
{
    public function __construct(
        private readonly WebhookUrlValidator $urlValidator,
        private readonly BillingPlanService $billingPlans,
    ) {
    }

    /**
     * @param array{label: string, target_url: string, subscribed_events?: array<int, string>, is_active?: bool} $attributes
     * @return array{subscription: StreamSubscription, signing_secret: string}
     */
    public function createSubscription(string $tenantId, array $attributes): array
    {
        $isActive = (bool) ($attributes['is_active'] ?? true);
        if ($isActive) {
            $this->billingPlans->assertCanCreateWebhookSubscription($tenantId);
        }

        $safeUrl = $this->urlValidator->assertSafeUrl((string) ($attributes['target_url'] ?? ''));
        $events = $this->normalizeSubscribedEvents($attributes['subscribed_events'] ?? ['ledger.posted']);

        $plainSecret = 'lgw_'.Str::random(44);
        $hint = substr($plainSecret, 0, 7).'...'.substr($plainSecret, -4);

        $subscription = StreamSubscription::withoutGlobalScopes()->create([
            'tenant_id' => $tenantId,
            'label' => trim((string) $attributes['label']),
            'target_url' => $safeUrl,
            'subscribed_events' => $events,
            'secret_encrypted' => Crypt::encryptString($plainSecret),
            'secret_hint' => $hint,
            'is_active' => $isActive,
        ]);

        return [
            'subscription' => $subscription,
            'signing_secret' => $plainSecret,
        ];
    }

    /**
     * @param array<string, mixed> $attributes
     * @return array{subscription: StreamSubscription, signing_secret: string|null}
     */
    public function updateSubscription(StreamSubscription $subscription, array $attributes): array
    {
        $updates = [];

        if (array_key_exists('label', $attributes)) {
            $updates['label'] = trim((string) $attributes['label']);
        }

        if (array_key_exists('target_url', $attributes)) {
            $updates['target_url'] = $this->urlValidator->assertSafeUrl((string) $attributes['target_url']);
        }

        if (array_key_exists('subscribed_events', $attributes)) {
            $updates['subscribed_events'] = $this->normalizeSubscribedEvents((array) $attributes['subscribed_events']);
        }

        if (array_key_exists('is_active', $attributes)) {
            $nextActive = (bool) $attributes['is_active'];
            if ($nextActive && ! $subscription->is_active) {
                $this->billingPlans->assertCanCreateWebhookSubscription($subscription->tenant_id);
            }
            $updates['is_active'] = $nextActive;
        }

        $newSecret = null;
        if (! empty($attributes['rotate_secret'])) {
            $newSecret = 'lgw_'.Str::random(44);
            $updates['secret_encrypted'] = Crypt::encryptString($newSecret);
            $updates['secret_hint'] = substr($newSecret, 0, 7).'...'.substr($newSecret, -4);
        }

        if ($updates !== []) {
            $subscription->update($updates);
        }

        return [
            'subscription' => $subscription->fresh(),
            'signing_secret' => $newSecret,
        ];
    }

    /**
     * Dispatches due pending StreamOutbox events across one or all tenants.
     *
     * @return array{processed: int, delivered: int, retried: int, dead_lettered: int, skipped: int}
     */
    public function dispatchDue(?string $tenantId = null, int $limit = 50): array
    {
        $limit = max(1, min(200, $limit));

        $dueIds = StreamOutbox::withoutGlobalScopes()
            ->when($tenantId !== null && $tenantId !== '', static fn ($q) => $q->where('tenant_id', $tenantId))
            ->where('status', 'pending')
            ->where('next_attempt_at', '<=', now())
            ->orderBy('next_attempt_at')
            ->orderBy('id')
            ->limit($limit)
            ->pluck('id')
            ->all();

        $stats = [
            'processed' => 0,
            'delivered' => 0,
            'retried' => 0,
            'dead_lettered' => 0,
            'skipped' => 0,
        ];

        foreach ($dueIds as $outboxId) {
            $outcome = $this->dispatchSingleById((string) $outboxId, false);
            $stats['processed']++;

            if ($outcome === 'delivered') {
                $stats['delivered']++;
            } elseif ($outcome === 'dead_letter') {
                $stats['dead_lettered']++;
            } elseif ($outcome === 'retry_scheduled') {
                $stats['retried']++;
            } else {
                $stats['skipped']++;
            }
        }

        return $stats;
    }

    /**
     * Retries a specific outbox item (including dead_letter or future-backoff pending items) for a tenant.
     */
    public function retryItem(string $tenantId, string $outboxId): StreamOutbox
    {
        $item = StreamOutbox::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->findOrFail($outboxId);

        if ($item->status === 'dead_letter') {
            $item->update([
                'status' => 'pending',
                'attempts' => 0,
                'next_attempt_at' => now(),
                'last_error' => null,
            ]);
        } elseif ($item->status === 'pending') {
            $item->update([
                'next_attempt_at' => now(),
            ]);
        }

        $this->dispatchSingleById($item->id, true);

        return StreamOutbox::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->findOrFail($outboxId);
    }

    private function dispatchSingleById(string $outboxId, bool $forceImmediate): string
    {
        return DB::transaction(function () use ($outboxId, $forceImmediate): string {
            $outbox = StreamOutbox::withoutGlobalScopes()
                ->lockForUpdate()
                ->find($outboxId);

            if (! $outbox || $outbox->status !== 'pending') {
                return 'skipped';
            }

            if (! $forceImmediate && $outbox->next_attempt_at && $outbox->next_attempt_at->isFuture()) {
                return 'skipped';
            }

            $subscriptions = StreamSubscription::withoutGlobalScopes()
                ->where('tenant_id', $outbox->tenant_id)
                ->where('is_active', true)
                ->orderBy('id')
                ->get()
                ->filter(static fn (StreamSubscription $sub): bool => $sub->matchesEvent($outbox->event_type))
                ->values();

            if ($subscriptions->isEmpty()) {
                return 'skipped';
            }

            $envelope = [
                'event_id' => $outbox->id,
                'event_type' => $outbox->event_type,
                'schema_version' => '1.0',
                'tenant_id' => $outbox->tenant_id,
                'source_app' => 'legacya-ledger',
                'aggregate_id' => $outbox->aggregate_id,
                'occurred_at' => ($outbox->created_at ?? now())->toIso8601String(),
                'payload' => $outbox->payload_json ?? [],
            ];

            $rawBody = (string) json_encode($envelope, JSON_UNESCAPED_SLASHES);
            $timeout = max(2, (int) config('ledger.stream.webhook_timeout_seconds', 10));
            $maxAttempts = max(1, (int) config('ledger.stream.outbox_max_attempts', 5));
            $baseBackoff = max(1, (int) config('ledger.stream.outbox_base_backoff_seconds', 30));

            $errors = [];
            $lastHttpStatus = null;

            foreach ($subscriptions as $sub) {
                try {
                    $safeUrl = $this->urlValidator->assertSafeUrl($sub->target_url);
                    $secret = $sub->decryptedSecret();
                    $timestamp = (string) now()->timestamp;
                    $signature = hash_hmac('sha256', $timestamp.'.'.$rawBody, $secret);

                    $response = Http::timeout($timeout)
                        ->withoutRedirecting()
                        ->withHeaders([
                            'Accept' => 'application/json',
                            'X-Legacya-Source' => 'legacya-ledger',
                            'X-Legacya-Timestamp' => $timestamp,
                            'X-Legacya-Signature' => $signature,
                            'X-Legacya-Event' => $outbox->event_type,
                            'X-Legacya-Delivery-Id' => $outbox->id,
                        ])
                        ->withBody($rawBody, 'application/json')
                        ->post($safeUrl);

                    $lastHttpStatus = $response->status();

                    if ($response->successful()) {
                        $sub->update([
                            'last_delivered_at' => now(),
                            'last_error' => null,
                        ]);
                    } else {
                        $errMsg = "HTTP {$response->status()} dari {$sub->target_url}";
                        $errors[] = $errMsg;
                        $sub->update(['last_error' => Str::limit($errMsg, 480, '')]);
                    }
                } catch (Throwable $e) {
                    $errMsg = Str::limit($e->getMessage(), 480, '');
                    $errors[] = $errMsg;
                    $sub->update(['last_error' => $errMsg]);
                }
            }

            $attempts = (int) $outbox->attempts + 1;

            if ($errors === []) {
                $outbox->update([
                    'status' => 'delivered',
                    'attempts' => $attempts,
                    'delivered_at' => now(),
                    'last_http_status' => $lastHttpStatus ?? 200,
                    'last_error' => null,
                ]);

                return 'delivered';
            }

            $combinedError = Str::limit(implode('; ', $errors), 480, '');

            if ($attempts >= $maxAttempts) {
                $outbox->update([
                    'status' => 'dead_letter',
                    'attempts' => $attempts,
                    'last_http_status' => $lastHttpStatus,
                    'last_error' => $combinedError,
                ]);

                return 'dead_letter';
            }

            $delaySeconds = min(3600, (int) ($baseBackoff * (2 ** max(0, $attempts - 1))));
            $outbox->update([
                'status' => 'pending',
                'attempts' => $attempts,
                'next_attempt_at' => now()->addSeconds($delaySeconds),
                'last_http_status' => $lastHttpStatus,
                'last_error' => $combinedError,
            ]);

            return 'retry_scheduled';
        });
    }

    /**
     * @param array<int, mixed> $events
     * @return array<int, string>
     */
    private function normalizeSubscribedEvents(array $events): array
    {
        $cleaned = array_values(array_unique(array_filter(array_map(
            static fn ($item): string => trim((string) $item),
            $events,
        ))));

        if ($cleaned === []) {
            throw new DomainValidationException('Langganan webhook wajib memilih minimal satu event_type (misalnya ledger.posted atau *).', [
                'subscribed_events' => ['Minimal satu event_type diperlukan.'],
            ]);
        }

        return $cleaned;
    }
}
