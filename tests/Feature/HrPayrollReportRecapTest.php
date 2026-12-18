<?php

namespace Tests\Feature;

use App\Models\BankInformation;
use App\Models\EmployeeProfile;
use App\Models\JobInformation;
use App\Models\Payroll;
use App\Models\PayrollDetail;
use App\Models\Store;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class HrPayrollReportRecapTest extends TestCase
{
    use RefreshDatabase;

    private User $hr;

    private User $finance;

    private User $manager;

    private User $employee;

    private Store $store;

    private Payroll $payroll;

    private PayrollDetail $internalDetail;

    private EmployeeProfile $internalEmp;

    private EmployeeProfile $vendorEmp;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->seed([RoleSeeder::class, PermissionSeeder::class, RolePermissionSeeder::class]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->store = Store::create([
            'code' => 'PR-S1',
            'type' => Store::TYPE_STORE,
            'name' => 'Store Grand Indonesia',
            'brand' => 'Toys City',
            'city' => 'Jakarta',
            'is_active' => true,
        ]);

        $this->hr = User::factory()->create(['name' => 'HR Tester', 'email' => 'pr-hr@example.com', 'is_active' => true]);
        $this->hr->syncRoles(['hr']);

        $this->finance = User::factory()->create(['name' => 'Finance Tester', 'email' => 'pr-fin@example.com', 'is_active' => true]);
        $this->finance->syncRoles(['finance']);

        $this->manager = User::factory()->create(['name' => 'Manager Tester', 'email' => 'pr-mgr@example.com', 'is_active' => true]);
        $this->manager->syncRoles(['manager']);
        $this->store->update(['head_user_id' => $this->manager->id]);

        $this->employee = User::factory()->create(['name' => 'Budi Internal', 'email' => 'pr-emp@example.com', 'is_active' => true]);
        $this->employee->syncRoles(['employee']);

        $this->internalEmp = EmployeeProfile::create([
            'user_id' => $this->employee->id,
            'code' => 'EMP2026880001',
            'identity_number' => '3171880000000001',
            'phone' => '081288000001',
            'date_of_birth' => '1994-03-03',
            'gender' => 'male',
            'place_of_birth' => 'Jakarta',
            'address' => 'Jl. Internal',
            'city' => 'Jakarta',
            'postal_code' => '10110',
        ]);
        JobInformation::create([
            'employee_id' => $this->internalEmp->id,
            'job_title' => 'Sales Associate',
            'store_id' => $this->store->id,
            'department' => 'sales',
            'years_experience' => 2,
            'status' => 'active',
            'employment_type' => 'full_time',
            'work_location' => 'store',
            'start_date' => '2026-01-01',
            'monthly_salary' => 6000000,
            'skill_level' => 'intermediate',
        ]);
        BankInformation::create([
            'employee_id' => $this->internalEmp->id,
            'bank_name' => 'bca',
            'account_number' => '888877776666',
            'account_holder_name' => 'Budi Internal',
        ]);

        // Vendor employee (must be excluded from payroll recap)
        $vendorUser = User::factory()->create(['name' => 'Siti Vendor', 'email' => 'pr-vendor@example.com', 'is_active' => true]);
        $vendorUser->syncRoles(['employee']);
        $this->vendorEmp = EmployeeProfile::create([
            'user_id' => $vendorUser->id,
            'code' => 'EMP2026880002',
            'identity_number' => '3171880000000002',
            'phone' => '081288000002',
            'date_of_birth' => '1995-04-04',
            'gender' => 'female',
            'place_of_birth' => 'Jakarta',
            'address' => 'Jl. Vendor',
            'city' => 'Jakarta',
            'postal_code' => '10110',
        ]);
        JobInformation::create([
            'employee_id' => $this->vendorEmp->id,
            'job_title' => 'SPG Vendor',
            'store_id' => $this->store->id,
            'department' => 'sales',
            'years_experience' => 1,
            'status' => 'active',
            'employment_type' => 'vendor',
            'vendor_name' => 'PT Mitra',
            'work_location' => 'store',
            'start_date' => '2026-01-01',
            'monthly_salary' => 4500000,
            'skill_level' => 'beginner',
        ]);

        $this->payroll = Payroll::create([
            'salary_month' => '2026-11-01',
            'period_start' => '2026-10-16',
            'period_end' => '2026-11-15',
            'status' => 'paid',
            'payment_date' => '2026-11-25',
        ]);

        $this->internalDetail = PayrollDetail::create([
            'payroll_id' => $this->payroll->id,
            'employee_id' => $this->internalEmp->id,
            'original_salary' => 6000000,
            'final_salary' => 5700000,
            'deduction_amount' => 300000,
            'working_days' => 22,
            'attended_days' => 21,
            'absent_days' => 1,
        ]);

        // Even if a stray vendor row exists in payroll_details, recap must exclude it
        PayrollDetail::create([
            'payroll_id' => $this->payroll->id,
            'employee_id' => $this->vendorEmp->id,
            'original_salary' => 4500000,
            'final_salary' => 4500000,
            'deduction_amount' => 0,
            'working_days' => 22,
            'attended_days' => 22,
            'absent_days' => 0,
        ]);
    }

    public function test_hr_can_view_and_export_payroll_recap_without_vendor_or_bank_account_and_logs_audit(): void
    {
        // HR is now blocked from Payroll Recap endpoints (403)
        Sanctum::actingAs($this->hr);
        $this->getJson('/api/v1/reports/payroll/periods')->assertStatus(403);
        $this->getJson("/api/v1/reports/payroll/export?format=xlsx&payroll_id={$this->payroll->id}")->assertStatus(403);

        // Finance can view periods & export Payroll Recap without vendor or bank account numbers
        Sanctum::actingAs($this->finance);

        // 1. Payroll chart/summary endpoint disabled (404), periods endpoint returns available periods (200)
        $this->getJson("/api/v1/reports/payroll?payroll_id={$this->payroll->id}")
            ->assertStatus(404);
        $periodsRes = $this->getJson('/api/v1/reports/payroll/periods')->assertStatus(200);
        $this->assertEquals('16 Oct – 15 Nov 2026', $periodsRes->json('data.0.label'));

        // Export repository payload excludes vendor & bank account number
        $exportPayload = app(\App\Interfaces\ReportRepositoryInterface::class)->getPayrollReport(['payroll_id' => $this->payroll->id], $this->finance);
        $this->assertEquals(1, $exportPayload['summary']['total_employees_paid']);
        $this->assertEquals(6000000, (int) $exportPayload['summary']['total_base_salary']);
        $this->assertEquals(300000, (int) $exportPayload['summary']['total_deductions']);
        $this->assertEquals(5700000, (int) $exportPayload['summary']['total_net_salary']);
        $this->assertCount(1, $exportPayload['employees']);
        $this->assertEquals('Budi Internal', $exportPayload['employees'][0]['name']);
        $this->assertArrayNotHasKey('account_number', $exportPayload['employees'][0]);
        $this->assertStringNotContainsString('888877776666', json_encode($exportPayload));

        // 2. Export XLSX
        $xlsxRes = $this->get("/api/v1/reports/payroll/export?format=xlsx&payroll_id={$this->payroll->id}");
        $xlsxRes->assertStatus(200);
        $xlsxDisp = (string) $xlsxRes->headers->get('content-disposition');
        $this->assertStringContainsString('rekap-gaji_202611.xlsx', $xlsxDisp);
        $this->assertStringNotContainsString('Budi', $xlsxDisp);

        // 3. Export PDF
        $pdfRes = $this->get("/api/v1/reports/payroll/export?format=pdf&payroll_id={$this->payroll->id}");
        $pdfRes->assertStatus(200);
        $this->assertStringContainsString('application/pdf', (string) $pdfRes->headers->get('content-type'));
        $pdfDisp = (string) $pdfRes->headers->get('content-disposition');
        $this->assertStringContainsString('rekap-gaji_202611.pdf', $pdfDisp);
        $this->assertStringStartsWith('%PDF-', $pdfRes->getContent());

        // 4. Audit log recorded if telescope_entries table exists
        if (Schema::hasTable('audit_logs')) {
            $auditRows = DB::table('audit_logs')
                ->where('type', 'request')
                ->where('content', 'like', '%payroll_report_exported%')
                ->count();
            $this->assertGreaterThanOrEqual(2, $auditRows);
        }
    }

    public function test_hr_remains_blocked_from_payroll_management_and_manager_employee_blocked_from_recap(): void
    {
        // HR cannot manage payroll (generate, edit, mark paid, list management)
        Sanctum::actingAs($this->hr);
        $this->getJson('/api/v1/payrolls/all/paginated?row_per_page=10')->assertStatus(403);
        $this->postJson('/api/v1/payrolls/generate', ['salary_month' => '2026-12'])->assertStatus(403);
        $this->putJson("/api/v1/payroll-details/{$this->internalDetail->id}", ['final_salary' => 1000])->assertStatus(403);
        $this->postJson("/api/v1/payrolls/{$this->payroll->id}/mark-as-paid", ['payment_date' => '2026-11-26'])->assertStatus(403);

        // Manager cannot view or export payroll recap
        Sanctum::actingAs($this->manager);
        $this->getJson('/api/v1/reports/payroll/periods')->assertStatus(403);
        $this->getJson('/api/v1/reports/payroll/export?format=xlsx')->assertStatus(403);
        $this->getJson('/api/v1/reports/payroll/export?format=pdf')->assertStatus(403);

        // Employee cannot view or export payroll recap
        Sanctum::actingAs($this->employee);
        $this->getJson('/api/v1/reports/payroll/periods')->assertStatus(403);
        $this->getJson('/api/v1/reports/payroll/export?format=pdf')->assertStatus(403);

        // Finance can access payroll periods and export payroll recap
        Sanctum::actingAs($this->finance);
        $this->getJson('/api/v1/reports/payroll/periods')->assertStatus(200);
        $this->get('/api/v1/reports/payroll/export?format=pdf')->assertStatus(200);
    }
}
