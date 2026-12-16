<?php

use App\Helpers\AuditCategoryHelper;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('audit_logs') || ! Schema::hasColumn('audit_logs', 'category')) {
            return;
        }

        DB::table('audit_logs')
            ->whereNull('category')
            ->orderBy('sequence')
            ->chunk(500, function ($rows) {
                foreach ($rows as $row) {
                    $decoded = is_array($row->content)
                        ? $row->content
                        : (json_decode((string) $row->content, true) ?: []);

                    $event = $row->event ?: ($decoded['mfa_event'] ?? null);
                    $method = $row->method ?: ($decoded['method'] ?? null);
                    $uri = $row->uri ?: ($decoded['uri'] ?? null);

                    $category = AuditCategoryHelper::resolve($event, $method, $uri);

                    DB::table('audit_logs')
                        ->where('sequence', $row->sequence)
                        ->update(['category' => $category]);
                }
            });
    }

    public function down(): void
    {
        // Data backfill migration: irreversible
    }
};
