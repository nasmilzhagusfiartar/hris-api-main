<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\EmployeeProfile;
use App\Models\JobInformation;
use App\Models\LeaveRequest;
use App\Models\Payroll;
use App\Models\PayrollDetail;
use App\Models\ProfileChangeRequest;
use App\Models\Project;
use App\Models\Store;
use App\Models\Team;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class IdorProtectionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $this->seed(RolePermissionSeeder::class);
    }

    private function makeStaff(string $role, string $code, Store $store): array
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole($role);

        $profile = EmployeeProfile::create([
            'user_id' => $user->id,
            'code' => $code,
            'identity_number' => '3174'.str_pad((string) $user->id, 12, '0', STR_PAD_LEFT),
            'phone' => '08123333'.str_pad((string) $user->id, 4, '0', STR_PAD_LEFT),
            'date_of_birth' => '1994-01-01',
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
            'work_location' => 'store',
            'start_date' => '2024-01-01',
            'monthly_salary' => 5000000,
            'status' => 'active',
            'skill_level' => 'intermediate',
        ]);

        return [$user->fresh(['roles', 'employeeProfile.jobInformation.store']), $profile];
    }

    public function test_manager_store_a_cannot_access_store_b_records_by_id(): void
    {
        $storeA = Store::create([
            'name' => 'Store A',
            'code' => 'IDOR-A',
            'brand' => 'Toys City',
            'city' => 'Jakarta',
            'type' => Store::TYPE_STORE,
            'is_active' => true,
        ]);
        $storeB = Store::create([
            'name' => 'Store B',
            'code' => 'IDOR-B',
            'brand' => 'Toys City',
            'city' => 'Bekasi',
            'type' => Store::TYPE_STORE,
            'is_active' => true,
        ]);

        [$mgrA, $mgrAProfile] = $this->makeStaff('manager', 'MGR-IDOR-A', $storeA);
        [$empA, $empAProfile] = $this->makeStaff('employee', 'EMP-IDOR-A', $storeA);
        [$empB, $empBProfile] = $this->makeStaff('employee', 'EMP-IDOR-B', $storeB);

        $attA = Attendance::create([
            'employee_id' => $empAProfile->id,
            'date' => now()->toDateString(),
            'check_in' => now()->setTime(9, 0),
            'status' => 'present',
        ]);
        $attB = Attendance::create([
            'employee_id' => $empBProfile->id,
            'date' => now()->toDateString(),
            'check_in' => now()->setTime(9, 0),
            'status' => 'present',
        ]);
        $leaveB = LeaveRequest::create([
            'employee_id' => $empBProfile->id,
            'leave_type' => 'sick_leave',
            'start_date' => now()->addDay()->toDateString(),
            'end_date' => now()->addDay()->toDateString(),
            'total_days' => 1,
            'reason' => 'Sick',
            'status' => 'pending',
        ]);
        $teamB = Team::create([
            'store_id' => $storeB->id,
            'name' => 'Team B',
            'status' => 'active',
            'expected_size' => 5,
            'responsibilities' => [],
        ]);
        $projectB = Project::create([
            'name' => 'Project B',
            'type' => 'store_renovation',
            'store_id' => $storeB->id,
            'start_date' => now()->addDays(2)->toDateString(),
            'end_date' => now()->addDays(10)->toDateString(),
            'status' => 'upcoming',
        ]);

        Sanctum::actingAs($mgrA);

        // Own store A attendance is accessible
        $this->getJson("/api/v1/attendances/{$attA->id}")->assertOk();

        // Store B records MUST be 403
        $this->getJson("/api/v1/attendances/{$attB->id}")->assertStatus(403);
        $this->getJson("/api/v1/leave-requests/{$leaveB->id}")->assertStatus(403);
        $this->getJson("/api/v1/employees/{$empBProfile->id}")->assertStatus(403);
        $this->getJson("/api/v1/teams/{$teamB->id}")->assertStatus(404);
        $this->getJson("/api/v1/projects/{$projectB->id}")->assertStatus(403);
        $this->getJson("/api/v1/stores/{$storeB->id}")->assertStatus(403);
    }

    public function test_employee_cannot_access_other_employees_payslip_notification_or_change_request(): void
    {
        $store = Store::create([
            'name' => 'Store IDOR Self',
            'code' => 'IDOR-S',
            'brand' => 'Toys City',
            'city' => 'Jakarta',
            'type' => Store::TYPE_STORE,
            'is_active' => true,
        ]);

        [$emp1, $emp1Profile] = $this->makeStaff('employee', 'EMP-S1', $store);
        [$emp2, $emp2Profile] = $this->makeStaff('employee', 'EMP-S2', $store);

        $payroll = Payroll::create([
            'salary_month' => '2026-11-01',
            'period_start' => '2026-10-16',
            'period_end' => '2026-11-15',
            'pay_date' => '2026-11-28',
            'status' => 'paid',
            'payment_date' => '2026-11-28',
        ]);
        $payslip2 = PayrollDetail::create([
            'payroll_id' => $payroll->id,
            'employee_id' => $emp2Profile->id,
            'original_salary' => 5000000,
            'final_salary' => 5000000,
            'working_days' => 26,
            'attended_days' => 26,
            'absent_days' => 0,
        ]);

        $notifId = (string) Str::uuid();
        DB::table('notifications')->insert([
            'id' => $notifId,
            'type' => 'App\\Notifications\\TestNotification',
            'notifiable_type' => User::class,
            'notifiable_id' => $emp2->id,
            'data' => json_encode(['title' => 'Private']),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $changeReq2 = ProfileChangeRequest::create([
            'employee_profile_id' => $emp2Profile->id,
            'requested_by' => $emp2->id,
            'section' => ProfileChangeRequest::SECTION_PERSONAL_IDENTITY,
            'changes' => ['religion' => ['old' => null, 'new' => 'Islam']],
            'status' => ProfileChangeRequest::STATUS_PENDING,
        ]);

        Sanctum::actingAs($emp1);

        $this->getJson("/api/v1/my-payslips/{$payslip2->id}")->assertStatus(404);
        $this->get("/api/v1/my-payslips/{$payslip2->id}/download")->assertStatus(404);
        $this->patchJson("/api/v1/notifications/{$notifId}/read")->assertStatus(404);
        $this->getJson("/api/v1/profile-change-requests/{$changeReq2->id}")->assertStatus(403);
        $this->postJson("/api/v1/my-profile/change-requests/{$changeReq2->id}/cancel")->assertStatus(403);
    }
}
