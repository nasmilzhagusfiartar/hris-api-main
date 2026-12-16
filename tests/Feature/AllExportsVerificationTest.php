<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\EmployeeProfile;
use App\Models\JobInformation;
use App\Models\Payroll;
use App\Models\PayrollDetail;
use App\Models\User;
use Database\Seeders\DepartmentSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AllExportsVerificationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        $this->seed(PermissionSeeder::class);
        $this->seed(RolePermissionSeeder::class);
        $this->seed(DepartmentSeeder::class);
    }

    private function makeUser(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    public function test_all_report_exports_return_valid_pdf_and_xlsx_and_log_audit_events(): void
    {
        $hr = $this->makeUser('hr');
        $finance = $this->makeUser('finance');
        $employee = $this->makeUser('employee');
        $security = $this->makeUser('security');

        $dept = Department::firstOrFail();
        $empProfile = EmployeeProfile::create([
            'user_id' => $employee->id,
            'code' => 'EMP-EXP-01',
            'identity_number' => '3174011234567890',
            'phone' => '081234567890',
            'date_of_birth' => '1994-03-10',
            'gender' => 'male',
            'hobby' => 'Reading',
            'place_of_birth' => 'Jakarta',
            'address' => 'Jl. Export 1',
            'city' => 'Jakarta',
            'postal_code' => '12345',
        ]);
        JobInformation::create([
            'employee_id' => $empProfile->id,
            'job_title' => 'Staff',
            'department_id' => $dept->id,
            'department' => strtolower($dept->code),
            'years_experience' => 2,
            'skill_level' => 'mid',
            'status' => 'active',
            'employment_type' => 'full_time',
            'work_location' => 'office',
            'start_date' => now()->subMonths(6)->format('Y-m-d'),
            'monthly_salary' => 5000000,
        ]);

        $payroll = Payroll::create([
            'salary_month' => now()->startOfMonth()->format('Y-m-d'),
            'status' => 'paid',
        ]);
        PayrollDetail::create([
            'payroll_id' => $payroll->id,
            'employee_id' => $empProfile->id,
            'original_salary' => 5000000,
            'final_salary' => 5000000,
            'working_days' => 22,
            'attended_days' => 22,
            'sick_days' => 0,
            'absent_days' => 0,
        ]);

        $exportStart = now()->subDays(14)->toDateString();
        $exportEnd = now()->toDateString();

        // 0. Disabled chart/summary endpoints return 404
        Sanctum::actingAs($hr);
        $this->getJson('/api/v1/reports/overview')->assertStatus(404);
        $this->get('/api/v1/reports/overview/export?format=pdf')->assertStatus(404);
        $this->getJson('/api/v1/reports/attendance')->assertStatus(404);
        $this->getJson('/api/v1/reports/employees')->assertStatus(404);
        $this->getJson('/api/v1/reports/payroll')->assertStatus(404);
        $this->getJson('/api/v1/reports/activity-log')->assertStatus(404);

        // 1. Unauthorized roles (employee, security) get 403 on all 3 report exports
        foreach ([$employee, $security] as $blocked) {
            Sanctum::actingAs($blocked);
            $this->get("/api/v1/reports/attendance/export?format=pdf&start_date={$exportStart}&end_date={$exportEnd}")->assertStatus(403);
            $this->get('/api/v1/reports/employees/export?format=xlsx')->assertStatus(403);
            $this->get('/api/v1/reports/payroll/export?format=pdf')->assertStatus(403);
        }

        // 1b. Manager: attendance 200, employees 403, payroll 403
        $manager = User::factory()->create(['email' => 'mgr-exp@example.com']);
        $manager->syncRoles(['manager']);
        Sanctum::actingAs($manager);
        $this->get("/api/v1/reports/attendance/export?format=pdf&start_date={$exportStart}&end_date={$exportEnd}")->assertStatus(200);
        $this->get('/api/v1/reports/employees/export?format=xlsx')->assertStatus(403);
        $this->get('/api/v1/reports/payroll/export?format=pdf')->assertStatus(403);

        // 1c. Finance: attendance 200, payroll 200, employees 403
        $finance = User::factory()->create(['email' => 'fin-exp@example.com']);
        $finance->syncRoles(['finance']);
        Sanctum::actingAs($finance);
        $this->get("/api/v1/reports/attendance/export?format=pdf&start_date={$exportStart}&end_date={$exportEnd}")->assertStatus(200);
        $this->get('/api/v1/reports/payroll/export?format=pdf')->assertStatus(200);
        $this->get('/api/v1/reports/employees/export?format=xlsx')->assertStatus(403);

        // 2. HR can export Attendance (PDF & XLSX) and Employee Data (XLSX-only); HR is blocked from Payroll Recap (403)
        Sanctum::actingAs($hr);

        // Attendance export requires start_date & end_date and rejects range > 31 days (422)
        $this->getJson('/api/v1/reports/attendance/export?format=pdf')->assertStatus(422);
        $this->getJson('/api/v1/reports/attendance/export?format=xlsx&start_date='.now()->subDays(45)->toDateString().'&end_date='.$exportEnd)
            ->assertStatus(422);

        // Employee Data PDF export is no longer supported (422)
        $this->getJson('/api/v1/reports/employees/export?format=pdf')->assertStatus(422);

        // HR cannot access Payroll Recap export (403)
        $this->getJson('/api/v1/reports/payroll/export?format=pdf')->assertStatus(403);
        $this->getJson('/api/v1/reports/payroll/export?format=xlsx')->assertStatus(403);

        // HR Attendance PDF & XLSX succeed
        $attPdf = $this->get("/api/v1/reports/attendance/export?start_date={$exportStart}&end_date={$exportEnd}&format=pdf");
        $attPdf->assertStatus(200);
        $this->assertStringContainsString('application/pdf', (string) $attPdf->headers->get('content-type'));
        $this->assertStringStartsWith('%PDF-', (string) $attPdf->getContent());

        $attXlsx = $this->get("/api/v1/reports/attendance/export?start_date={$exportStart}&end_date={$exportEnd}&format=xlsx");
        $attXlsx->assertStatus(200);
        $this->assertStringContainsString(
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            (string) $attXlsx->headers->get('content-type')
        );

        // Employee Data XLSX succeeds for HR
        $empXlsxRes = $this->get('/api/v1/reports/employees/export?status=active&format=xlsx');
        $empXlsxRes->assertStatus(200);
        $this->assertStringContainsString(
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            (string) $empXlsxRes->headers->get('content-type')
        );
        $this->assertStringContainsString('filename=', (string) $empXlsxRes->headers->get('content-disposition'));

        // Finance can export Payroll Recap in PDF & XLSX
        Sanctum::actingAs($finance);
        $payPdf = $this->get('/api/v1/reports/payroll/export?format=pdf&period=last_6_months');
        $payPdf->assertStatus(200);
        $this->assertStringContainsString('application/pdf', (string) $payPdf->headers->get('content-type'));
        $this->assertStringStartsWith('%PDF-', (string) $payPdf->getContent());

        $payXlsx = $this->get('/api/v1/reports/payroll/export?format=xlsx&period=last_6_months');
        $payXlsx->assertStatus(200);
        $this->assertStringContainsString(
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            (string) $payXlsx->headers->get('content-type')
        );

        // Verify report_exported logged in Audit Log
        $this->assertTrue(
            DB::table('audit_logs')
                ->where('type', 'request')
                ->where('content', 'like', '%"mfa_event":"report_exported"%')
                ->exists(),
            'report_exported audit event must be logged'
        );

        // 3. Finance can export Payroll Detail Excel
        Sanctum::actingAs($finance);
        $payrollExcel = $this->get("/api/v1/payrolls/{$payroll->id}/export-excel");
        $payrollExcel->assertStatus(200);
        $this->assertStringContainsString(
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            (string) $payrollExcel->headers->get('content-type')
        );
        $this->assertStringContainsString('filename=', (string) $payrollExcel->headers->get('content-disposition'));

        // 4. Self-service profile PDF export is disabled (404)
        Sanctum::actingAs($employee);
        $this->get('/api/v1/my-profile/export-pdf')->assertStatus(404);
    }
}
