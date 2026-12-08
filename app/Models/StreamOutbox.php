<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

class StreamOutbox extends Model
{
    use BelongsToTenant, HasUlids;

    protected $table = 'stream_outbox';

    protected $fillable = [
        'tenant_id',
        'event_type',
        'aggregate_id',
        'payload_json',
        'status',
        'attempts',
        'next_attempt_at',
    ];

    protected function casts(): array
    {
        return [
            'payload_json' => 'array',
            'attempts' => 'integer',
            'next_attempt_at' => 'datetime',
        ];
    }
}
