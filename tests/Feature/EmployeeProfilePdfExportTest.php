<?php

namespace Tests\Feature;

use App\Models\BankInformation;
use App\Models\EmergencyContact;
use App\Models\EmployeeEducation;
use App\Models\EmployeeProfile;
use App\Models\JobInformation;
use App\Models\Store;
use App\Models\User;
use App\Services\EmployeeProfilePdfService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class EmployeeProfilePdfExportTest extends TestCase
{
    use RefreshDatabase;

    private Role $superAdminRole;

    private Role $hrRole;

    private Role $managerRole;

    private Role $employeeRole;

    protected function setUp(): void
    {
        parent::setUp();

        $this->superAdminRole = Role::firstOrCreate(['name' => 'super-admin', 'guard_name' => 'sanctum']);
        $this->hrRole = Role::firstOrCreate(['name' => 'hr', 'guard_name' => 'sanctum']);
        $this->managerRole = Role::firstOrCreate(['name' => 'manager', 'guard_name' => 'sanctum']);
        $this->employeeRole = Role::firstOrCreate(['name' => 'employee', 'guard_name' => 'sanctum']);

        $exportPerm = Permission::firstOrCreate(['name' => 'employee-export', 'guard_name' => 'sanctum']);
        $profilePerm = Permission::firstOrCreate(['name' => 'profile-view', 'guard_name' => 'sanctum']);
        $payrollPerm = Permission::firstOrCreate(['name' => 'payroll-list', 'guard_name' => 'sanctum']);

        $this->superAdminRole->givePermissionTo([$exportPerm, $profilePerm, $payrollPerm]);
        $this->hrRole->givePermissionTo([$exportPerm, $profilePerm]);
        $this->managerRole->givePermissionTo([$profilePerm]);
        $this->employeeRole->givePermissionTo([$profilePerm]);
    }

    private function createEmployeeWithDetails(array $overrides = []): EmployeeProfile
    {
        $user = User::factory()->create([
            'name' => $overrides['name'] ?? 'Budi Santoso',
            'email' => $overrides['email'] ?? ('budi.'.uniqid().'@example.com'),
            'is_active' => true,
        ]);
        $user->assignRole($this->employeeRole);

        $profile = EmployeeProfile::create([
            'user_id' => $user->id,
            'code' => $overrides['code'] ?? 'EMP-2026-001',
            'identity_number' => $overrides['identity_number'] ?? ('317401'.random_int(1000000000, 9999999999)),
            'phone' => '081234567890',
            'date_of_birth' => '1995-05-15',
            'gender' => 'male',
            'place_of_birth' => 'Jakarta',
            'address' => 'Jl. Sudirman No. 10',
            'city' => 'Jakarta',
            'postal_code' => '10220',
        ]);

        JobInformation::create([
            'employee_id' => $profile->id,
            'job_title' => 'Sales Associate',
            'department' => 'sales',
            'store_id' => $overrides['store_id'] ?? null,
            'years_experience' => 2,
            'status' => 'active',
            'employment_type' => 'full_time',
            'work_location' => 'store',
            'start_date' => '2024-01-10',
            'monthly_salary' => 8500000,
            'skill_level' => 'intermediate',
        ]);

        BankInformation::create([
            'employee_id' => $profile->id,
            'bank_name' => 'BCA',
            'account_holder_name' => $user->name,
            'account_number' => $overrides['account_number'] ?? ('1234'.random_int(10000000, 99999999)),
            'bank_branch' => 'KCP Sudirman',
            'account_type' => 'payroll',
        ]);

        EmployeeEducation::create([
            'employee_id' => $profile->id,
            'level' => 's1',
            'institution' => 'Universitas Indonesia',
            'major' => 'Management',
            'start_year' => 2013,
            'end_year' => 2017,
            'gpa' => 3.75,
            'is_highest' => true,
        ]);

        EmergencyContact::create([
            'employee_id' => $profile->id,
            'full_name' => 'Siti Santoso',
            'relationship' => 'Spouse',
            'phone' => '081298765432',
            'email' => 'siti@example.com',
        ]);

        return $profile->fresh();
    }

    public function test_hr_can_export_employee_pdf_and_audit_log_is_recorded(): void
    {
        $hr = User::factory()->create(['name' => 'HR Officer', 'is_active' => true]);
        $hr->assignRole($this->hrRole);

        $employee = $this->createEmployeeWithDetails(['code' => 'EMP-2026-101']);

        Sanctum::actingAs($hr);
        $response = $this->get("/api/v1/employees/{$employee->id}/export-pdf");

        $response->assertStatus(200);
        $this->assertStringContainsString('application/pdf', (string) $response->headers->get('Content-Type'));

        $disposition = (string) $response->headers->get('Content-Disposition');
        $this->assertStringContainsString('attachment;', $disposition);
        $this->assertMatchesRegularExpression('/employee-EMP-2026-101-\d{8}\.pdf/', $disposition);
        $this->assertStringNotContainsString('Budi', $disposition);

        $this->assertStringStartsWith('%PDF-', (string) $response->getContent());

        // Verify Audit Log entry recorded
        $auditRows = DB::table('audit_logs')
            ->where('type', 'request')
            ->get()
            ->map(fn ($r) => json_decode((string) $r->content, true))
            ->filter(fn ($c) => ($c['mfa_event'] ?? null) === 'employee_exported')
            ->values();

        $this->assertCount(1, $auditRows);
        $meta = $auditRows[0]['mfa_meta'] ?? [];
        $this->assertSame($employee->id, $meta['employee_profile_id'] ?? null);
        $this->assertSame('EMP-2026-101', $meta['employee_code'] ?? null);
        $this->assertFalse($meta['include_salary'] ?? true);
        $this->assertFalse($meta['show_full_sensitive'] ?? true);
    }

    public function test_employee_cannot_export_other_employee_profile_but_can_export_own_profile(): void
    {
        $emp1 = $this->createEmployeeWithDetails(['name' => 'Emp One', 'code' => 'EMP-2026-201']);
        $emp2 = $this->createEmployeeWithDetails(['name' => 'Emp Two', 'code' => 'EMP-2026-202']);

        Sanctum::actingAs($emp1->user);

        // Cannot export someone else's profile via admin endpoint
        $this->get("/api/v1/employees/{$emp2->id}/export-pdf")
            ->assertStatus(403);

        // Can export own profile via dedicated self-service endpoint
        $own = $this->get('/api/v1/my-profile/export-pdf');
        $own->assertStatus(200);
        $this->assertStringContainsString('application/pdf', (string) $own->headers->get('Content-Type'));
        $this->assertStringContainsString('employee-EMP-2026-201-', (string) $own->headers->get('Content-Disposition'));
        $this->assertStringStartsWith('%PDF-', (string) $own->getContent());
    }

    public function test_store_head_is_blocked_from_exporting_other_employees(): void
    {
        $manager = User::factory()->create(['name' => 'Store Head A', 'is_active' => true]);
        $manager->assignRole($this->managerRole);

        $storeA = Store::create([
            'code' => 'STR-A',
            'name' => 'Store Alpha',
            'brand' => 'Toys City',
            'city' => 'Jakarta',
            'is_active' => true,
            'head_user_id' => $manager->id,
        ]);
        $storeB = Store::create([
            'code' => 'STR-B',
            'name' => 'Store Beta',
            'brand' => 'Toys City',
            'city' => 'Bandung',
            'is_active' => true,
        ]);

        $empInStoreA = $this->createEmployeeWithDetails(['code' => 'EMP-A01', 'store_id' => $storeA->id]);
        $empInStoreB = $this->createEmployeeWithDetails(['code' => 'EMP-B01', 'store_id' => $storeB->id]);

        Sanctum::actingAs($manager);

        // Manager no longer has employee-export permission -> 403 for all employees
        $this->get("/api/v1/employees/{$empInStoreA->id}/export-pdf")
            ->assertStatus(403);

        $this->get("/api/v1/employees/{$empInStoreB->id}/export-pdf")
            ->assertStatus(403);
    }

    public function test_sensitive_data_is_masked_by_default_and_salary_requires_payroll_permission_plus_option(): void
    {
        $this->assertSame('3174********0001', EmployeeProfilePdfService::maskSensitive('3174012345670001'));
        $this->assertSame('1234****9012', EmployeeProfilePdfService::maskSensitive('123456789012'));

        $hr = User::factory()->create(['name' => 'HR No Payroll', 'is_active' => true]);
        $hr->assignRole($this->hrRole);

        $superAdmin = User::factory()->create(['name' => 'Super Admin', 'is_active' => true]);
        $superAdmin->assignRole($this->superAdminRole);

        $employee = $this->createEmployeeWithDetails([
            'code' => 'EMP-SENS-01',
            'identity_number' => '3174012345670001',
            'account_number' => '123456789012',
        ]);

        // HR requests include_salary=1 without payroll permission -> include_salary forced false in audit/meta
        Sanctum::actingAs($hr);
        $this->get("/api/v1/employees/{$employee->id}/export-pdf?include_salary=1")
            ->assertStatus(200);

        $hrAudit = DB::table('audit_logs')
            ->where('type', 'request')
            ->orderByDesc('sequence')
            ->get()
            ->map(fn ($r) => json_decode((string) $r->content, true))
            ->first(fn ($c) => ($c['mfa_event'] ?? null) === 'employee_exported');

        $this->assertFalse($hrAudit['mfa_meta']['include_salary'] ?? true);
        $this->assertFalse($hrAudit['mfa_meta']['show_full_sensitive'] ?? true);

        // Verify Blade HTML rendering: default masks NIK & account and omits salary
        $defaultHtml = view('pdf.employee-profile', [
            'company' => ['name' => 'HIP HRIS'],
            'companyLogoDataUri' => null,
            'employee' => $employee->load(['user', 'jobInformation.store', 'educations', 'emergencyContacts', 'bankInformation']),
            'job' => $employee->jobInformation,
            'activeTeamNames' => [],
            'photoDataUri' => null,
            'identityDisplay' => EmployeeProfilePdfService::maskSensitive($employee->identity_number),
            'bankAccountDisplay' => EmployeeProfilePdfService::maskSensitive($employee->bankInformation->account_number),
            'showFullSensitive' => false,
            'includeSalary' => false,
            'tenure' => '2 years',
            'printDateWib' => '01 Dec 2026',
            'footerText' => 'Generated by HR No Payroll (HR) on 01 Dec 2026, 20:00 WIB — HIP HRIS',
        ])->render();

        $this->assertStringContainsString('3174********0001', $defaultHtml);
        $this->assertStringContainsString('1234****9012', $defaultHtml);
        $this->assertStringNotContainsString('3174012345670001', $defaultHtml);
        $this->assertStringNotContainsString('123456789012', $defaultHtml);
        $this->assertStringNotContainsString('8.500.000', $defaultHtml);
        $this->assertStringContainsString('CONFIDENTIAL', $defaultHtml);

        // Super Admin with payroll permission + include_salary=1 + show_full_sensitive=1
        Sanctum::actingAs($superAdmin);
        $this->get("/api/v1/employees/{$employee->id}/export-pdf?include_salary=1&show_full_sensitive=1")
            ->assertStatus(200);

        $saAudit = DB::table('audit_logs')
            ->where('type', 'request')
            ->orderByDesc('sequence')
            ->get()
            ->map(fn ($r) => json_decode((string) $r->content, true))
            ->first(fn ($c) => ($c['mfa_event'] ?? null) === 'employee_exported');

        $this->assertTrue($saAudit['mfa_meta']['include_salary'] ?? false);
        $this->assertTrue($saAudit['mfa_meta']['show_full_sensitive'] ?? false);
    }
}
