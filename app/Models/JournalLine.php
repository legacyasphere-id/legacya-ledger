<?php

namespace App\Models;

use App\Exceptions\ImmutableLedgerException;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class JournalLine extends Model
{
    use BelongsToTenant, HasUlids;

    protected $fillable = [
        'tenant_id',
        'journal_entry_id',
        'account_id',
        'contact_id',
        'description',
        'debit',
        'credit',
    ];

    protected function casts(): array
    {
        return [
            'debit' => 'integer',
            'credit' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        $guardParentDraft = static function (JournalLine $line): void {
            $parent = JournalEntry::withoutGlobalScopes()->find($line->journal_entry_id);
            if ($parent && $parent->status !== 'draft') {
                throw new ImmutableLedgerException('Journal lines belonging to a posted or reversed journal cannot be created, modified, or deleted.');
            }
        };

        static::creating($guardParentDraft);
        static::updating($guardParentDraft);
        static::deleting($guardParentDraft);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'account_id');
    }

    public function entry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'journal_entry_id');
    }
}