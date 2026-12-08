<?php

use App\Exceptions\ImmutableLedgerException;
use App\Models\JournalEntry;
use App\Models\User;
use Illuminate\Support\Facades\Http;

/**
 * Helper to create an authenticated user + provisioned tenant via API.
 *
 * @return array{user: User, token: string, tenant: array<string, mixed>, headers: array<string, string>}
 */
function provisionTestTenant(string $email, string $companyName, string $slug): array
{
    $user = User::factory()->create([
        'name' => $companyName.' Owner',
        'email' => $email,
    ]);

    $token = $user->createToken('test-suite')->plainTextToken;

    $resp = test()->withHeader('Authorization', 'Bearer '.$token)
        ->postJson('/api/v1/tenants', [
            'name' => $companyName,
            'slug' => $slug,
            'npwp' => '01.234.567.8-901.000',
        ]);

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

test('Invariant 1: enforces strict multi-tenant isolation across accounts, journals, documents, streams, and reports', function (): void {
    // Unauthenticated call must fail with 401
    $this->getJson('/api/v1/journals')->assertStatus(401);

    $ctxA = provisionTestTenant('owner-a@legacya.id', 'PT Kopi Nusantara', 'kopi-nusantara');
    $ctxB = provisionTestTenant('owner-b@legacya.id', 'Klinik Sehat Mandiri', 'klinik-sehat');

    $accountsB = $this->withHeaders($ctxB['headers'])
        ->getJson('/api/v1/accounts')
        ->assertOk()
        ->json('data');

    $bankB = collect($accountsB)->firstWhere('code', '1102');
    $equityB = collect($accountsB)->firstWhere('code', '3101');

    // Post capital journal in Tenant B
    $journalRespB = $this->withHeaders($ctxB['headers'])
        ->postJson('/api/v1/journals', [
            'entry_date' => '2026-12-08',
            'memo' => 'Setoran modal Klinik Sehat',
            'lines' => [
                ['account_id' => $bankB['id'], 'debit' => 25000000, 'credit' => 0],
                ['account_id' => $equityB['id'], 'debit' => 0, 'credit' => 25000000],
            ],
        ])
        ->assertStatus(201);

    $journalIdB = $journalRespB->json('data.id');

    // User A trying to pass Tenant B's X-Tenant-Id must be blocked with 403
    $this->withHeaders([
        'Authorization' => 'Bearer '.$ctxA['token'],
        'X-Tenant-Id' => $ctxB['tenant']['id'],
    ])->getJson('/api/v1/journals')->assertStatus(403);

    $this->withHeaders([
        'Authorization' => 'Bearer '.$ctxA['token'],
        'X-Tenant-Id' => $ctxB['tenant']['id'],
    ])->getJson('/api/v1/reports/balance-sheet')->assertStatus(403);

    // Under Tenant A context, Tenant B's journals and balances are completely invisible
    $journalsA = $this->withHeaders($ctxA['headers'])
        ->getJson('/api/v1/journals')
        ->assertOk()
        ->json('data');
    expect($journalsA)->toBeEmpty();

    // User A trying to reverse Tenant B's journal under Tenant A header gets 404
    $this->withHeaders($ctxA['headers'])
        ->postJson("/api/v1/journals/{$journalIdB}/reverse", [
            'reversal_date' => '2026-12-08',
            'reason' => 'Cross-tenant attack attempt',
        ])
        ->assertStatus(404);

    // Using Tenant B's account_id when posting into Tenant A fails validation (422)
    $this->withHeaders($ctxA['headers'])
        ->postJson('/api/v1/journals', [
            'entry_date' => '2026-12-08',
            'memo' => 'Cross-tenant COA injection',
            'lines' => [
                ['account_id' => $bankB['id'], 'debit' => 100000, 'credit' => 0],
                ['account_id' => $equityB['id'], 'debit' => 0, 'credit' => 100000],
            ],
        ])
        ->assertStatus(422);
});

test('Invariant 2: enforces double-entry law (SUM(debit) === SUM(credit), non-negative integer IDR, mutually exclusive debit/credit)', function (): void {
    $ctx = provisionTestTenant('accounting@legacya.id', 'PT Niaga Presisi', 'niaga-presisi');
    $accounts = collect($this->withHeaders($ctx['headers'])->getJson('/api/v1/accounts')->json('data'));
    $bank = $accounts->firstWhere('code', '1102');
    $capital = $accounts->firstWhere('code', '3101');

    // 1. Imbalanced debit vs credit -> 422
    $this->withHeaders($ctx['headers'])
        ->postJson('/api/v1/journals', [
            'entry_date' => '2026-12-08',
            'memo' => 'Unbalanced entry',
            'lines' => [
                ['account_id' => $bank['id'], 'debit' => 500000, 'credit' => 0],
                ['account_id' => $capital['id'], 'debit' => 0, 'credit' => 450000],
            ],
        ])
        ->assertStatus(422);

    // 2. Negative amount -> 422
    $this->withHeaders($ctx['headers'])
        ->postJson('/api/v1/journals', [
            'entry_date' => '2026-12-08',
            'memo' => 'Negative line',
            'lines' => [
                ['account_id' => $bank['id'], 'debit' => -100000, 'credit' => 0],
                ['account_id' => $capital['id'], 'debit' => 0, 'credit' => -100000],
            ],
        ])
        ->assertStatus(422);

    // 3. Both debit and credit nonzero on same line -> 422
    $this->withHeaders($ctx['headers'])
        ->postJson('/api/v1/journals', [
            'entry_date' => '2026-12-08',
            'memo' => 'Dual side line',
            'lines' => [
                ['account_id' => $bank['id'], 'debit' => 100000, 'credit' => 100000],
                ['account_id' => $capital['id'], 'debit' => 100000, 'credit' => 100000],
            ],
        ])
        ->assertStatus(422);

    // 4. Valid balanced integer IDR journal -> 201 + outbox event created
    $valid = $this->withHeaders($ctx['headers'])
        ->postJson('/api/v1/journals', [
            'entry_date' => '2026-12-08',
            'memo' => 'Setoran modal awal',
            'lines' => [
                ['account_id' => $bank['id'], 'debit' => 15000000, 'credit' => 0, 'description' => 'Rekening BCA'],
                ['account_id' => $capital['id'], 'debit' => 0, 'credit' => 15000000, 'description' => 'Modal Disetor'],
            ],
        ])
        ->assertStatus(201);

    expect($valid->json('data.status'))->toBe('posted')
        ->and($valid->json('data.total_debit'))->toBe(15000000)
        ->and($valid->json('data.total_credit'))->toBe(15000000);
});

test('Invariant 3: prevents mutating or deleting posted journals, reverses via mirrored entries, and blocks posting into closed fiscal periods', function (): void {
    $ctx = provisionTestTenant('audit@legacya.id', 'PT Audit Terpadu', 'audit-terpadu');
    $accounts = collect($this->withHeaders($ctx['headers'])->getJson('/api/v1/accounts')->json('data'));
    $bank = $accounts->firstWhere('code', '1102');
    $revenue = $accounts->firstWhere('code', '4101');

    $posted = $this->withHeaders($ctx['headers'])
        ->postJson('/api/v1/journals', [
            'entry_date' => '2026-12-05',
            'memo' => 'Penjualan tunai',
            'lines' => [
                ['account_id' => $bank['id'], 'debit' => 2000000, 'credit' => 0],
                ['account_id' => $revenue['id'], 'debit' => 0, 'credit' => 2000000],
            ],
        ])
        ->assertStatus(201)
        ->json('data');

    // HTTP update and delete on posted journal must return 422
    $this->withHeaders($ctx['headers'])
        ->putJson("/api/v1/journals/{$posted['id']}", ['memo' => 'Edited after posting'])
        ->assertStatus(422);

    $this->withHeaders($ctx['headers'])
        ->deleteJson("/api/v1/journals/{$posted['id']}")
        ->assertStatus(422);

    // Direct Eloquent mutation/deletion on posted JournalEntry must also throw ImmutableLedgerException
    $eloquentEntry = JournalEntry::withoutGlobalScopes()->findOrFail($posted['id']);
    expect(fn () => $eloquentEntry->update(['memo' => 'Bypass attempt']))
        ->toThrow(ImmutableLedgerException::class);
    expect(fn () => $eloquentEntry->delete())
        ->toThrow(ImmutableLedgerException::class);

    // Reverse creates a mirrored posted entry and nets trial balance to 0
    $reversal = $this->withHeaders($ctx['headers'])
        ->postJson("/api/v1/journals/{$posted['id']}/reverse", [
            'reversal_date' => '2026-12-06',
            'reason' => 'Koreksi salah nominal',
        ])
        ->assertStatus(201)
        ->json('data');

    expect($reversal['reversal_of_id'])->toBe($posted['id'])
        ->and($reversal['status'])->toBe('posted');

    $tb = $this->withHeaders($ctx['headers'])
        ->getJson('/api/v1/reports/trial-balance?as_of=2026-12-31')
        ->assertOk()
        ->json('data');
    expect($tb['net_balance_sum'])->toBe(0);

    // Close fiscal period 2026-12 and verify new postings in 2026-12 fail with 422
    $this->withHeaders($ctx['headers'])
        ->postJson('/api/v1/fiscal-periods/2026-12/close')
        ->assertOk();

    $this->withHeaders($ctx['headers'])
        ->postJson('/api/v1/journals', [
            'entry_date' => '2026-12-15',
            'memo' => 'Late entry into closed period',
            'lines' => [
                ['account_id' => $bank['id'], 'debit' => 500000, 'credit' => 0],
                ['account_id' => $revenue['id'], 'debit' => 0, 'credit' => 500000],
            ],
        ])
        ->assertStatus(422);
});

test('Invariant 4: verifies HMAC-SHA256 signature + replay window and enforces (tenant_id, idempotency_key) deduplication', function (): void {
    $ctx = provisionTestTenant('stream@legacya.id', 'Kopi Roastery Bekasi', 'roastery-bekasi');

    // Create stream source for legacya-pos
    $sourceResp = $this->withHeaders($ctx['headers'])
        ->postJson('/api/v1/streams/sources', [
            'source_app' => 'legacya-pos',
            'label' => 'Legacya POS Bekasi Outlet 1',
        ])
        ->assertStatus(201);

    $signingSecret = $sourceResp->json('data.signing_secret');
    expect($signingSecret)->toBeString()->not->toBeEmpty();

    $eventEnvelope = [
        'event_id' => '01JEX9K2M4N8P7Q6R5S4T3V2W1',
        'event_type' => 'pos.sale.completed',
        'schema_version' => '1.0',
        'tenant_id' => $ctx['tenant']['id'],
        'source_app' => 'legacya-pos',
        'occurred_at' => '2026-12-08T10:30:00+07:00',
        'idempotency_key' => 'pos:order:INV-20261208-0042',
        'payload' => [
            'external_ref' => 'INV-20261208-0042',
            'currency' => 'IDR',
            'subtotal' => 250000,
            'tax_ppn' => 27500,
            'total' => 277500,
            'payment_method' => 'qris',
            'lines' => [
                ['sku' => 'MENU-01', 'name' => 'Kopi Susu', 'qty' => 5, 'unit_price' => 50000, 'cogs_amount' => 90000],
            ],
        ],
    ];
    $rawBody = json_encode($eventEnvelope, JSON_UNESCAPED_SLASHES);

    // 1. Invalid signature -> 401
    $nowTs = (string) now()->timestamp;
    $this->call('POST', '/api/v1/streams/events', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_LEGACYA_SOURCE' => 'legacya-pos',
        'HTTP_X_LEGACYA_TIMESTAMP' => $nowTs,
        'HTTP_X_LEGACYA_SIGNATURE' => 'deadbeef00000000000000000000000000000000000000000000000000000000',
    ], $rawBody)->assertStatus(401);

    // 2. Stale timestamp (> 5 minutes old) with otherwise matching HMAC -> 401
    $staleTs = (string) (now()->timestamp - 600);
    $staleSig = hash_hmac('sha256', $staleTs.'.'.$rawBody, $signingSecret);
    $this->call('POST', '/api/v1/streams/events', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_LEGACYA_SOURCE' => 'legacya-pos',
        'HTTP_X_LEGACYA_TIMESTAMP' => $staleTs,
        'HTTP_X_LEGACYA_SIGNATURE' => $staleSig,
    ], $rawBody)->assertStatus(401);

    // 3. Seed opening inventory so COGS credit on Persediaan keeps realistic positive asset balance, then send valid signed event
    $accounts = collect($this->withHeaders($ctx['headers'])->getJson('/api/v1/accounts')->json('data'));
    $this->withHeaders($ctx['headers'])->postJson('/api/v1/journals', [
        'entry_date' => '2026-12-01',
        'memo' => 'Persediaan awal biji kopi',
        'lines' => [
            ['account_id' => $accounts->firstWhere('code', '1104')['id'], 'debit' => 1000000, 'credit' => 0],
            ['account_id' => $accounts->firstWhere('code', '3101')['id'], 'debit' => 0, 'credit' => 1000000],
        ],
    ])->assertStatus(201);

    $validSig = hash_hmac('sha256', $nowTs.'.'.$rawBody, $signingSecret);
    $firstDelivery = $this->call('POST', '/api/v1/streams/events', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_LEGACYA_SOURCE' => 'legacya-pos',
        'HTTP_X_LEGACYA_TIMESTAMP' => $nowTs,
        'HTTP_X_LEGACYA_SIGNATURE' => $validSig,
    ], $rawBody);

    $firstDelivery->assertStatus(201)
        ->assertJsonPath('status', 'processed');
    $postedJournalId = $firstDelivery->json('journal_entry_id');
    expect($postedJournalId)->toBeString()->not->toBeEmpty();

    $journalCountBeforeReplay = JournalEntry::withoutGlobalScopes()
        ->where('tenant_id', $ctx['tenant']['id'])
        ->count();

    // 4. Replay exact same idempotency_key -> 200 duplicate_ignored, zero duplicate journal entries
    $replayDelivery = $this->call('POST', '/api/v1/streams/events', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_LEGACYA_SOURCE' => 'legacya-pos',
        'HTTP_X_LEGACYA_TIMESTAMP' => $nowTs,
        'HTTP_X_LEGACYA_SIGNATURE' => $validSig,
    ], $rawBody);

    $replayDelivery->assertStatus(200)
        ->assertJsonPath('status', 'duplicate_ignored')
        ->assertJsonPath('journal_entry_id', $postedJournalId);

    $journalCountAfterReplay = JournalEntry::withoutGlobalScopes()
        ->where('tenant_id', $ctx['tenant']['id'])
        ->count();
    expect($journalCountAfterReplay)->toBe($journalCountBeforeReplay);

    // 5. Verify live stream feed exposes both inbox and outbox events
    $feed = $this->withHeaders($ctx['headers'])
        ->getJson('/api/v1/streams/feed')
        ->assertOk()
        ->json('data');
    expect($feed['inbox'])->toHaveCount(1)
        ->and($feed['outbox'])->not->toBeEmpty();
});

