<?php

namespace App\Services;

use App\Helpers\AuditCategoryHelper;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class AuditLogger
{
    public const ACCESS_DENIED_DEDUP_SECONDS = 300; // 5 minutes

    private const SENSITIVE_QUERY_FRAGMENTS = [
        'token',
        'password',
        'passwd',
        'signature',
        'sig',
        'secret',
        'api_key',
        'apikey',
        'otp',
        'auth',
        'cookie',
        'key',
        'code',
    ];

    /**
     * Record an access_denied event (401/403 or scoped-404 IDOR attempt) with
     * 5-minute deduplication per (user|ip + path + status) and sanitized URI.
     *
     * @param  array<string, mixed>  $meta
     */
    public static function accessDenied(
        Request $request,
        ?User $actor = null,
        int $statusCode = 403,
        array $meta = []
    ): void {
        $path = '/'.ltrim($request->path(), '/');
        $pathLower = strtolower($path);

        foreach (['/api/v1/health', '/sanctum/csrf-cookie', '/refresh-token'] as $ignored) {
            if (str_contains($pathLower, $ignored)) {
                return;
            }
        }

        if (! Schema::hasTable('audit_logs')) {
            return;
        }

        try {
            $resolvedActor = $actor ?? $request->user();
            $ipAddress = $request->ip() ?: '127.0.0.1';

            // Anti-flood: max 1 entry per 5 minutes for same (user_id or ip) + path + status
            $subjectKey = $resolvedActor ? 'u:'.$resolvedActor->id : 'ip:'.$ipAddress;
            $dedupKey = 'audit:access_denied:'.sha1("{$subjectKey}|{$pathLower}|{$statusCode}");
            if (! Cache::add($dedupKey, 1, self::ACCESS_DENIED_DEDUP_SECONDS)) {
                return;
            }

            $sanitizedUri = self::sanitizeUri($request);
            $method = strtoupper($request->method());

            $content = [
                'ip_address' => $ipAddress,
                'uri' => $sanitizedUri,
                'method' => $method,
                'controller_action' => (string) ($request->route()?->getActionName() ?: ''),
                'headers' => [
                    'user-agent' => (string) ($request->userAgent() ?: ''),
                ],
                'payload' => [],
                'response_status' => $statusCode,
                'mfa_event' => 'access_denied',
                'mfa_meta' => $meta,
                'user' => $resolvedActor ? [
                    'id' => $resolvedActor->id,
                    'name' => $resolvedActor->name,
                    'email' => $resolvedActor->email,
                ] : null,
            ];

            DB::table('audit_logs')->insert([
                'uuid' => (string) Str::uuid(),
                'type' => 'request',
                'event' => 'access_denied',
                'category' => AuditCategoryHelper::AUTH,
                'user_id' => $resolvedActor?->id,
                'method' => $method,
                'uri' => Str::limit($sanitizedUri, 500, ''),
                'response_status' => $statusCode,
                'content' => json_encode($content),
                'created_at' => now('UTC')->format('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable) {
            // Never disrupt API responses if audit logging fails
        }
    }

    /**
     * Build URI with sensitive query parameters (token, password, signature, etc.) stripped.
     */
    public static function sanitizeUri(Request $request): string
    {
        $path = '/'.ltrim($request->path(), '/');
        $query = $request->query();
        if (empty($query)) {
            return $path;
        }

        $safeParams = [];
        foreach ($query as $key => $val) {
            $keyLower = strtolower((string) $key);
            $isSensitive = false;
            foreach (self::SENSITIVE_QUERY_FRAGMENTS as $fragment) {
                if (str_contains($keyLower, $fragment)) {
                    $isSensitive = true;
                    break;
                }
            }
            if (! $isSensitive) {
                $safeParams[$key] = $val;
            }
        }

        if (empty($safeParams)) {
            return $path;
        }

        return Str::limit($path.'?'.http_build_query($safeParams), 500, '');
    }
}
