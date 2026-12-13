<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\UserAccountLifecycleService;
use Illuminate\Console\Command;

class SoftDeleteAccounts extends Command
{
    protected $signature = 'accounts:soft-delete
        {--email=* : Email address(es) to soft delete}
        {--reason=Soft deleted via CLI command : Reason recorded in audit log}';

    protected $description = 'Soft-delete specified user accounts (and their employee profiles) via application service';

    public function handle(UserAccountLifecycleService $lifecycle): int
    {
        $emails = array_values(array_filter(array_map(
            static fn ($e): string => strtolower(trim((string) $e)),
            (array) $this->option('email')
        )));

        if (empty($emails)) {
            $this->error('Specify at least one --email option.');

            return self::FAILURE;
        }

        $reason = (string) $this->option('reason');
        $deletedCount = 0;

        foreach ($emails as $email) {
            $user = User::withTrashed()->whereRaw('LOWER(email) = ?', [$email])->first();
            if (! $user) {
                $this->warn("User not found: {$email}");
                continue;
            }
            if ($user->hasRole('super-admin')) {
                $this->warn("Skipped protected super-admin account: #{$user->id} {$user->email}");
                continue;
            }
            if ($user->trashed()) {
                $this->line("Already soft-deleted: #{$user->id} {$user->email}");
                continue;
            }

            if ($lifecycle->softDeleteAccount($user, $reason, ['source' => 'cli:accounts:soft-delete'])) {
                $deletedCount++;
                $this->info("Soft-deleted: #{$user->id} {$user->name} ({$user->email})");
            }
        }

        $this->info("Done. Total newly soft-deleted: {$deletedCount}");

        return self::SUCCESS;
    }
}
