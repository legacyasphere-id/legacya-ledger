<?php

namespace App\Services\Ledger;

use App\Models\Account;
use App\Models\AiExtractionJob;
use App\Models\Contact;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\Hash;

class DemoWorkspaceSeederService
{
    public function __construct(
        private readonly TenantOnboardingService $onboarding,
        private readonly JournalPostingService $journals,
        private readonly DocumentPostingService $documents,
        private readonly StreamIngestionService $streams,
    ) {
    }

    /**
     * @return array{user: User, primary_tenant: Tenant}
     */
    public function ensureDemoWorkspaces(): array
    {
        $user = User::query()->firstOrCreate(
            ['email' => 'founder@legacyasphere.id'],
            [
                'name' => 'Yoga Pratama (Founder)',
                'password' => Hash::make('legacya-demo-2026'),
            ],
        );

        $existingPrimary = Tenant::query()->where('slug', 'nusantara-roastery')->first();
        if ($existingPrimary) {
            $this->onboarding->syncStarterStreamRules($existingPrimary);
            $secondary = Tenant::query()->where('slug', 'klinik-sehat-mandiri')->first();
            if ($secondary) {
                $this->onboarding->syncStarterStreamRules($secondary);
            }

            return ['user' => $user, 'primary_tenant' => $existingPrimary];
        }

        $primary = $this->onboarding->provision($user, [
            'name' => 'PT Nusantara Kopi & Roastery',
            'slug' => 'nusantara-roastery',
            'npwp' => '02.845.119.4-432.000',
            'base_currency' => 'IDR',
            'fiscal_year_start_month' => 1,
        ]);

        // Second isolated workspace for multi-tenant switcher testing
        $this->onboarding->provision($user, [
            'name' => 'Klinik Pratama Sehat Mandiri',
            'slug' => 'klinik-sehat-mandiri',
            'npwp' => '03.112.908.1-407.000',
            'base_currency' => 'IDR',
            'fiscal_year_start_month' => 1,
        ]);

        $tenantId = $primary->id;
        $accounts = Account::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->get()
            ->keyBy('code');

        $today = now()->toDateString();
        $monthStart = now()->startOfMonth()->toDateString();

        // 1. Opening Capital & Inventory
        $this->journals->post($tenantId, [
            'entry_date' => $monthStart,
            'memo' => 'Setoran modal awal & persediaan biji kopi roastery',
            'lines' => [
                ['account_id' => $accounts['1102']->id, 'debit' => 85000000, 'credit' => 0, 'description' => 'Rekening Operasional BCA'],
                ['account_id' => $accounts['1104']->id, 'debit' => 25000000, 'credit' => 0, 'description' => 'Stok Green Bean Arabica'],
                ['account_id' => $accounts['3101']->id, 'debit' => 0, 'credit' => 110000000, 'description' => 'Modal Disetor'],
            ],
        ], (string) $user->id);

        // 2. Contacts + Posted Sales Invoice & Purchase Bill
        $customer = Contact::withoutGlobalScopes()->create([
            'tenant_id' => $tenantId,
            'kind' => 'customer',
            'name' => 'Hotel Santika Premiere Bekasi',
            'email' => 'ap@santikabekasi.co.id',
            'phone_e164' => '+6281288001122',
        ]);

        $vendor = Contact::withoutGlobalScopes()->create([
            'tenant_id' => $tenantId,
            'kind' => 'vendor',
            'name' => 'Koperasi Kopi Gayo Aceh',
            'email' => 'sales@gayocoffee.co.id',
            'phone_e164' => '+6281377009988',
        ]);

        $invoice = $this->documents->createDraft($tenantId, [
            'kind' => 'sales_invoice',
            'doc_no' => 'INV-'.now()->format('Ym').'-0001',
            'contact_id' => $customer->id,
            'issue_date' => $today,
            'due_date' => now()->addDays(14)->toDateString(),
            'tax_amount' => 1320000,
            'lines' => [
                ['description' => 'House Blend Espresso 60kg @ Rp 200.000', 'qty' => 60, 'unit_price' => 200000],
            ],
        ]);
        $invoice = $this->documents->postDocument($invoice, (string) $user->id);
        $this->documents->recordPayment($invoice, [
            'payment_date' => $today,
            'amount' => 7000000,
            'cash_account_id' => $accounts['1102']->id,
            'reference' => 'VA-BCA-9921',
        ], (string) $user->id);

        $bill = $this->documents->createDraft($tenantId, [
            'kind' => 'purchase_bill',
            'doc_no' => 'BILL-'.now()->format('Ym').'-0001',
            'contact_id' => $vendor->id,
            'issue_date' => $today,
            'due_date' => now()->addDays(21)->toDateString(),
            'account_id' => $accounts['1104']->id,
            'tax_amount' => 660000,
            'lines' => [
                ['description' => 'Specialty Toraja Grade 1 50kg @ Rp 120.000', 'qty' => 50, 'unit_price' => 120000],
            ],
        ]);
        $this->documents->postDocument($bill, (string) $user->id);

        // 3. Stream Sources + Live POS Event
        $posSource = $this->streams->createOrRotateSource($tenantId, 'legacya-pos', 'Legacya POS Bekasi Flagship');
        $this->streams->createOrRotateSource($tenantId, 'mini-erp', 'InventoryOS Gudang Utama');
        $this->streams->createOrRotateSource($tenantId, 'n8n', 'n8n Automation Relay');

        $this->streams->ingest($tenantId, $posSource['source'], [
            'event_id' => '01JEXPOSDEMO00000000000001',
            'event_type' => 'pos.sale.completed',
            'schema_version' => '1.0',
            'tenant_id' => $tenantId,
            'source_app' => 'legacya-pos',
            'occurred_at' => now()->toIso8601String(),
            'idempotency_key' => 'pos:shift:demo-001',
            'payload' => [
                'external_ref' => 'SHIFT-PAGI-001',
                'currency' => 'IDR',
                'subtotal' => 2400000,
                'tax_ppn' => 264000,
                'total' => 2664000,
                'payment_method' => 'qris',
                'lines' => [
                    ['sku' => 'ESPRESSO-ICE', 'name' => 'Es Kopi Susu Nusantara', 'qty' => 96, 'unit_price' => 25000, 'cogs_amount' => 840000],
                ],
            ],
        ]);

        // 4. Sample Gemini AI Review Queue cards (< 0.85 awaiting human approval)
        AiExtractionJob::withoutGlobalScopes()->create([
            'tenant_id' => $tenantId,
            'job_type' => 'receipt_ocr',
            'model' => 'gemini-3.5-flash-lite',
            'input_ref' => 'struk-pln-roastery-desember.jpg',
            'raw_input_json' => ['receipt_text' => 'PLN Token Listrik Roastery Bekasi Rp 1.450.000'],
            'extracted_json' => [
                'vendor_name' => 'PT PLN (Persero)',
                'date' => $today,
                'lines' => [
                    ['description' => 'Token Listrik Mesin Roasting 5500VA', 'qty' => 1, 'unit_price' => 1450000, 'amount' => 1450000],
                ],
                'ppn_amount' => 0,
                'total' => 1450000,
                'suggested_coa_code' => '6102',
            ],
            'confidence' => 0.820,
            'status' => 'completed',
        ]);

        AiExtractionJob::withoutGlobalScopes()->create([
            'tenant_id' => $tenantId,
            'job_type' => 'bank_categorize',
            'model' => 'gemini-3.5-flash-lite',
            'input_ref' => 'TRSF E-BANKING DB META ADS SINGAPORE',
            'raw_input_json' => ['date' => $today, 'description' => 'TRSF E-BANKING DB META ADS SINGAPORE', 'amount' => 950000, 'direction' => 'debit'],
            'extracted_json' => [
                'date' => $today,
                'description' => 'TRSF E-BANKING DB META ADS SINGAPORE',
                'amount' => 950000,
                'direction' => 'debit',
                'suggested_coa_code' => '6104',
                'memo' => 'Kampanye Iklan Instagram Roastery',
            ],
            'confidence' => 0.790,
            'status' => 'completed',
        ]);

        return ['user' => $user, 'primary_tenant' => $primary];
    }
}
