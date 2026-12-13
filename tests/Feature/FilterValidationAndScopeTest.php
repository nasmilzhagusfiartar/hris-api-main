<?php

namespace Tests\Feature;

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
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class FilterValidationAndScopeTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $managerA;

    private Store $storeA;

    private Store $storeB;

    private EmployeeProfile $empA;

    private EmployeeProfile $empB;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->seed([RoleSeeder::class, PermissionSeeder::class, RolePermissionSeeder::class]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->admin = User::factory()->create(['email' => 'flt-admin@example.com', 'is_active' => true]);
        $this->admin->syncRoles(['super-admin']);

        $this->managerA = User::factory()->create(['email' => 'flt-mgra@example.com', 'is_active' => true]);
        $this->managerA->syncRoles(['manager']);

        $this->storeA = Store::create([
            'code' => 'FLT-A',
            'type' => Store::TYPE_STORE,
            'name' => 'Filter Store A',
            'brand' => 'Toys City',
            'city' => 'Jakarta',
            'head_user_id' => $this->managerA->id,
            'is_active' => true,
        ]);

        $this->storeB = Store::create([
            'code' => 'FLT-B',
            'type' => Store::TYPE_STORE,
            'name' => 'Filter Store B',
            'brand' => 'Intex Indonesia',
            'city' => 'Bandung',
            'is_active' => true,
        ]);

        $userA = User::factory()->create(['name' => 'Alice Event', 'email' => 'alice-flt@example.com', 'is_active' => true]);
        $userA->syncRoles(['employee']);
        $this->empA = EmployeeProfile::create([
            'user_id' => $userA->id,
            'code' => 'EMP2026000101',
            'identity_number' => '3171000000000101',
            'phone' => '081200000101',
            'date_of_birth' => '1995-01-01',
            'gender' => 'female',
            'place_of_birth' => 'Jakarta',
            'address' => 'Jl. A',
            'city' => 'Jakarta',
            'postal_code' => '10110',
        ]);
        JobInformation::create([
            'employee_id' => $this->empA->id,
            'job_title' => 'SPG Event',
            'store_id' => $this->storeA->id,
            'years_experience' => 2,
            'status' => 'active',
            'employment_type' => 'full_time',
            'work_location' => 'event',
            'start_date' => now()->subMonths(3)->toDateString(),
            'monthly_salary' => 5000000,
            'skill_level' => 'intermediate',
        ]);

        $userB = User::factory()->create(['name' => 'Bob Vendor', 'email' => 'bob-flt@example.com', 'is_active' => true]);
        $userB->syncRoles(['employee']);
        $this->empB = EmployeeProfile::create([
            'user_id' => $userB->id,
            'code' => 'EMP2026000102',
            'identity_number' => '3171000000000102',
            'phone' => '081200000102',
            'date_of_birth' => '1994-01-01',
            'gender' => 'male',
            'place_of_birth' => 'Bandung',
            'address' => 'Jl. B',
            'city' => 'Bandung',
            'postal_code' => '40111',
        ]);
        JobInformation::create([
            'employee_id' => $this->empB->id,
            'job_title' => 'Promotor',
            'store_id' => $this->storeB->id,
            'years_experience' => 1,
            'status' => 'active',
            'employment_type' => 'vendor',
            'vendor_name' => 'PT Mitra Toy',
            'work_location' => 'store',
            'start_date' => now()->subMonths(2)->toDateString(),
            'monthly_salary' => 4500000,
            'skill_level' => 'beginner',
        ]);
    }

    public function test_employees_filter_combinations_validation_and_store_head_scope(): void
    {
        Sanctum::actingAs($this->admin);

        // Valid combination: work_location=event & store_id=storeA
        $res = $this->getJson("/api/v1/employees/all/paginated?row_per_page=10&work_location=event&store_id={$this->storeA->id}&status=active")
            ->assertStatus(200);
        $ids = collect($res->json('data.data'))->pluck('id')->all();
        $this->assertEquals([$this->empA->id], $ids);

        // Invalid enum values return 422 (never 500)
        $this->getJson('/api/v1/employees/all/paginated?row_per_page=10&work_location=hybrid')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['work_location']);

        $this->getJson('/api/v1/employees/all/paginated?row_per_page=10&status=unknown_status')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['status']);

        $this->getJson('/api/v1/employees/all/paginated?row_per_page=10&type=invalid_type')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['type']);

        // Store Head cannot see Store B employees even when requesting store_id=storeB
        Sanctum::actingAs($this->managerA);
        $mgrRes = $this->getJson("/api/v1/employees/all/paginated?row_per_page=10&store_id={$this->storeB->id}")
            ->assertStatus(200);
        $mgrIds = collect($mgrRes->json('data.data'))->pluck('id')->all();
        $this->assertNotContains($this->empB->id, $mgrIds);
    }

    public function test_attendance_and_leave_filters_validation_and_scope(): void
    {
        $today = now()->toDateString();

        Attendance::create([
            'employee_id' => $this->empA->id,
            'date' => $today,
            'check_in' => now()->setTime(8, 30),
            'status' => 'present',
        ]);
        Attendance::create([
            'employee_id' => $this->empB->id,
            'date' => $today,
            'check_in' => now()->setTime(9, 45),
            'status' => 'late',
        ]);

        LeaveRequest::create([
            'employee_id' => $this->empA->id,
            'leave_type' => 'annual_leave',
            'start_date' => now()->addDays(2)->toDateString(),
            'end_date' => now()->addDays(3)->toDateString(),
            'total_days' => 2,
            'reason' => 'Family trip',
            'status' => 'pending',
        ]);

        Sanctum::actingAs($this->admin);

        // Attendance filter by status=present & store_id=storeA
        $attRes = $this->getJson("/api/v1/attendances/all/paginated?row_per_page=10&date={$today}&status=present&store_id={$this->storeA->id}")
            ->assertStatus(200);
        $this->assertCount(1, $attRes->json('data.data'));

        // Invalid attendance status -> 422
        $this->getJson('/api/v1/attendances/all/paginated?row_per_page=10&status=bogus')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['status']);

        // Leave filter by status=pending & leave_type=annual_leave
        $leaveRes = $this->getJson("/api/v1/leave-requests/all/paginated?row_per_page=10&status=pending&leave_type=annual_leave&store_id={$this->storeA->id}")
            ->assertStatus(200);
        $this->assertCount(1, $leaveRes->json('data.data'));

        // Invalid leave status -> 422
        $this->getJson('/api/v1/leave-requests/all/paginated?row_per_page=10&status=invalid')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['status']);

        // Store Head filtering by Store B returns 0 rows (cannot bypass scope)
        Sanctum::actingAs($this->managerA);
        $mgrAtt = $this->getJson("/api/v1/attendances/all/paginated?row_per_page=10&store_id={$this->storeB->id}")
            ->assertStatus(200);
        $this->assertCount(0, $mgrAtt->json('data.data'));

        $mgrLeave = $this->getJson("/api/v1/leave-requests/all/paginated?row_per_page=10&store_id={$this->storeB->id}")
            ->assertStatus(200);
        $this->assertCount(0, $mgrLeave->json('data.data'));
    }

    public function test_projects_and_audit_log_filters_reject_invalid_values(): void
    {
        Project::create([
            'store_id' => $this->storeA->id,
            'name' => 'Event Store A',
            'type' => 'event_exhibition',
            'priority' => 'high',
            'status' => 'planned',
            'start_date' => now('Asia/Jakarta')->addDays(2)->toDateString(),
            'end_date' => now('Asia/Jakarta')->addDays(5)->toDateString(),
            'project_leader_id' => $this->empA->id,
        ]);

        Sanctum::actingAs($this->admin);

        // Valid project filters
        $projRes = $this->getJson("/api/v1/projects/all/paginated?row_per_page=10&store_id={$this->storeA->id}&type=event_exhibition&status=planned")
            ->assertStatus(200);
        $this->assertCount(1, $projRes->json('data.data'));

        // Invalid project type / status -> 422
        $this->getJson('/api/v1/projects/all/paginated?row_per_page=10&type=web_development')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['type']);

        $this->getJson('/api/v1/projects/all/paginated?row_per_page=10&status=nonexistent')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['status']);

        // Invalid audit log activity_type / start_date -> 422
        $this->getJson('/api/v1/cti/audit-logs?activity_type=sql_injection_attempt')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['activity_type']);

        $this->getJson('/api/v1/cti/audit-logs?start_date=not-a-date')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['start_date']);
    }
}
