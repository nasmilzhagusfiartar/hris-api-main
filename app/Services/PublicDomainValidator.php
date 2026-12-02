<?php

namespace App\Services;

use Illuminate\Validation\ValidationException;

class PublicDomainValidator
{
    private const BLOCKED_TLDS = [
        'local',
        'localhost',
        'internal',
        'lan',
        'localdomain',
        'intranet',
        'corp',
        'home',
        'arpa',
        'example',
        'invalid',
        'test',
    ];

    /**
     * Optional custom DNS resolver for deterministic testing: fn(string $domain): array<int, string>
     *
     * @var (callable(string): array<int, string>)|null
     */
    private static $customDnsResolver = null;

    /**
     * @param  (callable(string): array<int, string>)|null  $resolver
     */
    public static function setDnsResolver(?callable $resolver): void
    {
        self::$customDnsResolver = $resolver;
    }

    /**
     * Normalize and strictly validate that the input is a safe public FQDN (anti-SSRF).
     *
     * @throws ValidationException
     */
    public function validateAndNormalize(string $rawInput): string
    {
        $raw = trim($rawInput);

        if ($raw === '') {
            throw ValidationException::withMessages([
                'domain' => ['Nama domain wajib diisi.'],
            ]);
        }

        // Reject whitespace, protocols, paths, ports, query strings, wildcards, credentials
        if (preg_match('/\s/', $raw)
            || str_contains($raw, '://')
            || str_contains($raw, '/')
            || str_contains($raw, ':')
            || str_contains($raw, '?')
            || str_contains($raw, '#')
            || str_contains($raw, '@')
            || str_contains($raw, '*')
        ) {
            throw ValidationException::withMessages([
                'domain' => ['Masukkan nama domain saja tanpa protokol (http/https), path, port, atau spasi (contoh: example.com).'],
            ]);
        }

        $domain = rtrim(strtolower($raw), '.');

        // Reject IPv4 or IPv6 literals
        if (filter_var($domain, FILTER_VALIDATE_IP) !== false) {
            throw ValidationException::withMessages([
                'domain' => ['Alamat IP tidak diperbolehkan. Masukkan nama domain publik yang valid.'],
            ]);
        }

        // Reject localhost explicitly
        if ($domain === 'localhost' || str_ends_with($domain, '.localhost')) {
            throw ValidationException::withMessages([
                'domain' => ['Domain lokal (localhost) tidak diperbolehkan.'],
            ]);
        }

        // Strict FQDN regex: max 253 chars, valid labels, must contain a dot, public TLD >= 2 alpha chars
        if (strlen($domain) > 253
            || ! str_contains($domain, '.')
            || ! preg_match('/^(?!-)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $domain)
        ) {
            throw ValidationException::withMessages([
                'domain' => ['Format domain tidak valid. Gunakan domain publik dengan TLD valid (contoh: herointiputra.com).'],
            ]);
        }

        // Reject internal/local TLDs
        $parts = explode('.', $domain);
        $tld = end($parts);
        if (in_array($tld, self::BLOCKED_TLDS, true)) {
            throw ValidationException::withMessages([
                'domain' => ["TLD internal/lokal (.{$tld}) tidak diperbolehkan untuk monitoring."],
            ]);
        }

        // Resolve DNS and reject private / loopback / link-local / reserved IPs
        $ips = $this->resolveIps($domain);
        foreach ($ips as $ip) {
            if (! $this->isPublicIp($ip)) {
                throw ValidationException::withMessages([
                    'domain' => ['Domain mengarah ke alamat IP privat/loopback/internal dan ditolak demi keamanan.'],
                ]);
            }
        }

        return $domain;
    }

    /**
     * Resolve IPv4 and IPv6 addresses for the domain.
     *
     * @return array<int, string>
     */
    private function resolveIps(string $domain): array
    {
        if (self::$customDnsResolver !== null) {
            return (self::$customDnsResolver)($domain);
        }

        $ips = [];

        $aRecords = @dns_get_record($domain, DNS_A);
        if (is_array($aRecords)) {
            foreach ($aRecords as $rec) {
                if (! empty($rec['ip'])) {
                    $ips[] = (string) $rec['ip'];
                }
            }
        }

        $aaaaRecords = @dns_get_record($domain, DNS_AAAA);
        if (is_array($aaaaRecords)) {
            foreach ($aaaaRecords as $rec) {
                if (! empty($rec['ipv6'])) {
                    $ips[] = (string) $rec['ipv6'];
                }
            }
        }

        return array_values(array_unique($ips));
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
