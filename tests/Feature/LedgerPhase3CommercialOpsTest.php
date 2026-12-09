<?php

use App\Models\Account;
use App\Models\JournalEntry;
use App\Models\StreamMappingRule;
use App\Models\StreamOutbox;
use App\Models\Tenant;
use App\Models\TenantMembership;
use App\Models\User;
use App\Services\Ledger\DemoWorkspaceSeederService;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Http;

/**
 * Helper to provision a Phase 3 test workspace.
 *
 * @param array<string, mixed> $extra
 * @return array{user: User, token: string, tenant: array<string, mixed>, headers: array<string, string>}
 */
function provisionPhase3Tenant(string $email, string $name, string $slug, array $extra = []): array
{
    $user = User::factory()->create([
        'name' => $name.' Owner',
        'email' => $email,
    ]);

    $token = $user->createToken('phase3-suite')->plainTextToken;

    $resp = test()->withHeader('Authorization', 'Bearer '.$token)
        ->postJson('/api/v1/tenants', array_merge([
            'name' => $name,
            'slug' => $slug,
        ], $extra));

    $resp->assertStatus(201);
    $tenant = $resp->json('data');

    return [
        'user' => $user,
        'token' => $token,
        'tenant' => $tenant,
        'headers' => [
            'Authorization' => 'Bearer '.$token,
            'X-Tenant-Id' => (string) $tenant['id'],
        ],
    ];
}

