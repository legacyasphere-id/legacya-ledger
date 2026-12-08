<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

class AiExtractionJob extends Model
{
    use BelongsToTenant, HasUlids;

    protected $fillable = [
        'tenant_id',
        'job_type',
        'model',
        'input_ref',
        'raw_input_json',
        'extracted_json',
        'confidence',
        'status',
        'error_message',
        'journal_entry_id',
    ];

    protected function casts(): array
    {
        return [
            'raw_input_json' => 'array',
            'extracted_json' => 'array',
            'confidence' => 'float',
        ];
    }
}
