<?php

namespace App\Console\Commands;

use App\Services\RoleMigrationService;
use Illuminate\Console\Command;

class MigrateAdminToSuperAdminCommand extends Command
{
    protected $signature = 'rbac:migrate-admin-to-super-admin';

    protected $description = 'Migrate all users with the legacy admin role to super-admin, revoke active tokens, and log to audit_logs.';

    public function handle(RoleMigrationService $migrationService): int
    {
        $migrated = $migrationService->migrateAdminToSuperAdmin();

        if (empty($migrated)) {
            $this->info('No users with the legacy admin role were found.');

            return self::SUCCESS;
        }

        foreach ($migrated as $entry) {
            $this->line("Migrated #{$entry['id']} {$entry['name']} <{$entry['email']}> (admin -> super-admin)");
        }

        $this->info('Migrated '.count($migrated).' user(s) and cleared Spatie permission cache.');

        return self::SUCCESS;
    }
}
