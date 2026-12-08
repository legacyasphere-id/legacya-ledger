<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

class StreamInbox extends Model
{
    use BelongsToTenant, HasUlids;

    protected $table = 'stream_inbox';

    protected $fillable = [
        'tenant_id',
        'source_app',
        'event_type',
        'external_event_id',
        'idempotency_key',
        'payload_json',
        'status',
        'journal_entry_id',
        'error_message',
        'received_at',
        'processed_at',
    ];

    protected function casts(): array
    {
        return [
            'payload_json' => 'array',
            'received_at' => 'datetime',
            'processed_at' => 'datetime',
        ];
    }
}
