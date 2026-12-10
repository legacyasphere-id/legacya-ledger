<?php

namespace App\Http\Controllers\Api\V1;

use App\Services\Ledger\RecurringJournalService;
use App\Services\Ledger\StreamOutboxDispatcherService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CronController
{
    /**
     * Serverless cron tick replacing long-running worker/scheduler daemons on Vercel.
     * Authenticated with Authorization: Bearer <CRON_SECRET> using constant-time comparison.
     */
    public function tick(
        Request $request,
        StreamOutboxDispatcherService $dispatcher,
        RecurringJournalService $recurring,
    ): JsonResponse {
        $expectedSecret = trim((string) config('ledger.cron_secret', ''));
        if ($expectedSecret === '') {
            return response()->json([
                'status' => 'unavailable',
                'message' => 'CRON_SECRET is not configured on this server.',
            ], 503);
        }

        $authHeader = trim((string) $request->header('Authorization', ''));
        $providedSecret = '';
        if (stripos($authHeader, 'Bearer ') === 0) {
            $providedSecret = trim(substr($authHeader, 7));
        }

        if ($providedSecret === '' || ! hash_equals($expectedSecret, $providedSecret)) {
            return response()->json([
                'status' => 'unauthorized',
                'message' => 'Invalid or missing cron bearer token.',
            ], 401);
        }

        $recurringStats = $recurring->runDueTemplates(null, null);
        $outboxStats = $dispatcher->dispatchDue(null, 50);

        return response()->json([
            'status' => 'ok',
            'executed_at' => now()->toIso8601String(),
            'commands' => [
                'ledger:dispatch-outbox',
                'ledger:run-recurring',
            ],
            'counts' => [
                'outbox' => [
                    'processed' => (int) ($outboxStats['processed'] ?? 0),
                    'delivered' => (int) ($outboxStats['delivered'] ?? 0),
                    'retried' => (int) ($outboxStats['retried'] ?? 0),
                    'dead_lettered' => (int) ($outboxStats['dead_lettered'] ?? 0),
                    'skipped' => (int) ($outboxStats['skipped'] ?? 0),
                ],
                'recurring' => [
                    'processed' => (int) ($recurringStats['processed'] ?? 0),
                    'posted' => (int) ($recurringStats['posted'] ?? 0),
                    'failed' => (int) ($recurringStats['failed'] ?? 0),
                ],
            ],
        ]);
    }
}
