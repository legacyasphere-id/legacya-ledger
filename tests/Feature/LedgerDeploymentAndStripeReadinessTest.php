<?php

use App\Models\Account;
use App\Models\JournalEntry;
use App\Models\StreamOutbox;
use App\Models\StreamSubscription;
use App\Models\Tenant;
use App\Models\User;
use App\Support\ServerlessRuntime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;

uses(RefreshDatabase::class);

function createDeployTestWorkspace(): array
{
    $user = User::factory()->create([
        'name' => 'Deploy Owner',
        'email' => 'deploy+'.uniqid().'@legacyasphere.id',
    ]);

    $token = $user->createToken('deploy-suite')->plainTextToken;

    $resp = test()->withHeader('Authorization', 'Bearer '.$token)
        ->postJson('/api/v1/tenants', [
            'name' => 'PT Legacya Cloud Sandbox',
            'slug' => 'legacya-cloud-'.uniqid(),
            'accounting_standard' => 'psak',
            'locale' => 'id',
        ])
        ->assertStatus(201);

    $tenantData = $resp->json('data');

    return [
        'user' => $user,
        'tenant_id' => (string) $tenantData['id'],
        'headers' => [
            'Authorization' => "Bearer {$token}",
            'X-Tenant-Id' => (string) $tenantData['id'],
        ],
    ];
}

test('healthcheck endpoints report database connectivity and billing webhook configuration safely', function (): void {
    config()->set('ledger.billing.webhook_secret', '');
    config()->set('services.stripe.webhook_secret', '');
    config()->set('ledger.billing.enforced', false);

    $this->get('/up')->assertOk();

    $this->getJson('/api/v1/health')
        ->assertOk()
        ->assertExactJson([
            'status' => 'ok',
            'service' => 'legacya-ledger',
            'database' => 'connected',
            'billing_webhook_configured' => false,
            'billing_enforced' => false,
        ]);

    // Fallback via config('services.stripe.webhook_secret') is recognized without exposing the secret
    config()->set('services.stripe.webhook_secret', 'whsec_test_services_fallback_secret');
    config()->set('ledger.billing.enforced', true);

    $res = $this->getJson('/api/v1/health')
        ->assertOk()
        ->assertExactJson([
            'status' => 'ok',
            'service' => 'legacya-ledger',
            'database' => 'connected',
            'billing_webhook_configured' => true,
            'billing_enforced' => true,
        ]);

    expect($res->getContent())->not->toContain('whsec_test_services_fallback_secret');
});

test('stripe sandbox lifecycle events handle checkout sessions, invoice failures by subscription id, deletions, and auxiliary cli events', function (): void {
    $ctx = createDeployTestWorkspace();
    $tenantId = $ctx['tenant_id'];

    // Configure secret through services.stripe fallback to verify dual config support
    $secret = 'whsec_stripe_cli_sandbox_998877665544';
    config()->set('ledger.billing.webhook_secret', null);
    config()->set('services.stripe.webhook_secret', $secret);

    $signStripe = static function (string $jsonPayload) use ($secret): string {
        $ts = (string) now()->timestamp;
        $sig = hash_hmac('sha256', $ts.'.'.$jsonPayload, $secret);

        return "t={$ts},v1={$sig}";
    };

    // 1. Auxiliary Stripe CLI event (charge.succeeded without tenant metadata) returns 200 ignored instead of 422
    $auxPayload = json_encode([
        'id' => 'evt_stripe_aux_charge_1',
        'type' => 'charge.succeeded',
        'data' => [
            'object' => [
                'id' => 'ch_test_12345',
                'object' => 'charge',
                'status' => 'succeeded',
            ],
        ],
    ], JSON_UNESCAPED_SLASHES);

    $this->call('POST', '/api/v1/billing/webhook', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => $signStripe($auxPayload),
    ], $auxPayload)
        ->assertOk()
        ->assertJsonPath('status', 'ignored')
        ->assertJsonPath('reason', 'unhandled_event_type');

    // 2. Stripe checkout.session.completed links client_reference_id + sub_... and activates growth plan
    $checkoutPayload = json_encode([
        'id' => 'evt_stripe_checkout_1',
        'type' => 'checkout.session.completed',
        'data' => [
            'object' => [
                'id' => 'cs_test_a1b2c3',
                'object' => 'checkout.session',
                'client_reference_id' => $tenantId,
                'subscription' => 'sub_sandbox_live_42',
                'status' => 'complete',
                'payment_status' => 'paid',
                'metadata' => [
                    'plan' => 'growth_monthly',
                ],
            ],
        ],
    ], JSON_UNESCAPED_SLASHES);

    $this->call('POST', '/api/v1/billing/webhook', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => $signStripe($checkoutPayload),
    ], $checkoutPayload)
        ->assertOk()
        ->assertJsonPath('status', 'processed')
        ->assertJsonPath('provider', 'stripe')
        ->assertJsonPath('plan', 'growth')
        ->assertJsonPath('subscription_status', 'active');

    $freshTenant = Tenant::query()->findOrFail($tenantId);
    expect($freshTenant->external_subscription_id)->toBe('sub_sandbox_live_42');

    // 3. Subsequent invoice.payment_failed resolves tenant purely from subscription ID without metadata.tenant_id
    $invoiceFailedPayload = json_encode([
        'id' => 'evt_stripe_inv_fail_2',
        'type' => 'invoice.payment_failed',
        'data' => [
            'object' => [
                'id' => 'in_test_9988',
                'object' => 'invoice',
                'subscription' => 'sub_sandbox_live_42',
                'status' => 'open',
            ],
        ],
    ], JSON_UNESCAPED_SLASHES);

    $this->call('POST', '/api/v1/billing/webhook', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => $signStripe($invoiceFailedPayload),
    ], $invoiceFailedPayload)
        ->assertOk()
        ->assertJsonPath('status', 'processed')
        ->assertJsonPath('plan', 'growth')
        ->assertJsonPath('subscription_status', 'past_due');

    // 4. customer.subscription.deleted cancels subscription cleanly
    $deletedPayload = json_encode([
        'id' => 'evt_stripe_sub_del_3',
        'type' => 'customer.subscription.deleted',
        'data' => [
            'object' => [
                'id' => 'sub_sandbox_live_42',
                'object' => 'subscription',
                'status' => 'canceled',
            ],
        ],
    ], JSON_UNESCAPED_SLASHES);

    $this->call('POST', '/api/v1/billing/webhook', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => $signStripe($deletedPayload),
    ], $deletedPayload)
        ->assertOk()
        ->assertJsonPath('status', 'processed')
        ->assertJsonPath('subscription_status', 'canceled');
});

