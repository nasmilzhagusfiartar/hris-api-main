<?php

namespace Tests\Feature;

use App\Enums\LeaveType;
use App\Models\BankInformation;
use App\Models\EmployeeProfile;
use App\Models\JobInformation;
use App\Models\LeaveRequest;
use App\Models\Payroll;
use App\Models\Store;
use App\Models\User;
use App\Services\LeaveBalanceService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class StageTwoMediumPriorityFixesTest extends TestCase
{
    use RefreshDatabase;

    private Store $hoStore;

    private Store $storeA;

    private Store $storeB;

    private User $admin;

    private User $finance;

    private User $managerA;

    private User $hoUser;

    private EmployeeProfile $hoEmp;

    private User $storeUser;

    private EmployeeProfile $storeEmp;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->seed(PermissionSeeder::class);
        $this->seed(RolePermissionSeeder::class);

        $this->admin = User::factory()->create([
            'email' => 'admin-s2@hip.co.id',
            'password' => Hash::make('OldPassword1!'),
            'is_active' => true,
            'must_change_password' => false,
        ]);
        $this->admin->assignRole('admin');

        $this->finance = User::factory()->create(['email' => 'fin-s2@hip.co.id', 'is_active' => true, 'must_change_password' => false]);
        $this->finance->assignRole('finance');

        $this->managerA = User::factory()->create(['email' => 'mgr-a-s2@hip.co.id', 'is_active' => true, 'must_change_password' => false]);
        $this->managerA->assignRole('manager');

        $this->hoStore = Store::create([
            'code' => 'HO-S2',
            'name' => 'Head Office',
            'brand' => 'PT Toys City',
            'city' => 'Bekasi',
            'type' => Store::TYPE_HEAD_OFFICE,
            'is_active' => true,
        ]);
        $this->storeA = Store::create([
            'code' => 'SA-S2',
            'name' => 'Toys City Store A',
            'brand' => 'Toys City',
            'city' => 'Jakarta',
            'type' => Store::TYPE_STORE,
            'is_active' => true,
            'head_user_id' => $this->managerA->id,
        ]);
        $this->storeB = Store::create([
            'code' => 'SB-S2',
            'name' => 'Toys City Store B',
            'brand' => 'Toys City',
            'city' => 'Tangerang',
            'type' => Store::TYPE_STORE,
            'is_active' => true,
        ]);

        [$this->hoUser, $this->hoEmp] = $this->makeEmployee('ho-s2@hip.co.id', $this->hoStore, 'office', 6000000, '3171011708952001');
        [$this->storeUser, $this->storeEmp] = $this->makeEmployee('store-s2@hip.co.id', $this->storeA, 'store', 5000000, '3171011708952002');
    }

    private function makeEmployee(string $email, Store $store, string $workLocation, float $salary, string $nik): array
    {
        $u = User::factory()->create(['email' => $email, 'is_active' => true, 'must_change_password' => false]);
        $u->assignRole('employee');
        $p = EmployeeProfile::create([
            'user_id' => $u->id,
            'code' => 'EMP'.random_int(10000, 99999),
            'identity_number' => $nik,
            'phone' => '0812'.random_int(10000000, 99999999),
            'date_of_birth' => '1995-08-17',
            'gender' => 'male',
            'place_of_birth' => 'Jakarta',
            'address' => 'Jl. Test',
            'city' => 'Jakarta',
            'postal_code' => '12345',
        ]);
        JobInformation::create([
            'employee_id' => $p->id,
            'store_id' => $store->id,
            'job_title' => 'Staff',
            'years_experience' => 2,
            'status' => 'active',
            'employment_type' => 'full_time',
            'work_location' => $workLocation,
            'start_date' => '2024-01-01',
            'monthly_salary' => $salary,
        ]);

        return [$u, $p];
    }

    public function test_bug04_calculate_days_matches_ho_vs_store_rules(): void
    {
        // Mon 2026-12-21 to Sun 2026-12-27 (7 calendar days):
        // HO (Mon-Fri) = 5 days; Store (7 calendar days - 1 rest day) = 6 days
        Sanctum::actingAs($this->hoUser);
        $this->getJson('/api/v1/leave-requests/calculate-days?start_date=2026-12-21&end_date=2026-12-27')
            ->assertOk()
            ->assertJsonPath('data.total_days', 5);

        Sanctum::actingAs($this->storeUser);
        $this->getJson('/api/v1/leave-requests/calculate-days?start_date=2026-12-21&end_date=2026-12-27')
            ->assertOk()
            ->assertJsonPath('data.total_days', 6);
    }

    public function test_bug05_cross_year_leave_splits_days_across_years_and_sums_multiple_pending(): void
    {
        // HO employee: 2026-12-28 (Mon) to 2027-01-03 (Sun) -> 2026 has 4 weekdays (Dec 28,29,30,31), 2027 has 1 weekday (Jan 1)
        LeaveRequest::create([
            'employee_id' => $this->hoEmp->id,
            'leave_type' => LeaveType::ANNUAL_LEAVE->value,
            'start_date' => '2026-12-28',
            'end_date' => '2027-01-03',
            'total_days' => 5,
            'reason' => 'Year-end family trip',
            'status' => 'pending',
        ]);
        // Second pending request in 2026 (2 weekdays: Dec 21-22)
        LeaveRequest::create([
            'employee_id' => $this->hoEmp->id,
            'leave_type' => LeaveType::ANNUAL_LEAVE->value,
            'start_date' => '2026-12-21',
            'end_date' => '2026-12-22',
            'total_days' => 2,
            'reason' => 'Personal errand',
            'status' => 'pending',
        ]);

        /** @var LeaveBalanceService $svc */
        $svc = app(LeaveBalanceService::class);
        $summary2026 = $svc->getAnnualLeaveSummary($this->hoEmp, 2026);
        $summary2027 = $svc->getAnnualLeaveSummary($this->hoEmp, 2027);

        // 2026 pending = 4 (from cross-year) + 2 = 6; 2027 pending = 1
        $this->assertSame(6, $summary2026['pending']);
        $this->assertSame(1, $summary2027['pending']);
    }

    public function test_bug06_employee_profile_pdf_export_logs_employee_profile_exported(): void
    {
        Sanctum::actingAs($this->admin);
        DB::table('audit_logs')->delete();

        $this->get("/api/v1/employees/{$this->hoEmp->id}/export-pdf")
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');

        $this->assertTrue(
            DB::table('audit_logs')
                ->where('event', 'employee_profile_exported')
                ->where('category', 'export')
                ->where('user_id', $this->admin->id)
                ->exists()
        );
    }

    public function test_bug07_single_audit_entry_per_action_and_named_events(): void
    {
        Sanctum::actingAs($this->admin);
        DB::table('audit_logs')->delete();

        // 1. Change password -> MUST produce exactly 1 audit entry with event = password_changed
        $this->postJson('/api/v1/settings/change-password', [
            'current_password' => 'OldPassword1!',
            'new_password' => 'NewPassword2@',
            'new_password_confirmation' => 'NewPassword2@',
        ])->assertOk();

        $pwLogs = DB::table('audit_logs')->where('uri', 'like', '%change-password%')->get();
        $this->assertCount(1, $pwLogs);
        $this->assertSame('password_changed', $pwLogs->first()->event);

        // 2. Approve leave -> exactly 1 audit entry with event = leave_approved (not null)
        $leave = LeaveRequest::create([
            'employee_id' => $this->storeEmp->id,
            'leave_type' => LeaveType::SICK_LEAVE->value,
            'start_date' => '2026-12-20',
            'end_date' => '2026-12-20',
            'total_days' => 1,
            'reason' => 'Sick fever rest needed',
            'status' => 'pending',
        ]);
        DB::table('audit_logs')->delete();

        $this->postJson("/api/v1/leave-requests/approve/{$leave->id}")->assertOk();
        $approveLogs = DB::table('audit_logs')->get();
        $this->assertCount(1, $approveLogs);
        $this->assertSame('leave_approved', $approveLogs->first()->event);
    }

    public function test_bug08_and_bug16_payroll_generate_sets_draft_and_skips_zero_salary(): void
    {
        // Add an employee with 0 salary
        [, $zeroSalaryEmp] = $this->makeEmployee('zero-sal@hip.co.id', $this->hoStore, 'office', 0, '3171011708952009');

        Sanctum::actingAs($this->finance);
        $res = $this->postJson('/api/v1/payrolls/generate', ['salary_month' => '2027-02'])
            ->assertOk()
            ->assertJsonPath('data.status', Payroll::STATUS_DRAFT)
            ->assertJsonPath('data.skipped_zero_salary_count', 1);

        $payrollId = $res->json('data.id');
        $payroll = Payroll::with('payrollDetails')->findOrFail($payrollId);
        $this->assertSame(Payroll::STATUS_DRAFT, $payroll->status);
        $this->assertFalse($payroll->payrollDetails->contains('employee_id', $zeroSalaryEmp->id));
        $this->assertTrue($payroll->payrollDetails->contains('employee_id', $this->hoEmp->id));
    }

    public function test_bug17_manager_export_attendance_out_of_scope_store_returns_403(): void
    {
        Sanctum::actingAs($this->managerA);

        $this->getJson("/api/v1/reports/attendance/export?format=pdf&start_date=2026-12-01&end_date=2026-12-10&store_id={$this->storeB->id}")
            ->assertStatus(403);

        $this->getJson("/api/v1/reports/attendance/export-excel?start_date=2026-12-01&end_date=2026-12-10&store_id={$this->storeB->id}")
            ->assertStatus(403);
    }

    public function test_bug13_self_service_bank_account_conflict_returns_generic_message_and_logs_audit(): void
    {
        BankInformation::create([
            'employee_id' => $this->storeEmp->id,
            'bank_name' => 'bca',
            'account_number' => '1234567890',
            'account_holder_name' => 'Store Staff',
        ]);

        Sanctum::actingAs($this->hoUser);
        DB::table('audit_logs')->delete();

        $res = $this->postJson('/api/v1/my-profile/change-requests', [
            'section' => 'bank_information',
            'payload' => [
                'bank_name' => 'bca',
                'account_number' => '1234567890',
                'account_holder_name' => 'HO Staff',
            ],
            'reason' => 'Updating my bank account number for salary transfer',
        ])->assertStatus(422);

        $errors = $res->json('data.errors.account_number.0') ?? $res->json('errors.account_number.0');
        $this->assertSame('This account number cannot be used. Please contact HR.', $errors);
        $this->assertStringNotContainsString('already been taken', $res->getContent());

        $this->assertTrue(
            DB::table('audit_logs')->where('event', 'bank_account_conflict')->exists()
        );
    }
}
