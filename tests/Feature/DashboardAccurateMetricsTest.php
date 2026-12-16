<?php

namespace Tests\Feature;

use App\Enums\AttendanceStatus;
use App\Enums\EmploymentType;
use App\Enums\JobStatus;
use App\Enums\LeaveType;
use App\Enums\ProjectPriority;
use App\Enums\ProjectStatus;
use App\Enums\ProjectType;
use App\Models\Attendance;
use App\Models\EmployeeProfile;
use App\Models\JobInformation;
use App\Models\LeaveRequest;
use App\Models\Project;
use App\Models\Store;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class DashboardAccurateMetricsTest extends TestCase
{
    use RefreshDatabase;

    private Store $hoStore;

    private Store $storeA;

    private Store $storeB;

    protected function setUp(): void
    {
        parent::setUp();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->seed([RoleSeeder::class, PermissionSeeder::class, RolePermissionSeeder::class]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Cache::flush();

        $this->hoStore = Store::where('type', Store::TYPE_HEAD_OFFICE)->first()
            ?? Store::create([
                'code' => 'HO-01',
                'type' => Store::TYPE_HEAD_OFFICE,
                'name' => 'Head Office',
                'brand' => 'PT Toys City',
                'city' => 'Bekasi',
                'is_active' => true,
            ]);

        $this->storeA = Store::create([
            'code' => '01',
            'type' => Store::TYPE_STORE,
            'name' => 'Toys City Branch A',
            'brand' => 'Toys City',
            'city' => 'Bekasi',
            'is_active' => true,
        ]);

        $this->storeB = Store::create([
            'code' => '02',
            'type' => Store::TYPE_STORE,
            'name' => 'Toys City Branch B',
            'brand' => 'Toys City',
            'city' => 'Bogor',
            'is_active' => true,
        ]);
    }

    private function createStaff(
        string $email,
        string $role,
        Store $store,
        string $status = JobStatus::ACTIVE->value,
        string $empType = EmploymentType::FULL_TIME->value,
        string $startDate = '2025-01-01',
        ?string $endDate = null
    ): EmployeeProfile {
        $user = User::factory()->create([
            'name' => 'Staff '.$email,
            'email' => $email,
            'is_active' => $status === JobStatus::ACTIVE->value,
        ]);
        $user->syncRoles([$role]);

        $profile = EmployeeProfile::create([
            'user_id' => $user->id,
            'code' => 'EMP-'.substr(md5($email), 0, 6),
            'identity_number' => '317101'.random_int(1000000000, 9999999999),
            'phone' => '0812'.random_int(10000000, 99999999),
            'date_of_birth' => '1995-01-01',
            'gender' => 'male',
            'place_of_birth' => 'Bekasi',
            'address' => 'Bekasi',
            'city' => 'Bekasi',
            'postal_code' => '17411',
        ]);

        JobInformation::create([
            'employee_id' => $profile->id,
            'store_id' => $store->id,
            'job_title' => $empType === EmploymentType::VENDOR->value ? 'Sales Counter' : 'Staff',
            'years_experience' => 2,
            'status' => $status,
            'employment_type' => $empType,
            'work_location' => $store->type === Store::TYPE_HEAD_OFFICE ? 'office' : 'store',
            'start_date' => $startDate,
            'end_date' => $endDate,
            'monthly_salary' => $empType === EmploymentType::VENDOR->value ? 0 : 5000000,
        ]);

        return $profile->load('user', 'jobInformation.store');
    }

    public function test_dashboard_today_card_uses_attendance_date_respects_manager_scope_and_omits_attendance_rate(): void
    {
        $today = now('Asia/Jakarta')->startOfDay();
        $yesterday = $today->copy()->subDay();

        $adminEmp = $this->createStaff('admin-dash@example.com', 'admin', $this->hoStore, JobStatus::ACTIVE->value, EmploymentType::FULL_TIME->value, '2024-01-01');
        $mgrA = $this->createStaff('mgra-dash@example.com', 'manager', $this->storeA, JobStatus::ACTIVE->value, EmploymentType::FULL_TIME->value, '2024-01-01');
        $this->storeA->update(['head_user_id' => $mgrA->user_id]);
        $vendorA = $this->createStaff('vendora-dash@example.com', 'employee', $this->storeA, JobStatus::ACTIVE->value, EmploymentType::VENDOR->value, $today->copy()->startOfMonth()->toDateString());
        $staffB = $this->createStaff('staffb-dash@example.com', 'employee', $this->storeB, JobStatus::ACTIVE->value, EmploymentType::FULL_TIME->value, '2024-01-01');
        $resignedEmp = $this->createStaff('resign-dash@example.com', 'employee', $this->storeA, JobStatus::RESIGNED->value, EmploymentType::FULL_TIME->value, '2024-01-01', $yesterday->toDateString());

        // 1. Attendance inserted TODAY (created_at = now) but with date = YESTERDAY -> must NOT count toward Today!
        Attendance::create([
            'employee_id' => $adminEmp->id,
            'date' => $yesterday->toDateString(),
            'check_in' => $yesterday->copy()->setTime(9, 0),
            'check_out' => $yesterday->copy()->setTime(17, 30),
            'status' => AttendanceStatus::PRESENT->value,
        ]);

        // 2. Store A manager clocked in today and NOT clocked out yet
        Attendance::create([
            'employee_id' => $mgrA->id,
            'date' => $today->toDateString(),
            'check_in' => $today->copy()->setTime(8, 30),
            'check_out' => null,
            'status' => AttendanceStatus::PRESENT->value,
        ]);

        // 3. Store B staff clocked in and clocked out today
        Attendance::create([
            'employee_id' => $staffB->id,
            'date' => $today->toDateString(),
            'check_in' => $today->copy()->setTime(8, 0),
            'check_out' => $today->copy()->setTime(16, 30),
            'status' => AttendanceStatus::PRESENT->value,
        ]);

        // 4. Store A vendor has approved leave covering today
        LeaveRequest::create([
            'employee_id' => $vendorA->id,
            'leave_type' => LeaveType::ANNUAL_LEAVE->value,
            'start_date' => $today->toDateString(),
            'end_date' => $today->copy()->addDay()->toDateString(),
            'total_days' => 2,
            'reason' => 'Annual leave',
            'status' => LeaveRequest::STATUS_APPROVED,
        ]);

        // Projects (ongoing & upcoming)
        Project::create([
            'store_id' => $this->storeA->id,
            'name' => 'Ongoing Store Promo',
            'type' => ProjectType::PROMO_CAMPAIGN->value,
            'priority' => ProjectPriority::MEDIUM->value,
            'status' => ProjectStatus::UPCOMING->value,
            'start_date' => $today->copy()->subDays(2)->toDateString(),
            'end_date' => $today->copy()->addDays(5)->toDateString(),
            'project_leader_id' => $mgrA->id,
        ]);

        // Admin sees global Today stats and NO attendance rate key
        Sanctum::actingAs($adminEmp->user);
        Cache::flush();
        $adminRes = $this->getJson('/api/v1/dashboard/statistics')->assertStatus(200);
        $adminData = $adminRes->json('data');

        $this->assertArrayNotHasKey('attendance', $adminData);
        $this->assertSame(4, $adminData['employees']['total']); // excludes resigned
        $this->assertSame(3, $adminData['employees']['internal_count']);
        $this->assertSame(1, $adminData['employees']['vendor_count']);
        $this->assertSame(1, $adminData['employees']['added_this_month']);
        $this->assertSame($today->toDateString(), $adminData['today']['date']);
        $this->assertSame(2, $adminData['today']['clocked_in']); // mgrA + staffB (NOT adminEmp yesterday!)
        $this->assertSame(1, $adminData['today']['on_leave']); // vendorA
        $this->assertSame(1, $adminData['today']['not_clocked_out']); // mgrA only
        $this->assertSame(1, $adminData['projects']['ongoing']);

        // Manager A sees ONLY Store A Today stats
        Sanctum::actingAs($mgrA->user);
        Cache::flush();
        $mgrRes = $this->getJson('/api/v1/dashboard/statistics')->assertStatus(200);
        $mgrData = $mgrRes->json('data');

        $this->assertArrayNotHasKey('attendance', $mgrData);
        $this->assertSame(2, $mgrData['employees']['total']); // mgrA + vendorA
        $this->assertSame(1, $mgrData['today']['clocked_in']); // mgrA only
        $this->assertSame(1, $mgrData['today']['on_leave']); // vendorA only
        $this->assertSame(1, $mgrData['today']['not_clocked_out']); // mgrA only

        $this->assertNotSame($resignedEmp->id, $mgrA->id);
    }
}
