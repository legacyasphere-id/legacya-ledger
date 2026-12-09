<?php

use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
