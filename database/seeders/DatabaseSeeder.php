<?php

namespace Database\Seeders;

use App\Services\Ledger\DemoWorkspaceSeederService;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        app(DemoWorkspaceSeederService::class)->ensureDemoWorkspaces();
    }
}
