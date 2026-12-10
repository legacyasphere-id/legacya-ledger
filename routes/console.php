<?php

use App\Services\Ledger\RecurringJournalService;
use App\Services\Ledger\StreamOutboxDispatcherService;
use App\Services\Ledger\TenantOnboardingService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('ledger:health', function (): void {
    $this->info('Legacya Ledger OK');
});

Artisan::command('ledger:dispatch-outbox {--tenant=} {--limit=50}', function (StreamOutboxDispatcherService $dispatcher): int {
    $tenant = $this->option('tenant') ? (string) $this->option('tenant') : null;
    $limit = (int) ($this->option('limit') ?: 50);

    $stats = $dispatcher->dispatchDue($tenant, $limit);

    $this->info(sprintf(
        'Outbox dispatch complete: processed=%d delivered=%d retried=%d dead_lettered=%d skipped=%d',
        $stats['processed'],
        $stats['delivered'],
        $stats['retried'],
        $stats['dead_lettered'],
        $stats['skipped'],
    ));

    return 0;
})->purpose('Dispatch pending StreamOutbox events with HMAC-SHA256 signatures and exponential backoff');

Artisan::command('ledger:run-recurring {--date=} {--tenant=}', function (RecurringJournalService $recurring): int {
    $date = $this->option('date') ? (string) $this->option('date') : null;
    $tenant = $this->option('tenant') ? (string) $this->option('tenant') : null;

    $stats = $recurring->runDueTemplates($tenant, $date);

    $this->info(sprintf(
        'Recurring journals complete: processed=%d posted=%d failed=%d',
        $stats['processed'],
        $stats['posted'],
        $stats['failed'],
    ));

    foreach ($stats['errors'] as $err) {
        $this->warn($err);
    }

    return 0;
})->purpose('Post due recurring journal templates across open fiscal periods');

Artisan::command('ledger:sync-starter-rules {--tenant=}', function (TenantOnboardingService $onboarding): int {
    $tenant = $this->option('tenant') ? (string) $this->option('tenant') : null;
    $stats = $onboarding->syncAllTenantsStarterRules($tenant);

    $this->info(sprintf(
        'Starter stream rule sync complete: tenants_scanned=%d rules_inserted=%d',
        $stats['tenants_scanned'],
        $stats['rules_inserted'],
    ));

    return 0;
})->purpose('Idempotently backfill missing starter stream mapping rules across existing workspaces');

Schedule::command('ledger:dispatch-outbox')->everyMinute()->withoutOverlapping();
Schedule::command('ledger:run-recurring')->dailyAt('00:15')->withoutOverlapping();
