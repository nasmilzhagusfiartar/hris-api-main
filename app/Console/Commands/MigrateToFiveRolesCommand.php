<?php

namespace App\Console\Commands;

use App\Services\RoleMigrationService;
use Illuminate\Console\Command;

class MigrateToFiveRolesCommand extends Command
{
    protected $signature = 'rbac:migrate-to-five-roles {--emails=admin@gmail.com,milzha@gmail.com,security@gmail.com}';

    protected $description = 'Migrate selected super-admin/security accounts to admin role for 5-role consolidation.';

    public function handle(RoleMigrationService $migrationService): int
    {
        $raw = (string) $this->option('emails');
        $emails = array_values(array_filter(array_map('trim', explode(',', $raw))));

        $migrated = $migrationService->migrateUsersToAdmin($emails);

        if (empty($migrated)) {
            $this->info('No matching accounts were migrated.');

            return self::SUCCESS;
        }

        foreach ($migrated as $entry) {
            $prev = implode(',', $entry['previous_roles']);
            $this->line("Migrated #{$entry['id']} {$entry['name']} <{$entry['email']}> ({$prev} -> admin)");
        }

        $this->info('Migrated '.count($migrated).' user(s) to admin and cleared Spatie permission cache.');

        return self::SUCCESS;
    }
}
