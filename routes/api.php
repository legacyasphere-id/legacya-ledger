<?php

use App\Http\Controllers\Api\V1\AccountController;
use App\Http\Controllers\Api\V1\AiController;
use App\Http\Controllers\Api\V1\AuthTenantController;
use App\Http\Controllers\Api\V1\BillingController;
use App\Http\Controllers\Api\V1\ContactController;
use App\Http\Controllers\Api\V1\CronController;
use App\Http\Controllers\Api\V1\DashboardController;
use App\Http\Controllers\Api\V1\DocumentController;
use App\Http\Controllers\Api\V1\FiscalPeriodController;
use App\Http\Controllers\Api\V1\JournalController;
use App\Http\Controllers\Api\V1\RecurringJournalController;
use App\Http\Controllers\Api\V1\ReportController;
use App\Http\Controllers\Api\V1\StreamController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    Route::get('/health', static function () {
        $dbConnected = false;
        try {
            \Illuminate\Support\Facades\DB::connection()->getPdo();
            $dbConnected = true;
        } catch (\Throwable) {
            $dbConnected = false;
        }

        $webhookSecret = trim((string) (config('ledger.billing.webhook_secret') ?: config('services.stripe.webhook_secret', '')));

        return response()->json([
            'status' => $dbConnected ? 'ok' : 'degraded',
            'service' => 'legacya-ledger',
            'database' => $dbConnected ? 'connected' : 'unreachable',
            'billing_webhook_configured' => $webhookSecret !== '',
            'billing_enforced' => (bool) config('ledger.billing.enforced', config('services.stripe.billing_enforced', false)),
        ], $dbConnected ? 200 : 503);
    });

    // Auth & Demo Bootstrap (rate-limited against brute-force)
    Route::middleware('throttle:ledger-auth')->group(function (): void {
        Route::post('/auth/login', [AuthTenantController::class, 'login']);
        Route::post('/auth/demo-session', [AuthTenantController::class, 'demoSession']);
    });

    // Cross-Project Signed Event Stream Consumer (rate-limited + HMAC-SHA256 + +-5m replay guard)
    Route::post('/streams/events', [StreamController::class, 'ingest'])
        ->middleware(['throttle:ledger-stream', 'stream.hmac']);

    // SaaS Billing Webhook Adapter (Lemon Squeezy / Stripe HMAC-SHA256 verified)
    Route::post('/billing/webhook', [BillingController::class, 'webhook'])
        ->middleware('throttle:ledger-stream');

    // Serverless Cron Tick for Vercel Cron / External Schedulers (Bearer CRON_SECRET verified)
    Route::get('/cron/tick', [CronController::class, 'tick'])
        ->middleware('throttle:ledger-stream');

    // Authenticated routes (user-level)
    Route::middleware('auth:sanctum')->group(function (): void {
        Route::get('/auth/me', [AuthTenantController::class, 'me']);
        Route::get('/tenants', [AuthTenantController::class, 'indexTenants']);
        Route::post('/tenants', [AuthTenantController::class, 'storeTenant']);

        // Tenant-isolated business routes (enforces X-Tenant-Id header + active owner/accountant/staff membership)
        Route::middleware('tenant')->group(function (): void {
            // Read-only & staff-safe receipt upload endpoints (owner, accountant, staff)
            Route::get('/dashboard', [DashboardController::class, 'show']);
            Route::get('/accounts', [AccountController::class, 'index']);
            Route::get('/fiscal-periods', [FiscalPeriodController::class, 'index']);
            Route::get('/journals', [JournalController::class, 'index']);
            Route::get('/journals/{id}', [JournalController::class, 'show']);
            Route::get('/recurring-journals', [RecurringJournalController::class, 'index']);
            Route::get('/contacts', [ContactController::class, 'index']);
            Route::get('/documents', [DocumentController::class, 'index']);
            Route::get('/reports/profit-loss', [ReportController::class, 'profitLoss']);
            Route::get('/reports/balance-sheet', [ReportController::class, 'balanceSheet']);
            Route::get('/reports/trial-balance', [ReportController::class, 'trialBalance']);
            Route::get('/reports/general-ledger', [ReportController::class, 'generalLedger']);
            Route::get('/reports/cash-flow', [ReportController::class, 'cashFlow']);
            Route::get('/reports/{report}/export', [ReportController::class, 'export']);
            Route::get('/streams/feed', [StreamController::class, 'feed']);
            Route::get('/billing/status', [BillingController::class, 'status']);
            Route::get('/ai/jobs', [AiController::class, 'indexJobs']);
            Route::patch('/tenants/preferences', [AuthTenantController::class, 'updatePreferences']);

            Route::middleware('throttle:ledger-ai')->group(function (): void {
                Route::post('/ai/extract-receipt', [AiController::class, 'extractReceipt']);
                Route::post('/ai/ask-ledger', [AiController::class, 'askLedger']);
            });

            // Accounting & Ledger mutation routes (owner, accountant only)
            Route::middleware('tenant.role:owner,accountant')->group(function (): void {
                Route::post('/accounts', [AccountController::class, 'store']);
                Route::post('/fiscal-periods/{periodYm}/close', [FiscalPeriodController::class, 'close']);

                Route::post('/journals', [JournalController::class, 'store']);
                Route::put('/journals/{id}', [JournalController::class, 'update']);
                Route::delete('/journals/{id}', [JournalController::class, 'destroy']);
                Route::post('/journals/{id}/reverse', [JournalController::class, 'reverse']);

                Route::post('/recurring-journals', [RecurringJournalController::class, 'store']);
                Route::patch('/recurring-journals/{id}', [RecurringJournalController::class, 'update']);
                Route::delete('/recurring-journals/{id}', [RecurringJournalController::class, 'destroy']);
                Route::post('/recurring-journals/{id}/run', [RecurringJournalController::class, 'run']);

                Route::post('/contacts', [ContactController::class, 'store']);
                Route::post('/documents', [DocumentController::class, 'store']);
                Route::post('/documents/{id}/post', [DocumentController::class, 'post']);
                Route::post('/documents/{id}/payments', [DocumentController::class, 'recordPayment']);

                Route::get('/streams/rules', [StreamController::class, 'listRules']);
                Route::post('/streams/rules', [StreamController::class, 'storeRule']);
                Route::post('/streams/rules/sync-defaults', [StreamController::class, 'syncStarterRules']);

                Route::get('/streams/subscriptions', [StreamController::class, 'listSubscriptions']);
                Route::post('/streams/subscriptions', [StreamController::class, 'storeSubscription']);
                Route::patch('/streams/subscriptions/{id}', [StreamController::class, 'updateSubscription']);
                Route::delete('/streams/subscriptions/{id}', [StreamController::class, 'destroySubscription']);
                Route::post('/streams/outbox/dispatch', [StreamController::class, 'dispatchOutbox']);
                Route::post('/streams/outbox/{id}/retry', [StreamController::class, 'retryOutbox']);

                Route::post('/streams/simulate', [StreamController::class, 'simulateEvent']);

                Route::post('/ai/categorize-transactions', [AiController::class, 'categorizeTransactions'])
                    ->middleware('throttle:ledger-ai');
                Route::post('/ai/jobs/{id}/approve', [AiController::class, 'approveJob']);
                Route::post('/ai/jobs/{id}/reject', [AiController::class, 'rejectJob']);
            });

            // Owner-only security & period unlock routes (HMAC secret rotation & reopening locked periods)
            Route::middleware('tenant.role:owner')->group(function (): void {
                Route::post('/fiscal-periods/{periodYm}/reopen', [FiscalPeriodController::class, 'reopen']);
                Route::get('/streams/sources', [StreamController::class, 'listSources']);
                Route::post('/streams/sources', [StreamController::class, 'storeSource']);
            });
        });
    });
});
