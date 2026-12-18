<?php

namespace App\Http\Middleware;

use App\Services\AuditLogger;
use App\Services\EmployeeProfilePdfService;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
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

    public function handle(Request $request, Closure $next): Response
    {
        $method = strtoupper($request->method());

        try {
            $response = $next($request);
        } catch (\Throwable $e) {
            if ($method === 'GET') {
                $exceptionStatus = $this->resolveDeniedExceptionStatus($e);
                if ($exceptionStatus !== null) {
                    AuditLogger::accessDenied($request, $request->user(), $exceptionStatus);
                }
            }

            throw $e;
        }

        $status = $response->getStatusCode();

        // Record denied GET attempts (401/403 only; never 404 or successful GET/HEAD/OPTIONS)
        if ($method === 'GET') {
            if (in_array($status, [401, 403], true)) {
                AuditLogger::accessDenied($request, $request->user(), $status);
            }

            return $response;
        }

        // Never record HEAD/OPTIONS or other non-mutating methods
        if (! in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            return $response;
        }

        // Prevent duplicate entries when a controller/service already logged a named business audit event
        if ($request->attributes->get('_audit_logged') === true) {
            return $response;
        }

        $uri = AuditLogger::sanitizeUri($request);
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

            $event = $this->resolveNamedEvent($method, $uriLower, $status);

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

    private function resolveNamedEvent(string $method, string $uriLower, int $status): ?string
    {
        $path = (string) (parse_url($uriLower, PHP_URL_PATH) ?: $uriLower);

        if (str_contains($path, '/login')) {
            return $status >= 400 ? 'failed_login' : 'login';
        }
        if (str_contains($path, '/logout')) {
            return 'logout';
        }
        if (str_contains($path, '/settings/change-password')) {
            return 'password_changed';
        }

        // Leave requests
        if (preg_match('#/leave-requests/approve/[^/]+$#', $path)) {
            return 'leave_approved';
        }
        if (preg_match('#/leave-requests/reject/[^/]+$#', $path)) {
            return 'leave_rejected';
        }
        if (preg_match('#/leave-requests$#', $path) && $method === 'POST') {
            return 'leave_requested';
        }

        // Payroll
        if (preg_match('#/payrolls/generate$#', $path)) {
            return 'payroll_generated';
        }
        if (preg_match('#/payrolls/[^/]+/mark-as-paid$#', $path)) {
            return 'payroll_marked_paid';
        }
        if (preg_match('#/payroll-details/[^/]+$#', $path) && in_array($method, ['PUT', 'PATCH'], true)) {
            return 'payroll_detail_updated';
        }

        // Employees & Import & Employment Letter
        if (preg_match('#/employees/import/commit$#', $path)) {
            return 'employees_imported';
        }
        if (preg_match('#/employees/[^/]+/employment-letter/signer$#', $path)) {
            return 'employment_letter_signer_updated';
        }
        if (preg_match('#/employees$#', $path) && $method === 'POST') {
            return 'employee_created';
        }
        if (preg_match('#/employees/[^/]+$#', $path)) {
            if (in_array($method, ['PUT', 'PATCH', 'POST'], true)) {
                return 'employee_updated';
            }
            if ($method === 'DELETE') {
                return 'employee_deleted';
            }
        }

        // Stores / Locations
        if (preg_match('#/stores$#', $path) && $method === 'POST') {
            return 'store_created';
        }
        if (preg_match('#/stores/[^/]+$#', $path)) {
            if (in_array($method, ['PUT', 'PATCH'], true)) {
                return 'store_updated';
            }
            if ($method === 'DELETE') {
                return 'store_deleted';
            }
        }

        // Projects
        if (preg_match('#/projects/[^/]+/finish$#', $path)) {
            return 'project_finished';
        }
        if (preg_match('#/projects/[^/]+/cancel$#', $path)) {
            return 'project_cancelled';
        }
        if (preg_match('#/projects$#', $path) && $method === 'POST') {
            return 'project_created';
        }
        if (preg_match('#/projects/[^/]+$#', $path)) {
            if (in_array($method, ['PUT', 'PATCH', 'POST'], true)) {
                return 'project_updated';
            }
            if ($method === 'DELETE') {
                return 'project_deleted';
            }
        }

        // Profile & Change Requests
        if (preg_match('#/my-profile/photo$#', $path)) {
            return $method === 'DELETE' ? 'profile_photo_deleted' : 'profile_photo_updated';
        }
        if (preg_match('#/my-profile/change-requests/[^/]+/cancel$#', $path)) {
            return 'profile_change_cancelled';
        }
        if (preg_match('#/my-profile/change-requests$#', $path) && $method === 'POST') {
            return 'profile_change_requested';
        }
        if (preg_match('#/my-profile$#', $path) && in_array($method, ['PUT', 'PATCH'], true)) {
            return 'profile_updated';
        }
        if (preg_match('#/profile-change-requests/[^/]+/approve$#', $path)) {
            return 'profile_change_approved';
        }
        if (preg_match('#/profile-change-requests/[^/]+/reject$#', $path)) {
            return 'profile_change_rejected';
        }

        // Roles & Permissions
        if (preg_match('#/roles/[^/]+/assign-permissions$#', $path)) {
            return 'role_permissions_updated';
        }
        if (preg_match('#/roles$#', $path) && $method === 'POST') {
            return 'role_created';
        }
        if (preg_match('#/roles/[^/]+$#', $path)) {
            if (in_array($method, ['PUT', 'PATCH'], true)) {
                return 'role_updated';
            }
            if ($method === 'DELETE') {
                return 'role_deleted';
            }
        }

        // CTI Breach checks
        if (preg_match('#/cti/breach-checks/check-all$#', $path)) {
            return 'breach_check_all';
        }
        if (preg_match('#/cti/breach-checks$#', $path) && $method === 'POST') {
            return 'breach_checked';
        }

        return null;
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
