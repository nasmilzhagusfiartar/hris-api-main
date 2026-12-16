<?php

namespace Tests\Feature;

use App\Models\EmployeeProfile;
use App\Models\JobInformation;
use App\Models\LeaveRequest;
use App\Models\Store;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ManagerStoreScopeAndLeaveApprovalTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $this->seed(RolePermissionSeeder::class);
    }

    private function createStaff(string $role, string $code, Store $store): array
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole($role);

        $profile = EmployeeProfile::create([
            'user_id' => $user->id,
            'code' => $code,
            'identity_number' => '3174'.str_pad((string) $user->id, 12, '0', STR_PAD_LEFT),
            'phone' => '08121111'.str_pad((string) $user->id, 4, '0', STR_PAD_LEFT),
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
            'job_title' => $role === 'manager' ? 'Supervisor' : 'Staff',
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

    public function test_supervisor_manager_can_access_assigned_store_and_enforce_leave_approval_rules(): void
    {
        $storeA = Store::create([
            'name' => 'Toys City Store A',
            'code' => 'TC-MGR-A',
            'brand' => 'Toys City',
            'city' => 'Jakarta',
            'type' => Store::TYPE_STORE,
            'is_active' => true,
        ]);

        $storeB = Store::create([
            'name' => 'Toys City Store B',
            'code' => 'TC-MGR-B',
            'brand' => 'Toys City',
            'city' => 'Bekasi',
            'type' => Store::TYPE_STORE,
            'is_active' => true,
        ]);

        [$headManager, $headProfile] = $this->createStaff('manager', 'MGR-HEAD', $storeA);
        $storeA->update(['head_user_id' => $headManager->id]);

        // Supervisor with manager role at Store A (NOT store head)
        [$supervisor, $supProfile] = $this->createStaff('manager', 'MGR-SUP', $storeA);
        [$staffA, $staffAProfile] = $this->createStaff('employee', 'EMP-A', $storeA);
        [$staffB, $staffBProfile] = $this->createStaff('employee', 'EMP-B', $storeB);
        [$hrUser, $hrProfile] = $this->createStaff('hr', 'HR-01', $storeA);

        // 1. Supervisor gets assigned store scope (My Store access) & blocked from Store B
        Sanctum::actingAs($supervisor);
        $this->getJson('/api/v1/me')
            ->assertOk()
            ->assertJsonPath('data.is_store_head', true)
            ->assertJsonPath('data.headed_store_id', $storeA->id);

        $this->getJson("/api/v1/stores/{$storeA->id}")->assertOk();
        $this->getJson("/api/v1/stores/{$storeB->id}")->assertStatus(403);

        // 2. Supervisor can approve regular employee leave in Store A
        $leaveStaffA = LeaveRequest::create([
            'employee_id' => $staffAProfile->id,
            'leave_type' => 'sick_leave',
            'start_date' => now()->addDays(2)->toDateString(),
            'end_date' => now()->addDays(2)->toDateString(),
            'total_days' => 1,
            'reason' => 'Flu',
            'status' => 'pending',
        ]);
        $this->postJson("/api/v1/leave-requests/approve/{$leaveStaffA->id}")->assertOk();

        // 3. Supervisor CANNOT approve leave of employee from Store B (403)
        $leaveStaffB = LeaveRequest::create([
            'employee_id' => $staffBProfile->id,
            'leave_type' => 'sick_leave',
            'start_date' => now()->addDays(3)->toDateString(),
            'end_date' => now()->addDays(3)->toDateString(),
            'total_days' => 1,
            'reason' => 'Flu',
            'status' => 'pending',
        ]);
        $this->postJson("/api/v1/leave-requests/approve/{$leaveStaffB->id}")->assertStatus(403);

        // 4. Supervisor CANNOT approve their own leave request (403)
        $leaveSupSelf = LeaveRequest::create([
            'employee_id' => $supProfile->id,
            'leave_type' => 'sick_leave',
            'start_date' => now()->addDays(4)->toDateString(),
            'end_date' => now()->addDays(4)->toDateString(),
            'total_days' => 1,
            'reason' => 'Checkup',
            'status' => 'pending',
        ]);
        $this->postJson("/api/v1/leave-requests/approve/{$leaveSupSelf->id}")->assertStatus(403);
        $this->postJson("/api/v1/leave-requests/reject/{$leaveSupSelf->id}", ['reason' => 'Not permitted to self-reject'])->assertStatus(403);

        // 5. Supervisor CANNOT approve another manager's leave request in the same store (403)
        $leaveHead = LeaveRequest::create([
            'employee_id' => $headProfile->id,
            'leave_type' => 'sick_leave',
            'start_date' => now()->addDays(5)->toDateString(),
            'end_date' => now()->addDays(5)->toDateString(),
            'total_days' => 1,
            'reason' => 'Medical',
            'status' => 'pending',
        ]);
        $this->postJson("/api/v1/leave-requests/approve/{$leaveHead->id}")->assertStatus(403);

        // 6. HR CAN view and approve manager's leave request
        Sanctum::actingAs($hrUser);
        $this->getJson('/api/v1/leave-requests/all/paginated?row_per_page=20')
            ->assertOk()
            ->assertJsonFragment(['id' => $leaveSupSelf->id])
            ->assertJsonFragment(['id' => $leaveHead->id]);

        $this->postJson("/api/v1/leave-requests/approve/{$leaveSupSelf->id}")->assertOk();
        $this->postJson("/api/v1/leave-requests/approve/{$leaveHead->id}")->assertOk();
    }
}
