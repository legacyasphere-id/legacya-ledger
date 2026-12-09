<?php

namespace App\Services\Ledger;

use App\Exceptions\DomainValidationException;
use App\Models\Account;
use App\Models\JournalEntry;
use App\Models\RecurringJournalTemplate;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class RecurringJournalService
{
    public const ALLOWED_FREQUENCIES = ['daily', 'weekly', 'monthly', 'quarterly', 'yearly'];

    public function __construct(
        private readonly JournalPostingService $journals,
        private readonly BillingPlanService $billingPlans,
    ) {
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function createTemplate(string $tenantId, array $payload, ?string $actorId = null): RecurringJournalTemplate
    {
        $isActive = (bool) ($payload['is_active'] ?? true);
        if ($isActive) {
            $this->billingPlans->assertCanCreateRecurringTemplate($tenantId);
        }

        $name = trim((string) ($payload['name'] ?? ''));
        if ($name === '') {
            throw new DomainValidationException('Nama template jurnal berulang wajib diisi.', [
                'name' => ['Nama template diperlukan.'],
            ]);
        }

        $frequency = strtolower(trim((string) ($payload['frequency'] ?? 'monthly')));
        if (! in_array($frequency, self::ALLOWED_FREQUENCIES, true)) {
            throw new DomainValidationException('Frekuensi jurnal berulang tidak valid.', [
                'frequency' => ['Pilih daily, weekly, monthly, quarterly, atau yearly.'],
            ]);
        }

        $nextRunDate = $this->normalizeDate((string) ($payload['next_run_date'] ?? ''));
        $normalizedLines = $this->validateBalancedLines($tenantId, $payload['lines'] ?? []);

        return RecurringJournalTemplate::withoutGlobalScopes()->create([
            'tenant_id' => $tenantId,
            'name' => Str::limit($name, 140, ''),
            'frequency' => $frequency,
            'next_run_date' => $nextRunDate,
            'memo' => isset($payload['memo']) ? Str::limit(trim((string) $payload['memo']), 250, '') : null,
            'lines_json' => $normalizedLines,
            'is_active' => $isActive,
            'created_by' => $actorId,
        ]);
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function updateTemplate(RecurringJournalTemplate $template, array $payload): RecurringJournalTemplate
    {
        $updates = [];

        if (array_key_exists('name', $payload)) {
            $name = trim((string) $payload['name']);
            if ($name === '') {
                throw new DomainValidationException('Nama template tidak boleh kosong.');
            }
            $updates['name'] = Str::limit($name, 140, '');
        }

        if (array_key_exists('frequency', $payload)) {
            $frequency = strtolower(trim((string) $payload['frequency']));
            if (! in_array($frequency, self::ALLOWED_FREQUENCIES, true)) {
                throw new DomainValidationException('Frekuensi jurnal berulang tidak valid.');
            }
            $updates['frequency'] = $frequency;
        }

        if (array_key_exists('next_run_date', $payload)) {
            $updates['next_run_date'] = $this->normalizeDate((string) $payload['next_run_date']);
        }

        if (array_key_exists('memo', $payload)) {
            $updates['memo'] = $payload['memo'] !== null
                ? Str::limit(trim((string) $payload['memo']), 250, '')
                : null;
        }

        if (array_key_exists('lines', $payload)) {
            $updates['lines_json'] = $this->validateBalancedLines($template->tenant_id, $payload['lines']);
        }

        if (array_key_exists('is_active', $payload)) {
            $nextActive = (bool) $payload['is_active'];
            if ($nextActive && ! $template->is_active) {
                $this->billingPlans->assertCanCreateRecurringTemplate($template->tenant_id);
            }
            $updates['is_active'] = $nextActive;
        }

        if ($updates !== []) {
            $template->update($updates);
        }

        return $template->fresh();
    }

    public function runTemplate(
        RecurringJournalTemplate $template,
        ?string $overrideDate = null,
        ?string $actorId = null,
    ): JournalEntry {
        return DB::transaction(function () use ($template, $overrideDate, $actorId): JournalEntry {
            $locked = RecurringJournalTemplate::withoutGlobalScopes()
                ->where('tenant_id', $template->tenant_id)
                ->lockForUpdate()
                ->findOrFail($template->id);

            $entryDate = ($overrideDate !== null && trim($overrideDate) !== '')
                ? $this->normalizeDate($overrideDate)
                : $this->normalizeDate((string) $locked->next_run_date);

            $entry = $this->journals->post(
                $locked->tenant_id,
                [
                    'entry_date' => $entryDate,
                    'source_type' => 'recurring',
                    'source_id' => $locked->id,
                    'memo' => $locked->memo ?: "Recurring: {$locked->name}",
                    'lines' => $locked->lines_json ?? [],
                ],
                $actorId ?? $locked->created_by,
            );

            $anchorDate = max($entryDate, $this->normalizeDate((string) $locked->next_run_date));
            $nextDate = $this->computeNextDate($anchorDate, $locked->frequency);

            $locked->update([
                'last_run_at' => now(),
                'last_journal_entry_id' => $entry->id,
                'next_run_date' => $nextDate,
            ]);

            return $entry;
        });
    }

    /**
     * @return array{processed: int, posted: int, failed: int, errors: array<int, string>}
     */
    public function runDueTemplates(?string $tenantId = null, ?string $asOfDate = null): array
    {
        $targetDate = ($asOfDate !== null && trim($asOfDate) !== '')
            ? $this->normalizeDate($asOfDate)
            : now()->toDateString();

        $dueTemplates = RecurringJournalTemplate::withoutGlobalScopes()
            ->when($tenantId !== null && trim($tenantId) !== '', static fn ($q) => $q->where('tenant_id', trim($tenantId)))
            ->where('is_active', true)
            ->where('next_run_date', '<=', $targetDate)
            ->orderBy('next_run_date')
            ->orderBy('id')
            ->get();

        $posted = 0;
        $failed = 0;
        $errors = [];

        foreach ($dueTemplates as $template) {
            try {
                $this->runTemplate($template, (string) $template->next_run_date, 'scheduler');
                $posted++;
            } catch (Throwable $e) {
                $failed++;
                $errors[] = "{$template->name} ({$template->id}): {$e->getMessage()}";
            }
        }

        return [
            'processed' => $dueTemplates->count(),
            'posted' => $posted,
            'failed' => $failed,
            'errors' => $errors,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function validateBalancedLines(string $tenantId, mixed $lines): array
    {
        if (! is_array($lines) || count($lines) < 2) {
            throw new DomainValidationException('Template jurnal berulang wajib memiliki minimal 2 baris (debit dan kredit).', [
                'lines' => ['Minimal 2 baris jurnal diperlukan.'],
            ]);
        }

        $totalDebit = 0;
        $totalCredit = 0;
        $normalized = [];
        $accountIds = [];

        foreach ($lines as $idx => $line) {
            if (! is_array($line)) {
                throw new DomainValidationException("Format baris ke-{$idx} tidak valid.");
            }

            $accountId = trim((string) ($line['account_id'] ?? ''));
            if ($accountId === '') {
                throw new DomainValidationException("Baris ke-{$idx} wajib menyertakan account_id.");
            }

            $rawDebit = $line['debit'] ?? 0;
            $rawCredit = $line['credit'] ?? 0;

            if (! is_int($rawDebit) && ! (is_string($rawDebit) && preg_match('/^-?\d+$/', $rawDebit))) {
                throw new DomainValidationException('Nominal debit harus berupa bilangan bulat (integer).');
            }
            if (! is_int($rawCredit) && ! (is_string($rawCredit) && preg_match('/^-?\d+$/', $rawCredit))) {
                throw new DomainValidationException('Nominal kredit harus berupa bilangan bulat (integer).');
            }

            $debit = (int) $rawDebit;
            $credit = (int) $rawCredit;

            if ($debit < 0 || $credit < 0 || ($debit === 0 && $credit === 0) || ($debit > 0 && $credit > 0)) {
                throw new DomainValidationException('Setiap baris wajib mengisi tepat satu sisi positif (debit > 0 atau kredit > 0).');
            }

            $totalDebit += $debit;
            $totalCredit += $credit;
            $accountIds[] = $accountId;

            $normalized[] = [
                'account_id' => $accountId,
                'contact_id' => ! empty($line['contact_id']) ? (string) $line['contact_id'] : null,
                'description' => isset($line['description']) ? Str::limit(trim((string) $line['description']), 250, '') : null,
                'debit' => $debit,
                'credit' => $credit,
            ];
        }

        if ($totalDebit <= 0 || $totalDebit !== $totalCredit) {
            throw new DomainValidationException('Template jurnal berulang tidak seimbang: Total Debit harus sama dengan Total Kredit.');
        }

        $uniqueAccountIds = array_values(array_unique($accountIds));
        $accounts = Account::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->whereIn('id', $uniqueAccountIds)
            ->get()
            ->keyBy('id');

        if ($accounts->count() !== count($uniqueAccountIds)) {
            throw new DomainValidationException('Satu atau lebih akun COA tidak aktif atau bukan milik workspace tenant ini.');
        }

        foreach ($normalized as &$nLine) {
            $acc = $accounts[$nLine['account_id']];
            $nLine['account_code'] = $acc->code;
            $nLine['account_name'] = $acc->name;
        }
        unset($nLine);

        return $normalized;
    }

    private function computeNextDate(string $anchorDate, string $frequency): string
    {
        $dt = Carbon::parse($anchorDate);

        return match ($frequency) {
            'daily' => $dt->addDay()->toDateString(),
            'weekly' => $dt->addWeek()->toDateString(),
            'quarterly' => $dt->addMonthsNoOverflow(3)->toDateString(),
            'yearly' => $dt->addYearNoOverflow()->toDateString(),
            default => $dt->addMonthNoOverflow()->toDateString(),
        };
    }

    private function normalizeDate(string $date): string
    {
        if (trim($date) === '') {
            throw new DomainValidationException('Tanggal jurnal berulang wajib diisi (YYYY-MM-DD).');
        }

        try {
            return Carbon::parse($date)->toDateString();
        } catch (Throwable) {
            throw new DomainValidationException('Format tanggal tidak valid (gunakan YYYY-MM-DD).');
        }
    }
}
