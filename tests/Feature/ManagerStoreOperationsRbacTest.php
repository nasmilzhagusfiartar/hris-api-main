<?php

namespace Tests\Feature;

use App\Models\BankInformation;
use App\Models\EmployeeProfile;
use App\Models\JobInformation;
use App\Models\LeaveRequest;
use App\Models\Project;
use App\Models\Store;
use App\Models\Team;
use App\Models\TeamMember;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ManagerStoreOperationsRbacTest extends TestCase
{
    use RefreshDatabase;

    private Store $storeA;

    private Store $storeB;

    private User $managerA;

    private EmployeeProfile $managerAEmp;

    private EmployeeProfile $empA;

    private EmployeeProfile $empB;

    protected function setUp(): void
    {
        parent::setUp();
        config(['features.teams' => true]);

        $this->seed(RoleSeeder::class);
        $this->seed(PermissionSeeder::class);
        $this->seed(RolePermissionSeeder::class);
        foreach (['hr', 'manager'] as $r) {
            \Spatie\Permission\Models\Role::findByName($r, 'sanctum')->givePermissionTo(['team-list', 'team-create', 'team-edit', 'team-delete']);
        }
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();

        $this->storeA = Store::create([
            'code' => 'STR-MGR-A',
            'name' => 'Store Alpha',
            'brand' => 'Toys City',
            'city' => 'Jakarta',
            'type' => Store::TYPE_STORE,
            'is_active' => true,
        ]);

        $this->storeB = Store::create([
            'code' => 'STR-MGR-B',
            'name' => 'Store Beta',
            'brand' => 'Toys City',
            'city' => 'Bandung',
            'type' => Store::TYPE_STORE,
            'is_active' => true,
        ]);

        [$this->managerA, $this->managerAEmp] = $this->createEmployee('Manager Alpha', 'manager', $this->storeA);
        $this->storeA->update(['head_user_id' => $this->managerA->id]);

        [, $this->empA] = $this->createEmployee('Staff Alpha', 'employee', $this->storeA);
        [, $this->empB] = $this->createEmployee('Staff Beta', 'employee', $this->storeB);
    }

    private function createEmployee(string $name, string $role, Store $store): array
    {
        $seq = random_int(100000, 999999);
        $user = User::factory()->create([
            'name' => $name,
            'email' => strtolower(str_replace(' ', '.', $name)).".{$seq}@test.local",
            'is_active' => true,
        ]);
        $user->assignRole($role);

        $emp = EmployeeProfile::create([
            'user_id' => $user->id,
            'code' => "EMP-MGR-{$seq}",
            'identity_number' => '3171000000'.$seq,
            'phone' => '081234'.$seq,
            'date_of_birth' => '1993-05-10',
            'gender' => 'male',
            'place_of_birth' => 'Jakarta',
            'address' => 'Jl. Operational',
            'city' => 'Jakarta',
            'postal_code' => '10110',
            'nationality' => 'Indonesia',
        ]);

        JobInformation::create([
            'employee_id' => $emp->id,
            'job_title' => $role === 'manager' ? 'Store Head' : 'Cashier',
            'store_id' => $store->id,
            'years_experience' => 2,
            'status' => 'active',
            'employment_type' => 'full_time',
            'work_location' => 'store',
            'start_date' => '2024-01-01',
            'monthly_salary' => 6000000,
            'skill_level' => 'intermediate',
        ]);

        BankInformation::create([
            'employee_id' => $emp->id,
            'bank_name' => 'bca',
            'account_number' => '7777'.$seq,
            'account_holder_name' => $name,
        ]);

        return [$user, $emp];
    }

    public function test_manager_cannot_create_edit_delete_export_or_reveal_sensitive_employee_data(): void
    {
        Sanctum::actingAs($this->managerA);

        // Read own store employee -> 200 (masked sensitive)
        $detail = $this->getJson("/api/v1/employees/{$this->empA->id}")
            ->assertStatus(200);
        $this->assertStringContainsString('*', (string) $detail->json('data.identity_number'));

        // Read other store employee -> 403
        $this->getJson("/api/v1/employees/{$this->empB->id}")
            ->assertStatus(403);

        // Create employee -> 403
        $this->postJson('/api/v1/employees', [
            'name' => 'Blocked Hire',
            'email' => 'blocked.hire@test.local',
        ])->assertStatus(403);

        // Edit employee -> 403
        $this->putJson("/api/v1/employees/{$this->empA->id}", [
            'job_title' => 'Unauthorized Promotion',
        ])->assertStatus(403);

        // Delete employee -> 403
        $this->deleteJson("/api/v1/employees/{$this->empA->id}")
            ->assertStatus(403);

        // Export employee PDF -> 403
        $this->get("/api/v1/employees/{$this->empA->id}/export-pdf")
            ->assertStatus(403);

        // Reveal sensitive data -> 403
        $this->getJson("/api/v1/employees/{$this->empA->id}/sensitive-data")
            ->assertStatus(403);
    }

    public function test_manager_project_crud_is_scoped_to_own_store(): void
    {
        Sanctum::actingAs($this->managerA);

        $startDate = now()->addDays(5)->toDateString();
        $endDate = now()->addDays(15)->toDateString();
        $updatedEndDate = now()->addDays(16)->toDateString();

        // Create project in own store -> 201
        $createRes = $this->postJson('/api/v1/projects', [
            'name' => 'Store Alpha Promo',
            'type' => 'promo_campaign',
            'priority' => 'medium',
            'status' => 'planned',
            'store_id' => $this->storeA->id,
            'start_date' => $startDate,
            'end_date' => $endDate,
            'budget' => 10000000,
            'leader_id' => $this->managerA->id,
        ])->assertStatus(201);

        $projectAId = $createRes->json('data.id');

        // Update project in own store -> 200
        $this->putJson("/api/v1/projects/{$projectAId}", [
            'name' => 'Store Alpha Promo Updated',
            'type' => 'promo_campaign',
            'priority' => 'high',
            'status' => 'ongoing',
            'store_id' => $this->storeA->id,
            'start_date' => $startDate,
            'end_date' => $updatedEndDate,
            'leader_id' => $this->managerA->id,
        ])->assertStatus(200);

        // Delete upcoming project in own store -> 200
        $this->deleteJson("/api/v1/projects/{$projectAId}")
            ->assertStatus(200);

        // Create project in OTHER store -> 403
        $this->postJson('/api/v1/projects', [
            'name' => 'Store Beta Intrusion',
            'type' => 'promo_campaign',
            'priority' => 'medium',
            'status' => 'planned',
            'store_id' => $this->storeB->id,
            'start_date' => $startDate,
            'end_date' => $endDate,
            'leader_id' => $this->managerA->id,
        ])->assertStatus(403);

        // Update / Delete project in OTHER store -> 403
        $projectB = Project::create([
            'name' => 'Store Beta Event',
            'type' => 'promo_campaign',
            'priority' => 'low',
            'status' => 'planned',
            'store_id' => $this->storeB->id,
            'start_date' => '2026-12-10',
            'end_date' => '2026-12-20',
            'leader_id' => $this->managerA->id,
        ]);

        $this->putJson("/api/v1/projects/{$projectB->id}", [
            'name' => 'Hijacked',
            'type' => 'promo_campaign',
            'priority' => 'low',
            'status' => 'planned',
            'store_id' => $this->storeB->id,
            'start_date' => '2026-12-10',
            'end_date' => '2026-12-20',
            'leader_id' => $this->managerA->id,
        ])->assertStatus(403);

        $this->deleteJson("/api/v1/projects/{$projectB->id}")
            ->assertStatus(403);
    }

    public function test_manager_team_crud_is_scoped_and_blocks_deleting_team_with_active_members(): void
    {
        Sanctum::actingAs($this->managerA);

        // Create team in own store -> 201
        $createRes = $this->postJson('/api/v1/teams', [
            'name' => 'Alpha Ops Team',
            'store_id' => $this->storeA->id,
            'status' => 'active',
        ])->assertStatus(201);

        $teamAId = $createRes->json('data.id');

        // Update team in own store -> 200
        $this->putJson("/api/v1/teams/{$teamAId}", [
            'name' => 'Alpha Ops Team Updated',
            'store_id' => $this->storeA->id,
            'status' => 'active',
        ])->assertStatus(200);

        // Add an active member to teamA -> delete MUST fail with 422
        TeamMember::create([
            'team_id' => $teamAId,
            'employee_id' => $this->empA->id,
            'joined_at' => now(),
            'left_at' => null,
        ]);

        $this->deleteJson("/api/v1/teams/{$teamAId}")
            ->assertStatus(422);

        // Remove active member -> delete succeeds with 200
        TeamMember::where('team_id', $teamAId)->update(['left_at' => now()]);
        $this->deleteJson("/api/v1/teams/{$teamAId}")
            ->assertStatus(200);

        // Create team in OTHER store -> 403
        $this->postJson('/api/v1/teams', [
            'name' => 'Beta Intrusion Team',
            'store_id' => $this->storeB->id,
            'status' => 'active',
        ])->assertStatus(403);

        // Update / Delete team in OTHER store -> 403
        $teamB = Team::create([
            'name' => 'Beta Team',
            'store_id' => $this->storeB->id,
            'status' => 'active',
        ]);

        $this->putJson("/api/v1/teams/{$teamB->id}", [
            'name' => 'Beta Hijack',
            'store_id' => $this->storeB->id,
            'status' => 'active',
        ])->assertStatus(403);

        $this->deleteJson("/api/v1/teams/{$teamB->id}")
            ->assertStatus(403);
    }

    public function test_manager_leave_approval_is_scoped_to_own_store(): void
    {
        $leaveA = LeaveRequest::create([
            'employee_id' => $this->empA->id,
            'leave_type' => 'annual_leave',
            'start_date' => now()->addDays(5)->format('Y-m-d'),
            'end_date' => now()->addDays(6)->format('Y-m-d'),
            'total_days' => 2,
            'reason' => 'Family trip',
            'status' => 'pending',
        ]);

        $leaveB = LeaveRequest::create([
            'employee_id' => $this->empB->id,
            'leave_type' => 'annual_leave',
            'start_date' => now()->addDays(5)->format('Y-m-d'),
            'end_date' => now()->addDays(6)->format('Y-m-d'),
            'total_days' => 2,
            'reason' => 'Personal',
            'status' => 'pending',
        ]);

        Sanctum::actingAs($this->managerA);

        // Approve own store employee's leave -> 200
        $this->postJson("/api/v1/leave-requests/approve/{$leaveA->id}")
            ->assertStatus(200);
        $this->assertSame('approved', $leaveA->fresh()->status);

        // Approve other store employee's leave -> 403
        $this->postJson("/api/v1/leave-requests/approve/{$leaveB->id}")
            ->assertStatus(403);
        $this->assertSame('pending', $leaveB->fresh()->status);
    }
}
