<?php

namespace App\Helpers;

class IpReputationHelper
{
    /**
     * Return true only if the IP address is a valid, globally routable public IPv4/IPv6 address
     * (excludes private ranges 10/8, 172.16/12, 192.168/16, loopback 127/8 & ::1, link-local, etc.).
     */
    public static function isPublicIp(?string $ip): bool
    {
        if (! is_string($ip)) {
            return false;
        }

        $trimmed = trim($ip);
        if ($trimmed === '') {
            return false;
        }

        return filter_var(
            $trimmed,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
        ) !== false;
    }

    /**
     * Build external reputation lookup URLs for public IPs without making any outbound API call.
     *
     * @return array{abuseipdb: string, virustotal: string}|null
     */
    public static function linksFor(?string $ip): ?array
    {
        if (! self::isPublicIp($ip)) {
            return null;
        }

        $encoded = rawurlencode(trim((string) $ip));

        return [
            'abuseipdb' => "https://www.abuseipdb.com/check/{$encoded}",
            'virustotal' => "https://www.virustotal.com/gui/ip-address/{$encoded}",
        ];
    }
}
