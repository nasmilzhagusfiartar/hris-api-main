<?php

namespace App\Http\Middleware;

use App\Services\EmployeeProfilePdfService;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\Exceptions\UnauthorizedException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class RecordAuditLog
{
    private const REDACTED_KEYS = [
        'password',
        'password_confirmation',
        'current_password',
        'new_password',
        'token',
        'access_token',
        'refresh_token',
        'mfa_token',
        'otp',
        'mfa_code',
        'totp_code',
        'verification_code',
        'recovery_code',
        'recovery_codes',
        'secret',
        'mfa_secret',
        'api_key',
        'authorization',
        'cookie',
    ];

    private const MASKED_KEYS = [
        'identity_number',
        'nik',
        'npwp',
        'bpjs_health_number',
        'bpjs_employment_number',
        'account_number',
    ];

    private const DENIED_GET_DEDUP_SECONDS = 300; // 5 minutes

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

    public function handle(Request $request, Closure $next): Response
    {
        $method = strtoupper($request->method());

        try {
            $response = $next($request);
        } catch (\Throwable $e) {
            if ($method === 'GET') {
                $exceptionStatus = $this->resolveDeniedExceptionStatus($e);
                if ($exceptionStatus !== null) {
                    $this->recordDeniedGet($request, $exceptionStatus);
                }
            }

            throw $e;
        }

        $status = $response->getStatusCode();

        // Record denied GET attempts (401/403 only; never 404 or successful GET/HEAD/OPTIONS)
        if ($method === 'GET') {
            if (in_array($status, [401, 403], true)) {
                $this->recordDeniedGet($request, $status);
            }

            return $response;
        }

        // Never record HEAD/OPTIONS or other non-mutating methods
        if (! in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            return $response;
        }

        $uri = $this->buildSanitizedUri($request);
        $uriLower = strtolower('/'.ltrim($request->path(), '/'));

        // Skip health checks, audit-log self-requests, and high-volume/low-value self-service noise
        $ignoredFragments = [
            '/api/v1/health',
            '/cti/audit-logs',
            '/attendances/check-in',
            '/attendances/check-out',
            '/logout',
            '/notifications/',
            '/refresh-token',
            '/sanctum/csrf-cookie',
        ];
        foreach ($ignoredFragments as $fragment) {
            if (str_contains($uriLower, $fragment)) {
                return $response;
            }
        }

        if (! Schema::hasTable('audit_logs')) {
            return $response;
        }

        try {
            $actor = $request->user();
            $isAuthOrMfaUri = str_contains($uriLower, '/mfa')
                || str_contains($uriLower, '/login')
                || str_contains($uriLower, '/2fa');

            // Combine input & file keys (without ever reading file contents)
            $rawPayload = $request->input();
            foreach ($request->allFiles() as $fileKey => $fileVal) {
                $rawPayload[$fileKey] = $fileVal;
            }
            $payload = $this->sanitizePayload($rawPayload, $isAuthOrMfaUri);

            $content = [
                'ip_address' => $request->ip() ?: '127.0.0.1',
                'uri' => $uri,
                'method' => $method,
                'controller_action' => (string) ($request->route()?->getActionName() ?: ''),
                // Only store user-agent; NEVER store Authorization or Cookie headers
                'headers' => [
                    'user-agent' => (string) ($request->userAgent() ?: ''),
                ],
                'payload' => $payload,
                'response_status' => $status,
                'user' => $actor ? [
                    'id' => $actor->id,
                    'name' => $actor->name,
                    'email' => $actor->email,
                ] : null,
            ];

            $event = null;
            if (str_contains($uriLower, '/login') && $status >= 400) {
                $event = 'failed_login';
            } elseif (str_contains($uriLower, '/login') && $status < 400) {
                $event = 'login';
            } elseif (str_contains($uriLower, '/logout')) {
                $event = 'logout';
            }

            $category = \App\Helpers\AuditCategoryHelper::resolve($event, $method, $uri);

            DB::table('audit_logs')->insert([
                'uuid' => (string) Str::uuid(),
                'type' => 'request',
                'event' => $event,
                'category' => $category,
                'user_id' => $actor?->id,
                'method' => $method,
                'uri' => Str::limit($uri, 500, ''),
                'response_status' => $status,
                'content' => json_encode($content),
                'created_at' => now('UTC')->format('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable) {
            // Never disrupt API responses if audit logging fails
        }

        return $response;
    }

    /**
     * Record denied GET access attempts (401/403) with 5-minute deduplication per (user|ip + path + status).
     */
    private function recordDeniedGet(Request $request, int $status): void
    {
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
            $actor = $request->user();
            $ipAddress = $request->ip() ?: '127.0.0.1';

            // Anti-flood: max 1 entry per 5 minutes for same (user_id or ip) + path + status
            $subjectKey = $actor ? 'u:'.$actor->id : 'ip:'.$ipAddress;
            $dedupKey = 'audit:denied_get:'.sha1("{$subjectKey}|{$pathLower}|{$status}");
            if (! Cache::add($dedupKey, 1, self::DENIED_GET_DEDUP_SECONDS)) {
                return;
            }

            $sanitizedUri = $this->buildSanitizedUri($request);

            $content = [
                'ip_address' => $ipAddress,
                'uri' => $sanitizedUri,
                'method' => 'GET',
                'controller_action' => (string) ($request->route()?->getActionName() ?: ''),
                'headers' => [
                    'user-agent' => (string) ($request->userAgent() ?: ''),
                ],
                'payload' => [],
                'response_status' => $status,
                'mfa_event' => 'access_denied',
                'user' => $actor ? [
                    'id' => $actor->id,
                    'name' => $actor->name,
                    'email' => $actor->email,
                ] : null,
            ];

            DB::table('audit_logs')->insert([
                'uuid' => (string) Str::uuid(),
                'type' => 'request',
                'event' => 'access_denied',
                'category' => \App\Helpers\AuditCategoryHelper::AUTH,
                'user_id' => $actor?->id,
                'method' => 'GET',
                'uri' => Str::limit($sanitizedUri, 500, ''),
                'response_status' => $status,
                'content' => json_encode($content),
                'created_at' => now('UTC')->format('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable) {
            // Never disrupt API responses if audit logging fails
        }
    }

    private function resolveDeniedExceptionStatus(\Throwable $e): ?int
    {
        if ($e instanceof AuthenticationException) {
            return 401;
        }
        if ($e instanceof AuthorizationException || $e instanceof UnauthorizedException) {
            return 403;
        }
        if ($e instanceof HttpExceptionInterface && in_array($e->getStatusCode(), [401, 403], true)) {
            return $e->getStatusCode();
        }

        return null;
    }

    /**
     * Build URI with sensitive query parameters (token, password, signature, etc.) stripped.
     */
    private function buildSanitizedUri(Request $request): string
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

    /**
     * Recursively redact secrets/credentials and mask sensitive PII/bank fields.
     *
     * @param  array<string|int, mixed>  $data
     * @return array<string|int, mixed>
     */
    private function sanitizePayload(array $data, bool $isAuthOrMfaUri): array
    {
        $clean = [];

        foreach ($data as $k => $v) {
            $keyLower = is_string($k) ? strtolower($k) : '';

            if ($keyLower !== '' && $this->isRedactedKey($keyLower, $isAuthOrMfaUri)) {
                $clean[$k] = '[REDACTED]';

                continue;
            }

            if ($v instanceof UploadedFile) {
                $clean[$k] = '[REDACTED]';

                continue;
            }

            if (is_array($v)) {
                $clean[$k] = $this->sanitizePayload($v, $isAuthOrMfaUri);

                continue;
            }

            if ($keyLower !== '' && in_array($keyLower, self::MASKED_KEYS, true)) {
                $strVal = is_scalar($v) ? trim((string) $v) : '';
                $clean[$k] = $strVal !== ''
                    ? EmployeeProfilePdfService::maskSensitive($strVal)
                    : null;

                continue;
            }

            if (is_scalar($v) || $v === null) {
                $clean[$k] = is_string($v) ? Str::limit($v, 200) : $v;
            }
        }

        return $clean;
    }

    private function isRedactedKey(string $keyLower, bool $isAuthOrMfaUri): bool
    {
        if (in_array($keyLower, self::REDACTED_KEYS, true)) {
            return true;
        }

        if ($isAuthOrMfaUri && $keyLower === 'code') {
            return true;
        }

        return false;
    }
}