test('Phase 3.1: signs outbound StreamOutbox webhooks with HMAC-SHA256, blocks SSRF targets, enforces RBAC, and transitions backoff to dead_letter then manual retry', function (): void {
    config()->set('ledger.stream.allow_private_webhooks', false);
    config()->set('ledger.stream.outbox_max_attempts', 2);
    config()->set('ledger.stream.outbox_base_backoff_seconds', 30);

    $ctx = provisionPhase3Tenant('outbox@legacya.id', 'PT Otomasi Niaga', 'otomasi-niaga');

    // 1. SSRF guard blocks loopback, private RFC1918, cloud metadata, and hex-obfuscated IPv4
    foreach ([
        'http://127.0.0.1:5678/webhook/ledger',
        'http://localhost:8000/internal',
        'http://169.254.169.254/latest/meta-data/',
        'http://10.0.0.12/hook',
        'http://0x7f000001/hook',
    ] as $unsafeUrl) {
        $this->withHeaders($ctx['headers'])
            ->postJson('/api/v1/streams/subscriptions', [
                'label' => 'Unsafe Target',
                'target_url' => $unsafeUrl,
                'subscribed_events' => ['ledger.posted'],
            ])
            ->assertStatus(422);
    }

    // Even if private webhooks are explicitly allowed in local/testing, cloud metadata 169.254.169.254 remains blocked
    config()->set('ledger.stream.allow_private_webhooks', true);
    $this->withHeaders($ctx['headers'])
        ->postJson('/api/v1/streams/subscriptions', [
            'label' => 'AWS Metadata Probe',
            'target_url' => 'http://169.254.169.254/latest/meta-data/iam',
            'subscribed_events' => ['*'],
        ])
        ->assertStatus(422);
    config()->set('ledger.stream.allow_private_webhooks', false);

    // 2. Staff member cannot register outbound webhook subscriptions or trigger dispatch (403)
    $staff = User::factory()->create(['email' => 'staff-outbox@legacya.id']);
    TenantMembership::query()->create([
        'tenant_id' => $ctx['tenant']['id'],
        'user_id' => $staff->id,
        'role' => 'staff',
        'is_active' => true,
    ]);
    $staffHeaders = [
        'Authorization' => 'Bearer '.$staff->createToken('staff')->plainTextToken,
        'X-Tenant-Id' => $ctx['tenant']['id'],
    ];
    $this->withHeaders($staffHeaders)
        ->postJson('/api/v1/streams/subscriptions', [
            'label' => 'Staff Hook',
            'target_url' => 'https://hooks.partner.test/ledger',
        ])
        ->assertStatus(403);

    // 3. Owner creates valid subscription and secret_encrypted is never exposed in list response
    $subResp = $this->withHeaders($ctx['headers'])
        ->postJson('/api/v1/streams/subscriptions', [
            'label' => 'n8n Production Relay',
            'target_url' => 'https://hooks.partner.test/webhook/ledger',
            'subscribed_events' => ['ledger.posted'],
        ])
        ->assertStatus(201);

    $webhookSecret = (string) $subResp->json('data.signing_secret');
    expect($webhookSecret)->toStartWith('lgw_');

    $listedSubs = $this->withHeaders($ctx['headers'])
        ->getJson('/api/v1/streams/subscriptions')
        ->assertOk()
        ->json('data');
    expect($listedSubs)->toHaveCount(1)
        ->and($listedSubs[0])->not->toHaveKey('secret_encrypted');

    // 4. Post a balanced journal -> creates pending StreamOutbox item
    $accounts = collect($this->withHeaders($ctx['headers'])->getJson('/api/v1/accounts')->json('data'));
    $bank = $accounts->firstWhere('code', '1102');
    $capital = $accounts->firstWhere('code', '3101');

    $this->withHeaders($ctx['headers'])
        ->postJson('/api/v1/journals', [
            'entry_date' => '2026-12-08',
            'memo' => 'Modal kerja awal',
            'lines' => [
                ['account_id' => $bank['id'], 'debit' => 12000000, 'credit' => 0],
                ['account_id' => $capital['id'], 'debit' => 0, 'credit' => 12000000],
            ],
        ])
        ->assertStatus(201);

    $outbox = StreamOutbox::withoutGlobalScopes()
        ->where('tenant_id', $ctx['tenant']['id'])
        ->firstOrFail();

    // 5. Simulate 2 consecutive 502 failures -> backoff then dead_letter, followed by 200 recovery on manual retry
    $callCount = 0;
    $capturedRequest = null;

    Http::fake(function (HttpClientRequest $request) use (&$callCount, &$capturedRequest) {
        $callCount++;
        $capturedRequest = $request;
        if ($callCount <= 2) {
            return Http::response(['error' => 'Bad Gateway'], 502);
        }

        return Http::response(['received' => true], 200);
    });

    // Attempt 1 via artisan command -> pending with backoff
    $this->artisan('ledger:dispatch-outbox', ['--tenant' => $ctx['tenant']['id']])
        ->assertExitCode(0);

    $outbox->refresh();
    expect($outbox->status)->toBe('pending')
        ->and($outbox->attempts)->toBe(1)
        ->and($outbox->next_attempt_at->isFuture())->toBeTrue();

    // Fast-forward next_attempt_at and run Attempt 2 -> transitions to dead_letter (max_attempts = 2)
    $outbox->update(['next_attempt_at' => now()->subSecond()]);
    $this->withHeaders($ctx['headers'])
        ->postJson('/api/v1/streams/outbox/dispatch')
        ->assertOk()
        ->assertJsonPath('data.dead_lettered', 1);

    $outbox->refresh();
    expect($outbox->status)->toBe('dead_letter')
        ->and($outbox->attempts)->toBe(2);

    // Manual retry endpoint recovers dead_letter item -> delivered with valid HMAC-SHA256 signature
    $retryResp = $this->withHeaders($ctx['headers'])
        ->postJson("/api/v1/streams/outbox/{$outbox->id}/retry")
        ->assertOk();

    expect($retryResp->json('data.status'))->toBe('delivered')
        ->and($capturedRequest)->not->toBeNull();

    /** @var HttpClientRequest $req */
    $req = $capturedRequest;
    $sentTs = $req->header('X-Legacya-Timestamp')[0] ?? '';
    $sentSig = $req->header('X-Legacya-Signature')[0] ?? '';
    $sentSource = $req->header('X-Legacya-Source')[0] ?? '';
    $expectedSig = hash_hmac('sha256', $sentTs.'.'.$req->body(), $webhookSecret);

    expect($sentSource)->toBe('legacya-ledger')
        ->and($sentSig)->toBe($expectedSig);
});