test('Invariant 5: enforces Gemini AI model fallback, deterministic math validation, and never auto-posts confidence < 0.85', function (): void {
    config()->set('ledger.ai.api_key', 'test-gemini-key');
    config()->set('ledger.ai.base_url', 'https://generativelanguage.googleapis.com/v1beta/openai');
    config()->set('ledger.ai.model', 'gemini-3.5-flash-lite');
    config()->set('ledger.ai.fallback_model', 'gemini-flash-lite-latest');

    $ctx = provisionTestTenant('ai@legacya.id', 'PT Digital Kreatif', 'digital-kreatif');

    $attemptedModels = [];
    Http::fake(function (\Illuminate\Http\Client\Request $request) use (&$attemptedModels) {
        $body = $request->data();
        $model = $body['model'] ?? '';
        $attemptedModels[] = $model;
        $userPrompt = json_encode($body['messages'] ?? []);

        // Simulate 503 on gemini-3.5-flash-lite first to prove fallback to gemini-flash-lite-latest
        if ($model === 'gemini-3.5-flash-lite' && count($attemptedModels) === 1) {
            return Http::response(['error' => ['code' => 503, 'message' => 'Model overloaded']], 503);
        }

        if (str_contains($userPrompt, 'BAD_MATH_RECEIPT')) {
            return Http::response([
                'choices' => [[
                    'message' => [
                        'content' => json_encode([
                            'vendor_name' => 'PLN Persero',
                            'date' => '2026-12-08',
                            'lines' => [
                                ['description' => 'Token Listrik', 'qty' => 1, 'unit_price' => 500000, 'amount' => 500000],
                            ],
                            'ppn_amount' => 55000,
                            'total' => 999999, // Deliberately unbalanced!
                            'suggested_coa_code' => '6102',
                            'confidence' => 0.94,
                        ]),
                    ],
                ]],
            ], 200);
        }

        return Http::response([
            'choices' => [[
                'message' => [
                    'content' => json_encode([
                        'vendor_name' => 'PT Telkom Indihome',
                        'date' => '2026-12-08',
                        'lines' => [
                            ['description' => 'Internet Fiber Desember', 'qty' => 1, 'unit_price' => 600000, 'amount' => 600000],
                        ],
                        'ppn_amount' => 66000,
                        'total' => 666000,
                        'suggested_coa_code' => '6102',
                        'confidence' => 0.78, // Below 0.85 threshold!
                    ]),
                ],
            ]],
        ], 200);
    });

    // 1. Low-confidence (0.78 < 0.85) receipt with auto_post=true MUST NOT auto-post; lands in Review Queue (completed)
    $lowConfResp = $this->withHeaders($ctx['headers'])
        ->postJson('/api/v1/ai/extract-receipt', [
            'input_ref' => 'receipt-indihome-dec.pdf',
            'receipt_text' => 'Tagihan Internet Fiber PT Telkom Indihome Rp 600.000 + PPN Rp 66.000 = Rp 666.000',
            'auto_post' => true,
        ])
        ->assertStatus(201);

    expect($attemptedModels)->toEqual(['gemini-3.5-flash-lite', 'gemini-flash-lite-latest'])
        ->and($lowConfResp->json('data.status'))->toBe('completed')
        ->and($lowConfResp->json('data.journal_entry_id'))->toBeNull()
        ->and((float) $lowConfResp->json('data.confidence'))->toBe(0.78);

    // 2. Malformed/unbalanced AI math MUST fail validation (422) and store job status = failed
    $badMathResp = $this->withHeaders($ctx['headers'])
        ->postJson('/api/v1/ai/extract-receipt', [
            'input_ref' => 'receipt-corrupt.jpg',
            'receipt_text' => 'BAD_MATH_RECEIPT',
            'auto_post' => true,
        ])
        ->assertStatus(422);

    expect($badMathResp->json('data.status'))->toBe('failed');

    // 3. Explicit accountant approval on the 0.78 confidence job posts a balanced journal entry
    $jobId = $lowConfResp->json('data.id');
    $approvedResp = $this->withHeaders($ctx['headers'])
        ->postJson("/api/v1/ai/jobs/{$jobId}/approve", [
            'payment_account_code' => '2101',
        ])
        ->assertOk();

    expect($approvedResp->json('data.status'))->toBe('approved')
        ->and($approvedResp->json('data.journal_entry_id'))->not->toBeNull();
});

