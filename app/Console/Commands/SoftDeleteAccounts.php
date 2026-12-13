<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\UserAccountLifecycleService;
use Illuminate\Console\Command;

class SoftDeleteAccounts extends Command
{
    protected $signature = 'accounts:soft-delete
        {--email=* : Email address(es) to soft delete}
        {--orphans : Also soft-delete users whose employee profile is already soft-deleted}
        {--reason=Soft deleted via CLI command : Reason recorded in audit log}';

    protected $description = 'Soft-delete specified user accounts (and their employee profiles) via application service';

    public function handle(UserAccountLifecycleService $lifecycle): int
    {
        $emails = array_values(array_filter(array_map(
            static fn ($e): string => strtolower(trim((string) $e)),
            (array) $this->option('email')
        )));
        $includeOrphans = (bool) $this->option('orphans');

        if (empty($emails) && ! $includeOrphans) {
            $this->error('Specify at least one --email option or --orphans.');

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

        if ($includeOrphans) {
            $orphans = User::query()
                ->whereHas('employeeProfile', fn ($q) => $q->onlyTrashed())
                ->get();

            foreach ($orphans as $orphan) {
                if ($orphan->hasRole('super-admin')) {
                    $this->warn("Skipped protected super-admin orphan: #{$orphan->id} {$orphan->email}");
                    continue;
                }
                if ($lifecycle->softDeleteAccount($orphan, $reason, ['source' => 'cli:accounts:soft-delete:orphans'])) {
                    $deletedCount++;
                    $this->info("Soft-deleted orphan user: #{$orphan->id} {$orphan->name} ({$orphan->email})");
                }
            }
        }

        $this->info("Done. Total newly soft-deleted: {$deletedCount}");

        return self::SUCCESS;
    }
}
