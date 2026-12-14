<?php

namespace Tests\Feature;

use App\Models\EmployeeProfile;
use App\Models\JobInformation;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\ProjectTask;
use App\Models\Store;
use App\Models\User;
use App\Services\UserAccountLifecycleService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class StoreEventProjectsTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    private User $admin;

    private User $hr;

    private User $finance;

    private User $managerA;

    private User $managerB;

    private Store $headOffice;

    private Store $storeA;

    private Store $storeB;

    private EmployeeProfile $empHO;

    private EmployeeProfile $empStoreA1;

    private EmployeeProfile $empStoreA2;

    private EmployeeProfile $empStoreAEvent;

    private EmployeeProfile $empStoreB;

    private EmployeeProfile $empResignedA;

    private int $empSeq = 1;

    protected function setUp(): void
    {
        parent::setUp();
        config(['features.project_tasks' => true]);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->seed([RoleSeeder::class, PermissionSeeder::class, RolePermissionSeeder::class]);
        foreach (['admin', 'hr', 'manager'] as $r) {
            \Spatie\Permission\Models\Role::findByName($r, 'sanctum')->givePermissionTo(['task-list', 'task-create', 'task-edit', 'task-delete']);
        }
        \Spatie\Permission\Models\Role::findByName('employee', 'sanctum')->givePermissionTo(['task-list', 'task-edit']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->headOffice = Store::where('type', Store::TYPE_HEAD_OFFICE)->first()
            ?? Store::create([
                'code' => 'HO-01',
                'type' => Store::TYPE_HEAD_OFFICE,
                'name' => 'Head Office',
                'brand' => 'PT Hero Intiputra',
                'city' => 'Jakarta',
                'is_active' => true,
            ]);

        $this->superAdmin = User::factory()->create(['email' => 'sa-proj@example.com', 'is_active' => true]);
        $this->superAdmin->syncRoles(['super-admin']);

        $this->admin = User::factory()->create(['email' => 'admin-proj@example.com', 'is_active' => true]);
        $this->admin->syncRoles(['admin']);

        $this->hr = User::factory()->create(['email' => 'hr-proj@example.com', 'is_active' => true]);
        $this->hr->syncRoles(['hr']);

        $this->finance = User::factory()->create(['email' => 'fin-proj@example.com', 'is_active' => true]);
        $this->finance->syncRoles(['finance']);

        $this->managerA = User::factory()->create(['email' => 'mgr-a@example.com', 'is_active' => true]);
        $this->managerA->syncRoles(['manager']);

        $this->managerB = User::factory()->create(['email' => 'mgr-b@example.com', 'is_active' => true]);
        $this->managerB->syncRoles(['manager']);

        $this->storeA = Store::create([
            'code' => 'STR-A1',
            'type' => Store::TYPE_STORE,
            'name' => 'Store Grand Indonesia',
            'brand' => 'Brand A',
            'city' => 'Jakarta',
            'head_user_id' => $this->managerA->id,
            'is_active' => true,
        ]);

        $this->storeB = Store::create([
            'code' => 'STR-B1',
            'type' => Store::TYPE_STORE,
            'name' => 'Store Plaza Indonesia',
            'brand' => 'Brand B',
            'city' => 'Jakarta',
            'head_user_id' => $this->managerB->id,
            'is_active' => true,
        ]);

        $this->empHO = $this->makeEmployee('ho-emp@example.com', $this->headOffice->id, 'active', 'office');
        $this->empStoreA1 = $this->makeEmployee('emp-a1@example.com', $this->storeA->id, 'active', 'store');
        $this->empStoreA2 = $this->makeEmployee('emp-a2@example.com', $this->storeA->id, 'active', 'store');
        $this->empStoreAEvent = $this->makeEmployee('emp-a-evt@example.com', $this->storeA->id, 'active', 'event');
        $this->empStoreB = $this->makeEmployee('emp-b1@example.com', $this->storeB->id, 'active', 'store');
        $this->empResignedA = $this->makeEmployee('emp-a-res@example.com', $this->storeA->id, 'resigned', 'store');
    }

    private function makeEmployee(string $email, int $storeId, string $status = 'active', string $workLocation = 'store'): EmployeeProfile
    {
        $seq = $this->empSeq++;
        $user = User::factory()->create([
            'email' => $email,
            'name' => 'Emp '.$seq,
            'is_active' => $status !== 'resigned',
        ]);
        $user->syncRoles(['employee']);

        $profile = EmployeeProfile::create([
            'user_id' => $user->id,
            'code' => 'EMP202699'.str_pad((string) $seq, 4, '0', STR_PAD_LEFT),
            'identity_number' => '317100000000'.str_pad((string) $seq, 4, '0', STR_PAD_LEFT),
            'phone' => '08120000'.str_pad((string) $seq, 4, '0', STR_PAD_LEFT),
            'date_of_birth' => '1995-01-01',
            'gender' => 'male',
            'place_of_birth' => 'Jakarta',
            'address' => 'Jl. Test',
            'city' => 'Jakarta',
            'postal_code' => '10110',
        ]);

        JobInformation::create([
            'employee_id' => $profile->id,
            'job_title' => 'Staff',
            'store_id' => $storeId,
            'years_experience' => 1,
            'status' => $status,
            'employment_type' => 'full_time',
            'work_location' => $workLocation,
            'start_date' => now()->subMonths(6)->toDateString(),
            'monthly_salary' => 5000000,
            'skill_level' => 'intermediate',
        ]);

        return $profile->fresh(['user', 'jobInformation']);
    }

    public function test_project_requires_store_id_and_creates_with_pic_and_checklist_template(): void
    {
        Sanctum::actingAs($this->admin);

        // Missing store_id -> 422
        $this->postJson('/api/v1/projects', [
            'name' => 'Pameran Tanpa Lokasi',
            'type' => 'event_exhibition',
            'priority' => 'high',
            'status' => 'planned',
            'start_date' => now()->addDays(2)->toDateString(),
            'end_date' => now()->addDays(5)->toDateString(),
            'project_leader_id' => $this->empStoreA1->id,
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['store_id']);

        // Valid creation with store_id, members, and checklist template
        $res = $this->postJson('/api/v1/projects', [
            'store_id' => $this->storeA->id,
            'name' => 'Pameran Mall GI',
            'type' => 'event_exhibition',
            'venue' => 'Atrium Utama Grand Indonesia',
            'priority' => 'high',
            'status' => 'planned',
            'budget' => 15000000,
            'start_date' => now()->addDays(3)->toDateString(),
            'end_date' => now()->addDays(7)->toDateString(),
            'project_leader_id' => $this->empStoreA1->id,
            'member_ids' => [
                $this->empStoreAEvent->id,
                $this->empHO->id,
            ],
            'use_checklist_template' => true,
        ])->assertStatus(201);

        $projectId = $res->json('data.id');
        $this->assertEquals($this->storeA->id, $res->json('data.store_id'));
        $this->assertEquals('Atrium Utama Grand Indonesia', $res->json('data.venue'));
        $this->assertArrayNotHasKey('budget', $res->json('data'));

        // Leader automatically added to project_members with role = PIC
        $this->assertDatabaseHas('project_members', [
            'project_id' => $projectId,
            'employee_id' => $this->empStoreA1->id,
            'role' => 'PIC',
            'left_at' => null,
        ]);

        // Other members added
        $this->assertDatabaseHas('project_members', [
            'project_id' => $projectId,
            'employee_id' => $this->empStoreAEvent->id,
            'role' => 'member',
        ]);
        $this->assertDatabaseHas('project_members', [
            'project_id' => $projectId,
            'employee_id' => $this->empHO->id,
            'role' => 'member',
        ]);

        // Checklist template generated tasks
        $this->assertGreaterThanOrEqual(4, ProjectTask::where('project_id', $projectId)->count());
    }

    public function test_store_head_can_crud_own_store_project_and_gets_403_for_other_store(): void
    {
        Sanctum::actingAs($this->managerA);

        // Create project in own store A -> 201
        $resOwn = $this->postJson('/api/v1/projects', [
            'store_id' => $this->storeA->id,
            'name' => 'Stock Opname Q4 Store A',
            'type' => 'stock_opname',
            'priority' => 'medium',
            'status' => 'planned',
            'budget' => 2500000,
            'start_date' => now()->addDays(2)->toDateString(),
            'end_date' => now()->addDays(3)->toDateString(),
            'project_leader_id' => $this->empStoreA1->id,
        ])->assertStatus(201);

        $projectAId = $resOwn->json('data.id');
        // Budget is hidden across all roles
        $this->assertArrayNotHasKey('budget', $resOwn->json('data'));

        // Create project in store B -> 403
        $this->postJson('/api/v1/projects', [
            'store_id' => $this->storeB->id,
            'name' => 'Illegal Store B Project',
            'type' => 'stock_opname',
            'priority' => 'low',
            'status' => 'planned',
            'start_date' => now()->addDays(2)->toDateString(),
            'end_date' => now()->addDays(3)->toDateString(),
            'project_leader_id' => $this->empStoreB->id,
        ])->assertStatus(403);

        // Manager B creates project in store B
        Sanctum::actingAs($this->managerB);
        $projectBId = $this->postJson('/api/v1/projects', [
            'store_id' => $this->storeB->id,
            'name' => 'Event Store B',
            'type' => 'event_exhibition',
            'priority' => 'medium',
            'status' => 'ongoing',
            'start_date' => now()->addDay()->toDateString(),
            'end_date' => now()->addDays(4)->toDateString(),
            'project_leader_id' => $this->empStoreB->id,
        ])->assertStatus(201)->json('data.id');

        // Manager A cannot view, update, or delete Store B project -> 403
        Sanctum::actingAs($this->managerA);
        $this->getJson("/api/v1/projects/{$projectBId}")->assertStatus(403);
        $this->putJson("/api/v1/projects/{$projectBId}", ['name' => 'Hijack'])->assertStatus(403);
        $this->deleteJson("/api/v1/projects/{$projectBId}")->assertStatus(403);

        // Manager A list only shows store A projects
        $listIds = collect($this->getJson('/api/v1/projects')->assertStatus(200)->json('data'))
            ->pluck('id')
            ->all();
        $this->assertContains($projectAId, $listIds);
        $this->assertNotContains($projectBId, $listIds);
    }

    public function test_members_and_leader_must_be_active_employees_from_project_store_or_head_office(): void
    {
        Sanctum::actingAs($this->admin);

        // Leader from other store B for Store A project -> 422
        $this->postJson('/api/v1/projects', [
            'store_id' => $this->storeA->id,
            'name' => 'Invalid Leader Store',
            'type' => 'promo_campaign',
            'priority' => 'medium',
            'status' => 'planned',
            'start_date' => now()->addDays(1)->toDateString(),
            'end_date' => now()->addDays(5)->toDateString(),
            'project_leader_id' => $this->empStoreB->id,
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['project_leader_id']);

        // Resigned employee as member -> 422
        $this->postJson('/api/v1/projects', [
            'store_id' => $this->storeA->id,
            'name' => 'Invalid Resigned Member',
            'type' => 'promo_campaign',
            'priority' => 'medium',
            'status' => 'planned',
            'start_date' => now()->addDays(1)->toDateString(),
            'end_date' => now()->addDays(5)->toDateString(),
            'project_leader_id' => $this->empStoreA1->id,
            'member_ids' => [
                $this->empResignedA->id,
            ],
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['member_ids']);

        // Eligible members endpoint prioritizes work_location=event for event_exhibition/bazaar
        $eligibleRes = $this->getJson("/api/v1/projects/eligible-members?store_id={$this->storeA->id}&type=event_exhibition")
            ->assertStatus(200);
        $eligibleIds = collect($eligibleRes->json('data'))->pluck('id')->all();
        $this->assertEquals($this->empStoreAEvent->id, $eligibleIds[0]);
        $this->assertContains($this->empHO->id, $eligibleIds);
        $this->assertNotContains($this->empStoreB->id, $eligibleIds);
        $this->assertNotContains($this->empResignedA->id, $eligibleIds);
    }

    public function test_task_assignee_must_be_active_project_member_and_resigned_employee_removed(): void
    {
        Sanctum::actingAs($this->admin);

        $projectId = $this->postJson('/api/v1/projects', [
            'store_id' => $this->storeA->id,
            'name' => 'Grand Opening Store A',
            'type' => 'store_opening',
            'priority' => 'high',
            'status' => 'ongoing',
            'start_date' => now()->toDateString(),
            'end_date' => now()->addDays(10)->toDateString(),
            'project_leader_id' => $this->empStoreA1->id,
            'member_ids' => [
                $this->empStoreA2->id,
            ],
        ])->assertStatus(201)->json('data.id');

        // Assign task to non-member (empStoreAEvent is not in project_members) -> 422
        $this->postJson('/api/v1/project-tasks', [
            'project_id' => $projectId,
            'name' => 'Setup Display',
            'priority' => 'high',
            'status' => 'todo',
            'assignee_id' => $this->empStoreAEvent->id,
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['assignee_id']);

        // Assign task to active member empStoreA2 -> 201
        $this->postJson('/api/v1/project-tasks', [
            'project_id' => $projectId,
            'name' => 'Setup Display',
            'priority' => 'high',
            'status' => 'todo',
            'assignee_id' => $this->empStoreA2->id,
        ])->assertStatus(201);

        // When empStoreA2 resigns via lifecycle service, left_at is set on active project_members
        app(UserAccountLifecycleService::class)->deactivate(
            $this->empStoreA2->user,
            'status_changed_to_resigned',
            ['employee_profile_id' => $this->empStoreA2->id]
        );

        $memberRow = ProjectMember::where('project_id', $projectId)
            ->where('employee_id', $this->empStoreA2->id)
            ->first();
        $this->assertNotNull($memberRow->left_at);
    }

    public function test_hr_can_manage_projects_across_all_locations_while_finance_is_readonly_and_budget_is_restricted(): void
    {
        Sanctum::actingAs($this->admin);

        $projectId = $this->postJson('/api/v1/projects', [
            'store_id' => $this->storeA->id,
            'name' => 'Renovasi Store A',
            'type' => 'renovation',
            'priority' => 'high',
            'status' => 'ongoing',
            'budget' => 50000000,
            'start_date' => now()->toDateString(),
            'end_date' => now()->addDays(15)->toDateString(),
            'project_leader_id' => $this->empStoreA1->id,
            'member_ids' => [
                $this->empStoreA2->id,
            ],
        ])->assertStatus(201)->json('data.id');

        // HR: GET 200 (can view budget as project owner / HR), CAN create/edit/delete projects & tasks across ALL locations (including Head Office)
        Sanctum::actingAs($this->hr);
        $hrShow = $this->getJson("/api/v1/projects/{$projectId}")->assertStatus(200);
        $this->assertArrayNotHasKey('budget', $hrShow->json('data'));

        // HR creates a Head Office gathering project
        $hrProjectId = $this->postJson('/api/v1/projects', [
            'store_id' => $this->headOffice->id,
            'name' => 'Annual Company Gathering HO',
            'type' => 'event_exhibition',
            'priority' => 'medium',
            'status' => 'planned',
            'start_date' => now()->addDays(5)->toDateString(),
            'end_date' => now()->addDays(6)->toDateString(),
            'project_leader_id' => $this->empHO->id,
            'member_ids' => [$this->empHO->id],
        ])->assertStatus(201)->json('data.id');

        // HR edits project & adds task on any store project
        $this->putJson("/api/v1/projects/{$hrProjectId}", ['name' => 'Annual Gathering HO Updated'])->assertStatus(200);
        $this->postJson('/api/v1/project-tasks', [
            'project_id' => $projectId,
            'name' => 'HR Onboarding Task',
            'priority' => 'low',
            'status' => 'todo',
            'assignee_id' => $this->empStoreA1->id,
        ])->assertStatus(201);
        $this->deleteJson("/api/v1/projects/{$hrProjectId}")->assertStatus(200);

        // Finance: GET 200 (budget hidden), POST/PUT/DELETE 403
        Sanctum::actingAs($this->finance);
        $finShow = $this->getJson("/api/v1/projects/{$projectId}")->assertStatus(200);
        $this->assertArrayNotHasKey('budget', $finShow->json('data'));
        $this->postJson('/api/v1/projects', ['store_id' => $this->storeA->id, 'name' => 'X'])->assertStatus(403);
        $this->putJson("/api/v1/projects/{$projectId}", ['name' => 'Y'])->assertStatus(403);
        $this->deleteJson("/api/v1/projects/{$projectId}")->assertStatus(403);

        // Employee member: GET 200 (NO budget)
        Sanctum::actingAs($this->empStoreA2->user);
        $empShow = $this->getJson("/api/v1/projects/{$projectId}")->assertStatus(200);
        $this->assertArrayNotHasKey('budget', $empShow->json('data'));
    }

    public function test_employee_scope_task_status_update_and_completed_project_lock(): void
    {
        Sanctum::actingAs($this->admin);

        $projectAId = $this->postJson('/api/v1/projects', [
            'store_id' => $this->storeA->id,
            'name' => 'Event Ramadhan A',
            'type' => 'event_exhibition',
            'priority' => 'high',
            'status' => 'ongoing',
            'start_date' => now()->addDays(2)->toDateString(),
            'end_date' => now()->addDays(10)->toDateString(),
            'project_leader_id' => $this->empStoreA1->id,
            'member_ids' => [
                $this->empStoreA2->id,
            ],
        ])->assertStatus(201)->json('data.id');

        $projectBId = $this->postJson('/api/v1/projects', [
            'store_id' => $this->storeB->id,
            'name' => 'Event Ramadhan B',
            'type' => 'event_exhibition',
            'priority' => 'medium',
            'status' => 'planned',
            'start_date' => now()->addDays(5)->toDateString(),
            'end_date' => now()->addDays(12)->toDateString(),
            'project_leader_id' => $this->empStoreB->id,
        ])->assertStatus(201)->json('data.id');

        $taskOwnId = $this->postJson('/api/v1/project-tasks', [
            'project_id' => $projectAId,
            'name' => 'Siapkan Booth',
            'priority' => 'high',
            'status' => 'todo',
            'assignee_id' => $this->empStoreA2->id,
        ])->assertStatus(201)->json('data.id');

        $taskOtherId = $this->postJson('/api/v1/project-tasks', [
            'project_id' => $projectAId,
            'name' => 'Koordinasi Mall',
            'priority' => 'high',
            'status' => 'todo',
            'assignee_id' => $this->empStoreA1->id,
        ])->assertStatus(201)->json('data.id');

        // Employee empStoreA2 only sees projectA in list, statistics, and upcoming
        Sanctum::actingAs($this->empStoreA2->user);
        $listIds = collect($this->getJson('/api/v1/projects')->assertStatus(200)->json('data'))->pluck('id')->all();
        $this->assertEquals([$projectAId], $listIds);
        $this->assertEquals(1, $this->getJson('/api/v1/projects/statistics')->assertStatus(200)->json('data.total'));

        $upcomingIds = collect($this->getJson('/api/v1/projects/upcoming')->assertStatus(200)->json('data'))->pluck('id')->all();
        $this->assertEquals([$projectAId], $upcomingIds);

        // Cannot view projectB
        $this->getJson("/api/v1/projects/{$projectBId}")->assertStatus(403);

        // Employee can update ONLY status of their own assigned task
        $this->putJson("/api/v1/project-tasks/{$taskOwnId}", [
            'status' => 'in_progress',
        ])->assertStatus(200);
        $this->assertDatabaseHas('project_tasks', ['id' => $taskOwnId, 'status' => 'in_progress']);

        // Employee cannot update other fields (e.g., name) -> 403
        $this->putJson("/api/v1/project-tasks/{$taskOwnId}", [
            'name' => 'Rename Task',
            'status' => 'done',
        ])->assertStatus(403);

        // Employee cannot update task assigned to someone else -> 403
        $this->putJson("/api/v1/project-tasks/{$taskOtherId}", [
            'status' => 'done',
        ])->assertStatus(403);

        // Mark projectA as completed -> tasks become read-only for manager & employee, editable by admin
        Sanctum::actingAs($this->admin);
        $this->putJson("/api/v1/projects/{$projectAId}", [
            'status' => 'completed',
        ])->assertStatus(200);

        Sanctum::actingAs($this->managerA);
        $this->postJson('/api/v1/project-tasks', [
            'project_id' => $projectAId,
            'name' => 'Late Task',
            'priority' => 'low',
            'status' => 'todo',
        ])->assertStatus(403);
        $this->putJson("/api/v1/project-tasks/{$taskOwnId}", [
            'status' => 'done',
        ])->assertStatus(403);

        Sanctum::actingAs($this->empStoreA2->user);
        $this->putJson("/api/v1/project-tasks/{$taskOwnId}", [
            'status' => 'done',
        ])->assertStatus(403);

        // Completed project is strictly read-only even for admin
        Sanctum::actingAs($this->admin);
        $this->putJson("/api/v1/project-tasks/{$taskOwnId}", [
            'status' => 'done',
        ])->assertStatus(403);
    }
}