test('force_https configuration generates https urls for reverse-proxied deployments', function (): void {
    URL::forceScheme('https');

    expect(url('/api/v1/billing/webhook'))->toStartWith('https://');

    URL::forceScheme(null);
});

test('serverless cron tick enforces CRON_SECRET bearer auth and executes outbox dispatch plus recurring journals', function (): void {
    // 1. 503 when CRON_SECRET is unset
    config()->set('ledger.cron_secret', '');

    $this->getJson('/api/v1/cron/tick')
        ->assertStatus(503)
        ->assertJsonPath('status', 'unavailable');

    // 2. 401 when Authorization header is missing or invalid
    $cronSecret = 'vercel_cron_secret_test_token_2026_secure';
    config()->set('ledger.cron_secret', $cronSecret);

    $this->getJson('/api/v1/cron/tick')
        ->assertStatus(401)
        ->assertJsonPath('status', 'unauthorized');

    $this->withHeader('Authorization', 'Bearer wrong_token_value')
        ->getJson('/api/v1/cron/tick')
        ->assertStatus(401)
        ->assertJsonPath('status', 'unauthorized');

    // 3. Seed a due recurring template + active webhook subscription and verify 200 execution counts
    config()->set('ledger.stream.allow_private_webhooks', true);
    Http::fake([
        'http://127.0.0.1:5678/*' => Http::response(['received' => true], 200),
    ]);

    $ctx = createDeployTestWorkspace();
    $tenantId = $ctx['tenant_id'];

    $accounts = Account::withoutGlobalScopes()->where('tenant_id', $tenantId)->get()->keyBy('code');
    $rentExpense = $accounts->get('5202') ?? $accounts->firstWhere('type', 'expense');
    $bankAccount = $accounts->get('1102') ?? $accounts->firstWhere('type', 'asset');

    $this->withHeaders($ctx['headers'])
        ->postJson('/api/v1/recurring-journals', [
            'name' => 'Sewa Server Bulanan Vercel',
            'frequency' => 'monthly',
            'next_run_date' => now()->toDateString(),
            'memo' => 'Accrual sewa cloud bulanan',
            'lines' => [
                ['account_id' => $rentExpense->id, 'debit' => 750000, 'credit' => 0],
                ['account_id' => $bankAccount->id, 'debit' => 0, 'credit' => 750000],
            ],
        ])
        ->assertStatus(201);

    $this->withHeaders($ctx['headers'])
        ->postJson('/api/v1/streams/subscriptions', [
            'label' => 'Vercel Cron Outbox Target',
            'target_url' => 'http://127.0.0.1:5678/webhook/ledger',
            'subscribed_events' => ['*'],
            'signing_secret' => 'sub_secret_vercel_cron_123456',
            'is_active' => true,
        ])
        ->assertStatus(201);

    $res = $this->withHeader('Authorization', "Bearer {$cronSecret}")
        ->getJson('/api/v1/cron/tick')
        ->assertOk()
        ->assertJsonPath('status', 'ok')
        ->assertJsonPath('counts.recurring.posted', 1)
        ->assertJsonPath('counts.recurring.failed', 0)
        ->assertJsonPath('counts.outbox.delivered', 1);

    expect($res->json('commands'))->toBe(['ledger:dispatch-outbox', 'ledger:run-recurring']);
    expect(JournalEntry::withoutGlobalScopes()->where('tenant_id', $tenantId)->count())->toBe(1);
});

