<?php

namespace App\Services;

use App\Models\DnsMonitorSnapshot;

class DomainDnsService
{
    /**
     * Optional fake record fetcher for deterministic tests (zero live internet):
     * fn(string $domain): array{A: array, AAAA: array, MX: array, NS: array, TXT: array}
     *
     * @var (callable(string): array<string, array<int, array<string, mixed>>>)|null
     */
    private static $customRecordFetcher = null;

    public function __construct(
        private PublicDomainValidator $domainValidator
    ) {}

    public static function setRecordFetcher(?callable $fetcher): void
    {
        self::$customRecordFetcher = $fetcher;
    }

    /**
     * Resolve public IPv4/IPv6 addresses for a domain with strict anti-SSRF validation.
     *
     * @return array{domain: string, ip: ?string, ips: array<int, string>}
     */
    public function resolvePublicIp(string $rawDomain): array
    {
        $domain = $this->domainValidator->validateAndNormalize($rawDomain);
        $records = $this->fetchAllRecords($domain);

        $ips = [];
        foreach ($records['A'] as $rec) {
            $ip = (string) ($rec['data'] ?? '');
            if ($this->isPublicIp($ip)) {
                $ips[] = $ip;
            }
        }
        foreach ($records['AAAA'] as $rec) {
            $ip = (string) ($rec['data'] ?? '');
            if ($this->isPublicIp($ip)) {
                $ips[] = $ip;
            }
        }

        $ips = array_values(array_unique($ips));

        return [
            'domain' => $domain,
            'ip' => $ips[0] ?? null,
            'ips' => $ips,
        ];
    }

    /**
     * Fetch A, AAAA, MX, NS, TXT records for a validated public domain.
     *
     * @return array<string, array<int, array<string, mixed>>>
     */
    public function fetchAllRecords(string $domain): array
    {
        if (self::$customRecordFetcher !== null) {
            $raw = (self::$customRecordFetcher)($domain);

            return [
                'A' => array_values($raw['A'] ?? []),
                'AAAA' => array_values($raw['AAAA'] ?? []),
                'MX' => array_values($raw['MX'] ?? []),
                'NS' => array_values($raw['NS'] ?? []),
                'TXT' => array_values($raw['TXT'] ?? []),
            ];
        }

        $result = [
            'A' => [],
            'AAAA' => [],
            'MX' => [],
            'NS' => [],
            'TXT' => [],
        ];

        $aRecords = @dns_get_record($domain, DNS_A);
        if (is_array($aRecords)) {
            foreach ($aRecords as $rec) {
                $ip = (string) ($rec['ip'] ?? '');
                if ($this->isPublicIp($ip)) {
                    $result['A'][] = ['type' => 'A', 'data' => $ip, 'TTL' => (int) ($rec['ttl'] ?? 300)];
                }
            }
        }

        // Fallback to gethostbynamel if dns_get_record returned empty (e.g. CNAME chain)
        if (empty($result['A'])) {
            $fallbackIps = @gethostbynamel($domain);
            if (is_array($fallbackIps)) {
                foreach ($fallbackIps as $ip) {
                    if ($this->isPublicIp((string) $ip)) {
                        $result['A'][] = ['type' => 'A', 'data' => (string) $ip, 'TTL' => 300];
                    }
                }
            }
        }

        $aaaaRecords = @dns_get_record($domain, DNS_AAAA);
        if (is_array($aaaaRecords)) {
            foreach ($aaaaRecords as $rec) {
                $ip = (string) ($rec['ipv6'] ?? '');
                if ($this->isPublicIp($ip)) {
                    $result['AAAA'][] = ['type' => 'AAAA', 'data' => $ip, 'TTL' => (int) ($rec['ttl'] ?? 300)];
                }
            }
        }

        $mxRecords = @dns_get_record($domain, DNS_MX);
        if (is_array($mxRecords)) {
            foreach ($mxRecords as $rec) {
                if (! empty($rec['target'])) {
                    $pri = isset($rec['pri']) ? $rec['pri'].' ' : '';
                    $result['MX'][] = ['type' => 'MX', 'data' => $pri.$rec['target'], 'TTL' => (int) ($rec['ttl'] ?? 300)];
                }
            }
        }

        $nsRecords = @dns_get_record($domain, DNS_NS);
        if (is_array($nsRecords)) {
            foreach ($nsRecords as $rec) {
                if (! empty($rec['target'])) {
                    $result['NS'][] = ['type' => 'NS', 'data' => (string) $rec['target'], 'TTL' => (int) ($rec['ttl'] ?? 300)];
                }
            }
        }

        $txtRecords = @dns_get_record($domain, DNS_TXT);
        if (is_array($txtRecords)) {
            foreach ($txtRecords as $rec) {
                if (! empty($rec['txt'])) {
                    $result['TXT'][] = ['type' => 'TXT', 'data' => (string) $rec['txt'], 'TTL' => (int) ($rec['ttl'] ?? 300)];
                }
            }
        }

        return $result;
    }

    /**
     * Refresh and persist a DNS snapshot for a single domain.
     */
    public function refreshSnapshot(string $rawDomain): DnsMonitorSnapshot
    {
        $domain = $this->domainValidator->validateAndNormalize($rawDomain);

        try {
            $records = $this->fetchAllRecords($domain);
            $primaryIp = $records['A'][0]['data'] ?? ($records['AAAA'][0]['data'] ?? null);

            return DnsMonitorSnapshot::updateOrCreate(
                ['domain' => $domain],
                [
                    'resolved_ip' => $primaryIp,
                    'records' => $records,
                    'status' => 'ready',
                    'error_message' => null,
                    'last_checked_at' => now(),
                ]
            );
        } catch (\Throwable $e) {
            return DnsMonitorSnapshot::updateOrCreate(
                ['domain' => $domain],
                [
                    'status' => 'failed',
                    'error_message' => 'DNS lookup failed.',
                    'last_checked_at' => now(),
                ]
            );
        }
    }

    private function isPublicIp(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        return filter_var(
            $ip,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
        ) !== false;
    }
}
