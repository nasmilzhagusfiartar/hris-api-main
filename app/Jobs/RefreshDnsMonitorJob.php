<?php

namespace App\Jobs;

use App\Services\DomainDnsService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class RefreshDnsMonitorJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 30;

    public int $tries = 1;

    /**
     * @param  array<int, string>  $domains
     */
    public function __construct(
        public array $domains
    ) {}

    public function handle(DomainDnsService $dnsService): void
    {
        foreach ($this->domains as $domain) {
            try {
                $dnsService->refreshSnapshot($domain);
            } catch (\Throwable) {
                // Continue refreshing remaining domains even if one fails validation/lookup
            }
        }
    }
}
