<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class PruneBreachChecksCommand extends Command
{
    protected $signature = 'breach-checks:prune {--days= : Override retention days}';

    protected $description = 'Prune email breach check history older than the configured retention period';

    public function handle(): int
    {
        if (! Schema::hasTable('breach_checks')) {
            $this->info('Table breach_checks does not exist.');

            return self::SUCCESS;
        }

        $days = $this->option('days') !== null
            ? max(1, (int) $this->option('days'))
            : max(1, (int) config('audit.breach_check_retention_days', 90));

        $cutoff = now()->subDays($days)->format('Y-m-d H:i:s');

        $deleted = DB::table('breach_checks')
            ->whereRaw('COALESCE(checked_at, created_at) < ?', [$cutoff])
            ->delete();

        Log::info('Pruned expired email breach check records', [
            'retention_days' => $days,
            'cutoff' => $cutoff,
            'deleted_count' => $deleted,
        ]);

        $this->info("Pruned {$deleted} breach_checks record(s) older than {$days} days.");

        return self::SUCCESS;
    }
}
