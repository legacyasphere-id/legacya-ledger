<?php

namespace App\Services\Ledger;

use App\Exceptions\DomainValidationException;
use App\Models\Account;
use App\Models\Contact;
use App\Models\Document;
use App\Models\DocumentLine;
use App\Models\DocumentPayment;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class DocumentPostingService
{
    public function __construct(
        private readonly JournalPostingService $journals,
    ) {
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function createDraft(string $tenantId, array $payload): Document
    {
        $kind = (string) ($payload['kind'] ?? '');
        if (! in_array($kind, ['sales_invoice', 'purchase_bill'], true)) {
            throw new DomainValidationException('Jenis dokumen harus sales_invoice atau purchase_bill.');
        }

        $contact = Contact::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->find($payload['contact_id'] ?? '');
        if (! $contact) {
            throw new DomainValidationException('Kontak pelanggan/pemasok tidak ditemukan di workspace ini.');
        }

        $lines = $payload['lines'] ?? [];
        if (! is_array($lines) || count($lines) === 0) {
            throw new DomainValidationException('Dokumen wajib memiliki minimal 1 baris item.');
        }

        $accountId = ! empty($payload['account_id']) ? trim((string) $payload['account_id']) : null;
        $referencedAccountIds = $accountId !== null ? [$accountId] : [];

        $issueDate = $this->parseDateOrFail((string) ($payload['issue_date'] ?? now()->toDateString()), 'tanggal dokumen');
        $dueDate = $this->parseDateOrFail((string) ($payload['due_date'] ?? $issueDate), 'tanggal jatuh tempo');

        $subtotal = 0;
        $normalizedLines = [];
        foreach ($lines as $idx => $line) {
            if (! is_array($line)) {
                throw new DomainValidationException("Format baris dokumen ke-{$idx} tidak valid.");
            }
            $qty = max(1, (int) ($line['qty'] ?? 1));
            $unitPrice = (int) ($line['unit_price'] ?? 0);
            if ($unitPrice < 0) {
                throw new DomainValidationException('Harga satuan item tidak boleh negatif.');
            }
            $lineTotal = $qty * $unitPrice;
            $subtotal += $lineTotal;

            $lineAccountId = ! empty($line['account_id']) ? trim((string) $line['account_id']) : $accountId;
            if ($lineAccountId !== null) {
                $referencedAccountIds[] = $lineAccountId;
            }

            $normalizedLines[] = [
                'account_id' => $lineAccountId,
                'description' => Str::limit(trim((string) ($line['description'] ?? 'Item')), 195, ''),
                'qty' => $qty,
                'unit_price' => $unitPrice,
                'line_total' => $lineTotal,
            ];
        }

        if ($referencedAccountIds !== []) {
            $uniqueAccIds = array_values(array_unique($referencedAccountIds));
            $validCount = Account::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('is_active', true)
                ->whereIn('id', $uniqueAccIds)
                ->count();
            if ($validCount !== count($uniqueAccIds)) {
                throw new DomainValidationException('Satu atau lebih akun COA pada dokumen/baris item tidak aktif atau bukan milik workspace ini.');
            }
        }

        if ($subtotal <= 0) {
            throw new DomainValidationException('Subtotal dokumen harus lebih besar dari Rp 0.');
        }

        $rawTax = $payload['tax_amount'] ?? 0;
        if (! is_numeric($rawTax) || (int) $rawTax < 0) {
            throw new DomainValidationException('Nominal pajak dokumen tidak boleh negatif.');
        }
        $taxAmount = (int) $rawTax;
        $total = $subtotal + $taxAmount;

        $requestedDocNo = trim((string) ($payload['doc_no'] ?? ''));

        return DB::transaction(function () use ($tenantId, $kind, $requestedDocNo, $contact, $issueDate, $dueDate, $accountId, $subtotal, $taxAmount, $total, $payload, $normalizedLines): Document {
            if ($requestedDocNo !== '') {
                $duplicate = Document::withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->where('kind', $kind)
                    ->where('doc_no', $requestedDocNo)
                    ->exists();
                if ($duplicate) {
                    throw new DomainValidationException("Nomor dokumen {$requestedDocNo} sudah digunakan di workspace ini.");
                }
                $docNo = $requestedDocNo;
            } else {
                $docNo = $this->generateUniqueDocNo($tenantId, $kind, $issueDate);
            }

            $doc = Document::withoutGlobalScopes()->create([
                'tenant_id' => $tenantId,
                'kind' => $kind,
                'doc_no' => $docNo,
                'contact_id' => $contact->id,
                'issue_date' => $issueDate,
                'due_date' => $dueDate,
                'account_id' => $accountId,
                'subtotal' => $subtotal,
                'tax_amount' => $taxAmount,
                'total' => $total,
                'paid_amount' => 0,
                'status' => 'draft',
                'external_ref' => $payload['external_ref'] ?? null,
                'notes' => $payload['notes'] ?? null,
            ]);

            foreach ($normalizedLines as $nl) {
                DocumentLine::withoutGlobalScopes()->create([
                    'tenant_id' => $tenantId,
                    'document_id' => $doc->id,
                    'account_id' => $nl['account_id'],
                    'description' => $nl['description'],
                    'qty' => $nl['qty'],
                    'unit_price' => $nl['unit_price'],
                    'line_total' => $nl['line_total'],
                ]);
            }

            return $doc->load(['contact', 'lines']);
        });
    }

    public function postDocument(Document $doc, ?string $actorId = null): Document
    {
        if ($doc->status !== 'draft') {
            throw new DomainValidationException('Hanya dokumen berstatus draft yang dapat diposting ke jurnal.');
        }

        return DB::transaction(function () use ($doc, $actorId): Document {
            $tenantId = $doc->tenant_id;

            if ($doc->kind === 'sales_invoice') {
                $arAccount = $this->accountByCode($tenantId, '1103');
                $revAccount = $doc->account_id
                    ? Account::withoutGlobalScopes()->where('tenant_id', $tenantId)->findOrFail($doc->account_id)
                    : $this->accountByCode($tenantId, '4101');

                $jLines = [
                    [
                        'account_id' => $arAccount->id,
                        'contact_id' => $doc->contact_id,
                        'description' => "Piutang {$doc->doc_no}",
                        'debit' => (int) $doc->total,
                        'credit' => 0,
                    ],
                    [
                        'account_id' => $revAccount->id,
                        'contact_id' => $doc->contact_id,
                        'description' => "Pendapatan {$doc->doc_no}",
                        'debit' => 0,
                        'credit' => (int) $doc->subtotal,
                    ],
                ];

                if ((int) $doc->tax_amount > 0) {
                    $ppnOut = $this->accountByCode($tenantId, '2102');
                    $jLines[] = [
                        'account_id' => $ppnOut->id,
                        'contact_id' => $doc->contact_id,
                        'description' => "PPN Keluaran {$doc->doc_no}",
                        'debit' => 0,
                        'credit' => (int) $doc->tax_amount,
                    ];
                }

                $journal = $this->journals->post($tenantId, [
                    'entry_date' => $doc->issue_date,
                    'source_type' => 'invoice',
                    'source_id' => $doc->id,
                    'memo' => "Posting Faktur Penjualan {$doc->doc_no}",
                    'lines' => $jLines,
                ], $actorId);
            } else {
                $apAccount = $this->accountByCode($tenantId, '2101');
                $targetAccount = $doc->account_id
                    ? Account::withoutGlobalScopes()->where('tenant_id', $tenantId)->findOrFail($doc->account_id)
                    : $this->accountByCode($tenantId, '6105');

                $jLines = [
                    [
                        'account_id' => $targetAccount->id,
                        'contact_id' => $doc->contact_id,
                        'description' => "Pembelian / Beban {$doc->doc_no}",
                        'debit' => (int) $doc->subtotal,
                        'credit' => 0,
                    ],
                ];

                if ((int) $doc->tax_amount > 0) {
                    $ppnIn = $this->accountByCode($tenantId, '1105');
                    $jLines[] = [
                        'account_id' => $ppnIn->id,
                        'contact_id' => $doc->contact_id,
                        'description' => "PPN Masukan {$doc->doc_no}",
                        'debit' => (int) $doc->tax_amount,
                        'credit' => 0,
                    ];
                }

                $jLines[] = [
                    'account_id' => $apAccount->id,
                    'contact_id' => $doc->contact_id,
                    'description' => "Utang Usaha {$doc->doc_no}",
                    'debit' => 0,
                    'credit' => (int) $doc->total,
                ];

                $journal = $this->journals->post($tenantId, [
                    'entry_date' => $doc->issue_date,
                    'source_type' => 'bill',
                    'source_id' => $doc->id,
                    'memo' => "Posting Tagihan Pembelian {$doc->doc_no}",
                    'lines' => $jLines,
                ], $actorId);
            }

            $doc->update([
                'status' => 'posted',
                'journal_entry_id' => $journal->id,
            ]);

            return $doc->fresh(['contact', 'lines', 'payments']);
        });
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function recordPayment(Document $doc, array $payload, ?string $actorId = null): Document
    {
        if (! in_array($doc->status, ['posted', 'partial'], true)) {
            throw new DomainValidationException('Pembayaran hanya dapat dicatat pada dokumen berstatus posted atau partial.');
        }

        $amount = (int) ($payload['amount'] ?? 0);
        $remaining = (int) $doc->total - (int) $doc->paid_amount;
        if ($amount <= 0 || $amount > $remaining) {
            throw new DomainValidationException("Nominal pembayaran harus antara Rp 1 hingga sisa tagihan Rp {$remaining}.");
        }

        $tenantId = $doc->tenant_id;
        $cashAccount = ! empty($payload['cash_account_id'])
            ? Account::withoutGlobalScopes()->where('tenant_id', $tenantId)->where('is_active', true)->find($payload['cash_account_id'])
            : $this->accountByCode($tenantId, '1102');

        if (! $cashAccount) {
            throw new DomainValidationException('Akun kas/bank pembayaran tidak ditemukan di workspace ini.');
        }

        $paymentDate = $this->parseDateOrFail((string) ($payload['payment_date'] ?? now()->toDateString()), 'tanggal pembayaran');

        return DB::transaction(function () use ($doc, $tenantId, $amount, $cashAccount, $paymentDate, $payload, $actorId): Document {
            if ($doc->kind === 'sales_invoice') {
                $arAccount = $this->accountByCode($tenantId, '1103');
                $lines = [
                    [
                        'account_id' => $cashAccount->id,
                        'contact_id' => $doc->contact_id,
                        'description' => "Penerimaan pembayaran {$doc->doc_no}",
                        'debit' => $amount,
                        'credit' => 0,
                    ],
                    [
                        'account_id' => $arAccount->id,
                        'contact_id' => $doc->contact_id,
                        'description' => "Pelunasan piutang {$doc->doc_no}",
                        'debit' => 0,
                        'credit' => $amount,
                    ],
                ];
            } else {
                $apAccount = $this->accountByCode($tenantId, '2101');
                $lines = [
                    [
                        'account_id' => $apAccount->id,
                        'contact_id' => $doc->contact_id,
                        'description' => "Pelunasan utang {$doc->doc_no}",
                        'debit' => $amount,
                        'credit' => 0,
                    ],
                    [
                        'account_id' => $cashAccount->id,
                        'contact_id' => $doc->contact_id,
                        'description' => "Pembayaran kas/bank {$doc->doc_no}",
                        'debit' => 0,
                        'credit' => $amount,
                    ],
                ];
            }

            $journal = $this->journals->post($tenantId, [
                'entry_date' => $paymentDate,
                'source_type' => 'payment',
                'source_id' => $doc->id,
                'memo' => "Pembayaran {$doc->doc_no}".(! empty($payload['reference']) ? " ({$payload['reference']})" : ''),
                'lines' => $lines,
            ], $actorId);

            DocumentPayment::withoutGlobalScopes()->create([
                'tenant_id' => $tenantId,
                'document_id' => $doc->id,
                'payment_date' => $paymentDate,
                'amount' => $amount,
                'cash_account_id' => $cashAccount->id,
                'journal_entry_id' => $journal->id,
                'reference' => $payload['reference'] ?? null,
            ]);

            $newPaid = (int) $doc->paid_amount + $amount;
            $doc->update([
                'paid_amount' => $newPaid,
                'status' => $newPaid >= (int) $doc->total ? 'paid' : 'partial',
            ]);

            return $doc->fresh(['contact', 'lines', 'payments']);
        });
    }

    private function generateUniqueDocNo(string $tenantId, string $kind, string $issueDate): string
    {
        $prefix = $kind === 'sales_invoice' ? 'INV' : 'BILL';
        $ym = str_replace('-', '', substr($issueDate, 0, 7));
        $seq = Document::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('kind', $kind)
            ->where('doc_no', 'like', "{$prefix}-{$ym}-%")
            ->count() + 1;

        do {
            $candidate = sprintf('%s-%s-%04d', $prefix, $ym, $seq++);
            $exists = Document::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('kind', $kind)
                ->where('doc_no', $candidate)
                ->exists();
        } while ($exists);

        return $candidate;
    }

    private function parseDateOrFail(string $raw, string $label): string
    {
        try {
            return Carbon::parse($raw)->toDateString();
        } catch (Throwable) {
            throw new DomainValidationException("Format {$label} tidak valid (gunakan YYYY-MM-DD).");
        }
    }

    private function accountByCode(string $tenantId, string $code): Account
    {
        $acc = Account::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('code', $code)
            ->first();

        if (! $acc) {
            throw new DomainValidationException("Akun sistem wajib ({$code}) tidak ditemukan di COA tenant.");
        }

        return $acc;
    }
}