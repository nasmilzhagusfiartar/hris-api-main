<?php

namespace App\Console\Commands;

use App\Models\JobInformation;
use Illuminate\Console\Command;

class FixMultipliedSalariesCommand extends Command
{
    protected $signature = 'salaries:fix-multiplied {--dry-run : Preview changes without updating the database} {--threshold=100000000 : Salary threshold above which values are divided by 100}';

    protected $description = 'Fix employee monthly_salary values accidentally multiplied by 100 on edit (never touches paid payrolls)';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $threshold = (float) $this->option('threshold');

        $records = JobInformation::with('employee.user')
            ->where('monthly_salary', '>', $threshold)
            ->orderBy('id')
            ->get();

        if ($records->isEmpty()) {
            $this->info('No job_information records found above threshold.');

            return self::SUCCESS;
        }

        $updated = 0;
        foreach ($records as $job) {
            $before = (float) $job->monthly_salary;
            $after = $before;
            while ($after > $threshold) {
                $after = round($after / 100, 2);
            }

            $name = $job->employee?->user?->name ?? ('Employee #'.$job->employee_id);
            $this->line(sprintf(
                '[%s] %s: %s -> %s',
                $dryRun ? 'DRY-RUN' : 'FIXED',
                $name,
                number_format($before, 2, '.', ','),
                number_format($after, 2, '.', ',')
            ));

            if (! $dryRun) {
                $job->update(['monthly_salary' => $after]);
                $updated++;
            }
        }

        $this->info($dryRun
            ? "Dry-run complete. {$records->count()} record(s) would be updated. Paid payrolls are untouched."
            : "Updated {$updated} record(s). Paid payrolls were untouched.");

        return self::SUCCESS;
    }
}
