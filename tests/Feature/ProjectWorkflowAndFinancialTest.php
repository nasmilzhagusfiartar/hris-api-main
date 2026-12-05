<?php

namespace Tests\Feature;

use App\Models\BankInformation;
use App\Models\EmployeeProfile;
use App\Models\JobInformation;
use App\Models\Project;
use App\Models\ProjectTask;
use App\Models\Store;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProjectWorkflowAndFinancialTest extends TestCase
{
    use RefreshDatabase;

    private Store $headOffice;

    private Store $storeA;

    private Store $storeB;

    private User $superAdmin;

    private User $admin;

    private User $hr;

    private User $finance;

    private User $managerA;

    private User $picUser;

    private EmployeeProfile $picEmp;

    private User $memberAUser;

    private EmployeeProfile $memberAEmp;

    private User $memberBUser;

    private EmployeeProfile $memberBEmp;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        $this->seed(PermissionSeeder::class);
        $this->seed(RolePermissionSeeder::class);

        $this->headOffice = Store::firstOrCreate(
            ['code' => 'HO-PRJ'],
            [
                'name' => 'Head Office',
                'brand' => 'HIP',
                'city' => 'Jakarta',
                'type' => Store::TYPE_HEAD_OFFICE,
                'is_active' => true,
            ]
        );

        $this->storeA = Store::create([
            'code' => 'STR-PRJ-A',
            'name' => 'Store Alpha',
            'brand' => 'Toys City',
            'city' => 'Jakarta',
            'type' => Store::TYPE_STORE,
            'is_active' => true,
        ]);

        $this->storeB = Store::create([
            'code' => 'STR-PRJ-B',
            'name' => 'Store Beta',
            'brand' => 'Toys City',
            'city' => 'Bandung',
            'type' => Store::TYPE_STORE,
            'is_active' => true,
        ]);

        [$this->superAdmin] = $this->createEmployee('Super Admin Prj', 'super-admin', $this->headOffice);
        [$this->admin] = $this->createEmployee('Admin Prj', 'admin', $this->headOffice);
        [$this->hr] = $this->createEmployee('HR Prj', 'hr', $this->headOffice);
        [$this->finance] = $this->createEmployee('Finance Prj', 'finance', $this->headOffice);
        [$this->managerA] = $this->createEmployee('Manager A', 'manager', $this->storeA);
        $this->storeA->update(['head_user_id' => $this->managerA->id]);

        [$this->picUser, $this->picEmp] = $this->createEmployee('PIC Staff', 'employee', $this->storeA);
        [$this->memberAUser, $this->memberAEmp] = $this->createEmployee('Member One', 'employee', $this->storeA);
        [$this->memberBUser, $this->memberBEmp] = $this->createEmployee('Member Two', 'employee', $this->storeA);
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
            'code' => "EMP-WF-{$seq}",
            'identity_number' => '3171000000'.$seq,
            'phone' => '081234'.$seq,
            'date_of_birth' => '1994-06-15',
            'gender' => 'male',
            'place_of_birth' => 'Jakarta',
            'address' => 'Jl. Workflow',
            'city' => 'Jakarta',
            'postal_code' => '10110',
            'nationality' => 'Indonesia',
        ]);

        JobInformation::create([
            'employee_id' => $emp->id,
            'job_title' => ucfirst($role),
            'store_id' => $store->id,
            'years_experience' => 2,
            'status' => 'active',
            'employment_type' => 'full_time',
            'work_location' => $store->type === Store::TYPE_HEAD_OFFICE ? 'head_office' : 'store',
            'start_date' => '2024-01-01',
            'monthly_salary' => 6000000,
            'skill_level' => 'intermediate',
        ]);

        BankInformation::create([
            'employee_id' => $emp->id,
            'bank_name' => 'bca',
            'account_number' => '8888'.$seq,
            'account_holder_name' => $name,
        ]);

        return [$user, $emp];
    }

    public function test_date_based_status_upcoming_ongoing_finished_and_read_only_description_edit(): void
    {
        $today = now('Asia/Jakarta');
        Sanctum::actingAs($this->managerA);

        // 1. Upcoming (today < start_date)
        $startStr = $today->copy()->addDays(3)->toDateString();
        $endStr = $today->copy()->addDays(10)->toDateString();
        $upcomingRes = $this->postJson('/api/v1/projects', [
            'store_id' => $this->storeA->id,
            'name' => 'Upcoming Event',
            'type' => 'event_exhibition',
            'start_date' => $startStr,
            'end_date' => $endStr,
            'project_leader_id' => $this->picEmp->id,
        ])->assertStatus(201);

        $this->assertSame('upcoming', $upcomingRes->json('data.status'));
        $this->assertSame('Upcoming', $upcomingRes->json('data.status_label'));
        $this->assertFalse($upcomingRes->json('data.is_read_only'));
        // Date strings must match exact Y-m-d without timezone shift
        $this->assertSame($startStr, $upcomingRes->json('data.start_date'));
        $this->assertSame($endStr, $upcomingRes->json('data.end_date'));
        $this->assertTrue(DB::table('audit_logs')->where('event', 'project_created')->exists());

        // 2. Ongoing (start_date <= today <= end_date)
        $ongoingRes = $this->postJson('/api/v1/projects', [
            'store_id' => $this->storeA->id,
            'name' => 'Ongoing Promo',
            'type' => 'promo_campaign',
            'start_date' => $today->copy()->subDay()->toDateString(),
            'end_date' => $today->copy()->addDays(2)->toDateString(),
            'project_leader_id' => $this->picEmp->id,
        ])->assertStatus(201);

        $this->assertSame('ongoing', $ongoingRes->json('data.status'));
        $this->assertFalse($ongoingRes->json('data.is_read_only'));

        // 3. Finished (today > end_date) -> read-only except owner may update description
        $finishedRes = $this->postJson('/api/v1/projects', [
            'store_id' => $this->storeA->id,
            'name' => 'Past Event',
            'type' => 'event_exhibition',
            'start_date' => $today->copy()->subDays(10)->toDateString(),
            'end_date' => $today->copy()->subDays(2)->toDateString(),
            'project_leader_id' => $this->picEmp->id,
        ])->assertStatus(201);

        $finishedId = $finishedRes->json('data.id');
        $this->assertSame('finished', $finishedRes->json('data.status'));
        $this->assertTrue($finishedRes->json('data.is_read_only'));

        // Editing name on finished project -> 422
        $this->putJson("/api/v1/projects/{$finishedId}", [
            'name' => 'Cannot Rename Finished',
        ])->assertStatus(422);

        // Editing ONLY description by owner -> 200
        $this->putJson("/api/v1/projects/{$finishedId}", [
            'description' => 'Updated post-event wrap-up notes.',
        ])->assertStatus(200)
            ->assertJsonPath('data.description', 'Updated post-event wrap-up notes.');
    }

    public function test_cancel_by_owner_succeeds_with_optional_reason_and_member_gets_403(): void
    {
        $today = now('Asia/Jakarta');
        Sanctum::actingAs($this->managerA);

        $projectId = $this->postJson('/api/v1/projects', [
            'store_id' => $this->storeA->id,
            'name' => 'Cancellable Event',
            'type' => 'promo_campaign',
            'start_date' => $today->copy()->addDays(2)->toDateString(),
            'project_leader_id' => $this->picEmp->id,
            'members' => [
                ['employee_id' => $this->picEmp->id, 'duty' => 'Lead Coordinator'],
                ['employee_id' => $this->memberAEmp->id, 'duty' => 'Booth keeper'],
            ],
        ])->assertStatus(201)->json('data.id');

        // Member cannot cancel -> 403
        Sanctum::actingAs($this->memberAUser);
        $this->postJson("/api/v1/projects/{$projectId}/cancel")
            ->assertStatus(403);

        // Owner cancels with optional reason (blank allowed) -> 200 + audit log
        Sanctum::actingAs($this->managerA);
        $this->postJson("/api/v1/projects/{$projectId}/cancel", [])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'cancelled')
            ->assertJsonPath('data.is_read_only', true);

        $this->assertTrue(
            DB::table('audit_logs')->where('event', 'project_cancelled')->exists()
        );
    }

    public function test_member_duty_saved_no_auto_tasks_and_simple_task_transitions(): void
    {
        $today = now('Asia/Jakarta')->toDateString();
        Sanctum::actingAs($this->managerA);

        $res = $this->postJson('/api/v1/projects', [
            'store_id' => $this->storeA->id,
            'name' => 'Weekend Event',
            'type' => 'event_exhibition',
            'start_date' => $today,
            'project_leader_id' => $this->picEmp->id,
            'members' => [
                ['employee_id' => $this->picEmp->id, 'duty' => 'PIC Booth'],
                ['employee_id' => $this->memberAEmp->id, 'duty' => 'Event cashier'],
                ['employee_id' => $this->memberBEmp->id, 'duty' => 'Stock runner'],
            ],
        ])->assertStatus(201);

        $projectId = $res->json('data.id');

        // 1. Tasks are NOT created automatically
        $this->assertSame(0, $res->json('data.tasks_count'));

        // 2. Member duties are persisted in DB
        $duties = collect($res->json('data.members'))->pluck('duty', 'employee_id')->all();
        $this->assertSame('PIC Booth', $duties[$this->picEmp->id]);
        $this->assertSame('Event cashier', $duties[$this->memberAEmp->id]);
        $this->assertSame('Stock runner', $duties[$this->memberBEmp->id]);

        // 3. Removed apply-checklist-template endpoint returns 404
        Sanctum::actingAs($this->picUser);
        $this->postJson("/api/v1/projects/{$projectId}/apply-checklist-template")
            ->assertStatus(404);

        // 4. Task can be created WITHOUT priority field (defaults to medium)
        $createTaskRes = $this->postJson('/api/v1/project-tasks', [
            'project_id' => $projectId,
            'name' => 'Prepare Cash Register',
            'assignee_id' => $this->memberAEmp->id,
            'description' => 'Check POS battery',
        ])->assertStatus(201);

        $taskAId = $createTaskRes->json('data.id');
        $this->assertSame('todo', $createTaskRes->json('data.status'));

        // 5. Task status rules: assignee / PIC / owner can move freely (including todo -> done); other member -> 403
        // Other member (memberB) -> 403
        Sanctum::actingAs($this->memberBUser);
        $this->putJson("/api/v1/project-tasks/{$taskAId}", ['status' => 'done'])
            ->assertStatus(403);

        // Assignee (memberA) direct transition todo -> done -> 200
        Sanctum::actingAs($this->memberAUser);
        $this->putJson("/api/v1/project-tasks/{$taskAId}", ['status' => 'done'])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'done');

        // PIC can also update task status -> 200
        Sanctum::actingAs($this->picUser);
        $this->putJson("/api/v1/project-tasks/{$taskAId}", ['status' => 'in_progress'])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'in_progress');

        // Project owner (managerA) can update task status -> 200
        Sanctum::actingAs($this->managerA);
        $this->putJson("/api/v1/project-tasks/{$taskAId}", ['status' => 'done'])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'done');
    }

    public function test_budget_visibility_removed_endpoints_404_and_store_scope(): void
    {
        $today = now('Asia/Jakarta')->toDateString();

        // HR creates project in Store A with budget & target_sales
        Sanctum::actingAs($this->hr);
        $projectId = $this->postJson('/api/v1/projects', [
            'store_id' => $this->storeA->id,
            'name' => 'Alpha Store Opening',
            'type' => 'store_opening',
            'start_date' => $today,
            'budget' => 25000000,
            'target_sales' => 80000000,
            'project_leader_id' => $this->picEmp->id,
            'member_ids' => [$this->picEmp->id, $this->memberAEmp->id],
        ])->assertStatus(201)->json('data.id');

        // Regular member does NOT receive budget or target_sales
        Sanctum::actingAs($this->memberAUser);
        $memberData = $this->getJson("/api/v1/projects/{$projectId}")->assertStatus(200)->json('data');
        $this->assertArrayNotHasKey('budget', $memberData);
        $this->assertArrayNotHasKey('target_sales', $memberData);

        // Authorized roles (PIC, owner/managerA, HR, Finance, Admin) receive budget & target_sales (and NOT actual_cost)
        foreach ([$this->picUser, $this->managerA, $this->hr, $this->finance, $this->admin] as $authUser) {
            Sanctum::actingAs($authUser);
            $data = $this->getJson("/api/v1/projects/{$projectId}")->assertStatus(200)->json('data');
            $this->assertEquals(25000000, $data['budget']);
            $this->assertEquals(80000000, $data['target_sales']);
            $this->assertArrayNotHasKey('actual_cost', $data);
            $this->assertArrayNotHasKey('actual_sales', $data);
        }

        // Removed endpoints return 404
        Sanctum::actingAs($this->finance);
        $this->getJson('/api/v1/reports/project-financial-summary')->assertStatus(404);
        $this->get('/api/v1/reports/project-financial-summary/export')->assertStatus(404);

        Sanctum::actingAs($this->managerA);
        $this->postJson("/api/v1/projects/{$projectId}/start")->assertStatus(404);
        $this->postJson("/api/v1/projects/{$projectId}/complete")->assertStatus(404);

        // Store scope: Manager A cannot create/edit/cancel project in Store B -> 403
        $this->postJson('/api/v1/projects', [
            'store_id' => $this->storeB->id,
            'name' => 'Unauthorized Beta Event',
            'type' => 'event_exhibition',
            'start_date' => $today,
        ])->assertStatus(403);

        $storeBProject = Project::create([
            'store_id' => $this->storeB->id,
            'name' => 'Store Beta Promo',
            'type' => 'promo_campaign',
            'status' => 'planned',
            'start_date' => $today,
        ]);

        $this->putJson("/api/v1/projects/{$storeBProject->id}", ['description' => 'Hijack'])->assertStatus(403);
        $this->postJson("/api/v1/projects/{$storeBProject->id}/cancel")->assertStatus(403);
    }

    public function test_bazaar_rejected_for_new_project_and_legacy_bazaar_displays_as_event_exhibition(): void
    {
        $today = now('Asia/Jakarta');
        Sanctum::actingAs($this->admin);

        // 1. New project with type 'bazaar' -> 422
        $this->postJson('/api/v1/projects', [
            'store_id' => $this->storeA->id,
            'name' => 'Legacy Type Bazaar',
            'type' => 'bazaar',
            'start_date' => $today->copy()->addDays(2)->toDateString(),
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['type']);

        // 2. Existing legacy row in DB with type 'bazaar' renders as event_exhibition / Event / Exhibition
        $legacy = Project::create([
            'store_id' => $this->storeA->id,
            'name' => 'Old Bazaar Record',
            'type' => 'bazaar',
            'status' => 'planned',
            'start_date' => $today->copy()->addDays(2)->toDateString(),
        ]);

        $this->getJson("/api/v1/projects/{$legacy->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.type', 'event_exhibition')
            ->assertJsonPath('data.type_label', 'Event / Exhibition');
    }

    public function test_mark_as_finished_by_owner_or_pic_locks_project_and_tasks_while_member_gets_403(): void
    {
        $today = now('Asia/Jakarta');
        Sanctum::actingAs($this->managerA);

        $projectId = $this->postJson('/api/v1/projects', [
            'store_id' => $this->storeA->id,
            'name' => 'Early Finish Event',
            'type' => 'event_exhibition',
            'start_date' => $today->toDateString(),
            'end_date' => $today->copy()->addDays(5)->toDateString(),
            'project_leader_id' => $this->picEmp->id,
            'member_ids' => [$this->picEmp->id, $this->memberAEmp->id],
        ])->assertStatus(201)->json('data.id');

        $taskId = $this->postJson('/api/v1/project-tasks', [
            'project_id' => $projectId,
            'name' => 'Packing Booth',
            'assignee_id' => $this->memberAEmp->id,
        ])->assertStatus(201)->json('data.id');

        // Regular member cannot mark finished -> 403
        Sanctum::actingAs($this->memberAUser);
        $this->postJson("/api/v1/projects/{$projectId}/finish")
            ->assertStatus(403);

        // PIC marks project as finished -> 200, status finished, read-only, audit log recorded
        Sanctum::actingAs($this->picUser);
        $finishRes = $this->postJson("/api/v1/projects/{$projectId}/finish")
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'finished')
            ->assertJsonPath('data.is_read_only', true);
        $this->assertNotNull($finishRes->json('data.finished_at'));
        $this->assertTrue(
            DB::table('audit_logs')->where('event', 'project_marked_finished')->exists()
        );

        // Task inside finished project cannot be modified -> 403
        Sanctum::actingAs($this->memberAUser);
        $this->putJson("/api/v1/project-tasks/{$taskId}", ['status' => 'done'])
            ->assertStatus(403);

        Sanctum::actingAs($this->managerA);
        $this->putJson("/api/v1/project-tasks/{$taskId}", ['status' => 'done'])
            ->assertStatus(403);
    }

    public function test_delete_project_permissions_and_soft_delete_exclusion(): void
    {
        $today = now('Asia/Jakarta');

        $upcoming = Project::create([
            'store_id' => $this->storeA->id,
            'name' => 'Upcoming To Delete',
            'type' => 'promo_campaign',
            'status' => 'planned',
            'start_date' => $today->copy()->addDays(5)->toDateString(),
            'end_date' => $today->copy()->addDays(8)->toDateString(),
            'project_leader_id' => $this->picEmp->id,
        ]);

        $cancelled = Project::create([
            'store_id' => $this->storeA->id,
            'name' => 'Cancelled To Delete',
            'type' => 'promo_campaign',
            'status' => 'cancelled',
            'cancelled_at' => now(),
            'start_date' => $today->copy()->addDays(1)->toDateString(),
            'project_leader_id' => $this->picEmp->id,
        ]);

        $ongoing = Project::create([
            'store_id' => $this->storeA->id,
            'name' => 'Ongoing Protected',
            'type' => 'event_exhibition',
            'status' => 'ongoing',
            'start_date' => $today->copy()->subDay()->toDateString(),
            'end_date' => $today->copy()->addDays(3)->toDateString(),
            'project_leader_id' => $this->picEmp->id,
        ]);

        $finished = Project::create([
            'store_id' => $this->storeA->id,
            'name' => 'Finished Protected',
            'type' => 'event_exhibition',
            'status' => 'completed',
            'finished_at' => now(),
            'start_date' => $today->copy()->subDays(5)->toDateString(),
            'end_date' => $today->copy()->subDay()->toDateString(),
            'project_leader_id' => $this->picEmp->id,
        ]);

        // Employee -> 403
        Sanctum::actingAs($this->memberAUser);
        $this->deleteJson("/api/v1/projects/{$upcoming->id}")->assertStatus(403);

        // Owner (managerA): can delete Upcoming & Cancelled, rejected (422) for Ongoing & Finished
        Sanctum::actingAs($this->managerA);
        $this->deleteJson("/api/v1/projects/{$ongoing->id}")->assertStatus(422);
        $this->deleteJson("/api/v1/projects/{$finished->id}")->assertStatus(422);
        $this->deleteJson("/api/v1/projects/{$upcoming->id}")->assertStatus(200);
        $this->deleteJson("/api/v1/projects/{$cancelled->id}")->assertStatus(200);

        // Admin can delete Ongoing; Super Admin can delete Finished
        Sanctum::actingAs($this->admin);
        $this->deleteJson("/api/v1/projects/{$ongoing->id}")->assertStatus(200);

        Sanctum::actingAs($this->superAdmin);
        $this->deleteJson("/api/v1/projects/{$finished->id}")->assertStatus(200);

        $this->assertTrue(
            DB::table('audit_logs')->where('event', 'project_deleted')->exists()
        );

        // Soft-deleted projects do NOT appear in project list
        $listIds = collect($this->getJson('/api/v1/projects')->assertStatus(200)->json('data'))
            ->pluck('id')
            ->all();
        $this->assertNotContains($upcoming->id, $listIds);
        $this->assertNotContains($cancelled->id, $listIds);
        $this->assertNotContains($ongoing->id, $listIds);
        $this->assertNotContains($finished->id, $listIds);
    }
}
