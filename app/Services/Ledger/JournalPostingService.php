<?php

namespace App\Services\Ledger;

use App\Exceptions\DomainValidationException;
use App\Models\Account;
use App\Models\FiscalPeriod;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\StreamOutbox;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class JournalPostingService
{
    /**
     * Post an immutable, balanced double-entry journal in integer IDR.
     *
     * @param array{
     *   entry_date: string,
     *   source_type?: string,
     *   source_id?: string|null,
     *   stream_event_id?: string|null,
     *   memo?: string|null,
     *   reversal_of_id?: string|null,
     *   lines: array<int, array{account_id: string, contact_id?: string|null, description?: string|null, debit: int|string, credit: int|string}>
     * } $payload
     */
    public function post(string $tenantId, array $payload, ?string $actorId = null): JournalEntry
    {
        $entryDate = $this->normalizeDate((string) ($payload['entry_date'] ?? ''));
        $lines = $payload['lines'] ?? [];

        if (! is_array($lines) || count($lines) < 2) {
            throw new DomainValidationException('Jurnal wajib memiliki minimal 2 baris (debit dan kredit).', [
                'lines' => ['Minimal 2 baris jurnal diperlukan.'],
            ]);
        }

        $totalDebit = 0;
        $totalCredit = 0;
        $normalizedLines = [];
        $accountIds = [];

        foreach ($lines as $idx => $line) {
            if (! is_array($line)) {
                throw new DomainValidationException("Format baris jurnal ke-{$idx} tidak valid.");
            }

            $accountId = trim((string) ($line['account_id'] ?? ''));
            if ($accountId === '') {
                throw new DomainValidationException("Baris jurnal ke-{$idx} tidak memiliki account_id.");
            }

            $rawDebit = $line['debit'] ?? 0;
            $rawCredit = $line['credit'] ?? 0;

            if (! is_int($rawDebit) && ! (is_string($rawDebit) && preg_match('/^-?\d+$/', $rawDebit))) {
                throw new DomainValidationException('Nominal debit harus berupa bilangan bulat Rupiah (integer IDR).');
            }
            if (! is_int($rawCredit) && ! (is_string($rawCredit) && preg_match('/^-?\d+$/', $rawCredit))) {
                throw new DomainValidationException('Nominal kredit harus berupa bilangan bulat Rupiah (integer IDR).');
            }

            $debit = (int) $rawDebit;
            $credit = (int) $rawCredit;

            if ($debit < 0 || $credit < 0) {
                throw new DomainValidationException('Nominal debit atau kredit tidak boleh negatif.', [
                    'lines' => ['Nominal negatif tidak diizinkan dalam sistem double-entry.'],
                ]);
            }

            if (($debit === 0 && $credit === 0) || ($debit > 0 && $credit > 0)) {
                throw new DomainValidationException('Setiap baris jurnal wajib mengisi salah satu sisi saja (debit > 0 atau kredit > 0).', [
                    'lines' => ['Baris jurnal tidak boleh nol di kedua sisi atau terisi di kedua sisi sekaligus.'],
                ]);
            }

            $totalDebit += $debit;
            $totalCredit += $credit;
            $accountIds[] = $accountId;

            $normalizedLines[] = [
                'account_id' => $accountId,
                'contact_id' => ! empty($line['contact_id']) ? (string) $line['contact_id'] : null,
                'description' => isset($line['description']) ? Str::limit(trim((string) $line['description']), 250, '') : null,
                'debit' => $debit,
                'credit' => $credit,
            ];
        }

        if ($totalDebit <= 0 || $totalDebit !== $totalCredit) {
            throw new DomainValidationException(
                "Jurnal tidak seimbang: Total Debit (Rp {$totalDebit}) tidak sama dengan Total Kredit (Rp {$totalCredit}).",
                ['lines' => ['Total debit wajib sama persis dengan total kredit.']],
            );
        }

        return DB::transaction(function () use ($tenantId, $entryDate, $payload, $normalizedLines, $accountIds, $totalDebit, $totalCredit, $actorId): JournalEntry {
            // 1. Check fiscal period lock
            $this->assertOpenFiscalPeriod($tenantId, $entryDate);

            // 2. Verify all referenced accounts belong to this tenant and are active
            $uniqueAccountIds = array_values(array_unique($accountIds));
            $validCount = Account::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('is_active', true)
                ->whereIn('id', $uniqueAccountIds)
                ->count();

            if ($validCount !== count($uniqueAccountIds)) {
                throw new DomainValidationException('Satu atau lebih akun COA tidak aktif atau bukan milik workspace tenant ini.', [
                    'account_id' => ['Akun tidak valid untuk tenant aktif.'],
                ]);
            }

            $entryNo = $this->generateEntryNo($tenantId, $entryDate);
            $sourceType = (string) ($payload['source_type'] ?? 'manual');

            $entry = JournalEntry::withoutGlobalScopes()->create([
                'tenant_id' => $tenantId,
                'entry_no' => $entryNo,
                'entry_date' => $entryDate,
                'source_type' => $sourceType,
                'source_id' => $payload['source_id'] ?? null,
                'stream_event_id' => $payload['stream_event_id'] ?? null,
                'memo' => isset($payload['memo']) ? Str::limit(trim((string) $payload['memo']), 250, '') : null,
                'status' => 'posted',
                'reversal_of_id' => $payload['reversal_of_id'] ?? null,
                'posted_at' => now(),
                'created_by' => $actorId,
            ]);

            foreach ($normalizedLines as $lineData) {
                JournalLine::withoutGlobalScopes()->create([
                    'tenant_id' => $tenantId,
                    'journal_entry_id' => $entry->id,
                    'account_id' => $lineData['account_id'],
                    'contact_id' => $lineData['contact_id'],
                    'description' => $lineData['description'],
                    'debit' => $lineData['debit'],
                    'credit' => $lineData['credit'],
                ]);
            }

            StreamOutbox::withoutGlobalScopes()->create([
                'tenant_id' => $tenantId,
                'event_type' => 'ledger.posted',
                'aggregate_id' => $entry->id,
                'payload_json' => [
                    'journal_entry_id' => $entry->id,
                    'entry_no' => $entry->entry_no,
                    'entry_date' => $entry->entry_date,
                    'source_type' => $entry->source_type,
                    'total_debit' => $totalDebit,
                    'total_credit' => $totalCredit,
                ],
                'status' => 'pending',
                'attempts' => 0,
                'next_attempt_at' => now(),
            ]);

            return $entry->load(['lines.account']);
        });
    }

    /**
     * Reverse a posted journal entry by creating a mirrored reversal entry.
     */
    public function reverse(JournalEntry $entry, string $reversalDate, string $reason = '', ?string $actorId = null): JournalEntry
    {
        if ($entry->status !== 'posted') {
            throw new DomainValidationException('Hanya jurnal berstatus posted yang dapat di-reverse.', [
                'status' => ['Jurnal sudah pernah di-reverse atau masih berstatus draft.'],
            ]);
        }

        $normalizedDate = $this->normalizeDate($reversalDate);

        return DB::transaction(function () use ($entry, $normalizedDate, $reason, $actorId): JournalEntry {
            $lines = $entry->lines()->withoutGlobalScopes()->get();
            $mirroredLines = $lines->map(static fn (JournalLine $line): array => [
                'account_id' => $line->account_id,
                'contact_id' => $line->contact_id,
                'description' => 'Reversal: '.($line->description ?: $entry->entry_no),
                'debit' => (int) $line->credit,
                'credit' => (int) $line->debit,
            ])->all();

            $memo = trim("Reversal {$entry->entry_no}".($reason !== '' ? ": {$reason}" : ''));

            $reversalEntry = $this->post(
                $entry->tenant_id,
                [
                    'entry_date' => $normalizedDate,
                    'source_type' => 'reversal',
                    'source_id' => $entry->id,
                    'reversal_of_id' => $entry->id,
                    'memo' => $memo,
                    'lines' => $mirroredLines,
                ],
                $actorId,
            );

            $entry->allowReversalTransition = true;
            $entry->update([
                'status' => 'reversed',
                'reversed_by_id' => $reversalEntry->id,
            ]);
            $entry->allowReversalTransition = false;

            return $reversalEntry;
        });
    }

    public function assertOpenFiscalPeriod(string $tenantId, string $entryDate): void
    {
        $periodYm = substr($entryDate, 0, 7);
        $period = FiscalPeriod::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('period_ym', $periodYm)
            ->first();

        if (! $period) {
            FiscalPeriod::withoutGlobalScopes()->create([
                'tenant_id' => $tenantId,
                'period_ym' => $periodYm,
                'status' => 'open',
            ]);

            return;
        }

        if ($period->status === 'closed') {
            throw new DomainValidationException(
                "Periode fiskal {$periodYm} sudah ditutup (closed). Transaksi baru tidak dapat diposting ke periode terkunci.",
                ['entry_date' => ["Periode {$periodYm} berstatus closed."]],
            );
        }
    }

    private function normalizeDate(string $date): string
    {
        try {
            return Carbon::parse($date)->toDateString();
        } catch (\Throwable) {
            throw new DomainValidationException('Format tanggal jurnal tidak valid (gunakan YYYY-MM-DD).');
        }
    }

    private function generateEntryNo(string $tenantId, string $entryDate): string
    {
        $ym = str_replace('-', '', substr($entryDate, 0, 7));
        $count = JournalEntry::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('entry_no', 'like', "JRN-{$ym}-%")
            ->count();

        $seq = $count + 1;
        do {
            $candidate = sprintf('JRN-%s-%04d', $ym, $seq++);
            $exists = JournalEntry::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('entry_no', $candidate)
                ->exists();
        } while ($exists);

        return $candidate;
    }
}
