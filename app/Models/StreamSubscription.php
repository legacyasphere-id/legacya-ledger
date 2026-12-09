<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;

class StreamSubscription extends Model
{
    use BelongsToTenant, HasUlids;

    protected $table = 'stream_subscriptions';

    protected $fillable = [
        'tenant_id',
        'label',
        'target_url',
        'subscribed_events',
        'secret_encrypted',
        'secret_hint',
        'is_active',
        'last_delivered_at',
        'last_error',
    ];

    protected $hidden = [
        'secret_encrypted',
    ];

    protected function casts(): array
    {
        return [
            'subscribed_events' => 'array',
            'is_active' => 'boolean',
            'last_delivered_at' => 'datetime',
        ];
    }

    public function decryptedSecret(): string
    {
        return Crypt::decryptString($this->secret_encrypted);
    }

    public function matchesEvent(string $eventType): bool
    {
        $events = is_array($this->subscribed_events) ? $this->subscribed_events : [];

        return in_array('*', $events, true) || in_array($eventType, $events, true);
    }
}
