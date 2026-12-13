<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class PruneAuditLogsCommand extends Command
{
    protected $signature = 'audit-logs:prune {--days= : Override retention days from config}';

    protected $description = 'Prune audit_logs records older than the configured retention period.';

    public function handle(): int
    {
        if (! Schema::hasTable('audit_logs')) {
            $this->info('Table audit_logs does not exist.');

            return self::SUCCESS;
        }

        $daysOpt = $this->option('days');
        $days = $daysOpt !== null && is_numeric($daysOpt)
            ? max(1, (int) $daysOpt)
            : max(1, (int) config('audit.retention_days', 365));

        $cutoff = now('UTC')->subDays($days)->format('Y-m-d H:i:s');

        $deleted = DB::table('audit_logs')
            ->where('created_at', '<', $cutoff)
            ->delete();

        Log::info("audit-logs:prune deleted {$deleted} record(s) older than {$days} day(s) (cutoff UTC: {$cutoff}).");
        $this->info("Pruned {$deleted} audit log record(s) older than {$days} day(s).");

        return self::SUCCESS;
    }
}
