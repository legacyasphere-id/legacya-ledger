<?php

use Illuminate\Support\Facades\Artisan;

Artisan::command('ledger:health', function (): void {
    $this->info('Legacya Ledger OK');
});
