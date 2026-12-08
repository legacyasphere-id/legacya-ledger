<?php

use App\Exceptions\ImmutableLedgerException;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\Tenant;
use App\Models\TenantMembership;
use App\Models\User;
use App\Services\Ledger\TenantContext;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;

function createMemberHeaders(string $tenantId, string $role, string $email): array
{
    $user = User::factory()->create([
        'name' => ucfirst($role).' Member',
        'email' => $email,
    ]);

    TenantMembership::query()->create([
        'tenant_id' => $tenantId,
        'user_id' => $user->id,
        'role' => $role,
        'is_active' => true,
    ]);

    $token = $user->createToken("role-{$role}")->plainTextToken;

    return [
        'Authorization' => 'Bearer '.$token,
        'X-Tenant-Id' => $tenantId,
    ];
}

test('OWASP 1: CORS allows X-Tenant-Id, query-string tenant_id is rejected, and null membership never defaults to owner', function (): void {
    $allowedHeaders = config('cors.allowed_headers');
    expect($allowedHeaders)->toContain('X-Tenant-Id')
        ->and($allowedHeaders)->toContain('X-Legacya-Source')
        ->and($allowedHeaders)->toContain('X-Legacya-Timestamp')
        ->and($allowedHeaders)->toContain('X-Legacya-Signature');

    $ctx = provisionTestTenant('cors-owner@legacya.id', 'PT Aman Sentosa', 'aman-sentosa');

    // Query-string tenant_id without X-Tenant-Id header must be rejected with 403
    $this->withHeader('Authorization', 'Bearer '.$ctx['token'])
        ->getJson('/api/v1/journals?tenant_id='.$ctx['tenant']['id'])
        ->assertStatus(403);

    // Null membership on TenantContext (such as HMAC stream context) must never default to owner
    $tenantModel = Tenant::query()->findOrFail($ctx['tenant']['id']);
    $tenantCtx = new TenantContext();
    $tenantCtx->set($tenantModel, null);
    expect($tenantCtx->role())->not->toBe('owner')
        ->and($tenantCtx->role())->toBe('api_stream');
});

