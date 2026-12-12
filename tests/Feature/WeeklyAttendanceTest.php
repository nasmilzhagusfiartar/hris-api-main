<?php

namespace Tests\Feature;

use App\Enums\AttendanceStatus;
use App\Enums\LeaveType;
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

class WeeklyAttendanceTest extends TestCase
{
    use RefreshDatabase;

    private Store $storeA;

    private Store $storeB;

    private int $seq = 1;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->seed([RoleSeeder::class, PermissionSeeder::class, RolePermissionSeeder::class]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->storeA = Store::create([
            'code' => 'WK-A',
            'name' => 'Store Alpha',
            'brand' => 'TC',
            'city' => 'Jakarta',
            'type' => Store::TYPE_STORE,
            'is_active' => true,
        ]);

        $this->storeB = Store::create([
            'code' => 'WK-B',
            'name' => 'Store Beta',
            'brand' => 'TC',
            'city' => 'Bandung',
            'type' => Store::TYPE_STORE,
            'is_active' => true,
        ]);
    }

    private function createEmployee(string $role, Store $store, string $workLocation = 'office'): array
    {
        $n = $this->seq++;
        $user = User::factory()->create([
            'name' => "Weekly User {$n}",
            'email' => "weekly-{$n}@example.com",
            'is_active' => true,
        ]);
        $user->syncRoles([$role]);

        $profile = EmployeeProfile::create([
            'user_id' => $user->id,
            'code' => 'WK-EMP-'.str_pad((string) $n, 4, '0', STR_PAD_LEFT),
            'identity_number' => '317199990000'.str_pad((string) $n, 4, '0', STR_PAD_LEFT),
            'phone' => '08127777'.str_pad((string) $n, 4, '0', STR_PAD_LEFT),
            'date_of_birth' => '1995-01-01',
            'gender' => 'male',
            'place_of_birth' => 'Jakarta',
            'address' => 'Jl. Weekly',
            'city' => 'Jakarta',
            'postal_code' => '10110',
        ]);

        JobInformation::create([
            'employee_id' => $profile->id,
            'store_id' => $store->id,
            'job_title' => 'Staff',
            'years_experience' => 2,
            'status' => 'active',
            'employment_type' => 'full_time',
            'work_location' => $workLocation,
            'start_date' => '2024-01-01',
            'monthly_salary' => 6000000,
            'skill_level' => 'intermediate',
        ]);

        return [$user, $profile];
    }

    public function test_employee_can_view_own_weekly_attendance_with_statuses_and_non_working_days(): void
    {
        [$empUser, $empProfile] = $this->createEmployee('employee', $this->storeA, 'office');

        // Use last week (all days in the past) so Mon-Fri working days are deterministic
        $monday = Carbon::now('Asia/Jakarta')->subWeek()->startOfWeek(Carbon::MONDAY);
        $tuesday = $monday->copy()->addDay();
        $wednesday = $monday->copy()->addDays(2);
        $saturday = $monday->copy()->addDays(5);

        Attendance::create([
            'employee_id' => $empProfile->id,
            'date' => $monday->toDateString(),
            'check_in' => $monday->copy()->setTime(9, 0),
            'check_out' => $monday->copy()->setTime(18, 0),
            'status' => AttendanceStatus::PRESENT,
        ]);

        LeaveRequest::create([
            'employee_id' => $empProfile->id,
            'leave_type' => LeaveType::SICK_LEAVE,
            'start_date' => $tuesday->toDateString(),
            'end_date' => $tuesday->toDateString(),
            'total_days' => 1,
            'reason' => 'Flu',
            'status' => 'approved',
        ]);

        Sanctum::actingAs($empUser);

        $res = $this->getJson('/api/v1/my-attendances/weekly?week_start='.$monday->toDateString())
            ->assertOk()
            ->assertJsonPath('data.week_start', $monday->toDateString());

        $row = $res->json('data.rows.0');
        $this->assertNotNull($row);
        $this->assertCount(7, $row['days']);

        $byDate = collect($row['days'])->keyBy('date');
        $this->assertSame('present', $byDate[$monday->toDateString()]['status']);
        $this->assertSame('sick', $byDate[$tuesday->toDateString()]['status']);
        $this->assertSame('absent', $byDate[$wednesday->toDateString()]['status']);
        $this->assertSame('non_working', $byDate[$saturday->toDateString()]['status']);
        $this->assertFalse($byDate[$saturday->toDateString()]['is_working_day']);

        // Regular employee cannot access team weekly attendance -> 403
        $this->getJson('/api/v1/attendances/weekly')->assertStatus(403);
    }

    public function test_team_weekly_attendance_respects_manager_store_scope_and_hr_global_scope(): void
    {
        [$managerUser] = $this->createEmployee('manager', $this->storeA, 'store');
        $this->storeA->update(['head_user_id' => $managerUser->id]);

        [$empA, $profA] = $this->createEmployee('employee', $this->storeA, 'store');
        [$empB, $profB] = $this->createEmployee('employee', $this->storeB, 'store');
        [$hrUser] = $this->createEmployee('hr', $this->storeA, 'office');

        // Manager only sees Store Alpha employees
        Sanctum::actingAs($managerUser);
        $mgrRes = $this->getJson('/api/v1/attendances/weekly')->assertOk();
        $mgrEmpIds = collect($mgrRes->json('data.rows'))->pluck('employee_id')->all();
        $this->assertContains($profA->id, $mgrEmpIds);
        $this->assertNotContains($profB->id, $mgrEmpIds);

        // HR sees both Store Alpha and Store Beta employees
        app('auth')->forgetGuards();
        Sanctum::actingAs($hrUser);
        $hrRes = $this->getJson('/api/v1/attendances/weekly')->assertOk();
        $hrEmpIds = collect($hrRes->json('data.rows'))->pluck('employee_id')->all();
        $this->assertContains($profA->id, $hrEmpIds);
        $this->assertContains($profB->id, $hrEmpIds);
    }
}
