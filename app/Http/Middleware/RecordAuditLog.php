<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class RecordAuditLog
{
    private const SENSITIVE_KEYS = [
        'password',
        'password_confirmation',
        'current_password',
        'new_password',
        'token',
        'secret',
        'code',
        'recovery_code',
        'mfa_token',
        'api_key',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $method = strtoupper($request->method());
        if (! in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            return $response;
        }

        $uri = '/'.ltrim($request->path(), '/');
        if (str_contains($uri, '/api/v1/health') || str_contains($uri, '/cti/audit-logs')) {
            return $response;
        }

        if (! Schema::hasTable('audit_logs')) {
            return $response;
        }

        try {
            $actor = $request->user();
            $status = $response->getStatusCode();
            $payload = $this->scrubPayload($request->except(self::SENSITIVE_KEYS));

            $content = [
                'ip_address' => $request->ip() ?: '127.0.0.1',
                'uri' => $uri,
                'method' => $method,
                'controller_action' => (string) ($request->route()?->getActionName() ?: ''),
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

            DB::table('audit_logs')->insert([
                'uuid' => (string) Str::uuid(),
                'type' => 'request',
                'event' => null,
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
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function scrubPayload(array $data): array
    {
        $clean = [];
        foreach ($data as $k => $v) {
            if (is_string($k) && in_array(strtolower($k), self::SENSITIVE_KEYS, true)) {
                continue;
            }
            if (is_array($v)) {
                $clean[$k] = $this->scrubPayload($v);
            } elseif (is_scalar($v) || $v === null) {
                $clean[$k] = is_string($v) ? Str::limit($v, 200) : $v;
            }
        }

        return $clean;
    }
}
