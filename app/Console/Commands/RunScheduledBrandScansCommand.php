<?php

namespace App\Console\Commands;

use App\Exceptions\BrandScanConflictException;
use App\Interfaces\BrandScanRepositoryInterface;
use App\Models\MonitoredDomain;
use Illuminate\Console\Command;

class RunScheduledBrandScansCommand extends Command
{
    protected $signature = 'brand-scans:run-scheduled';

    protected $description = 'Dispatch brand protection scans for all active monitored domains in database';

    public function handle(BrandScanRepositoryInterface $brandScanRepository): int
    {
        $domains = MonitoredDomain::active()
            ->orderByDesc('is_primary')
            ->orderBy('domain')
            ->get();

        $dispatched = 0;
        $skipped = 0;

        foreach ($domains as $monitored) {
            try {
                $brandScanRepository->createScan($monitored->domain);
                $dispatched++;
            } catch (BrandScanConflictException) {
                $skipped++;
            }
        }

        $this->info("Scheduled brand scans dispatched: {$dispatched}, skipped (already running): {$skipped}.");

        return self::SUCCESS;
    }
}
