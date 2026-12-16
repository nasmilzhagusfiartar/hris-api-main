<?php

namespace Tests\Feature;

use App\Models\BreachCheck;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class BreachCheckExportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $this->seed(RolePermissionSeeder::class);
    }

    public function test_admin_can_export_breach_check_history_to_excel_with_filters_and_audit_log(): void
    {
        $admin = User::factory()->create(['name' => 'Admin User', 'email' => 'admin.test@hip.co.id']);
        $admin->assignRole('admin');

        $emp1 = User::factory()->create(['name' => 'Nadia Putri', 'email' => 'nadia.putri@hip.co.id']);
        $emp1->assignRole('employee');

        $emp2 = User::factory()->create(['name' => 'Budi Santoso', 'email' => 'budi.santoso@hip.co.id']);
        $emp2->assignRole('employee');

        BreachCheck::create([
            'user_id' => $emp1->id,
            'email' => 'nadia.putri@hip.co.id',
            'is_breached' => true,
            'breaches' => ['Adobe', 'LinkedIn'],
            'checked_at' => now()->subDays(2),
        ]);

        BreachCheck::create([
            'user_id' => $emp2->id,
            'email' => 'budi.santoso@hip.co.id',
            'is_breached' => false,
            'breaches' => [],
            'checked_at' => now()->subDays(1),
        ]);

        Sanctum::actingAs($admin);

        $response = $this->get('/api/v1/cti/breach-checks/export/excel?search=nadia');

        $response->assertStatus(200);
        $disposition = (string) $response->headers->get('content-disposition');
        $this->assertStringContainsString('kebocoran-email_', $disposition);
        $this->assertStringContainsString('.xlsx', $disposition);

        // Parse XLSX content from BinaryFileResponse
        $filePath = $response->baseResponse->getFile()->getPathname();
        $spreadsheet = IOFactory::load($filePath);
        $sheet = $spreadsheet->getActiveSheet();

        $this->assertSame('RAHASIA', $sheet->getCell('G1')->getValue());
        $this->assertSame('RIWAYAT PENGECEKAN KEBOCORAN EMAIL', $sheet->getCell('A3')->getValue());
        $this->assertSame('No', $sheet->getCell('A8')->getValue());
        $this->assertSame('Tanggal Cek', $sheet->getCell('B8')->getValue());
        $this->assertSame('Email', $sheet->getCell('C8')->getValue());
        $this->assertSame('Nama Karyawan', $sheet->getCell('D8')->getValue());
        $this->assertSame('Jumlah Breach', $sheet->getCell('E8')->getValue());
        $this->assertSame('Nama Breach', $sheet->getCell('F8')->getValue());
        $this->assertSame('Diperiksa Oleh', $sheet->getCell('G8')->getValue());

        // Row 9 should be Nadia only (filtered by search=nadia) with full email
        $this->assertSame(1, $sheet->getCell('A9')->getValue());
        $this->assertSame('nadia.putri@hip.co.id', $sheet->getCell('C9')->getValue());
        $this->assertSame('Nadia Putri', $sheet->getCell('D9')->getValue());
        $this->assertSame(2, $sheet->getCell('E9')->getValue());
        $this->assertSame('Adobe, LinkedIn', $sheet->getCell('F9')->getValue());

        // Row 10 should be empty (Budi filtered out)
        $this->assertNull($sheet->getCell('A10')->getValue());

        // Verify audit_logs recorded with category = export
        $log = DB::table('audit_logs')
            ->where('event', 'breach_check_exported')
            ->where('user_id', $admin->id)
            ->first();

        $this->assertNotNull($log, 'breach_check_exported event should be logged in audit_logs');
        $this->assertSame('export', $log->category);
    }

    public function test_non_admin_roles_cannot_export_breach_check_history(): void
    {
        foreach (['hr', 'manager', 'finance', 'employee'] as $role) {
            $user = User::factory()->create();
            $user->assignRole($role);

            Sanctum::actingAs($user);

            $response = $this->get('/api/v1/cti/breach-checks/export/excel');
            $response->assertStatus(403, "Role {$role} must receive 403 on breach check export");
        }
    }

    public function test_breach_check_export_rejects_date_range_exceeding_90_days(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('admin');

        Sanctum::actingAs($admin);

        $response = $this->getJson('/api/v1/cti/breach-checks/export/excel?start_date=2026-01-01&end_date=2026-06-01');

        $response->assertStatus(422);
    }
}
