<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;

class StreamSource extends Model
{
    use BelongsToTenant, HasUlids;

    protected $fillable = [
        'tenant_id',
        'source_app',
        'label',
        'secret_encrypted',
        'secret_hint',
        'is_active',
        'last_received_at',
    ];

    protected $hidden = [
        'secret_encrypted',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'last_received_at' => 'datetime',
        ];
    }

    public function decryptedSecret(): string
    {
        return Crypt::decryptString($this->secret_encrypted);
    }
}