test('Phase 3.2: provisions IFRS English workspaces with locale switching and idempotently backfills missing starter stream rules on existing tenants', function (): void {
    config()->set('ledger.demo_enabled', true);

    // 1. Provision IFRS workspace -> English COA names, USD base currency, default en locale
    $ifrsCtx = provisionPhase3Tenant('global@acme.io', 'Acme Global Commerce Ltd', 'acme-global', [
        'accounting_standard' => 'ifrs',
        'base_currency' => 'USD',
    ]);

    expect($ifrsCtx['tenant']['accounting_standard'])->toBe('ifrs')
        ->and($ifrsCtx['tenant']['locale'])->toBe('en')
        ->and($ifrsCtx['tenant']['base_currency'])->toBe('USD');

    $ifrsAccounts = collect(
        $this->withHeaders($ifrsCtx['headers'])->getJson('/api/v1/accounts')->assertOk()->json('data'),
    );
    expect($ifrsAccounts->firstWhere('code', '1102')['name'])->toBe('Operating Bank & Digital Settlement')
        ->and($ifrsAccounts->firstWhere('code', '4101')['name'])->toBe('Sales Revenue')
        ->and($ifrsAccounts->firstWhere('code', '5101')['name'])->toBe('Cost of Goods Sold (COGS)');

    // Toggle UI locale preference on tenant
    $this->withHeaders($ifrsCtx['headers'])
        ->patchJson('/api/v1/tenants/preferences', ['locale' => 'id'])
        ->assertOk()
        ->assertJsonPath('data.locale', 'id');

    // 2. Pre-seeded demo workspace missing pos.shift_closed automatically self-heals on ensureDemoWorkspaces() and artisan sync
    /** @var DemoWorkspaceSeederService $seeder */
    $seeder = app(DemoWorkspaceSeederService::class);
    $seeded = $seeder->ensureDemoWorkspaces();
    $demoTenant = $seeded['primary_tenant'];

    // Simulate legacy pre-seeded state: delete pos.shift_closed and customize pos.sale.completed description
    StreamMappingRule::withoutGlobalScopes()
        ->where('tenant_id', $demoTenant->id)
        ->where('event_type', 'pos.shift_closed')
        ->delete();

    StreamMappingRule::withoutGlobalScopes()
        ->where('tenant_id', $demoTenant->id)
        ->where('event_type', 'pos.sale.completed')
        ->update(['description' => 'Custom Roastery POS Mapping']);

    expect(
        StreamMappingRule::withoutGlobalScopes()
            ->where('tenant_id', $demoTenant->id)
            ->where('event_type', 'pos.shift_closed')
            ->exists(),
    )->toBeFalse();

    // Re-running demo seeder backfills pos.shift_closed while preserving customized pos.sale.completed
    $seeder->ensureDemoWorkspaces();

    $restoredShiftRule = StreamMappingRule::withoutGlobalScopes()
        ->where('tenant_id', $demoTenant->id)
        ->where('event_type', 'pos.shift_closed')
        ->first();
    $preservedSaleRule = StreamMappingRule::withoutGlobalScopes()
        ->where('tenant_id', $demoTenant->id)
        ->where('event_type', 'pos.sale.completed')
        ->firstOrFail();

    expect($restoredShiftRule)->not->toBeNull()
        ->and($preservedSaleRule->description)->toBe('Custom Roastery POS Mapping');

    // Delete pos.shift_closed on IFRS tenant and restore via artisan command ledger:sync-starter-rules
    StreamMappingRule::withoutGlobalScopes()
        ->where('tenant_id', $ifrsCtx['tenant']['id'])
        ->where('event_type', 'pos.shift_closed')
        ->delete();

    $this->artisan('ledger:sync-starter-rules', ['--tenant' => $ifrsCtx['tenant']['id']])
        ->assertExitCode(0);

    expect(
        StreamMappingRule::withoutGlobalScopes()
            ->where('tenant_id', $ifrsCtx['tenant']['id'])
            ->where('event_type', 'pos.shift_closed')
            ->exists(),
    )->toBeTrue();
});

