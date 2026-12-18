<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class MfaAuditLogger
{
    /**
     * Record a security or business audit event into the permanent `audit_logs` table
     * (completely independent of Laravel Telescope).
     *
     * @param  array<string, mixed>  $meta
     */
    public function log(
        string $event,
        ?User $actor,
        ?Request $request = null,
        array $meta = [],
        int $statusCode = 200
    ): void {
        if (! Schema::hasTable('audit_logs')) {
            return;
        }

        try {
            $ipAddress = $request?->ip() ?: '127.0.0.1';
            $userAgent = (string) ($request?->userAgent() ?: 'CLI / System');
            $uri = $request ? ('/'.$request->path()) : '/artisan/'.$event;
            $method = $request ? strtoupper($request->method()) : 'CLI';

            $content = [
                'ip_address' => $ipAddress,
                'uri' => $uri,
                'method' => $method,
                'controller_action' => 'Audit::'.$event,
                'headers' => [
                    'user-agent' => $userAgent,
                ],
                'payload' => [],
                'response_status' => $statusCode,
                'user' => $actor ? [
                    'id' => $actor->id,
                    'name' => $actor->name,
                    'email' => $actor->email,
                ] : null,
                'mfa_event' => $event,
                'mfa_meta' => $meta,
            ];

            DB::table('audit_logs')->insert([
                'uuid' => (string) Str::uuid(),
                'type' => 'request',
                'event' => $event,
                'category' => \App\Helpers\AuditCategoryHelper::resolve($event, $method, $uri),
                'user_id' => $actor?->id,
                'method' => $method,
                'uri' => Str::limit($uri, 500, ''),
                'response_status' => $statusCode,
                'content' => json_encode($content),
                'created_at' => now('UTC')->format('Y-m-d H:i:s'),
            ]);

            if ($request) {
                $request->attributes->set('_audit_logged', true);
            }
        } catch (\Throwable) {
            // Never block business/auth flows if audit log insert fails
        }
    }
}