test('OWASP 2: enforces strict RBAC across owner, accountant, staff, and api_stream roles', function (): void {
    config()->set('ledger.ai.api_key', 'test-gemini-key');
    Http::fake([
        '*' => Http::response([
            'choices' => [[
                'message' => [
                    'content' => json_encode([
                        'vendor_name' => 'PLN Persero',
                        'date' => '2026-12-08',
                        'lines' => [
                            ['description' => 'Token Listrik', 'qty' => 1, 'unit_price' => 300000, 'amount' => 300000],
                        ],
                        'ppn_amount' => 0,
                        'total' => 300000,
                        'suggested_coa_code' => '6102',
                        'confidence' => 0.96, // High confidence, yet staff must not auto-post
                    ]),
                ],
            ]],
        ], 200),
    ]);

    $ownerCtx = provisionTestTenant('rbac-owner@legacya.id', 'PT Kontrol Akses', 'kontrol-akses');
    $tenantId = (string) $ownerCtx['tenant']['id'];

    $staffHeaders = createMemberHeaders($tenantId, 'staff', 'staff@legacya.id');
    $accountantHeaders = createMemberHeaders($tenantId, 'accountant', 'accountant@legacya.id');
    $streamRoleHeaders = createMemberHeaders($tenantId, 'api_stream', 'machine@legacya.id');

    $accounts = collect($this->withHeaders($ownerCtx['headers'])->getJson('/api/v1/accounts')->json('data'));
    $bank = $accounts->firstWhere('code', '1102');
    $capital = $accounts->firstWhere('code', '3101');

    // api_stream cannot access user workspace APIs
    $this->withHeaders($streamRoleHeaders)->getJson('/api/v1/dashboard')->assertStatus(403);
    $this->withHeaders($streamRoleHeaders)->postJson('/api/v1/streams/sources', [
        'source_app' => 'legacya-pos',
        'label' => 'Unauthorized Machine Rotation',
    ])->assertStatus(403);

    // staff CAN view dashboard/journals and upload receipts, but auto_post=true is forced to Review Queue
    $this->withHeaders($staffHeaders)->getJson('/api/v1/dashboard')->assertOk();
    $staffAi = $this->withHeaders($staffHeaders)->postJson('/api/v1/ai/extract-receipt', [
        'input_ref' => 'staff-upload.jpg',
        'receipt_text' => 'Token Listrik Rp 300.000',
        'auto_post' => true,
    ])->assertStatus(201)->json('data');

    expect($staffAi['status'])->toBe('completed')
        ->and($staffAi['journal_entry_id'])->toBeNull();

    // staff CANNOT mutate journals, COA, periods, HMAC secrets, stream rules, or AI approvals
    $this->withHeaders($staffHeaders)->postJson('/api/v1/streams/sources', [
        'source_app' => 'legacya-pos',
        'label' => 'Staff Hack',
    ])->assertStatus(403);
    $this->withHeaders($staffHeaders)->postJson('/api/v1/streams/rules', [
        'event_type' => 'pos.sale.completed',
        'debit_account_code' => '1102',
        'credit_account_code' => '4101',
    ])->assertStatus(403);
    $this->withHeaders($staffHeaders)->postJson('/api/v1/fiscal-periods/2026-12/close')->assertStatus(403);
    $this->withHeaders($staffHeaders)->postJson('/api/v1/journals', [
        'entry_date' => '2026-12-08',
        'memo' => 'Staff unauthorized post',
        'lines' => [
            ['account_id' => $bank['id'], 'debit' => 100000, 'credit' => 0],
            ['account_id' => $capital['id'], 'debit' => 0, 'credit' => 100000],
        ],
    ])->assertStatus(403);
    $this->withHeaders($staffHeaders)->postJson("/api/v1/ai/jobs/{$staffAi['id']}/approve")->assertStatus(403);
    $this->withHeaders($staffHeaders)->postJson("/api/v1/ai/jobs/{$staffAi['id']}/reject")->assertStatus(403);

    // accountant CAN approve AI jobs and close fiscal periods, but CANNOT rotate HMAC stream secrets or reopen closed periods
    $this->withHeaders($accountantHeaders)->postJson("/api/v1/ai/jobs/{$staffAi['id']}/approve", [
        'payment_account_code' => '2101',
    ])->assertOk();
    $this->withHeaders($accountantHeaders)->postJson('/api/v1/streams/sources', [
        'source_app' => 'legacya-pos',
        'label' => 'Accountant Secret Rotate',
    ])->assertStatus(403);
    $this->withHeaders($accountantHeaders)->postJson('/api/v1/fiscal-periods/2026-11/close')->assertOk();
    $this->withHeaders($accountantHeaders)->postJson('/api/v1/fiscal-periods/2026-11/reopen')->assertStatus(403);

    // owner CAN reopen closed fiscal periods and rotate HMAC stream secrets
    $this->withHeaders($ownerCtx['headers'])->postJson('/api/v1/fiscal-periods/2026-11/reopen')->assertOk();
});

test('OWASP 3: disables unauthenticated demo-session by default and throttles auth login brute-force attempts', function (): void {
    // Default config file evaluation when LEDGER_DEMO_ENABLED is unset must be false
    expect(config('ledger.demo_enabled'))->toBeFalse();

    $this->postJson('/api/v1/auth/demo-session')->assertStatus(403);

    RateLimiter::clear('ledger-auth');
    $lastStatus = 0;
    for ($i = 0; $i < 12; $i++) {
        $resp = $this->postJson('/api/v1/auth/login', [
            'email' => 'nobody@legacya.id',
            'password' => 'wrong-password',
        ]);
        $lastStatus = $resp->getStatusCode();
    }

    expect($lastStatus)->toBe(429);
});

