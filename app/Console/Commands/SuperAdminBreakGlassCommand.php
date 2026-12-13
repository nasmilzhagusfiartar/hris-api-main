<?php

namespace App\Console\Commands;

use App\Services\AccountStatusService;
use Illuminate\Console\Command;

class SuperAdminBreakGlassCommand extends Command
{
    protected $signature = 'account:superadmin {--enable : Enable break-glass super-admin account} {--disable : Disable break-glass super-admin account and revoke tokens}';

    protected $description = 'Enable or disable the hidden break-glass super-admin account (CLI only).';

    public function handle(AccountStatusService $service): int
    {
        $enable = (bool) $this->option('enable');
        $disable = (bool) $this->option('disable');

        if ($enable === $disable) {
            $this->error('Please specify exactly one option: --enable or --disable.');

            return self::FAILURE;
        }

        $affected = $service->setSuperAdminActive($enable);

        if (empty($affected)) {
            $this->warn('No super-admin account found.');

            return self::FAILURE;
        }

        $verb = $enable ? 'Enabled' : 'Disabled';
        foreach ($affected as $acc) {
            $this->line("{$verb} super-admin #{$acc['id']} {$acc['name']} <{$acc['email']}>");
        }

        return self::SUCCESS;
    }
}