test('Phase 3.3: validates recurring journal balance, blocks closed fiscal periods without advancing schedule, and posts due templates via artisan', function (): void {
    $ctx = provisionPhase3Tenant('recurring@legacya.id', 'PT Akrual Presisi', 'akrual-presisi');
    $accounts = collect($this->withHeaders($ctx['headers'])->getJson('/api/v1/accounts')->json('data'));
    $rentExpense = $accounts->firstWhere('code', '6103');
    $bank = $accounts->firstWhere('code', '1102');

    // 1. Unbalanced template rejected with 422
    $this->withHeaders($ctx['headers'])
        ->postJson('/api/v1/recurring-journals', [
            'name' => 'Broken Rent Schedule',
            'frequency' => 'monthly',
            'next_run_date' => '2026-11-01',
            'lines' => [
                ['account_id' => $rentExpense['id'], 'debit' => 5000000, 'credit' => 0],
                ['account_id' => $bank['id'], 'debit' => 0, 'credit' => 4000000],
            ],
        ])
        ->assertStatus(422);

    // 2. Valid balanced monthly template created
    $tpl = $this->withHeaders($ctx['headers'])
        ->postJson('/api/v1/recurring-journals', [
            'name' => 'Sewa Gudang Bulanan',
            'frequency' => 'monthly',
            'next_run_date' => '2026-11-01',
            'memo' => 'Beban sewa gudang roastery',
            'lines' => [
                ['account_id' => $rentExpense['id'], 'debit' => 5000000, 'credit' => 0],
                ['account_id' => $bank['id'], 'debit' => 0, 'credit' => 5000000],
            ],
        ])
        ->assertStatus(201)
        ->json('data');

    // 3. Close fiscal period 2026-11 -> immediate run fails (422) and next_run_date stays 2026-11-01
    $this->withHeaders($ctx['headers'])
        ->postJson('/api/v1/fiscal-periods/2026-11/close')
        ->assertOk();

    $this->withHeaders($ctx['headers'])
        ->postJson("/api/v1/recurring-journals/{$tpl['id']}/run")
        ->assertStatus(422);

    $listedAfterBlock = $this->withHeaders($ctx['headers'])
        ->getJson('/api/v1/recurring-journals')
        ->assertOk()
        ->json('data.0');
    expect(substr((string) $listedAfterBlock['next_run_date'], 0, 10))->toBe('2026-11-01')
        ->and($listedAfterBlock['last_journal_entry_id'])->toBeNull();

    // 4. Reopen 2026-11 and execute scheduler command -> posts balanced journal and advances next_run_date to 2026-12-01
    $this->withHeaders($ctx['headers'])
        ->postJson('/api/v1/fiscal-periods/2026-11/reopen')
        ->assertOk();

    $this->artisan('ledger:run-recurring', [
        '--tenant' => $ctx['tenant']['id'],
        '--date' => '2026-11-05',
    ])->assertExitCode(0);

    $updatedTpl = $this->withHeaders($ctx['headers'])
        ->getJson('/api/v1/recurring-journals')
        ->assertOk()
        ->json('data.0');

    expect(substr((string) $updatedTpl['next_run_date'], 0, 10))->toBe('2026-12-01')
        ->and($updatedTpl['last_journal_entry_id'])->not->toBeNull();

    $postedEntry = JournalEntry::withoutGlobalScopes()->findOrFail($updatedTpl['last_journal_entry_id']);
    expect($postedEntry->source_type)->toBe('recurring')
        ->and($postedEntry->status)->toBe('posted');
});