test('OWASP 4: blocks manual journal metadata spoofing and forbids creating new JournalLines on posted entries', function (): void {
    $ctx = provisionTestTenant('journal-sec@legacya.id', 'PT Buku Besar', 'buku-besar');
    $accounts = collect($this->withHeaders($ctx['headers'])->getJson('/api/v1/accounts')->json('data'));
    $bank = $accounts->firstWhere('code', '1102');
    $capital = $accounts->firstWhere('code', '3101');

    $posted = $this->withHeaders($ctx['headers'])
        ->postJson('/api/v1/journals', [
            'entry_date' => '2026-12-08',
            'source_type' => 'stream',
            'source_id' => '01JFAKE0000000000000000000',
            'stream_event_id' => '01JFAKESTREAM0000000000000',
            'reversal_of_id' => '01JFAKEREVERSAL00000000000',
            'memo' => 'Attempted spoofed source metadata',
            'lines' => [
                ['account_id' => $bank['id'], 'debit' => 1000000, 'credit' => 0],
                ['account_id' => $capital['id'], 'debit' => 0, 'credit' => 1000000],
            ],
        ])
        ->assertStatus(201)
        ->json('data');

    expect($posted['source_type'])->toBe('manual')
        ->and($posted['source_id'])->toBeNull()
        ->and($posted['stream_event_id'])->toBeNull()
        ->and($posted['reversal_of_id'])->toBeNull();

    // Direct JournalLine insertion onto an already-posted JournalEntry must throw ImmutableLedgerException
    expect(fn () => JournalLine::withoutGlobalScopes()->create([
        'tenant_id' => $ctx['tenant']['id'],
        'journal_entry_id' => $posted['id'],
        'account_id' => $bank['id'],
        'description' => 'Injected unbalanced line',
        'debit' => 999999,
        'credit' => 0,
    ]))->toThrow(ImmutableLedgerException::class);
});

test('OWASP 5: validates document line COA tenant ownership and avoids auto-generated doc_no collisions', function (): void {
    $ctxA = provisionTestTenant('doc-a@legacya.id', 'PT Dokumen Satu', 'dokumen-satu');
    $ctxB = provisionTestTenant('doc-b@legacya.id', 'PT Dokumen Dua', 'dokumen-dua');

    $accountsB = collect($this->withHeaders($ctxB['headers'])->getJson('/api/v1/accounts')->json('data'));
    $foreignAccountB = $accountsB->firstWhere('code', '4101');

    $customerA = $this->withHeaders($ctxA['headers'])->postJson('/api/v1/contacts', [
        'kind' => 'customer',
        'name' => 'PT Pelanggan A',
    ])->assertStatus(201)->json('data');

    // Cross-tenant lines.*.account_id must be rejected with 422
    $this->withHeaders($ctxA['headers'])->postJson('/api/v1/documents', [
        'kind' => 'sales_invoice',
        'contact_id' => $customerA['id'],
        'issue_date' => '2026-12-08',
        'due_date' => '2026-12-20',
        'lines' => [
            ['description' => 'Foreign COA injection', 'qty' => 1, 'unit_price' => 500000, 'account_id' => $foreignAccountB['id']],
        ],
    ])->assertStatus(422);

    // Pre-create custom INV-202612-0001, then omit doc_no and confirm auto-generator skips collision to INV-202612-0002
    $this->withHeaders($ctxA['headers'])->postJson('/api/v1/documents', [
        'kind' => 'sales_invoice',
        'doc_no' => 'INV-202612-0001',
        'contact_id' => $customerA['id'],
        'issue_date' => '2026-12-08',
        'due_date' => '2026-12-20',
        'lines' => [
            ['description' => 'Custom Numbered Invoice', 'qty' => 1, 'unit_price' => 250000],
        ],
    ])->assertStatus(201);

    $autoDoc = $this->withHeaders($ctxA['headers'])->postJson('/api/v1/documents', [
        'kind' => 'sales_invoice',
        'contact_id' => $customerA['id'],
        'issue_date' => '2026-12-08',
        'due_date' => '2026-12-20',
        'lines' => [
            ['description' => 'Auto Numbered Invoice', 'qty' => 1, 'unit_price' => 300000],
        ],
    ])->assertStatus(201)->json('data');

    expect($autoDoc['doc_no'])->toBe('INV-202612-0002');
});

