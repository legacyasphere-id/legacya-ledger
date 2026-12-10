<?php

namespace App\Services\Ledger;

use App\Exceptions\DomainValidationException;
use App\Models\BillingWebhookEvent;
use App\Models\Tenant;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class BillingWebhookService
{
    /**
     * Verifies HMAC-SHA256 signature for Lemon Squeezy (X-Signature), Stripe (Stripe-Signature),
     * or unified adapter (X-Billing-Signature) and updates tenant plan metadata idempotently.
     *
     * @return array{http_status: int, body: array<string, mixed>}
     */
    public function handleRequest(Request $request): array
    {
        $secret = trim((string) (config('ledger.billing.webhook_secret') ?: config('services.stripe.webhook_secret', '')));
        if ($secret === '') {
            return [
                'http_status' => 401,
                'body' => ['message' => 'Billing webhook secret is not configured.'],
            ];
        }

        $rawBody = (string) $request->getContent();
        if ($rawBody === '') {
            return [
                'http_status' => 401,
                'body' => ['message' => 'Empty billing webhook payload.'],
            ];
        }

        $verifiedProvider = $this->verifySignature($request, $rawBody, $secret);
        if ($verifiedProvider === null) {
            return [
                'http_status' => 401,
                'body' => ['message' => 'Invalid or expired billing webhook HMAC-SHA256 signature.'],
            ];
        }

        $payload = json_decode($rawBody, true);
        if (! is_array($payload)) {
            return [
                'http_status' => 422,
                'body' => ['message' => 'Invalid JSON payload in billing webhook.'],
            ];
        }

        $normalized = $this->normalizeAdapterPayload($verifiedProvider, $payload);

        if (
            $normalized['provider'] === 'stripe'
            && ! $this->isActionableStripeEvent($normalized['event_type'])
            && $normalized['tenant_id'] === null
            && $normalized['external_subscription_id'] === null
        ) {
            return [
                'http_status' => 200,
                'body' => [
                    'status' => 'ignored',
                    'provider' => 'stripe',
                    'event_type' => $normalized['event_type'],
                    'reason' => 'unhandled_event_type',
                ],
            ];
        }

        return DB::transaction(function () use ($normalized, $payload): array {
            $existing = BillingWebhookEvent::query()
                ->where('provider', $normalized['provider'])
                ->where('external_event_id', $normalized['external_event_id'])
                ->lockForUpdate()
                ->first();

            if ($existing) {
                return [
                    'http_status' => 200,
                    'body' => [
                        'status' => 'duplicate_ignored',
                        'provider' => $existing->provider,
                        'external_event_id' => $existing->external_event_id,
                    ],
                ];
            }

            $tenant = $this->resolveTenant($normalized['tenant_id'], $normalized['external_subscription_id']);
            if (! $tenant) {
                throw new DomainValidationException('Tenant workspace untuk billing webhook tidak ditemukan.');
            }

            $updates = [
                'plan' => $normalized['plan'] ?? ($tenant->plan ?: 'starter'),
                'subscription_status' => $normalized['subscription_status'] ?? ($tenant->subscription_status ?: 'active'),
            ];

            if ($normalized['external_subscription_id'] !== null) {
                $updates['external_subscription_id'] = $normalized['external_subscription_id'];
            }

            if ($normalized['renews_at'] !== null) {
                $updates['billing_renews_at'] = $normalized['renews_at'];
            }

            $tenant->update($updates);

            BillingWebhookEvent::query()->create([
                'provider' => $normalized['provider'],
                'external_event_id' => $normalized['external_event_id'],
                'tenant_id' => $tenant->id,
                'event_type' => $normalized['event_type'],
                'payload_json' => $payload,
                'processed_at' => now(),
            ]);

            return [
                'http_status' => 200,
                'body' => [
                    'status' => 'processed',
                    'provider' => $normalized['provider'],
                    'tenant_id' => $tenant->id,
                    'plan' => $tenant->plan,
                    'subscription_status' => $tenant->subscription_status,
                ],
            ];
        });
    }

    private function verifySignature(Request $request, string $rawBody, string $secret): ?string
    {
        $stripeHeader = trim((string) $request->header('Stripe-Signature', ''));
        if ($stripeHeader !== '') {
            $timestamp = null;
            $signatures = [];
            foreach (explode(',', $stripeHeader) as $part) {
                $kv = explode('=', trim($part), 2);
                if (count($kv) !== 2) {
                    continue;
                }
                if ($kv[0] === 't') {
                    $timestamp = $kv[1];
                } elseif ($kv[0] === 'v1') {
                    $signatures[] = strtolower($kv[1]);
                }
            }

            if ($timestamp === null || ! ctype_digit($timestamp) || $signatures === []) {
                return null;
            }

            $tolerance = max(30, (int) config(
                'ledger.billing.webhook_tolerance_seconds',
                config('ledger.stream.replay_tolerance_seconds', 300)
            ));
            if (abs(now()->timestamp - (int) $timestamp) > $tolerance) {
                return null;
            }

            $expected = hash_hmac('sha256', $timestamp.'.'.$rawBody, $secret);
            foreach ($signatures as $candidate) {
                if (hash_equals($expected, $candidate)) {
                    return 'stripe';
                }
            }

            return null;
        }

        $lemonHeader = trim((string) $request->header('X-Signature', ''));
        if ($lemonHeader !== '') {
            $provided = str_starts_with($lemonHeader, 'sha256=') ? substr($lemonHeader, 7) : $lemonHeader;
            $expected = hash_hmac('sha256', $rawBody, $secret);

            return hash_equals($expected, strtolower($provided)) ? 'lemon_squeezy' : null;
        }

        $genericHeader = trim((string) $request->header('X-Billing-Signature', ''));
        if ($genericHeader !== '') {
            $provided = str_starts_with($genericHeader, 'sha256=') ? substr($genericHeader, 7) : $genericHeader;
            $expected = hash_hmac('sha256', $rawBody, $secret);

            return hash_equals($expected, strtolower($provided)) ? 'generic' : null;
        }

        return null;
    }

    private function isActionableStripeEvent(string $eventType): bool
    {
        return str_starts_with($eventType, 'customer.subscription.')
            || str_starts_with($eventType, 'checkout.session.')
            || str_starts_with($eventType, 'invoice.');
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{
     *   provider: string,
     *   external_event_id: string,
     *   event_type: string,
     *   tenant_id: string|null,
     *   external_subscription_id: string|null,
     *   plan: string|null,
     *   subscription_status: string|null,
     *   renews_at: Carbon|null
     * }
     */
    private function normalizeAdapterPayload(string $provider, array $payload): array
    {
        // 1. Lemon Squeezy envelope: { meta: { event_name, webhook_id, custom_data: { tenant_id, plan } }, data: { id, attributes: { status, variant_name, renews_at } } }
        if (isset($payload['meta']) && is_array($payload['meta'])) {
            $meta = $payload['meta'];
            $custom = is_array($meta['custom_data'] ?? null) ? $meta['custom_data'] : [];
            $data = is_array($payload['data'] ?? null) ? $payload['data'] : [];
            $attrs = is_array($data['attributes'] ?? null) ? $data['attributes'] : [];

            $rawPlan = (string) ($custom['plan'] ?? $attrs['variant_name'] ?? '');
            $rawStatus = (string) ($attrs['status'] ?? '');
            $subId = isset($data['id']) ? (string) $data['id'] : null;
            $eventId = (string) ($meta['webhook_id'] ?? ($meta['event_name'] ?? 'ls').':'.($subId ?? sha1((string) json_encode($payload))));

            return [
                'provider' => 'lemon_squeezy',
                'external_event_id' => Str::limit($eventId, 120, ''),
                'event_type' => (string) ($meta['event_name'] ?? 'subscription_updated'),
                'tenant_id' => isset($custom['tenant_id']) ? trim((string) $custom['tenant_id']) : null,
                'external_subscription_id' => $subId,
                'plan' => $this->mapPlan($rawPlan),
                'subscription_status' => $this->mapStatus($rawStatus),
                'renews_at' => $this->parseDate($attrs['renews_at'] ?? null),
            ];
        }

        // 2. Stripe envelope: supports customer.subscription.*, checkout.session.*, invoice.*, and Stripe CLI triggers
        if (isset($payload['data']['object']) && is_array($payload['data']['object'])) {
            $obj = $payload['data']['object'];
            $eventType = (string) ($payload['type'] ?? 'customer.subscription.updated');
            $objectType = (string) ($obj['object'] ?? '');
            $objId = isset($obj['id']) ? trim((string) $obj['id']) : '';

            $metadata = is_array($obj['metadata'] ?? null) ? $obj['metadata'] : [];
            $subDetailsMeta = is_array($obj['subscription_details']['metadata'] ?? null)
                ? $obj['subscription_details']['metadata']
                : (is_array($obj['parent']['subscription_details']['metadata'] ?? null)
                    ? $obj['parent']['subscription_details']['metadata']
                    : []);
            $firstLine = is_array($obj['lines']['data'][0] ?? null) ? $obj['lines']['data'][0] : [];
            $lineMeta = is_array($firstLine['metadata'] ?? null) ? $firstLine['metadata'] : [];

            $rawTenantId = $metadata['tenant_id']
                ?? $subDetailsMeta['tenant_id']
                ?? $lineMeta['tenant_id']
                ?? ($obj['client_reference_id'] ?? null);
            $tenantId = is_string($rawTenantId) && trim($rawTenantId) !== '' ? trim($rawTenantId) : null;

            $externalSubId = null;
            if ($objectType === 'subscription' || str_starts_with($objId, 'sub_')) {
                $externalSubId = $objId !== '' ? $objId : null;
            } elseif (isset($obj['subscription']) && is_string($obj['subscription']) && trim($obj['subscription']) !== '') {
                $externalSubId = trim($obj['subscription']);
            } elseif (
                isset($obj['parent']['subscription_details']['subscription'])
                && is_string($obj['parent']['subscription_details']['subscription'])
                && trim($obj['parent']['subscription_details']['subscription']) !== ''
            ) {
                $externalSubId = trim($obj['parent']['subscription_details']['subscription']);
            } elseif ($objectType === '' && $objId !== '' && $this->isActionableStripeEvent($eventType)) {
                $externalSubId = $objId;
            }

            $firstItem = is_array($obj['items']['data'][0] ?? null) ? $obj['items']['data'][0] : [];
            $rawPlan = (string) (
                $metadata['plan']
                ?? $subDetailsMeta['plan']
                ?? $lineMeta['plan']
                ?? ($firstItem['price']['lookup_key'] ?? null)
                ?? ($firstItem['price']['nickname'] ?? null)
                ?? ($firstItem['plan']['nickname'] ?? null)
                ?? ($firstLine['price']['lookup_key'] ?? null)
                ?? ($firstLine['price']['nickname'] ?? null)
                ?? ''
            );

            $renewsAt = null;
            $periodEnd = $obj['current_period_end']
                ?? ($firstItem['current_period_end'] ?? null)
                ?? ($firstLine['period']['end'] ?? null);
            if (is_numeric($periodEnd)) {
                $renewsAt = Carbon::createFromTimestamp((int) $periodEnd);
            }

            $status = $this->resolveStripeSubscriptionStatus($eventType, $obj);

            return [
                'provider' => $provider === 'generic' ? 'stripe' : $provider,
                'external_event_id' => Str::limit((string) ($payload['id'] ?? sha1((string) json_encode($payload))), 120, ''),
                'event_type' => $eventType,
                'tenant_id' => $tenantId,
                'external_subscription_id' => $externalSubId,
                'plan' => $this->mapPlan($rawPlan),
                'subscription_status' => $status,
                'renews_at' => $renewsAt,
            ];
        }

        // 3. Flat / direct SaaS adapter format
        return [
            'provider' => strtolower(trim((string) ($payload['provider'] ?? $provider))),
            'external_event_id' => Str::limit((string) ($payload['event_id'] ?? sha1((string) json_encode($payload))), 120, ''),
            'event_type' => (string) ($payload['event_type'] ?? 'subscription.updated'),
            'tenant_id' => isset($payload['tenant_id']) ? trim((string) $payload['tenant_id']) : null,
            'external_subscription_id' => isset($payload['external_subscription_id']) ? trim((string) $payload['external_subscription_id']) : null,
            'plan' => $this->mapPlan((string) ($payload['plan'] ?? '')),
            'subscription_status' => $this->mapStatus((string) ($payload['subscription_status'] ?? '')),
            'renews_at' => $this->parseDate($payload['renews_at'] ?? null),
        ];
    }

    /**
     * @param array<string, mixed> $obj
     */
    private function resolveStripeSubscriptionStatus(string $eventType, array $obj): ?string
    {
        if ($eventType === 'customer.subscription.deleted') {
            return 'canceled';
        }

        if ($eventType === 'invoice.payment_failed') {
            return 'past_due';
        }

        if (in_array($eventType, ['invoice.paid', 'invoice.payment_succeeded'], true)) {
            return 'active';
        }

        if ($eventType === 'checkout.session.completed') {
            $paymentStatus = strtolower(trim((string) ($obj['payment_status'] ?? '')));
            $sessionStatus = strtolower(trim((string) ($obj['status'] ?? '')));
            if ($paymentStatus === 'paid' || $paymentStatus === 'no_payment_required' || $sessionStatus === 'complete') {
                return 'active';
            }
        }

        return $this->mapStatus((string) ($obj['status'] ?? ''));
    }

    private function resolveTenant(?string $tenantId, ?string $externalSubId): ?Tenant
    {
        if ($tenantId !== null && $tenantId !== '') {
            $found = Tenant::query()->find($tenantId);
            if ($found) {
                return $found;
            }
        }

        if ($externalSubId !== null && $externalSubId !== '') {
            return Tenant::query()->where('external_subscription_id', $externalSubId)->first();
        }

        return null;
    }

    private function mapPlan(string $raw): ?string
    {
        $val = strtolower(trim($raw));
        if ($val === '') {
            return null;
        }
        if (str_contains($val, 'enterprise')) {
            return 'enterprise';
        }
        if (str_contains($val, 'growth') || str_contains($val, 'pro')) {
            return 'growth';
        }
        if (str_contains($val, 'starter') || str_contains($val, 'basic')) {
            return 'starter';
        }

        return null;
    }

    private function mapStatus(string $raw): ?string
    {
        $val = strtolower(trim($raw));
        if ($val === '') {
            return null;
        }

        return match ($val) {
            'on_trial', 'trialing' => 'trialing',
            'active', 'paid' => 'active',
            'past_due', 'unpaid', 'paused', 'incomplete' => 'past_due',
            'cancelled', 'canceled', 'expired', 'incomplete_expired' => 'canceled',
            default => null,
        };
    }

    private function parseDate(mixed $value): ?Carbon
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (Throwable) {
            return null;
        }
    }
}
