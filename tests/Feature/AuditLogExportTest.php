<?php

namespace Tests\Feature;

use App\Http\Controllers\AuditLogController;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AuditLogExportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        $this->seed(PermissionSeeder::class);
        $this->seed(RolePermissionSeeder::class);
    }

    private function makeUserWithRole(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    private function insertAuditEntry(array $content, ?string $createdAt = null): void
    {
        DB::table('audit_logs')->insert([
            'uuid' => (string) Str::uuid(),
            'type' => 'request',
            'method' => $content['method'] ?? 'GET',
            'uri' => $content['uri'] ?? '/',
            'response_status' => $content['response_status'] ?? 200,
            'content' => json_encode($content),
            'created_at' => $createdAt ?? now('UTC')->format('Y-m-d H:i:s'),
        ]);
    }

    public function test_security_role_can_export_filtered_pdf_and_xlsx_and_audit_log_is_recorded(): void
    {
        $security = $this->makeUserWithRole('security');
        $target = $this->makeUserWithRole('employee');

        $this->insertAuditEntry([
            'method' => 'POST',
            'uri' => '/api/v1/login',
            'response_status' => 200,
            'ip_address' => '10.0.0.15',
            'headers' => ['user-agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/120.0.0.0'],
            'user' => ['id' => $target->id, 'name' => $target->name, 'email' => $target->email],
        ]);

        $this->insertAuditEntry([
            'method' => 'POST',
            'uri' => '/api/v1/login',
            'response_status' => 401,
            'ip_address' => '10.0.0.99',
            'headers' => ['user-agent' => 'curl/8.0'],
            'payload' => ['email' => 'intruder@example.com'],
        ]);

        Sanctum::actingAs($security);

        // 1. Export PDF with filter
        $pdfResponse = $this->get('/api/v1/audit-logs/export?format=pdf&activity_type=login');
        $pdfResponse->assertStatus(200);
        $this->assertStringContainsString('application/pdf', (string) $pdfResponse->headers->get('content-type'));
        $this->assertStringStartsWith('%PDF-', (string) $pdfResponse->getContent());

        // Verify audit_log_exported recorded for PDF
        $exportedPdf = DB::table('audit_logs')
            ->where('type', 'request')
            ->where('content', 'like', '%"mfa_event":"audit_log_exported"%')
            ->where('content', 'like', '%"format":"pdf"%')
            ->exists();
        $this->assertTrue($exportedPdf, 'PDF export must be logged as audit_log_exported');

        // 2. Export XLSX via /cti/audit-logs/export
        $xlsxResponse = $this->get('/api/v1/cti/audit-logs/export?format=xlsx&activity_type=failed_login');
        $xlsxResponse->assertStatus(200);
        $this->assertStringContainsString(
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            (string) $xlsxResponse->headers->get('content-type')
        );

        $exportedXlsx = DB::table('audit_logs')
            ->where('type', 'request')
            ->where('content', 'like', '%"mfa_event":"audit_log_exported"%')
            ->where('content', 'like', '%"format":"xlsx"%')
            ->exists();
        $this->assertTrue($exportedXlsx, 'XLSX export must be logged as audit_log_exported');
    }

    public function test_export_exceeding_max_rows_returns_422(): void
    {
        $admin = $this->makeUserWithRole('admin');

        $now = now('UTC')->format('Y-m-d H:i:s');
        $batchId = (string) Str::uuid();
        $payload = json_encode([
            'method' => 'GET',
            'uri' => '/api/v1/employees',
            'response_status' => 200,
            'ip_address' => '127.0.0.1',
            'headers' => ['user-agent' => 'PHPUnit'],
        ]);

        // Bulk insert 5,005 rows in chunks of 500
        $totalToInsert = AuditLogController::MAX_EXPORT_ROWS + 5;
        $chunk = [];
        for ($i = 0; $i < $totalToInsert; $i++) {
            $chunk[] = [
                'uuid' => (string) Str::uuid(),
                'type' => 'request',
                'method' => 'GET',
                'uri' => '/api/v1/employees',
                'response_status' => 200,
                'content' => $payload,
                'created_at' => $now,
            ];
            if (count($chunk) === 500) {
                DB::table('audit_logs')->insert($chunk);
                $chunk = [];
            }
        }
        if (! empty($chunk)) {
            DB::table('audit_logs')->insert($chunk);
        }

        Sanctum::actingAs($admin);

        $res = $this->getJson('/api/v1/audit-logs/export?format=pdf');
        $res->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('data.max_rows', AuditLogController::MAX_EXPORT_ROWS);
    }

    public function test_roles_without_audit_log_view_receive_403(): void
    {
        foreach (['employee', 'hr', 'manager', 'finance'] as $role) {
            $user = $this->makeUserWithRole($role);
            Sanctum::actingAs($user);

            $this->getJson('/api/v1/audit-logs/export?format=pdf')
                ->assertStatus(403);
            $this->getJson('/api/v1/cti/audit-logs/export?format=xlsx')
                ->assertStatus(403);
        }
    }
}
