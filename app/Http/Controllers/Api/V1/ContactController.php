<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Contact;
use App\Services\Ledger\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ContactController
{
    public function index(Request $request): JsonResponse
    {
        $kind = trim((string) $request->query('kind', ''));
        $contacts = Contact::query()
            ->when($kind !== '', static fn ($q) => $q->whereIn('kind', [$kind, 'both']))
            ->orderBy('name')
            ->get();

        return response()->json(['data' => $contacts]);
    }

    public function store(Request $request, TenantContext $ctx): JsonResponse
    {
        $validated = $request->validate([
            'kind' => ['required', Rule::in(['customer', 'vendor', 'both'])],
            'name' => ['required', 'string', 'max:150'],
            'email' => ['nullable', 'email', 'max:150'],
            'phone_e164' => ['nullable', 'string', 'max:30'],
            'npwp' => ['nullable', 'string', 'max:30'],
        ]);

        $contact = Contact::query()->create(array_merge($validated, [
            'tenant_id' => $ctx->tenantId(),
        ]));

        return response()->json(['data' => $contact], 201);
    }
}