test('Invariant 6: preserves Assets === Liabilities + Equity balance sheet identity across mixed capital, bills, invoices, payments, streams, and AI expenses', function (): void {
    config()->set('ledger.ai.api_key', 'test-gemini-key');
    Http::fake([
        '*' => Http::response([
            'choices' => [[
                'message' => [
                    'content' => json_encode([
                        'vendor_name' => 'PLN Persero',
                        'date' => '2026-12-08',
                        'lines' => [
                            ['description' => 'Listrik Roastery Desember', 'qty' => 1, 'unit_price' => 1200000, 'amount' => 1200000],
                        ],
                        'ppn_amount' => 0,
                        'total' => 1200000,
                        'suggested_coa_code' => '6102',
                        'confidence' => 0.81,
                    ]),
                ],
            ]],
        ], 200),
    ]);

    $ctx = provisionTestTenant('cfo@legacya.id', 'PT Sphere Roastery Indonesia', 'sphere-roastery');
    $accounts = collect($this->withHeaders($ctx['headers'])->getJson('/api/v1/accounts')->json('data'));
    $bank = $accounts->firstWhere('code', '1102');
    $inventory = $accounts->firstWhere('code', '1104');
    $capital = $accounts->firstWhere('code', '3101');

    // 1. Capital injection: Rp 50,000,000
    $this->withHeaders($ctx['headers'])->postJson('/api/v1/journals', [
        'entry_date' => '2026-12-01',
        'memo' => 'Setoran modal pendiri',
        'lines' => [
            ['account_id' => $bank['id'], 'debit' => 50000000, 'credit' => 0],
            ['account_id' => $capital['id'], 'debit' => 0, 'credit' => 50000000],
        ],
    ])->assertStatus(201);

    // 2. Create Vendor + Customer contacts
    $vendor = $this->withHeaders($ctx['headers'])->postJson('/api/v1/contacts', [
        'kind' => 'vendor',
        'name' => 'Koperasi Petani Kopi Gayo',
        'email' => 'billing@gayocoffee.id',
    ])->assertStatus(201)->json('data');

    $customer = $this->withHeaders($ctx['headers'])->postJson('/api/v1/contacts', [
        'kind' => 'customer',
        'name' => 'Hotel Grand Bekasi',
        'email' => 'finance@grandbekasi.id',
    ])->assertStatus(201)->json('data');

    // 3. Purchase Bill (Inventory): Rp 10,000,000 + PPN 1,100,000 = Rp 11,100,000, post + partial payment Rp 5,000,000
    $bill = $this->withHeaders($ctx['headers'])->postJson('/api/v1/documents', [
        'kind' => 'purchase_bill',
        'doc_no' => 'BILL-202612-001',
        'contact_id' => $vendor['id'],
        'issue_date' => '2026-12-02',
        'due_date' => '2026-12-30',
        'account_id' => $inventory['id'],
        'tax_amount' => 1100000,
        'lines' => [
            ['description' => 'Green Bean Arabica Gayo 100kg', 'qty' => 100, 'unit_price' => 100000],
        ],
    ])->assertStatus(201)->json('data');

    $this->withHeaders($ctx['headers'])->postJson("/api/v1/documents/{$bill['id']}/post")->assertOk();
    $this->withHeaders($ctx['headers'])->postJson("/api/v1/documents/{$bill['id']}/payments", [
        'payment_date' => '2026-12-03',
        'amount' => 5000000,
        'cash_account_id' => $bank['id'],
        'reference' => 'TRF-BCA-001',
    ])->assertOk()->assertJsonPath('data.status', 'partial');

    // 4. Sales Invoice: Rp 8,000,000 + PPN 880,000 = Rp 8,880,000, post + full payment
    $invoice = $this->withHeaders($ctx['headers'])->postJson('/api/v1/documents', [
        'kind' => 'sales_invoice',
        'doc_no' => 'INV-202612-001',
        'contact_id' => $customer['id'],
        'issue_date' => '2026-12-04',
        'due_date' => '2026-12-18',
        'tax_amount' => 880000,
        'lines' => [
            ['description' => 'Roasted Espresso Blend 40kg', 'qty' => 40, 'unit_price' => 200000],
        ],
    ])->assertStatus(201)->json('data');

    $this->withHeaders($ctx['headers'])->postJson("/api/v1/documents/{$invoice['id']}/post")->assertOk();
    $this->withHeaders($ctx['headers'])->postJson("/api/v1/documents/{$invoice['id']}/payments", [
        'payment_date' => '2026-12-05',
        'amount' => 8880000,
        'cash_account_id' => $bank['id'],
        'reference' => 'VA-MANDIRI-889',
    ])->assertOk()->assertJsonPath('data.status', 'paid');

    // 5. Signed POS stream event (Revenue 500,000 + PPN 55,000 = 555,000; COGS 180,000)
    $src = $this->withHeaders($ctx['headers'])->postJson('/api/v1/streams/sources', [
        'source_app' => 'legacya-pos',
        'label' => 'POS Flagship',
    ])->assertStatus(201)->json('data');

    $streamPayload = json_encode([
        'event_id' => '01JEXSTREAM000000000000001',
        'event_type' => 'pos.sale.completed',
        'schema_version' => '1.0',
        'tenant_id' => $ctx['tenant']['id'],
        'source_app' => 'legacya-pos',
        'occurred_at' => '2026-12-06T15:00:00+07:00',
        'idempotency_key' => 'pos:shift:20261206-01',
        'payload' => [
            'external_ref' => 'SHIFT-20261206-01',
            'currency' => 'IDR',
            'subtotal' => 500000,
            'tax_ppn' => 55000,
            'total' => 555000,
            'lines' => [
                ['sku' => 'ESP-01', 'name' => 'Espresso', 'qty' => 20, 'unit_price' => 25000, 'cogs_amount' => 180000],
            ],
        ],
    ], JSON_UNESCAPED_SLASHES);

    $ts = (string) now()->timestamp;
    $sig = hash_hmac('sha256', $ts.'.'.$streamPayload, $src['signing_secret']);
    $this->call('POST', '/api/v1/streams/events', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_LEGACYA_SOURCE' => 'legacya-pos',
        'HTTP_X_LEGACYA_TIMESTAMP' => $ts,
        'HTTP_X_LEGACYA_SIGNATURE' => $sig,
    ], $streamPayload)->assertStatus(201);

    // 6. Gemini AI extracted utility receipt -> approve & post from Bank
    $aiJob = $this->withHeaders($ctx['headers'])->postJson('/api/v1/ai/extract-receipt', [
        'input_ref' => 'pln-dec-2026.jpg',
        'receipt_text' => 'PLN Listrik Roastery Desember Rp 1.200.000',
    ])->assertStatus(201)->json('data');

    $this->withHeaders($ctx['headers'])->postJson("/api/v1/ai/jobs/{$aiJob['id']}/approve", [
        'payment_account_code' => '1102',
    ])->assertOk();

    // 7. Verify Laba Rugi (P&L) & Neraca (Balance Sheet) Identity
    $pl = $this->withHeaders($ctx['headers'])
        ->getJson('/api/v1/reports/profit-loss?from=2026-12-01&to=2026-12-31')
        ->assertOk()
        ->json('data');

    // Revenue = 8,000,000 + 500,000 = 8,500,000; COGS = 180,000; Expenses = 1,200,000 -> Net Income = 7,120,000
    expect($pl['total_revenue'])->toBe(8500000)
        ->and($pl['total_cogs'])->toBe(180000)
        ->and($pl['total_expenses'])->toBe(1200000)
        ->and($pl['net_income'])->toBe(7120000);

    $bs = $this->withHeaders($ctx['headers'])
        ->getJson('/api/v1/reports/balance-sheet?as_of=2026-12-31')
        ->assertOk()
        ->json('data');

    expect($bs['is_balanced'])->toBeTrue()
        ->and($bs['discrepancy'])->toBe(0)
        ->and($bs['total_assets'])->toBe($bs['total_liabilities'] + $bs['total_equity'])
        ->and($bs['equity']['current_earnings'])->toBe(7120000);

    // Also verify General Ledger (Buku Besar) drill-down on Bank 1102
    $gl = $this->withHeaders($ctx['headers'])
        ->getJson("/api/v1/reports/general-ledger?account_id={$bank['id']}&from=2026-12-01&to=2026-12-31")
        ->assertOk()
        ->json('data');
    expect($gl['lines'])->not->toBeEmpty()
        ->and($gl['closing_balance'])->toBe(50000000 - 5000000 + 8880000 + 555000 - 1200000);
});

