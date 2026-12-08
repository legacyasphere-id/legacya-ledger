<?php

namespace App\Models;

use App\Exceptions\ImmutableLedgerException;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class JournalEntry extends Model
{
    use BelongsToTenant, HasUlids;

    public bool $allowReversalTransition = false;

    protected $fillable = [
        'tenant_id',
        'entry_no',
        'entry_date',
        'source_type',
        'source_id',
        'stream_event_id',
        'memo',
        'status',
        'reversal_of_id',
        'reversed_by_id',
        'posted_at',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'posted_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (JournalEntry $entry): void {
            $originalStatus = (string) $entry->getOriginal('status');
            if ($originalStatus === 'draft') {
                return;
            }

            if ($originalStatus === 'posted' && $entry->allowReversalTransition) {
                $dirtyKeys = array_keys($entry->getDirty());
                $allowedKeys = ['status', 'reversed_by_id', 'updated_at'];
                if (array_diff($dirtyKeys, $allowedKeys) === [] && $entry->status === 'reversed') {
                    return;
                }
            }

            throw new ImmutableLedgerException('Posted or reversed journal entries are immutable. Post a reversal entry instead.');
        });

        static::deleting(function (JournalEntry $entry): void {
            $originalStatus = (string) $entry->getOriginal('status');
            if ($originalStatus !== 'draft') {
                throw new ImmutableLedgerException('Posted or reversed journal entries cannot be deleted.');
            }
        });
    }

    public function lines(): HasMany
    {
        return $this->hasMany(JournalLine::class, 'journal_entry_id');
    }
}