test('vercel serverless runtime normalizes Neon POSTGRES_URL ssl params and prepares writable tmp storage directories', function (): void {
    // 1. POSTGRES_URL resolution priority and libpq SSL normalization
    $resolved = ServerlessRuntime::resolvePostgresUrl([
        'POSTGRES_URL' => 'postgres://neondb_owner:p%40ss@ep-cool-123-pooler.ap-southeast-1.aws.neon.tech/neondb?sslmode=require&channel_binding=require',
    ]);
    expect($resolved)->toBe('postgresql://neondb_owner:p%40ss@ep-cool-123-pooler.ap-southeast-1.aws.neon.tech/neondb?sslmode=require');

    // Node/pg sslmode=no-verify and ssl=true translate safely to libpq sslmode=require
    expect(ServerlessRuntime::normalizePostgresUrl(
        'postgres://user:secret@ep-neon.aws.neon.tech:5432/appdb?sslmode=no-verify&pgbouncer=true'
    ))->toBe('postgresql://user:secret@ep-neon.aws.neon.tech:5432/appdb?sslmode=require');

    expect(ServerlessRuntime::normalizePostgresUrl(
        'postgresql://user:secret@ep-neon.aws.neon.tech/appdb?ssl=true'
    ))->toBe('postgresql://user:secret@ep-neon.aws.neon.tech/appdb?sslmode=require');

    // Remote host without query string defaults to sslmode=require; localhost does not force require
    expect(ServerlessRuntime::normalizePostgresUrl(
        'postgresql://user:secret@ep-neon.aws.neon.tech/appdb'
    ))->toBe('postgresql://user:secret@ep-neon.aws.neon.tech/appdb?sslmode=require');

    expect(ServerlessRuntime::normalizePostgresUrl(
        'postgresql://postgres:postgres@127.0.0.1:5432/legacya_ledger'
    ))->toBe('postgresql://postgres:postgres@127.0.0.1:5432/legacya_ledger');

    // 2. Writable /tmp storage & bootstrap cache preparation + non-overriding env defaults
    $sandboxTmp = rtrim(sys_get_temp_dir(), '/\\').'/legacya-vercel-test-'.uniqid();

    try {
        $prepared = ServerlessRuntime::prepareVercelEnvironment($sandboxTmp, [
            'VERCEL' => '1',
            'SESSION_DRIVER' => 'database', // explicit user override must be preserved
        ]);

        expect(is_dir($sandboxTmp.'/storage/framework/views'))->toBeTrue()
            ->and(is_dir($sandboxTmp.'/storage/framework/cache/data'))->toBeTrue()
            ->and(is_dir($sandboxTmp.'/storage/framework/sessions'))->toBeTrue()
            ->and(is_dir($sandboxTmp.'/storage/logs'))->toBeTrue()
            ->and(is_dir($sandboxTmp.'/bootstrap/cache'))->toBeTrue()
            ->and($prepared['applied_defaults']['LOG_CHANNEL'])->toBe('stderr')
            ->and($prepared['applied_defaults']['QUEUE_CONNECTION'])->toBe('sync')
            ->and($prepared['applied_defaults'])->not->toHaveKey('SESSION_DRIVER');
    } finally {
        // Clean up temporary directories created in OS temp dir during test
        $cleanupDirs = [
            $sandboxTmp.'/storage/app/public',
            $sandboxTmp.'/storage/app',
            $sandboxTmp.'/storage/framework/cache/data',
            $sandboxTmp.'/storage/framework/cache',
            $sandboxTmp.'/storage/framework/sessions',
            $sandboxTmp.'/storage/framework/views',
            $sandboxTmp.'/storage/framework',
            $sandboxTmp.'/storage/logs',
            $sandboxTmp.'/storage',
            $sandboxTmp.'/bootstrap/cache',
            $sandboxTmp.'/bootstrap',
            $sandboxTmp,
        ];
        foreach ($cleanupDirs as $dir) {
            if (is_dir($dir)) {
                @rmdir($dir);
            }
        }
    }
});