test('Phase 3.4: exports profit-loss, balance-sheet, trial-balance, and general-ledger in CSV and PDF formats with strict tenant isolation and CSV formula defense', function (): void {
    $ctxA = provisionPhase3Tenant('export-a@legacya.id', 'PT Ekspor Alpha', 'ekspor-alpha');
    $ctxB = provisionPhase3Tenant('export-b@legacya.id', 'PT Rahasia Beta', 'rahasia-beta');

    // Create a custom revenue account with leading '=' in Tenant A to verify CSV injection neutralization
    $formulaAccount = $this->withHeaders($ctxA['headers'])
        ->postJson('/api/v1/accounts', [
            'code' => '4199',
            'name' => '=SUM(1+1) Promo Revenue',
            'type' => 'revenue',
            'normal_balance' => 'credit',
        ])
        ->assertStatus(201)
        ->json('data');

    $accountsA = collect($this->withHeaders($ctxA['headers'])->getJson('/api/v1/accounts')->json('data'));
    $bankA = $accountsA->firstWhere('code', '1102');

    $this->withHeaders($ctxA['headers'])
        ->postJson('/api/v1/journals', [
            'entry_date' => '2026-12-08',
            'memo' => 'Alpha revenue receipt',
            'lines' => [
                ['account_id' => $bankA['id'], 'debit' => 9500000, 'credit' => 0],
                ['account_id' => $formulaAccount['id'], 'debit' => 0, 'credit' => 9500000],
            ],
        ])
        ->assertStatus(201);

    // Post huge secret balance in Tenant B that must NEVER appear in Tenant A exports
    $accountsB = collect($this->withHeaders($ctxB['headers'])->getJson('/api/v1/accounts')->json('data'));
    $bankB = $accountsB->firstWhere('code', '1102');
    $revB = $accountsB->firstWhere('code', '4101');

    $this->withHeaders($ctxB['headers'])
        ->postJson('/api/v1/journals', [
            'entry_date' => '2026-12-08',
            'memo' => 'Confidential Beta Deal',
            'lines' => [
                ['account_id' => $bankB['id'], 'debit' => 888777666, 'credit' => 0],
                ['account_id' => $revB['id'], 'debit' => 0, 'credit' => 888777666],
            ],
        ])
        ->assertStatus(201);

    // 1. Export all 4 required reports in CSV and PDF for Tenant A
    foreach ([
        '/api/v1/reports/profit-loss/export?from=2026-12-01&to=2026-12-31',
        '/api/v1/reports/balance-sheet/export?as_of=2026-12-31',
        '/api/v1/reports/trial-balance/export?as_of=2026-12-31',
        "/api/v1/reports/general-ledger/export?account_id={$bankA['id']}&from=2026-12-01&to=2026-12-31",
    ] as $baseUrl) {
        $csvResp = $this->withHeaders($ctxA['headers'])->get($baseUrl.'&format=csv');
        $csvResp->assertOk();
        expect((string) $csvResp->headers->get('Content-Type'))->toContain('text/csv')
            ->and($csvResp->getContent())->toContain('PT Ekspor Alpha')
            ->and($csvResp->getContent())->not->toContain('888777666')
            ->and($csvResp->getContent())->not->toContain('Rahasia Beta');

        $pdfResp = $this->withHeaders($ctxA['headers'])->get($baseUrl.'&format=pdf');
        $pdfResp->assertOk();
        $pdfBody = (string) $pdfResp->getContent();
        expect((string) $pdfResp->headers->get('Content-Type'))->toContain('application/pdf')
            ->and($pdfBody)->toStartWith('%PDF-1.4')
            ->and(trim($pdfBody))->toEndWith('%%EOF')
            ->and($pdfBody)->not->toContain('888,777,666');
    }

    // Verify CSV formula injection is prefixed with single quote
    $plCsv = (string) $this->withHeaders($ctxA['headers'])
        ->get('/api/v1/reports/profit-loss/export?format=csv&from=2026-12-01&to=2026-12-31')
        ->getContent();
    expect($plCsv)->toContain("'=SUM(1+1) Promo Revenue");

    // 2. Cross-tenant export access blocked (403 on foreign X-Tenant-Id, 422 on foreign account_id in GL export)
    $this->withHeaders([
        'Authorization' => 'Bearer '.$ctxA['token'],
        'X-Tenant-Id' => $ctxB['tenant']['id'],
    ])->getJson('/api/v1/reports/balance-sheet/export?format=csv')->assertStatus(403);

    $this->withHeaders($ctxA['headers'])
        ->getJson("/api/v1/reports/general-ledger/export?format=pdf&account_id={$bankB['id']}")
        ->assertStatus(422);
});

