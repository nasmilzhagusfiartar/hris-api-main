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
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProjectWorkflowAndFinancialTest extends TestCase
{
    use RefreshDatabase;

    private Store $headOffice;

    private Store $storeA;

    private Store $storeB;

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

        $this->headOffice = Store::create([
            'code' => 'HO-PRJ',
            'name' => 'Head Office',
            'brand' => 'HIP',
            'city' => 'Jakarta',
            'type' => Store::TYPE_HEAD_OFFICE,
            'is_active' => true,
        ]);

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

    public function test_auto_ongoing_on_create_and_daily_scheduler_command(): void
    {
        $today = now('Asia/Jakarta')->toDateString();
        $future = now('Asia/Jakarta')->addDays(5)->toDateString();

        Sanctum::actingAs($this->managerA);

        // 1. Project created with start_date = today & status = planned -> immediately ongoing
        $resToday = $this->postJson('/api/v1/projects', [
            'store_id' => $this->storeA->id,
            'name' => 'Today Bazaar',
            'type' => 'bazaar',
            'status' => 'planned',
            'start_date' => $today,
            'end_date' => $future,
            'budget' => 10000000,
            'target_sales' => 30000000,
            'project_leader_id' => $this->picEmp->id,
            'member_ids' => [$this->picEmp->id, $this->memberAEmp->id],
        ])->assertStatus(201);

        $this->assertSame('ongoing', $resToday->json('data.status'));
        $this->assertNotNull($resToday->json('data.started_at'));
        // Checklist template auto-created as tasks
        $this->assertGreaterThan(0, $resToday->json('data.tasks_count'));

        // 2. Planned project with start_date <= today in DB -> daily command activates to ongoing
        $dueProject = Project::create([
            'store_id' => $this->storeA->id,
            'name' => 'Due Planned Event',
            'type' => 'promo_campaign',
            'status' => 'planned',
            'start_date' => now('Asia/Jakarta')->subDay()->toDateString(),
            'end_date' => $future,
            'project_leader_id' => $this->picEmp->id,
        ]);

        Artisan::call('projects:activate-due');

        $dueProject->refresh();
        $this->assertSame('ongoing', $dueProject->status);
        $this->assertNotNull($dueProject->started_at);
        $this->assertTrue(
            DB::table('audit_logs')->where('event', 'project_started')->exists()
        );
    }

    public function test_complete_and_cancel_validation_audit_logs_and_read_only_lock(): void
    {
        $future = now('Asia/Jakarta')->addDays(5)->toDateString();
        Sanctum::actingAs($this->managerA);

        // Create project with target_sales and 1 task
        $createRes = $this->postJson('/api/v1/projects', [
            'store_id' => $this->storeA->id,
            'name' => 'Grand Opening Alpha',
            'type' => 'store_opening',
            'status' => 'planned',
            'start_date' => $future,
            'budget' => 20000000,
            'target_sales' => 50000000,
            'project_leader_id' => $this->picEmp->id,
            'member_ids' => [$this->picEmp->id, $this->memberAEmp->id],
            'checklist_tasks' => ['Setup Booth'],
        ])->assertStatus(201);

        $projectId = $createRes->json('data.id');
        $task = ProjectTask::where('project_id', $projectId)->firstOrFail();

        // Start manually by PIC
        Sanctum::actingAs($this->picUser);
        $this->postJson("/api/v1/projects/{$projectId}/start")
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'ongoing');

        // Complete while task is unfinished -> 422 with unfinished_tasks
        $this->postJson("/api/v1/projects/{$projectId}/complete", [
            'actual_cost' => 18000000,
            'actual_sales' => 55000000,
        ])
            ->assertStatus(422)
            ->assertJsonStructure(['data' => ['unfinished_tasks']]);

        // Mark task done
        $task->update(['status' => 'done']);

        // Complete without actual_cost -> 422
        $this->postJson("/api/v1/projects/{$projectId}/complete", [
            'actual_sales' => 55000000,
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['actual_cost']);

        // Complete without actual_sales when target_sales is set -> 422
        $this->postJson("/api/v1/projects/{$projectId}/complete", [
            'actual_cost' => 18000000,
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['actual_sales']);

        // Complete with valid actual_cost & actual_sales -> 200
        $this->postJson("/api/v1/projects/{$projectId}/complete", [
            'actual_cost' => 18000000,
            'actual_sales' => 55000000,
            'cost_notes' => 'Under budget by 2M',
        ])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.is_read_only', true);

        $this->assertTrue(
            DB::table('audit_logs')->where('event', 'project_completed')->exists()
        );

        // Completed project is read-only -> edit returns 422
        Sanctum::actingAs($this->managerA);
        $this->putJson("/api/v1/projects/{$projectId}", [
            'name' => 'Should Fail Edit',
        ])->assertStatus(422);

        // Cancel flow on a separate project
        $cancelRes = $this->postJson('/api/v1/projects', [
            'store_id' => $this->storeA->id,
            'name' => 'Cancelled Promo',
            'type' => 'promo_campaign',
            'status' => 'planned',
            'start_date' => $future,
            'use_checklist_template' => false,
        ])->assertStatus(201);
        $cancelId = $cancelRes->json('data.id');

        // Cancel without reason or short reason -> 422
        $this->postJson("/api/v1/projects/{$cancelId}/cancel", [
            'cancellation_reason' => 'Too short',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['cancellation_reason']);

        // Cancel with valid reason -> 200 + audit log
        $this->postJson("/api/v1/projects/{$cancelId}/cancel", [
            'cancellation_reason' => 'Venue cancelled by mall management due to renovation.',
        ])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'cancelled')
            ->assertJsonPath('data.is_read_only', true);

        $this->assertTrue(
            DB::table('audit_logs')->where('event', 'project_cancelled')->exists()
        );
    }

    public function test_task_status_workflow_permissions_and_invalid_transitions(): void
    {
        $today = now('Asia/Jakarta')->toDateString();
        Sanctum::actingAs($this->managerA);

        $projectId = $this->postJson('/api/v1/projects', [
            'store_id' => $this->storeA->id,
            'name' => 'Workflow Event',
            'type' => 'event_exhibition',
            'status' => 'planned',
            'start_date' => $today,
            'project_leader_id' => $this->picEmp->id,
            'member_ids' => [$this->picEmp->id, $this->memberAEmp->id, $this->memberBEmp->id],
            'use_checklist_template' => false,
        ])->assertStatus(201)->json('data.id');

        // Create two tasks assigned to Member A and Member B
        $taskA = ProjectTask::create([
            'project_id' => $projectId,
            'name' => 'Task for Member A',
            'assignee_id' => $this->memberAEmp->id,
            'priority' => 'high',
            'status' => 'todo',
        ]);
        $taskB = ProjectTask::create([
            'project_id' => $projectId,
            'name' => 'Task for Member B',
            'assignee_id' => $this->memberBEmp->id,
            'priority' => 'medium',
            'status' => 'todo',
        ]);

        // 1. Member A tries to update Member B's task -> 403
        Sanctum::actingAs($this->memberAUser);
        $this->putJson("/api/v1/project-tasks/{$taskB->id}", [
            'status' => 'in_progress',
        ])->assertStatus(403);

        // 2. Invalid transition (todo -> done) -> 422
        $this->putJson("/api/v1/project-tasks/{$taskA->id}", [
            'status' => 'done',
        ])->assertStatus(422);

        // 3. Valid member transitions: todo -> in_progress -> review
        $this->putJson("/api/v1/project-tasks/{$taskA->id}", [
            'status' => 'in_progress',
        ])->assertStatus(200)->assertJsonPath('data.status', 'in_progress');

        $this->putJson("/api/v1/project-tasks/{$taskA->id}", [
            'status' => 'review',
        ])->assertStatus(200)->assertJsonPath('data.status', 'review');

        // 4. Regular member CANNOT move review -> done -> 403
        $this->putJson("/api/v1/project-tasks/{$taskA->id}", [
            'status' => 'done',
        ])->assertStatus(403);

        // 5. PIC returns review -> in_progress with note -> 200
        Sanctum::actingAs($this->picUser);
        $this->putJson("/api/v1/project-tasks/{$taskA->id}", [
            'status' => 'in_progress',
            'review_note' => 'Please attach booth photo before approval.',
        ])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'in_progress')
            ->assertJsonPath('data.review_note', 'Please attach booth photo before approval.');

        // Member resubmits for review -> PIC approves to done -> 200
        Sanctum::actingAs($this->memberAUser);
        $this->putJson("/api/v1/project-tasks/{$taskA->id}", ['status' => 'review'])->assertStatus(200);

        Sanctum::actingAs($this->picUser);
        $this->putJson("/api/v1/project-tasks/{$taskA->id}", ['status' => 'done'])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'done');

        // 6. Project owner (managerA) as fallback can also approve review -> done
        $taskB->update(['status' => 'review']);
        Sanctum::actingAs($this->managerA);
        $this->putJson("/api/v1/project-tasks/{$taskB->id}", ['status' => 'done'])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'done');
    }

    public function test_financial_visibility_stock_opname_ignores_sales_and_report_scope(): void
    {
        $today = now('Asia/Jakarta')->toDateString();

        // 1. Stock Opname ignores target_sales
        Sanctum::actingAs($this->hr);
        $stockRes = $this->postJson('/api/v1/projects', [
            'store_id' => $this->storeA->id,
            'name' => 'Q4 Stock Opname',
            'type' => 'stock_opname',
            'status' => 'planned',
            'start_date' => $today,
            'budget' => 5000000,
            'target_sales' => 99000000,
            'project_leader_id' => $this->picEmp->id,
            'member_ids' => [$this->picEmp->id, $this->memberAEmp->id],
            'use_checklist_template' => false,
        ])->assertStatus(201);

        $this->assertNull($stockRes->json('data.target_sales'));
        $this->assertFalse($stockRes->json('data.supports_sales_target'));

        // Create a Store B project with budget & target_sales
        $storeBRes = $this->postJson('/api/v1/projects', [
            'store_id' => $this->storeB->id,
            'name' => 'Bandung Bazaar',
            'type' => 'bazaar',
            'status' => 'planned',
            'start_date' => $today,
            'budget' => 12000000,
            'target_sales' => 40000000,
            'use_checklist_template' => false,
        ])->assertStatus(201);

        $stockProjectId = $stockRes->json('data.id');
        $storeBProjectId = $storeBRes->json('data.id');

        // 2. Regular member does NOT receive financial fields
        Sanctum::actingAs($this->memberAUser);
        $memberView = $this->getJson("/api/v1/projects/{$stockProjectId}")->assertStatus(200)->json('data');
        $this->assertArrayNotHasKey('budget', $memberView);
        $this->assertArrayNotHasKey('actual_cost', $memberView);
        $this->assertArrayNotHasKey('target_sales', $memberView);
        $this->assertArrayNotHasKey('actual_sales', $memberView);

        // 3. PIC, HR, Finance, Manager (owner) DO receive financial fields
        foreach ([$this->picUser, $this->hr, $this->finance, $this->managerA] as $authorized) {
            Sanctum::actingAs($authorized);
            $view = $this->getJson("/api/v1/projects/{$stockProjectId}")->assertStatus(200)->json('data');
            $this->assertArrayHasKey('budget', $view);
            $this->assertArrayHasKey('actual_cost', $view);
        }

        // 4. Project Financial Summary report:
        //    - Employee -> 403
        Sanctum::actingAs($this->memberAUser);
        $this->getJson('/api/v1/reports/project-financial-summary')->assertStatus(403);

        //    - Finance sees all locations & can export Excel
        Sanctum::actingAs($this->finance);
        $finReport = $this->getJson('/api/v1/reports/project-financial-summary')->assertStatus(200);
        $finIds = collect($finReport->json('data.rows'))->pluck('id')->all();
        $this->assertContains($stockProjectId, $finIds);
        $this->assertContains($storeBProjectId, $finIds);

        $this->get('/api/v1/reports/project-financial-summary/export')->assertStatus(200);

        //    - Manager A sees ONLY Store A projects (not Store B)
        Sanctum::actingAs($this->managerA);
        $mgrReport = $this->getJson('/api/v1/reports/project-financial-summary')->assertStatus(200);
        $mgrIds = collect($mgrReport->json('data.rows'))->pluck('id')->all();
        $this->assertContains($stockProjectId, $mgrIds);
        $this->assertNotContains($storeBProjectId, $mgrIds);
    }
}
