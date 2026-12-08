<?php

namespace App\Http\Middleware;

use App\Models\StreamSource;
use App\Models\Tenant;
use App\Services\Ledger\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class StreamSignatureMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $sourceApp = strtolower(trim((string) $request->header('X-Legacya-Source')));
        $timestampHeader = trim((string) $request->header('X-Legacya-Timestamp'));
        $signatureHeader = trim((string) $request->header('X-Legacya-Signature'));

        if ($sourceApp === '' || $timestampHeader === '' || $signatureHeader === '') {
            return response()->json([
                'message' => 'Missing required stream signature headers (X-Legacya-Source, X-Legacya-Timestamp, X-Legacya-Signature).',
            ], 401);
        }

        if (! ctype_digit($timestampHeader)) {
            return response()->json([
                'message' => 'Invalid X-Legacya-Timestamp format.',
            ], 401);
        }

        $timestamp = (int) $timestampHeader;
        $tolerance = max(30, (int) config('ledger.stream.replay_tolerance_seconds', 300));
        if (abs(now()->timestamp - $timestamp) > $tolerance) {
            return response()->json([
                'message' => 'Stream event timestamp is outside the allowed replay window.',
            ], 401);
        }

        $rawBody = (string) $request->getContent();
        $decoded = json_decode($rawBody, true);
        if (! is_array($decoded) || empty($decoded['tenant_id']) || ! is_string($decoded['tenant_id'])) {
            return response()->json([
                'message' => 'Invalid stream JSON envelope or missing tenant_id.',
            ], 401);
        }

        if (isset($decoded['source_app']) && (! is_string($decoded['source_app']) || strtolower(trim($decoded['source_app'])) !== $sourceApp)) {
            return response()->json([
                'message' => 'Stream envelope source_app does not match X-Legacya-Source header.',
            ], 401);
        }

        $tenantId = trim($decoded['tenant_id']);
        $streamSource = StreamSource::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('source_app', $sourceApp)
            ->where('is_active', true)
            ->first();

        if (! $streamSource) {
            return response()->json([
                'message' => 'Unknown or inactive stream source for tenant.',
            ], 401);
        }

        try {
            $secret = $streamSource->decryptedSecret();
        } catch (Throwable) {
            return response()->json([
                'message' => 'Unable to verify stream source signing key.',
            ], 401);
        }

        $providedSig = str_starts_with($signatureHeader, 'sha256=')
            ? substr($signatureHeader, 7)
            : $signatureHeader;

        $expectedSig = hash_hmac('sha256', $timestampHeader.'.'.$rawBody, $secret);
        if (! hash_equals($expectedSig, strtolower($providedSig))) {
            return response()->json([
                'message' => 'Invalid HMAC-SHA256 stream signature.',
            ], 401);
        }

        $tenant = Tenant::query()->find($tenantId);
        if (! $tenant) {
            return response()->json([
                'message' => 'Target tenant does not exist.',
            ], 401);
        }

        app(TenantContext::class)->set($tenant, null);
        $request->attributes->set('verified_stream_source', $streamSource);
        $request->attributes->set('verified_stream_envelope', $decoded);

        return $next($request);
    }
}