test('Phase 3.5: verifies HMAC-SHA256 billing webhooks for Lemon Squeezy and Stripe adapters and enforces optional plan quotas', function (): void {
    $webhookSecret = 'whsec_test_phase3_billing_secret_9912';
    config()->set('ledger.billing.webhook_secret', $webhookSecret);
    config()->set('ledger.billing.enforced', false);

    $ctx = provisionPhase3Tenant('billing@legacya.id', 'PT SaaS Nusantara', 'saas-nusantara');
    $tenantId = (string) $ctx['tenant']['id'];

    // 1. Forged signature rejected with 401
    $lsPayload = json_encode([
        'meta' => [
            'event_name' => 'subscription_created',
            'webhook_id' => 'evt_ls_0001',
            'custom_data' => [
                'tenant_id' => $tenantId,
                'plan' => 'growth',
            ],
        ],
        'data' => [
            'id' => 'sub_ls_8812',
            'attributes' => [
                'status' => 'active',
                'variant_name' => 'Growth Monthly',
                'renews_at' => '2027-01-08T00:00:00Z',
            ],
        ],
    ], JSON_UNESCAPED_SLASHES);

    $this->call('POST', '/api/v1/billing/webhook', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_SIGNATURE' => '0000deadbeef0000',
    ], $lsPayload)->assertStatus(401);

    // 2. Valid Lemon Squeezy X-Signature upgrades tenant to growth/active + replay is deduplicated
    $validLsSig = hash_hmac('sha256', $lsPayload, $webhookSecret);
    $this->call('POST', '/api/v1/billing/webhook', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_SIGNATURE' => $validLsSig,
    ], $lsPayload)
        ->assertOk()
        ->assertJsonPath('status', 'processed')
        ->assertJsonPath('plan', 'growth')
        ->assertJsonPath('subscription_status', 'active');

    $this->call('POST', '/api/v1/billing/webhook', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_SIGNATURE' => $validLsSig,
    ], $lsPayload)
        ->assertOk()
        ->assertJsonPath('status', 'duplicate_ignored');

    // 3. Stripe adapter signature verification (t=<unix>,v1=<hmac>) + stale replay rejection
    $stripePayload = json_encode([
        'id' => 'evt_stripe_0002',
        'type' => 'customer.subscription.updated',
        'data' => [
            'object' => [
                'id' => 'sub_stripe_9901',
                'status' => 'past_due',
                'current_period_end' => now()->addMonth()->timestamp,
                'metadata' => [
                    'tenant_id' => $tenantId,
                    'plan' => 'starter',
                ],
            ],
        ],
    ], JSON_UNESCAPED_SLASHES);

    $staleTs = (string) (now()->timestamp - 900);
    $staleStripeSig = hash_hmac('sha256', $staleTs.'.'.$stripePayload, $webhookSecret);
    $this->call('POST', '/api/v1/billing/webhook', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => "t={$staleTs},v1={$staleStripeSig}",
    ], $stripePayload)->assertStatus(401);

    $freshTs = (string) now()->timestamp;
    $freshStripeSig = hash_hmac('sha256', $freshTs.'.'.$stripePayload, $webhookSecret);
    $this->call('POST', '/api/v1/billing/webhook', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => "t={$freshTs},v1={$freshStripeSig}",
    ], $stripePayload)
        ->assertOk()
        ->assertJsonPath('status', 'processed')
        ->assertJsonPath('plan', 'starter')
        ->assertJsonPath('subscription_status', 'past_due');

    // 4. With LEDGER_BILLING_ENFORCED=false (default), dev/demo posting stays unblocked even on past_due
    $accounts = collect($this->withHeaders($ctx['headers'])->getJson('/api/v1/accounts')->json('data'));
    $bank = $accounts->firstWhere('code', '1102');
    $capital = $accounts->firstWhere('code', '3101');

    $this->withHeaders($ctx['headers'])
        ->postJson('/api/v1/journals', [
            'entry_date' => now()->toDateString(),
            'memo' => 'Unblocked sandbox journal',
            'lines' => [
                ['account_id' => $bank['id'], 'debit' => 1000000, 'credit' => 0],
                ['account_id' => $capital['id'], 'debit' => 0, 'credit' => 1000000],
            ],
        ])
        ->assertStatus(201);

    // 5. Enable LEDGER_BILLING_ENFORCED=true -> past_due blocks with 402, and active starter max_monthly_journals=1 blocks 2nd journal
    config()->set('ledger.billing.enforced', true);
    config()->set('ledger.billing.plans.starter.max_monthly_journals', 1);

    $this->withHeaders($ctx['headers'])
        ->postJson('/api/v1/journals', [
            'entry_date' => now()->toDateString(),
            'memo' => 'Blocked while past_due',
            'lines' => [
                ['account_id' => $bank['id'], 'debit' => 500000, 'credit' => 0],
                ['account_id' => $capital['id'], 'debit' => 0, 'credit' => 500000],
            ],
        ])
        ->assertStatus(402)
        ->assertJsonPath('error_code', 'SUBSCRIPTION_INACTIVE');

    Tenant::query()->where('id', $tenantId)->update(['subscription_status' => 'active']);

    // Already has 1 journal in current month -> quota limit reached (402)
    $this->withHeaders($ctx['headers'])
        ->postJson('/api/v1/journals', [
            'entry_date' => now()->toDateString(),
            'memo' => 'Exceeds starter monthly quota',
            'lines' => [
                ['account_id' => $bank['id'], 'debit' => 500000, 'credit' => 0],
                ['account_id' => $capital['id'], 'debit' => 0, 'credit' => 500000],
            ],
        ])
        ->assertStatus(402)
        ->assertJsonPath('error_code', 'MONTHLY_JOURNAL_LIMIT_REACHED');
});
