<?php

namespace App\Http\Controllers;

use App\Helpers\ResponseHelper;
use App\Jobs\RefreshDnsMonitorJob;
use App\Models\DnsMonitorSnapshot;
use App\Models\MonitoredDomain;
use App\Services\DomainDnsService;
use App\Services\PublicDomainValidator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Spatie\Permission\Middleware\RoleMiddleware;

class DnsMonitorController extends Controller implements HasMiddleware
{
    public function __construct(
        private DomainDnsService $dnsService,
        private PublicDomainValidator $domainValidator
    ) {}

    public static function middleware(): array
    {
        return [
            new Middleware(PermissionMiddleware::using(['cti.brand-protection.view']), only: ['index', 'refresh', 'resolveIp']),
            new Middleware(RoleMiddleware::using(['super-admin|security']), only: ['index', 'refresh', 'resolveIp']),
        ];
    }

    /**
     * GET /api/v1/cti/dns-monitor
     * Returns cached DNS snapshots immediately; queues background refresh for unchecked domains.
     */
    public function index(Request $request): JsonResponse
    {
        try {
            $activeDomains = MonitoredDomain::active()
                ->orderByDesc('is_primary')
                ->orderBy('domain')
                ->get(['id', 'domain', 'label', 'is_primary']);

            $domainList = $activeDomains->pluck('domain')->map(fn ($d) => strtolower($d))->all();
            $snapshots = DnsMonitorSnapshot::whereIn('domain', $domainList)
                ->get()
                ->keyBy(fn ($s) => strtolower($s->domain));

            $domainsToRefresh = [];
            $items = [];

            foreach ($activeDomains as $dom) {
                $key = strtolower($dom->domain);
                $snap = $snapshots->get($key);

                if (! $snap) {
                    $snap = DnsMonitorSnapshot::create([
                        'domain' => $key,
                        'records' => ['A' => [], 'AAAA' => [], 'MX' => [], 'NS' => [], 'TXT' => []],
                        'status' => 'checking',
                    ]);
                    $domainsToRefresh[] = $key;
                }

                $items[] = [
                    'domain' => $dom->domain,
                    'label' => $dom->label,
                    'is_primary' => (bool) $dom->is_primary,
                    'resolved_ip' => $snap->resolved_ip,
                    'records' => $snap->records ?: ['A' => [], 'AAAA' => [], 'MX' => [], 'NS' => [], 'TXT' => []],
                    'status' => $snap->status ?: 'idle',
                    'error' => $snap->error_message,
                    'last_checked_at' => $snap->last_checked_at?->toIso8601String(),
                ];
            }

            if (! empty($domainsToRefresh)) {
                RefreshDnsMonitorJob::dispatch($domainsToRefresh);
            }

            return ResponseHelper::jsonResponse(true, 'DNS monitor snapshots retrieved successfully', $items, 200);
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    /**
     * POST /api/v1/cti/dns-monitor/refresh
     * Marks target domain(s) as 'checking' and queues a background DNS refresh job.
     */
    public function refresh(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'domain' => ['nullable', 'string', 'max:255'],
        ]);

        try {
            if (! empty($validated['domain'])) {
                $targetDomains = [strtolower(trim($validated['domain']))];
            } else {
                $targetDomains = MonitoredDomain::active()
                    ->pluck('domain')
                    ->map(fn ($d) => strtolower($d))
                    ->all();
            }

            foreach ($targetDomains as $d) {
                DnsMonitorSnapshot::updateOrCreate(
                    ['domain' => $d],
                    ['status' => 'checking', 'error_message' => null]
                );
            }

            if (! empty($targetDomains)) {
                RefreshDnsMonitorJob::dispatch($targetDomains);
            }

            return ResponseHelper::jsonResponse(true, 'DNS refresh queued successfully', [
                'queued_domains' => $targetDomains,
                'status' => 'checking',
            ], 202);
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    /**
     * GET /api/v1/cti/resolve-ip?domain=...
     * Resolves public IP strictly for registered Monitored Domains (or their subdomains) with anti-SSRF protection.
     */
    public function resolveIp(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'domain' => ['required', 'string', 'max:255'],
        ]);

        try {
            $normalized = $this->domainValidator->validateAndNormalize($validated['domain']);

            $monitoredDomains = MonitoredDomain::active()
                ->pluck('domain')
                ->map(fn ($d) => strtolower(trim((string) $d)))
                ->filter()
                ->all();

            $isAllowed = false;
            foreach ($monitoredDomains as $monitored) {
                if ($normalized === $monitored || str_ends_with($normalized, '.'.$monitored)) {
                    $isAllowed = true;
                    break;
                }
            }

            if (! $isAllowed) {
                return ResponseHelper::jsonResponse(
                    false,
                    'Only registered monitored domains or their subdomains can be resolved.',
                    ['errors' => ['domain' => ['Only registered monitored domains or their subdomains can be resolved.']]],
                    422
                );
            }

            $resolved = $this->dnsService->resolvePublicIp($normalized);

            // Persist resolved IP in snapshot if already tracked
            DnsMonitorSnapshot::where('domain', $resolved['domain'])
                ->update([
                    'resolved_ip' => $resolved['ip'],
                    'last_checked_at' => now(),
                ]);

            return ResponseHelper::jsonResponse(true, 'Domain IP resolved successfully', $resolved, 200);
        } catch (ValidationException $e) {
            return ResponseHelper::jsonResponse(false, $e->getMessage(), ['errors' => $e->errors()], 422);
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }
}