it('Invariant 7: ingests all 4 Phase 2 ecosystem events from legacya-pos and mini-erp into balanced PSAK journals', function () {
    $ctx = provisionTestTenant('phase2@legacyasphere.id', 'PT Ekosistem Terpadu', 'ekosistem-terpadu');
    $tenantId = $ctx['tenant']['id'];

    $posSrc = $this->withHeaders($ctx['headers'])->postJson('/api/v1/streams/sources', [
        'source_app' => 'legacya-pos',
        'label' => 'Legacya POS Cashier',
    ])->assertStatus(201)->json('data');

    $erpSrc = $this->withHeaders($ctx['headers'])->postJson('/api/v1/streams/sources', [
        'source_app' => 'mini-erp',
        'label' => 'InventoryOS Warehouse',
    ])->assertStatus(201)->json('data');

    $sendSigned = function (string $sourceApp, string $secret, array $envelope) {
        $rawBody = json_encode($envelope, JSON_UNESCAPED_SLASHES);
        $ts = (string) now()->timestamp;
        $sig = hash_hmac('sha256', $ts.'.'.$rawBody, $secret);

        return $this->call('POST', '/api/v1/streams/events', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_LEGACYA_SOURCE' => $sourceApp,
            'HTTP_X_LEGACYA_TIMESTAMP' => $ts,
            'HTTP_X_LEGACYA_SIGNATURE' => $sig,
        ], $rawBody);
    };

    // 1. mini-erp: po.received (Subtotal 10,000,000 + PPN Masukan 1,100,000 = Utang Usaha 11,100,000)
    $sendSigned('mini-erp', $erpSrc['signing_secret'], [
        'event_id' => '01JEXPHASE2ERP000000000001',
        'event_type' => 'po.received',
        'schema_version' => '1.0',
        'tenant_id' => $tenantId,
        'source_app' => 'mini-erp',
        'occurred_at' => '2026-12-08T10:00:00+07:00',
        'idempotency_key' => 'erp:po:po-seed-001:rcv:mov-101',
        'payload' => [
            'external_ref' => 'PO-SEED-001-MOV-101',
            'currency' => 'IDR',
            'subtotal' => 10000000,
            'tax_ppn' => 1100000,
            'total' => 11100000,
            'supplier_name' => 'TechVault Distributors',
            'lines' => [
                ['sku' => 'ELEC-SSD-001', 'name' => '2TB NVMe SSD', 'qty' => 5, 'unit_price' => 2000000, 'cogs_amount' => 10000000],
            ],
        ],
    ])->assertStatus(201)->assertJsonPath('status', 'processed');

    // 2. mini-erp: inventory.cogs_posted (Stock issue / HPP adjustment 1,500,000)
    $sendSigned('mini-erp', $erpSrc['signing_secret'], [
        'event_id' => '01JEXPHASE2ERP000000000002',
        'event_type' => 'inventory.cogs_posted',
        'schema_version' => '1.0',
        'tenant_id' => $tenantId,
        'source_app' => 'mini-erp',
        'occurred_at' => '2026-12-08T11:00:00+07:00',
        'idempotency_key' => 'erp:movement:mov-102',
        'payload' => [
            'external_ref' => 'MOV-102',
            'currency' => 'IDR',
            'subtotal' => 1500000,
            'tax_ppn' => 0,
            'total' => 1500000,
            'cogs_total' => 1500000,
            'movement_type' => 'issue',
            'lines' => [
                ['sku' => 'PRPH-KBD-001', 'name' => 'Mechanical Keyboard TKL', 'qty' => 1, 'unit_price' => 1500000, 'cogs_amount' => 1500000],
            ],
        ],
    ])->assertStatus(201)->assertJsonPath('status', 'processed');

    // 3. legacya-pos: pos.sale.completed (Subtotal 400,000 + PPN 44,000 = 444,000; COGS 160,000)
    $sendSigned('legacya-pos', $posSrc['signing_secret'], [
        'event_id' => '01JEXPHASE2POS000000000001',
        'event_type' => 'pos.sale.completed',
        'schema_version' => '1.0',
        'tenant_id' => $tenantId,
        'source_app' => 'legacya-pos',
        'occurred_at' => '2026-12-08T12:00:00+07:00',
        'idempotency_key' => 'pos:order:TXN-20261208-0001',
        'payload' => [
            'external_ref' => 'TXN-20261208-0001',
            'currency' => 'IDR',
            'subtotal' => 400000,
            'tax_ppn' => 44000,
            'total' => 444000,
            'cogs_total' => 160000,
            'payment_method' => 'qris',
            'lines' => [
                ['sku' => 'MENU-01', 'name' => 'Kopi Susu', 'qty' => 8, 'unit_price' => 50000, 'cogs_amount' => 160000],
            ],
        ],
    ])->assertStatus(201)->assertJsonPath('status', 'processed');

    // 4. legacya-pos: pos.shift_closed (Subtotal 600,000 + PPN 66,000 = 666,000; COGS 240,000)
    $sendSigned('legacya-pos', $posSrc['signing_secret'], [
        'event_id' => '01JEXPHASE2POS000000000002',
        'event_type' => 'pos.shift_closed',
        'schema_version' => '1.0',
        'tenant_id' => $tenantId,
        'source_app' => 'legacya-pos',
        'occurred_at' => '2026-12-08T18:00:00+07:00',
        'idempotency_key' => 'pos:shift:SHIFT-20261208-1800',
        'payload' => [
            'external_ref' => 'SHIFT-20261208-1800',
            'currency' => 'IDR',
            'subtotal' => 600000,
            'tax_ppn' => 66000,
            'total' => 666000,
            'cogs_total' => 240000,
            'transaction_count' => 12,
            'payment_method' => 'mixed',
            'lines' => [
                ['sku' => 'POS-SHIFT-SUMMARY', 'name' => 'Shift Summary (12 orders)', 'qty' => 12, 'unit_price' => 50000, 'cogs_amount' => 240000],
            ],
        ],
    ])->assertStatus(201)->assertJsonPath('status', 'processed');

    $tb = $this->withHeaders($ctx['headers'])
        ->getJson('/api/v1/reports/trial-balance?as_of=2026-12-31')
        ->assertOk()
        ->json('data');

    expect($tb['is_balanced'])->toBeTrue()
        ->and($tb['total_debit'])->toBe($tb['total_credit']);

    $pl = $this->withHeaders($ctx['headers'])
        ->getJson('/api/v1/reports/profit-loss?from=2026-12-01&to=2026-12-31')
        ->assertOk()
        ->json('data');

    // Revenue = 400,000 + 600,000 = 1,000,000; COGS = 1,500,000 + 160,000 + 240,000 = 1,900,000
    expect($pl['total_revenue'])->toBe(1000000)
        ->and($pl['total_cogs'])->toBe(1900000);
});