<?php

namespace App\Console\Commands;

use App\Services\AccountStatusService;
use Illuminate\Console\Command;

class DeactivateAccountsCommand extends Command
{
    protected $signature = 'account:deactivate {--emails=milzha@gmail.com,security@gmail.com,superadmin@gmail.com} {--reason=Redundant admin account deactivated}';

    protected $description = 'Deactivate specified user accounts (is_active=false), revoke tokens, and log to audit_logs.';

    public function handle(AccountStatusService $service): int
    {
        $emails = array_values(array_filter(array_map('trim', explode(',', (string) $this->option('emails')))));
        $reason = (string) $this->option('reason');

        $deactivated = $service->deactivateByEmails($emails, $reason);

        if (empty($deactivated)) {
            $this->info('No matching accounts were found.');

            return self::SUCCESS;
        }

        foreach ($deactivated as $acc) {
            $this->line("Deactivated #{$acc['id']} {$acc['name']} <{$acc['email']}> (tokens revoked)");
        }

        $this->info('Deactivated '.count($deactivated).' account(s).');

        return self::SUCCESS;
    }
}
