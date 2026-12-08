<?php

namespace App\Services\Ledger;

use App\Exceptions\DomainValidationException;
use App\Models\Account;
use App\Models\StreamInbox;
use App\Models\StreamMappingRule;
use App\Models\StreamSource;
use Carbon\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class StreamIngestionService
{
    public function __construct(
        private readonly JournalPostingService $journals,
    ) {
    }

    /**
     * Create or rotate a StreamSource HMAC signing secret.
     *
     * @return array{source: StreamSource, signing_secret: string}
     */
    public function createOrRotateSource(string $tenantId, string $sourceApp, string $label): array
    {
        $plainSecret = 'lgs_'.Str::random(44);
        $hint = substr($plainSecret, 0, 7).'...'.substr($plainSecret, -4);

        $source = StreamSource::withoutGlobalScopes()->updateOrCreate(
            [
                'tenant_id' => $tenantId,
                'source_app' => strtolower(trim($sourceApp)),
            ],
            [
                'label' => trim($label),
                'secret_encrypted' => Crypt::encryptString($plainSecret),
                'secret_hint' => $hint,
                'is_active' => true,
            ],
        );

        return [
            'source' => $source,
            'signing_secret' => $plainSecret,
        ];
    }

    /**
     * Ingest a verified cross-project event stream envelope with (tenant_id, idempotency_key) deduplication.
     *
     * @param array<string, mixed> $envelope
     * @return array{http_status: int, body: array<string, mixed>}
     */
    public function ingest(string $tenantId, StreamSource $source, array $envelope): array
    {
        $idempotencyKey = trim((string) ($envelope['idempotency_key'] ?? ''));
        $eventType = trim((string) ($envelope['event_type'] ?? ''));
        $eventId = trim((string) ($envelope['event_id'] ?? Str::ulid()->toBase32()));
        $payload = is_array($envelope['payload'] ?? null) ? $envelope['payload'] : [];

        if ($idempotencyKey === '' || $eventType === '') {
            throw new DomainValidationException('Stream envelope wajib menyertakan event_type dan idempotency_key.');
        }

        $existing = StreamInbox::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('idempotency_key', $idempotencyKey)
            ->first();

        if ($existing) {
            return [
                'http_status' => 200,
                'body' => [
                    'status' => 'duplicate_ignored',
                    'inbox_id' => $existing->id,
                    'journal_entry_id' => $existing->journal_entry_id,
                ],
            ];
        }

        $rule = StreamMappingRule::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('event_type', $eventType)
            ->where('is_active', true)
            ->first();

        if (! $rule) {
            $inbox = StreamInbox::withoutGlobalScopes()->create([
                'tenant_id' => $tenantId,
                'source_app' => $source->source_app,
                'event_type' => $eventType,
                'external_event_id' => $eventId,
                'idempotency_key' => $idempotencyKey,
                'payload_json' => $envelope,
                'status' => 'needs_review',
                'received_at' => now(),
            ]);

            $source->update(['last_received_at' => now()]);

            return [
                'http_status' => 202,
                'body' => [
                    'status' => 'needs_review',
                    'inbox_id' => $inbox->id,
                    'journal_entry_id' => null,
                ],
            ];
        }

        return DB::transaction(function () use ($tenantId, $source, $rule, $envelope, $payload, $eventId, $eventType, $idempotencyKey): array {
            $occurredDate = ! empty($envelope['occurred_at'])
                ? Carbon::parse((string) $envelope['occurred_at'])->toDateString()
                : now()->toDateString();

            $total = (int) ($payload['total'] ?? $payload['amount'] ?? 0);
            $tax = max(0, (int) ($payload['tax_ppn'] ?? $payload['tax_amount'] ?? 0));
            $subtotal = isset($payload['subtotal']) ? (int) $payload['subtotal'] : ($total - $tax);

            if ($total <= 0 || $subtotal < 0 || ($subtotal + $tax) !== $total) {
                throw new DomainValidationException('Nominal payload stream tidak valid atau subtotal + tax tidak sama dengan total.');
            }

            $debitAcc = $this->resolveAccountByCode($tenantId, $rule->debit_account_code);
            $creditAcc = $this->resolveAccountByCode($tenantId, $rule->credit_account_code);
            $externalRef = (string) ($payload['external_ref'] ?? $idempotencyKey);

            $journalLines = [];
            if ($rule->tax_side === 'debit' && $tax > 0 && $rule->tax_account_code) {
                $taxAcc = $this->resolveAccountByCode($tenantId, $rule->tax_account_code);
                if ($subtotal > 0) {
                    $journalLines[] = [
                        'account_id' => $debitAcc->id,
                        'description' => "{$eventType} ({$externalRef})",
                        'debit' => $subtotal,
                        'credit' => 0,
                    ];
                }
                $journalLines[] = [
                    'account_id' => $taxAcc->id,
                    'description' => "PPN Masukan ({$externalRef})",
                    'debit' => $tax,
                    'credit' => 0,
                ];
                $journalLines[] = [
                    'account_id' => $creditAcc->id,
                    'description' => "{$eventType} ({$externalRef})",
                    'debit' => 0,
                    'credit' => $total,
                ];
            } elseif ($rule->tax_side === 'credit' && $tax > 0 && $rule->tax_account_code) {
                $taxAcc = $this->resolveAccountByCode($tenantId, $rule->tax_account_code);
                $journalLines[] = [
                    'account_id' => $debitAcc->id,
                    'description' => "{$eventType} ({$externalRef})",
                    'debit' => $total,
                    'credit' => 0,
                ];
                if ($subtotal > 0) {
                    $journalLines[] = [
                        'account_id' => $creditAcc->id,
                        'description' => "Pendapatan ({$externalRef})",
                        'debit' => 0,
                        'credit' => $subtotal,
                    ];
                }
                $journalLines[] = [
                    'account_id' => $taxAcc->id,
                    'description' => "PPN Keluaran ({$externalRef})",
                    'debit' => 0,
                    'credit' => $tax,
                ];
            } else {
                $journalLines[] = [
                    'account_id' => $debitAcc->id,
                    'description' => "{$eventType} ({$externalRef})",
                    'debit' => $total,
                    'credit' => 0,
                ];
                $journalLines[] = [
                    'account_id' => $creditAcc->id,
                    'description' => "{$eventType} ({$externalRef})",
                    'debit' => 0,
                    'credit' => $total,
                ];
            }

            // Optional COGS / HPP automatic pairing when stream payload carries cogs_amount
            $cogsTotal = (int) ($payload['cogs_total'] ?? 0);
            if ($cogsTotal === 0 && is_array($payload['lines'] ?? null)) {
                foreach ($payload['lines'] as $pLine) {
                    if (is_array($pLine) && isset($pLine['cogs_amount'])) {
                        $cogsTotal += max(0, (int) $pLine['cogs_amount']);
                    }
                }
            }

            if ($cogsTotal > 0 && $rule->cogs_debit_account_code && $rule->cogs_credit_account_code) {
                $cogsDr = $this->resolveAccountByCode($tenantId, $rule->cogs_debit_account_code);
                $cogsCr = $this->resolveAccountByCode($tenantId, $rule->cogs_credit_account_code);
                $journalLines[] = [
                    'account_id' => $cogsDr->id,
                    'description' => "HPP Otomatis ({$externalRef})",
                    'debit' => $cogsTotal,
                    'credit' => 0,
                ];
                $journalLines[] = [
                    'account_id' => $cogsCr->id,
                    'description' => "Pengurangan Persediaan ({$externalRef})",
                    'debit' => 0,
                    'credit' => $cogsTotal,
                ];
            }

            $journal = $this->journals->post($tenantId, [
                'entry_date' => $occurredDate,
                'source_type' => 'stream',
                'stream_event_id' => $eventId,
                'memo' => "Stream [{$source->source_app}] {$eventType} - {$externalRef}",
                'lines' => $journalLines,
            ]);

            $inbox = StreamInbox::withoutGlobalScopes()->create([
                'tenant_id' => $tenantId,
                'source_app' => $source->source_app,
                'event_type' => $eventType,
                'external_event_id' => $eventId,
                'idempotency_key' => $idempotencyKey,
                'payload_json' => $envelope,
                'status' => 'processed',
                'journal_entry_id' => $journal->id,
                'received_at' => now(),
                'processed_at' => now(),
            ]);

            $source->update(['last_received_at' => now()]);

            return [
                'http_status' => 201,
                'body' => [
                    'status' => 'processed',
                    'inbox_id' => $inbox->id,
                    'journal_entry_id' => $journal->id,
                ],
            ];
        });
    }

    private function resolveAccountByCode(string $tenantId, string $code): Account
    {
        $account = Account::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('code', $code)
            ->where('is_active', true)
            ->first();

        if (! $account) {
            throw new DomainValidationException("Kode akun mapping rule ({$code}) tidak ditemukan atau tidak aktif di COA tenant.");
        }

        return $account;
    }
}
