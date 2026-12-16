<?php

namespace Tests\Feature;

use App\Interfaces\PayrollRepositoryInterface;
use App\Models\Attendance;
use App\Models\EmployeeProfile;
use App\Models\JobInformation;
use App\Models\LeaveRequest;
use App\Models\Store;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class LeaveBalanceTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    private User $hr;

    private int $seq = 1;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-06-01 09:00:00', 'Asia/Jakarta'));

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->seed([RoleSeeder::class, PermissionSeeder::class, RolePermissionSeeder::class]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->store = Store::create([
            'code' => 'STR-LV-01',
            'name' => 'Store Leave Test',
            'brand' => 'HIP',
            'type' => Store::TYPE_STORE,
            'city' => 'Jakarta',
            'is_active' => true,
        ]);

        $this->hr = User::factory()->create(['is_active' => true]);
        $this->hr->syncRoles(['hr']);
    }

    private function makeEmployee(string $startDate, string $employmentType = 'full_time', string $workLocation = 'office'): array
    {
        $n = $this->seq++;
        $user = User::factory()->create(['is_active' => true]);
        $user->syncRoles(['employee']);

        $emp = EmployeeProfile::create([
            'user_id' => $user->id,
            'code' => 'EMP-LV-'.str_pad((string) $n, 4, '0', STR_PAD_LEFT),
            'identity_number' => '317100000000'.str_pad((string) $n, 4, '0', STR_PAD_LEFT),
            'phone' => '08127700'.str_pad((string) $n, 4, '0', STR_PAD_LEFT),
            'date_of_birth' => '1994-01-01',
            'gender' => 'female',
            'place_of_birth' => 'Jakarta',
            'address' => 'Jl. Leave',
            'city' => 'Jakarta',
            'postal_code' => '10110',
        ]);

        JobInformation::create([
            'employee_id' => $emp->id,
            'job_title' => $employmentType === 'vendor' ? 'Brand Promoter' : 'Staff',
            'store_id' => $this->store->id,
            'years_experience' => 2,
            'status' => 'active',
            'employment_type' => $employmentType,
            'vendor_name' => $employmentType === 'vendor' ? 'Hasbro Indonesia' : null,
            'work_location' => $workLocation,
            'start_date' => $startDate,
            'monthly_salary' => $employmentType === 'vendor' ? 0 : 6000000,
            'skill_level' => 'intermediate',
        ]);

        return [$user, $emp->fresh(['user', 'jobInformation'])];
    }

    private function nextMonday(): Carbon
    {
        $d = now()->addWeek()->startOfWeek(Carbon::MONDAY);

        return $d;
    }

    public function test_tenure_under_12_months_has_zero_balance_and_annual_leave_is_rejected(): void
    {
        $startDate = now()->subMonths(6)->toDateString();
        $expectedEligible = Carbon::parse($startDate)->addMonthsNoOverflow(12)->format('d M Y');
        [$user] = $this->makeEmployee($startDate);

        Sanctum::actingAs($user);

        $stats = $this->getJson('/api/v1/my-attendance-statistics')->assertStatus(200);
        $this->assertSame(0, $stats->json('data.leave_balance'));
        $this->assertFalse($stats->json('data.leave_eligible'));
        $this->assertSame("Eligible from {$expectedEligible}", $stats->json('data.leave_eligible_from_label'));

        $monday = $this->nextMonday();
        $this->postJson('/api/v1/leave-requests', [
            'leave_type' => 'annual_leave',
            'start_date' => $monday->toDateString(),
            'end_date' => $monday->copy()->addDay()->toDateString(),
            'reason' => 'Early annual leave',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['leave_type']);

        // Sick leave is still allowed even when tenure < 12 months
        $this->postJson('/api/v1/leave-requests', [
            'leave_type' => 'sick_leave',
            'start_date' => $monday->toDateString(),
            'end_date' => $monday->toDateString(),
            'reason' => 'Fever',
        ])->assertStatus(201);
    }

    public function test_tenure_at_least_12_months_deducts_only_approved_annual_leave_and_rejects_over_quota(): void
    {
        [$user, $emp] = $this->makeEmployee(now()->subMonths(18)->toDateString(), 'full_time', 'office');

        // Approved sick leave (3 working days) MUST NOT reduce annual leave balance
        $sickMon = $this->nextMonday()->subWeeks(2);
        LeaveRequest::create([
            'employee_id' => $emp->id,
            'leave_type' => 'sick_leave',
            'start_date' => $sickMon->toDateString(),
            'end_date' => $sickMon->copy()->addDays(2)->toDateString(),
            'total_days' => 3,
            'reason' => 'Flu',
            'status' => 'approved',
        ]);

        // Approved annual leave (Mon-Tue = 2 working days) reduces 12 -> 10
        $annMon = $this->nextMonday()->subWeek();
        LeaveRequest::create([
            'employee_id' => $emp->id,
            'leave_type' => 'annual_leave',
            'start_date' => $annMon->toDateString(),
            'end_date' => $annMon->copy()->addDay()->toDateString(),
            'total_days' => 2,
            'reason' => 'Personal trip',
            'status' => 'approved',
        ]);

        // Pending annual leave MUST NOT reduce balance yet
        $pendMon = $this->nextMonday();
        LeaveRequest::create([
            'employee_id' => $emp->id,
            'leave_type' => 'annual_leave',
            'start_date' => $pendMon->toDateString(),
            'end_date' => $pendMon->toDateString(),
            'total_days' => 1,
            'reason' => 'Pending leave',
            'status' => 'pending',
        ]);

        Sanctum::actingAs($user);

        $stats = $this->getJson('/api/v1/my-attendance-statistics')->assertStatus(200);
        $this->assertSame(10, $stats->json('data.leave_balance'));
        $this->assertTrue($stats->json('data.leave_eligible'));

        // Requesting 11 working days (exceeding remaining 10) -> 422
        $farMon = $this->nextMonday()->addWeeks(2);
        $this->postJson('/api/v1/leave-requests', [
            'leave_type' => 'annual_leave',
            'start_date' => $farMon->toDateString(),
            'end_date' => $farMon->copy()->addDays(14)->toDateString(), // 11 Mon-Fri working days
            'reason' => 'Long holiday',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['leave_type']);
    }

    public function test_vendor_with_12_months_tenure_can_request_leave_and_remains_excluded_from_payroll(): void
    {
        [$regularUser, $regularEmp] = $this->makeEmployee(now()->subMonths(24)->toDateString(), 'full_time', 'store');
        [$vendorUser, $vendorEmp] = $this->makeEmployee(now()->subMonths(24)->toDateString(), 'vendor', 'store');

        // Vendor can view my-leave-requests & submit annual leave
        Sanctum::actingAs($vendorUser);
        $this->getJson('/api/v1/my-leave-requests')->assertStatus(200);

        $monday = $this->nextMonday();
        $leaveRes = $this->postJson('/api/v1/leave-requests', [
            'leave_type' => 'annual_leave',
            'start_date' => $monday->toDateString(),
            'end_date' => $monday->copy()->addDays(2)->toDateString(), // 3 working days
            'reason' => 'Vendor annual leave',
        ])->assertStatus(201);

        $leaveId = $leaveRes->json('data.id');

        // HR sees vendor leave request in list (with employee_leave_balance) and approves it
        Sanctum::actingAs($this->hr);
        $listRes = $this->getJson('/api/v1/leave-requests')->assertStatus(200);
        $vendorRow = collect($listRes->json('data'))->firstWhere('id', $leaveId);
        $this->assertNotNull($vendorRow);
        $this->assertSame(12, $vendorRow['employee_leave_balance']['remaining']);

        $this->postJson("/api/v1/leave-requests/approve/{$leaveId}")->assertStatus(200);

        // Vendor balance is now 12 - 3 = 9
        Sanctum::actingAs($vendorUser);
        $stats = $this->getJson('/api/v1/my-attendance-statistics')->assertStatus(200);
        $this->assertSame(9, $stats->json('data.leave_balance'));

        // Vendor is STILL blocked from payslips & excluded from payroll generation
        $this->getJson('/api/v1/my-payslips')->assertStatus(403);

        $pastDay = now()->day > 1 ? now()->subDay() : now();
        foreach ([$regularEmp, $vendorEmp] as $e) {
            Attendance::create([
                'employee_id' => $e->id,
                'date' => $pastDay->toDateString(),
                'check_in' => $pastDay->copy()->setTime(9, 0),
                'check_out' => $pastDay->copy()->setTime(17, 0),
                'status' => 'present',
            ]);
        }

        $payroll = app(PayrollRepositoryInterface::class)->generatePayroll(now()->format('Y-m'));
        $payrollEmpIds = $payroll->payrollDetails()->pluck('employee_id')->all();
        $this->assertContains($regularEmp->id, $payrollEmpIds);
        $this->assertNotContains($vendorEmp->id, $payrollEmpIds);
    }

    public function test_pending_requests_cannot_exceed_quota_and_approve_rechecks_balance_to_prevent_negative(): void
    {
        [$user, $emp] = $this->makeEmployee(now()->subMonths(24)->toDateString(), 'full_time', 'office');

        // Two non-overlapping future weekday ranges in the current calendar year
        $range1Start = now()->copy()->next(Carbon::MONDAY);
        $range1End = $range1Start->copy()->addDays(9); // Mon-Fri + Mon-Wed = 8 working days

        $range2Start = $range1Start->copy()->addWeeks(2); // Monday in same year
        $range2End = $range2Start->copy()->addDays(4); // Mon-Fri = 5 working days (8 + 5 = 13 > 12)

        Sanctum::actingAs($user);

        // First pending request (8 working days) -> 201
        $this->postJson('/api/v1/leave-requests', [
            'leave_type' => 'annual_leave',
            'start_date' => $range1Start->toDateString(),
            'end_date' => $range1End->toDateString(),
            'reason' => 'First annual leave block',
        ])->assertStatus(201);

        // Stats expose remaining = 12, pending = 8, available = 4
        $stats = $this->getJson('/api/v1/my-attendance-statistics')->assertStatus(200);
        $this->assertSame(12, $stats->json('data.leave_balance'));
        $this->assertSame(8, $stats->json('data.leave_pending'));
        $this->assertSame(4, $stats->json('data.leave_available'));

        $dashStats = $this->getJson('/api/v1/dashboard/my-statistics')->assertStatus(200);
        $this->assertSame(12, $dashStats->json('data.leave_balance'));
        $this->assertSame(8, $dashStats->json('data.leave_pending'));

        // Second pending request (5 working days; 8 + 5 = 13 > 12) -> 422 mentioning 4 available days
        $secondRes = $this->postJson('/api/v1/leave-requests', [
            'leave_type' => 'annual_leave',
            'start_date' => $range2Start->toDateString(),
            'end_date' => $range2End->toDateString(),
            'reason' => 'Second annual leave exceeding quota',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['leave_type']);

        $this->assertStringContainsString('4 more days', (string) $secondRes->json('errors.leave_type.0'));

        // Simulate concurrent/legacy state where 10 days are already approved earlier this year and a pending 4-day request exists
        $approvedStart = Carbon::create($range1Start->year, 2, 1)->next(Carbon::MONDAY);
        LeaveRequest::create([
            'employee_id' => $emp->id,
            'leave_type' => 'annual_leave',
            'start_date' => $approvedStart->toDateString(),
            'end_date' => $approvedStart->copy()->addDays(11)->toDateString(), // 10 Mon-Fri working days
            'total_days' => 10,
            'reason' => 'Approved block',
            'status' => 'approved',
        ]);

        $pendingExcessStart = $approvedStart->copy()->addWeeks(4);
        $pendingExcess = LeaveRequest::create([
            'employee_id' => $emp->id,
            'leave_type' => 'annual_leave',
            'start_date' => $pendingExcessStart->toDateString(),
            'end_date' => $pendingExcessStart->copy()->addDays(3)->toDateString(), // 4 working days (> remaining 2)
            'total_days' => 4,
            'reason' => 'Would cause negative balance',
            'status' => 'pending',
        ]);

        // HR approving the 4-day request when only 2 days remain -> 422, status stays pending
        Sanctum::actingAs($this->hr);
        $this->postJson("/api/v1/leave-requests/approve/{$pendingExcess->id}")
            ->assertStatus(422)
            ->assertJsonValidationErrors(['leave_request']);

        $this->assertSame('pending', $pendingExcess->fresh()->status->value ?? (string) $pendingExcess->fresh()->status);
    }
}
