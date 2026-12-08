<?php

use App\Http\Controllers\Api\V1\AccountController;
use App\Http\Controllers\Api\V1\AiController;
use App\Http\Controllers\Api\V1\AuthTenantController;
use App\Http\Controllers\Api\V1\ContactController;
use App\Http\Controllers\Api\V1\DashboardController;
use App\Http\Controllers\Api\V1\DocumentController;
use App\Http\Controllers\Api\V1\FiscalPeriodController;
use App\Http\Controllers\Api\V1\JournalController;
use App\Http\Controllers\Api\V1\ReportController;
use App\Http\Controllers\Api\V1\StreamController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    Route::get('/health', static fn () => response()->json([
        'status' => 'ok',
        'service' => 'legacya-ledger',
    ]));

    // Auth & Demo Bootstrap
    Route::post('/auth/login', [AuthTenantController::class, 'login']);
    Route::post('/auth/demo-session', [AuthTenantController::class, 'demoSession']);

    // Cross-Project Signed Event Stream Consumer (HMAC-SHA256 + +-5m replay guard)
    Route::post('/streams/events', [StreamController::class, 'ingest'])
        ->middleware('stream.hmac');

    // Authenticated routes (user-level)
    Route::middleware('auth:sanctum')->group(function (): void {
        Route::get('/auth/me', [AuthTenantController::class, 'me']);
        Route::get('/tenants', [AuthTenantController::class, 'indexTenants']);
        Route::post('/tenants', [AuthTenantController::class, 'storeTenant']);

        // Tenant-isolated business routes (enforces X-Tenant-Id + active TenantMembership)
        Route::middleware('tenant')->group(function (): void {
            Route::get('/dashboard', [DashboardController::class, 'show']);

            // Chart of Accounts & Fiscal Periods
            Route::get('/accounts', [AccountController::class, 'index']);
            Route::post('/accounts', [AccountController::class, 'store']);
            Route::get('/fiscal-periods', [FiscalPeriodController::class, 'index']);
            Route::post('/fiscal-periods/{periodYm}/close', [FiscalPeriodController::class, 'close']);
            Route::post('/fiscal-periods/{periodYm}/reopen', [FiscalPeriodController::class, 'reopen']);

            // Immutable Double-Entry Journals
            Route::get('/journals', [JournalController::class, 'index']);
            Route::get('/journals/{id}', [JournalController::class, 'show']);
            Route::post('/journals', [JournalController::class, 'store']);
            Route::put('/journals/{id}', [JournalController::class, 'update']);
            Route::delete('/journals/{id}', [JournalController::class, 'destroy']);
            Route::post('/journals/{id}/reverse', [JournalController::class, 'reverse']);

            // Contacts & AR/AP Documents (Sales Invoices & Purchase Bills)
            Route::get('/contacts', [ContactController::class, 'index']);
            Route::post('/contacts', [ContactController::class, 'store']);
            Route::get('/documents', [DocumentController::class, 'index']);
            Route::post('/documents', [DocumentController::class, 'store']);
            Route::post('/documents/{id}/post', [DocumentController::class, 'post']);
            Route::post('/documents/{id}/payments', [DocumentController::class, 'recordPayment']);

            // Accurate-Grade Financial Reports
            Route::get('/reports/profit-loss', [ReportController::class, 'profitLoss']);
            Route::get('/reports/balance-sheet', [ReportController::class, 'balanceSheet']);
            Route::get('/reports/trial-balance', [ReportController::class, 'trialBalance']);
            Route::get('/reports/general-ledger', [ReportController::class, 'generalLedger']);
            Route::get('/reports/cash-flow', [ReportController::class, 'cashFlow']);

            // Event Stream Feed, Sources & Mapping Rules
            Route::get('/streams/feed', [StreamController::class, 'feed']);
            Route::get('/streams/sources', [StreamController::class, 'listSources']);
            Route::post('/streams/sources', [StreamController::class, 'storeSource']);
            Route::get('/streams/rules', [StreamController::class, 'listRules']);
            Route::post('/streams/rules', [StreamController::class, 'storeRule']);
            Route::post('/streams/simulate', [StreamController::class, 'simulateEvent']);

            // Gemini AI Extraction, Categorization, Review Queue & Copilot
            Route::get('/ai/jobs', [AiController::class, 'indexJobs']);
            Route::post('/ai/extract-receipt', [AiController::class, 'extractReceipt']);
            Route::post('/ai/categorize-transactions', [AiController::class, 'categorizeTransactions']);
            Route::post('/ai/ask-ledger', [AiController::class, 'askLedger']);
            Route::post('/ai/jobs/{id}/approve', [AiController::class, 'approveJob']);
            Route::post('/ai/jobs/{id}/reject', [AiController::class, 'rejectJob']);
        });
    });
});
