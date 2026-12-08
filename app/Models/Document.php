<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Document extends Model
{
    use BelongsToTenant, HasUlids;

    protected $fillable = [
        'tenant_id',
        'kind',
        'doc_no',
        'contact_id',
        'issue_date',
        'due_date',
        'account_id',
        'subtotal',
        'tax_amount',
        'total',
        'paid_amount',
        'status',
        'journal_entry_id',
        'external_ref',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'subtotal' => 'integer',
            'tax_amount' => 'integer',
            'total' => 'integer',
            'paid_amount' => 'integer',
        ];
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'contact_id');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(DocumentLine::class, 'document_id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(DocumentPayment::class, 'document_id');
    }
}
