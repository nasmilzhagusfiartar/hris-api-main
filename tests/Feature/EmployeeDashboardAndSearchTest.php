<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\EmployeeProfile;
use App\Models\JobInformation;
use App\Models\LeaveRequest;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class EmployeeDashboardAndSearchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['features.global_search' => true]);
    }

    public function test_employee_cannot_search_other_employees_and_sees_own_recent_activities(): void
    {
        $empRole = Role::firstOrCreate(['name' => 'employee', 'guard_name' => 'sanctum']);
        $dashPerm = \Spatie\Permission\Models\Permission::firstOrCreate(['name' => 'dashboard-view', 'guard_name' => 'sanctum']);
        $empRole->givePermissionTo($dashPerm);

        $store = Store::create([
            'name' => 'Test Store Alpha',
            'code' => 'TSA01',
            'brand' => 'Toys City',
            'type' => Store::TYPE_STORE,
            'city' => 'Jakarta',
            'is_active' => true,
        ]);

        $empAUser = User::factory()->create(['name' => 'Alice Employee', 'email' => 'alice@test.local']);
        $empAUser->assignRole('employee');
        $empA = EmployeeProfile::create([
            'user_id' => $empAUser->id,
            'code' => 'EMP-A01',
            'identity_number' => '3171000000000001',
            'phone' => '+6281211112222',
            'date_of_birth' => '1995-01-01',
            'gender' => 'female',
            'hobby' => 'Reading',
            'place_of_birth' => 'Jakarta',
            'address' => 'Jl. Test 1',
            'city' => 'Jakarta',
            'postal_code' => '12345',
        ]);
        JobInformation::create([
            'employee_id' => $empA->id,
            'store_id' => $store->id,
            'job_title' => 'Staff',
            'years_experience' => 2,
            'skill_level' => 'intermediate',
            'status' => 'active',
            'employment_type' => 'full_time',
            'work_location' => 'office',
            'start_date' => '2024-01-01',
            'monthly_salary' => 5000000,
        ]);

        $empBUser = User::factory()->create(['name' => 'Zlatan SecretColleague', 'email' => 'zlatan@test.local']);
        $empBUser->assignRole('employee');
        $empB = EmployeeProfile::create([
            'user_id' => $empBUser->id,
            'code' => 'EMP-B02',
            'identity_number' => '3171000000000002',
            'phone' => '+6281233334444',
            'date_of_birth' => '1994-01-01',
            'gender' => 'male',
            'hobby' => 'Coding',
            'place_of_birth' => 'Jakarta',
            'address' => 'Jl. Test 2',
            'city' => 'Jakarta',
            'postal_code' => '12345',
        ]);
        JobInformation::create([
            'employee_id' => $empB->id,
            'store_id' => $store->id,
            'job_title' => 'Senior Staff',
            'years_experience' => 4,
            'skill_level' => 'senior',
            'status' => 'active',
            'employment_type' => 'full_time',
            'work_location' => 'office',
            'start_date' => '2023-01-01',
            'monthly_salary' => 7000000,
        ]);

        // 1. Employee A calling global search -> 403 Forbidden (search removed for employee role)
        $this->actingAs($empAUser, 'sanctum')
            ->getJson('/api/v1/search?q=Zlatan')
            ->assertStatus(403);

        // 2. Create own attendance (clock in & out), leave request, and audit_logs profile update for Employee A
        Attendance::create([
            'employee_id' => $empA->id,
            'date' => now()->toDateString(),
            'check_in' => now()->setTime(8, 30, 0),
            'check_out' => now()->setTime(17, 15, 0),
            'status' => 'present',
        ]);

        LeaveRequest::create([
            'employee_id' => $empA->id,
            'leave_type' => 'annual_leave',
            'start_date' => now()->addDays(2)->toDateString(),
            'end_date' => now()->addDays(3)->toDateString(),
            'total_days' => 2,
            'reason' => 'Family trip',
            'status' => 'pending',
        ]);

        if (DB::getSchemaBuilder()->hasTable('audit_logs')) {
            // Insert 3 consecutive profile updates on the same day to verify grouping "(3×)"
            for ($i = 0; $i < 3; $i++) {
                DB::table('audit_logs')->insert([
                    'uuid' => (string) \Illuminate\Support\Str::uuid(),
                    'type' => 'request',
                    'user_id' => $empAUser->id,
                    'content' => json_encode([
                        'method' => 'PUT',
                        'uri' => '/api/v1/my-profile',
                        'response_status' => 200,
                    ]),
                    'created_at' => now()->addMinutes(1)->addSeconds($i),
                ]);
            }
        }

        if (DB::getSchemaBuilder()->hasTable('profile_change_requests')) {
            DB::table('profile_change_requests')->insert([
                'employee_profile_id' => $empA->id,
                'requested_by' => $empAUser->id,
                'section' => 'personal_identity',
                'changes' => json_encode([]),
                'status' => 'pending',
                'created_at' => now()->subMinute(),
                'updated_at' => now()->subMinute(),
            ]);
        }

        // Also create an activity for Employee B that must NOT leak into Employee A's recent activities
        LeaveRequest::create([
            'employee_id' => $empB->id,
            'leave_type' => 'sick_leave',
            'start_date' => now()->addDays(5)->toDateString(),
            'end_date' => now()->addDays(5)->toDateString(),
            'total_days' => 1,
            'reason' => 'Private medical',
            'status' => 'approved',
        ]);

        $statsRes = $this->actingAs($empAUser, 'sanctum')
            ->getJson('/api/v1/dashboard/my-statistics');

        $statsRes->assertStatus(200);
        $activities = $statsRes->json('data.recent_activities') ?? [];
        $this->assertNotEmpty($activities);

        $titles = array_column($activities, 'title');
        $this->assertTrue(collect($titles)->contains(fn ($t) => str_contains($t, 'Clocked in')));
        $this->assertTrue(collect($titles)->contains(fn ($t) => str_contains($t, 'Clocked out')));
        $this->assertTrue(collect($titles)->contains(fn ($t) => str_contains($t, 'Annual') && str_contains($t, 'Pending')));
        $this->assertTrue(collect($titles)->contains(fn ($t) => str_contains($t, 'Updated contact & address (3×)')));
        $this->assertTrue(collect($titles)->contains(fn ($t) => str_contains($t, 'Submitted a change request (Personal Identity)')));
        $this->assertLessThanOrEqual(8, count($activities));
        // Ensure Employee B's sick leave is not present
        $this->assertFalse(collect($titles)->contains(fn ($t) => str_contains($t, 'Sick') && str_contains($t, 'Approved')));
    }

    public function test_hr_can_search_leave_without_enum_error_and_security_role_gets_403(): void
    {
        $hrRole = Role::firstOrCreate(['name' => 'hr', 'guard_name' => 'sanctum']);
        $secRole = Role::firstOrCreate(['name' => 'security', 'guard_name' => 'sanctum']);
        $empRole = Role::firstOrCreate(['name' => 'employee', 'guard_name' => 'sanctum']);

        $store = Store::create([
            'name' => 'Test Store Search',
            'code' => 'TSS01',
            'brand' => 'Toys City',
            'type' => Store::TYPE_STORE,
            'city' => 'Jakarta',
            'is_active' => true,
        ]);

        $hrUser = User::factory()->create(['name' => 'HR Searcher', 'email' => 'hr-search@test.local']);
        $hrUser->assignRole($hrRole);

        $secUser = User::factory()->create(['name' => 'Sec User', 'email' => 'sec-search@test.local']);
        $secUser->assignRole($secRole);

        $empUser = User::factory()->create(['name' => 'Budi Staff', 'email' => 'budi-search@test.local']);
        $empUser->assignRole($empRole);
        $emp = EmployeeProfile::create([
            'user_id' => $empUser->id,
            'code' => 'EMP-S01',
            'identity_number' => '3171000000000099',
            'phone' => '081299990000',
            'date_of_birth' => '1995-01-01',
            'gender' => 'male',
            'place_of_birth' => 'Jakarta',
            'address' => 'Jl. Search',
            'city' => 'Jakarta',
            'postal_code' => '12345',
        ]);
        JobInformation::create([
            'employee_id' => $emp->id,
            'store_id' => $store->id,
            'job_title' => 'Staff',
            'years_experience' => 1,
            'skill_level' => 'intermediate',
            'status' => 'active',
            'employment_type' => 'full_time',
            'work_location' => 'store',
            'start_date' => '2024-01-01',
            'monthly_salary' => 5000000,
        ]);

        LeaveRequest::create([
            'employee_id' => $emp->id,
            'leave_type' => 'annual_leave',
            'start_date' => now()->addDays(2)->toDateString(),
            'end_date' => now()->addDays(3)->toDateString(),
            'total_days' => 2,
            'reason' => 'Annual family leave',
            'status' => 'pending',
        ]);

        // HR searching "leave" -> 200 without LeaveType/LeaveStatus enum conversion error
        $hrRes = $this->actingAs($hrUser, 'sanctum')
            ->getJson('/api/v1/search?q=leave')
            ->assertStatus(200);
        $this->assertGreaterThanOrEqual(1, $hrRes->json('data.total'));

        // Security role without cross-employee HRIS list permissions -> 403
        $this->actingAs($secUser, 'sanctum')
            ->getJson('/api/v1/search?q=leave')
            ->assertStatus(403);
    }
}