test('OWASP 6: rejects mismatched stream source_app, negative tax_ppn, malformed occurred_at, and invalid rule COA codes', function (): void {
    $ctx = provisionTestTenant('stream-sec@legacya.id', 'PT Stream Tangguh', 'stream-tangguh');

    // Invalid COA code in mapping rule must fail with 422
    $this->withHeaders($ctx['headers'])->postJson('/api/v1/streams/rules', [
        'event_type' => 'pos.sale.completed',
        'debit_account_code' => '9999',
        'credit_account_code' => '4101',
    ])->assertStatus(422);

    $src = $this->withHeaders($ctx['headers'])->postJson('/api/v1/streams/sources', [
        'source_app' => 'legacya-pos',
        'label' => 'POS Outlet',
    ])->assertStatus(201)->json('data');

    $secret = $src['signing_secret'];
    $ts = (string) now()->timestamp;

    // 1. Mismatched envelope source_app ('mini-erp') vs X-Legacya-Source ('legacya-pos') -> 401
    $mismatchBody = json_encode([
        'event_id' => '01JMISMATCH000000000000001',
        'event_type' => 'pos.sale.completed',
        'tenant_id' => $ctx['tenant']['id'],
        'source_app' => 'mini-erp',
        'occurred_at' => '2026-12-08T10:00:00+07:00',
        'idempotency_key' => 'pos:mismatch:1',
        'payload' => ['subtotal' => 100000, 'tax_ppn' => 0, 'total' => 100000],
    ], JSON_UNESCAPED_SLASHES);
    $mismatchSig = hash_hmac('sha256', $ts.'.'.$mismatchBody, $secret);

    $this->call('POST', '/api/v1/streams/events', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_LEGACYA_SOURCE' => 'legacya-pos',
        'HTTP_X_LEGACYA_TIMESTAMP' => $ts,
        'HTTP_X_LEGACYA_SIGNATURE' => $mismatchSig,
    ], $mismatchBody)->assertStatus(401);

    // 2. Negative tax_ppn must fail with 422 instead of clamping silently via max(0, ...)
    $negTaxBody = json_encode([
        'event_id' => '01JNEGTAX00000000000000001',
        'event_type' => 'pos.sale.completed',
        'tenant_id' => $ctx['tenant']['id'],
        'source_app' => 'legacya-pos',
        'occurred_at' => '2026-12-08T10:00:00+07:00',
        'idempotency_key' => 'pos:negtax:1',
        'payload' => ['subtotal' => 100000, 'tax_ppn' => -11000, 'total' => 100000],
    ], JSON_UNESCAPED_SLASHES);
    $negTaxSig = hash_hmac('sha256', $ts.'.'.$negTaxBody, $secret);

    $this->call('POST', '/api/v1/streams/events', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_LEGACYA_SOURCE' => 'legacya-pos',
        'HTTP_X_LEGACYA_TIMESTAMP' => $ts,
        'HTTP_X_LEGACYA_SIGNATURE' => $negTaxSig,
    ], $negTaxBody)->assertStatus(422);

    // 3. Invalid occurred_at string must fail cleanly with 422 instead of 500
    $badDateBody = json_encode([
        'event_id' => '01JBADDATE0000000000000001',
        'event_type' => 'pos.sale.completed',
        'tenant_id' => $ctx['tenant']['id'],
        'source_app' => 'legacya-pos',
        'occurred_at' => 'not-a-valid-timestamp',
        'idempotency_key' => 'pos:baddate:1',
        'payload' => ['subtotal' => 100000, 'tax_ppn' => 0, 'total' => 100000],
    ], JSON_UNESCAPED_SLASHES);
    $badDateSig = hash_hmac('sha256', $ts.'.'.$badDateBody, $secret);

    $this->call('POST', '/api/v1/streams/events', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_LEGACYA_SOURCE' => 'legacya-pos',
        'HTTP_X_LEGACYA_TIMESTAMP' => $ts,
        'HTTP_X_LEGACYA_SIGNATURE' => $badDateSig,
    ], $badDateBody)->assertStatus(422);
});

