<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

class BillingWebhookEvent extends Model
{
    use HasUlids;

    protected $table = 'billing_webhook_events';

    protected $fillable = [
        'provider',
        'external_event_id',
        'tenant_id',
        'event_type',
        'payload_json',
        'processed_at',
    ];

    protected function casts(): array
    {
        return [
            'payload_json' => 'array',
            'processed_at' => 'datetime',
        ];
    }
}
