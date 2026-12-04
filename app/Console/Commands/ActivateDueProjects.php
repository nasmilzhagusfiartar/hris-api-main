<?php

namespace App\Console\Commands;

use App\Models\Project;
use App\Services\MfaAuditLogger;
use Illuminate\Console\Command;

class ActivateDueProjects extends Command
{
    protected $signature = 'projects:activate-due';

    protected $description = 'Automatically transition planned projects whose start_date <= today to ongoing.';

    public function handle(MfaAuditLogger $auditLogger): int
    {
        $today = now('Asia/Jakarta')->toDateString();

        $dueProjects = Project::query()
            ->where('status', 'planned')
            ->whereDate('start_date', '<=', $today)
            ->get();

        $count = 0;
        foreach ($dueProjects as $project) {
            $project->update([
                'status' => 'ongoing',
                'started_at' => $project->started_at ?? now(),
            ]);

            $auditLogger->log('project_started', null, null, [
                'project_id' => $project->id,
                'project_name' => $project->name,
                'store_id' => $project->store_id,
                'trigger' => 'scheduled_command',
                'start_date' => $project->start_date?->format('Y-m-d'),
            ], 200);

            $count++;
        }

        $this->info("Activated {$count} due project(s).");

        return self::SUCCESS;
    }
}