test('OWASP 7: guards Gemini AI against zero-subtotal receipts, malformed AI dates, control chars, and rejecting already-approved jobs', function (): void {
    config()->set('ledger.ai.api_key', 'test-gemini-key');
    $capturedBodies = [];

    Http::fake(function (\Illuminate\Http\Client\Request $request) use (&$capturedBodies) {
        $payload = json_encode($request->data());
        $capturedBodies[] = $payload;

        if (str_contains($payload, 'ZERO_SUBTOTAL_RECEIPT')) {
            return Http::response([
                'choices' => [[
                    'message' => [
                        'content' => json_encode([
                            'vendor_name' => 'Vendor Pajak Saja',
                            'date' => '2026-12-08',
                            'lines' => [
                                ['description' => 'Free item', 'qty' => 1, 'unit_price' => 0, 'amount' => 0],
                            ],
                            'ppn_amount' => 55000,
                            'total' => 55000,
                            'suggested_coa_code' => '6102',
                            'confidence' => 0.80,
                        ]),
                    ],
                ]],
            ], 200);
        }

        if (str_contains($payload, 'INVALID_AI_DATE')) {
            return Http::response([
                'choices' => [[
                    'message' => [
                        'content' => json_encode([
                            'vendor_name' => 'Vendor Tanggal Rusak',
                            'date' => '99-99-2026-INVALID',
                            'lines' => [
                                ['description' => 'Item', 'qty' => 1, 'unit_price' => 100000, 'amount' => 100000],
                            ],
                            'ppn_amount' => 0,
                            'total' => 100000,
                            'suggested_coa_code' => '6102',
                            'confidence' => 0.80,
                        ]),
                    ],
                ]],
            ], 200);
        }

        if (str_contains($payload, 'transactions')) {
            return Http::response([
                'choices' => [[
                    'message' => [
                        'content' => json_encode([
                            'items' => [
                                ['index' => 0, 'suggested_coa_code' => '6102', 'memo' => 'Token PLN', 'confidence' => 0.82],
                            ],
                        ]),
                    ],
                ]],
            ], 200);
        }

        return Http::response([
            'choices' => [[
                'message' => [
                    'content' => json_encode([
                        'vendor_name' => 'PT Telkom',
                        'date' => '2026-12-08',
                        'lines' => [
                            ['description' => 'Internet', 'qty' => 1, 'unit_price' => 500000, 'amount' => 500000],
                        ],
                        'ppn_amount' => 55000,
                        'total' => 555000,
                        'suggested_coa_code' => '6102',
                        'confidence' => 0.80,
                    ]),
                ],
            ]],
        ], 200);
    });

    $ctx = provisionTestTenant('ai-sec@legacya.id', 'PT AI Presisi', 'ai-presisi');

    // 1. Zero-subtotal receipt (subtotal=0, ppn=55000) must fail validation (422) rather than building a 0-amount line
    $this->withHeaders($ctx['headers'])->postJson('/api/v1/ai/extract-receipt', [
        'input_ref' => 'zero-sub.jpg',
        'receipt_text' => 'ZERO_SUBTOTAL_RECEIPT',
    ])->assertStatus(422);

    // 2. Malformed AI date must fail validation (422) rather than throwing Carbon 500
    $this->withHeaders($ctx['headers'])->postJson('/api/v1/ai/extract-receipt', [
        'input_ref' => 'bad-date.jpg',
        'receipt_text' => 'INVALID_AI_DATE',
    ])->assertStatus(422);

    // 3. categorizeTransactions must strip control bytes via sanitizePromptData
    $this->withHeaders($ctx['headers'])->postJson('/api/v1/ai/categorize-transactions', [
        'transactions' => [
            ['date' => '2026-12-08', 'description' => "TRSF PLN\x07\x1B TOKEN", 'amount' => 250000, 'direction' => 'debit'],
        ],
    ])->assertStatus(201);
    expect( end($capturedBodies) )->not->toContain('\\u0007')
        ->and( end($capturedBodies) )->not->toContain('\\u001b');

    // 4. Rejecting an already-approved AI job must return 422 and never overwrite status/journal_entry_id
    $job = $this->withHeaders($ctx['headers'])->postJson('/api/v1/ai/extract-receipt', [
        'input_ref' => 'valid-telkom.jpg',
        'receipt_text' => 'Tagihan Telkom Rp 555.000',
    ])->assertStatus(201)->json('data');

    $approved = $this->withHeaders($ctx['headers'])
        ->postJson("/api/v1/ai/jobs/{$job['id']}/approve")
        ->assertOk()
        ->json('data');

    $this->withHeaders($ctx['headers'])
        ->postJson("/api/v1/ai/jobs/{$job['id']}/reject")
        ->assertStatus(422);

    $jobsList = collect($this->withHeaders($ctx['headers'])->getJson('/api/v1/ai/jobs')->json('data'));
    $reloaded = $jobsList->firstWhere('id', $job['id']);
    expect($reloaded['status'])->toBe('approved')
        ->and($reloaded['journal_entry_id'])->toBe($approved['journal_entry_id']);
});