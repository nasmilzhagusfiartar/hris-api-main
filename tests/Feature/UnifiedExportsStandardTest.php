<?php

namespace Tests\Feature;

use App\Exports\AttendanceReportExport;
use App\Exports\EmployeeDataReportExport;
use App\Exports\PayrollRecapExport;
use App\Models\BankInformation;
use App\Models\EmployeeProfile;
use App\Models\JobInformation;
use App\Models\Payroll;
use App\Models\PayrollDetail;
use App\Models\Store;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class UnifiedExportsStandardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $this->seed(RolePermissionSeeder::class);
    }

    private function createUserWithProfile(string $role, string $code, Store $store): array
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole($role);

        $profile = EmployeeProfile::create([
            'user_id' => $user->id,
            'code' => $code,
            'identity_number' => '3174'.str_pad((string) $user->id, 12, '0', STR_PAD_LEFT),
            'phone' => '08120000'.str_pad((string) $user->id, 4, '0', STR_PAD_LEFT),
            'date_of_birth' => '1995-05-05',
            'gender' => 'male',
            'hobby' => 'Reading',
            'place_of_birth' => 'Jakarta',
            'address' => 'Jl. Test',
            'city' => 'Jakarta',
            'postal_code' => '12345',
        ]);

        JobInformation::create([
            'employee_id' => $profile->id,
            'store_id' => $store->id,
            'job_title' => 'Staff',
            'years_experience' => 2,
            'employment_type' => 'full_time',
            'work_location' => 'office',
            'start_date' => '2024-01-01',
            'monthly_salary' => 6000000,
            'status' => 'active',
            'skill_level' => 'intermediate',
        ]);

        BankInformation::create([
            'employee_id' => $profile->id,
            'bank_name' => 'BCA',
            'account_number' => '1234567890'.str_pad((string) $user->id, 2, '0', STR_PAD_LEFT),
            'account_holder_name' => $user->name,
            'account_type' => 'savings',
        ]);

        return [$user, $profile];
    }

    public function test_all_exports_follow_unified_filenames_company_branding_masking_and_rbac(): void
    {
        config(['company.name' => 'PT Toys City Test']);

        $store = Store::create([
            'name' => 'Head Office',
            'code' => 'HO-TEST-99',
            'brand' => 'Toys City',
            'city' => 'Bekasi',
            'type' => 'head_office',
            'is_active' => true,
        ]);

        [$admin, $adminProfile] = $this->createUserWithProfile('admin', 'ADM99', $store);
        [$employee, $empProfile] = $this->createUserWithProfile('employee', 'EMP99', $store);

        $payroll = Payroll::create([
            'salary_month' => '2026-11-01',
            'period_start' => '2026-10-16',
            'period_end' => '2026-11-15',
            'pay_date' => '2026-11-28',
            'status' => 'paid',
            'payment_date' => '2026-11-28',
        ]);

        $detail = PayrollDetail::create([
            'payroll_id' => $payroll->id,
            'employee_id' => $empProfile->id,
            'employee_name_snapshot' => $employee->name,
            'employee_code_snapshot' => 'EMP99',
            'employee_location_snapshot' => 'Head Office',
            'employee_job_title_snapshot' => 'Staff',
            'original_salary' => 6000000,
            'final_salary' => 5700000,
            'working_days' => 21,
            'attended_days' => 20,
            'absent_days' => 1,
            'deduction_amount' => 300000,
        ]);

        // 1. Admin exports: verify consistent filenames & HTTP 200
        Sanctum::actingAs($admin);

        $attPdf = $this->get('/api/v1/reports/attendance/export?format=pdf&start_date=2026-11-01&end_date=2026-11-15');
        $attPdf->assertOk();
        $this->assertStringContainsString('rekap-absensi_20261101-20261115.pdf', (string) $attPdf->headers->get('Content-Disposition'));
        $this->assertStringStartsWith('%PDF-', $attPdf->getContent());

        $empXlsx = $this->get('/api/v1/reports/employees/export?format=xlsx');
        $empXlsx->assertOk();
        $this->assertMatchesRegularExpression('/data-karyawan_\d{8}\.xlsx/', (string) $empXlsx->headers->get('Content-Disposition'));

        $payPdf = $this->get('/api/v1/reports/payroll/export?format=pdf&payroll_id='.$payroll->id);
        $payPdf->assertOk();
        $this->assertStringContainsString('rekap-gaji_202611.pdf', (string) $payPdf->headers->get('Content-Disposition'));

        $payExcel = $this->get("/api/v1/payrolls/{$payroll->id}/export-excel");
        $payExcel->assertOk();
        $this->assertStringContainsString('rekap-gaji_202611.xlsx', (string) $payExcel->headers->get('Content-Disposition'));

        $profilePdf = $this->get("/api/v1/employees/{$empProfile->id}/export-pdf");
        $profilePdf->assertOk();
        $this->assertStringContainsString('profil-karyawan_emp99.pdf', (string) $profilePdf->headers->get('Content-Disposition'));

        $auditXlsx = $this->get('/api/v1/audit-logs/export?format=xlsx&start_date=2026-11-01&end_date=2026-11-15');
        $auditXlsx->assertOk();
        $this->assertStringContainsString('audit-log_20261101-20261115.xlsx', (string) $auditXlsx->headers->get('Content-Disposition'));

        // Removed PDF formats return 422
        $this->getJson('/api/v1/audit-logs/export?format=pdf&start_date=2026-11-01&end_date=2026-11-15')->assertStatus(422);
        $this->getJson('/api/v1/reports/employees/export?format=pdf')->assertStatus(422);

        $tpl = $this->get('/api/v1/employees/import/template');
        $tpl->assertOk();
        $this->assertStringContainsString('template-import-karyawan.xlsx', (string) $tpl->headers->get('Content-Disposition'));

        // 2. Employee downloads own payslip PDF: filename + masked bank account (no raw 123456789012)
        Sanctum::actingAs($employee);
        $slipPdf = $this->get("/api/v1/my-payslips/{$detail->id}/download");
        $slipPdf->assertOk();
        $this->assertStringContainsString('slip-gaji_emp99_202611.pdf', (string) $slipPdf->headers->get('Content-Disposition'));
        $this->assertStringStartsWith('%PDF-', $slipPdf->getContent());
        $rawEmpAccount = (string) $empProfile->bankInformation->account_number;
        $this->assertStringNotContainsString($rawEmpAccount, $slipPdf->getContent());

        // 3. Employee blocked (403) on admin/HR/Finance exports
        $this->getJson('/api/v1/reports/attendance/export?format=pdf&start_date=2026-11-01&end_date=2026-11-15')->assertStatus(403);
        $this->getJson('/api/v1/reports/employees/export?format=xlsx')->assertStatus(403);
        $this->getJson('/api/v1/reports/payroll/export?format=pdf&payroll_id='.$payroll->id)->assertStatus(403);
        $this->getJson('/api/v1/audit-logs/export?format=xlsx')->assertStatus(403);
    }

    public function test_excel_exports_store_numeric_values_and_sum_formulas(): void
    {
        config(['company.name' => 'PT Toys City']);

        $raw = Excel::raw(new AttendanceReportExport([
            [
                'employee_code' => 'EMP01',
                'name' => 'Budi',
                'location' => 'Head Office',
                'job_title' => 'Staff',
                'working_days' => 21,
                'present' => 20,
                'leave' => 0,
                'sick' => 0,
                'permission' => 0,
                'absent' => 1,
                'incomplete_checkouts' => 0,
                'attendance_rate' => 95.2,
            ],
        ], ['period_label' => '1 Nov 2026 – 30 Nov 2026']), \Maatwebsite\Excel\Excel::XLSX);

        $tmp = tempnam(sys_get_temp_dir(), 'att_xlsx_');
        file_put_contents($tmp, $raw);
        $spreadsheet = IOFactory::load($tmp);
        @unlink($tmp);

        $sheet = $spreadsheet->getActiveSheet();
        $this->assertSame('PT Toys City', $sheet->getCell('A1')->getValue());
        $this->assertSame('RAHASIA', $sheet->getCell('M1')->getValue());
        // Row 9 is first data row: F9=21 (int/float), H9=0 (numeric 0), M9=0.952 (decimal)
        $this->assertSame(21, (int) $sheet->getCell('F9')->getValue());
        $this->assertTrue(is_numeric($sheet->getCell('H9')->getValue()));
        $this->assertEquals(0, $sheet->getCell('H9')->getValue());
        $this->assertEqualsWithDelta(0.952, (float) $sheet->getCell('M9')->getValue(), 0.001);
        // Row 10 is TOTAL row with =SUM(...) formula
        $this->assertSame('=SUM(F9:F9)', $sheet->getCell('F10')->getValue());
    }
}
