<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

class RecurringJournalTemplate extends Model
{
    use BelongsToTenant, HasUlids;

    protected $table = 'recurring_journal_templates';

    protected $fillable = [
        'tenant_id',
        'name',
        'frequency',
        'next_run_date',
        'last_run_at',
        'last_journal_entry_id',
        'memo',
        'lines_json',
        'is_active',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'lines_json' => 'array',
            'is_active' => 'boolean',
            'last_run_at' => 'datetime',
        ];
    }
}
