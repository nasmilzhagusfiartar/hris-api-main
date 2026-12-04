<?php

namespace Tests\Feature;

use App\Models\EmployeeProfile;
use App\Models\JobInformation;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ProjectScopeAndPriorityTest extends TestCase
{
    use RefreshDatabase;

    public function test_project_can_be_created_without_priority_and_rejects_out_of_scope_members(): void
    {
        $adminRole = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'sanctum']);
        Role::firstOrCreate(['name' => 'employee', 'guard_name' => 'sanctum']);
        foreach (['project-create', 'project-list', 'project-view'] as $perm) {
            $p = Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'sanctum']);
            $adminRole->givePermissionTo($p);
        }

        $admin = User::factory()->create();
        $admin->assignRole('admin');

        $storeA = Store::create([
            'name' => 'Store A PIM',
            'code' => 'STPIM',
            'brand' => 'Toys City',
            'type' => Store::TYPE_STORE,
            'city' => 'Jakarta',
            'is_active' => true,
        ]);

        $storeB = Store::create([
            'name' => 'Store B GI',
            'code' => 'STGI',
            'brand' => 'Toys City',
            'type' => Store::TYPE_STORE,
            'city' => 'Jakarta',
            'is_active' => true,
        ]);

        $empAUser = User::factory()->create(['name' => 'Rina StoreA']);
        $empA = EmployeeProfile::create([
            'user_id' => $empAUser->id,
            'code' => 'EMP-SA',
            'identity_number' => '3171000000001111',
            'phone' => '+6281211111111',
            'date_of_birth' => '1995-01-01',
            'gender' => 'female',
            'hobby' => 'Reading',
            'place_of_birth' => 'Jakarta',
            'address' => 'Jl. A',
            'city' => 'Jakarta',
            'postal_code' => '12345',
        ]);
        JobInformation::create([
            'employee_id' => $empA->id,
            'store_id' => $storeA->id,
            'job_title' => 'Store Supervisor',
            'years_experience' => 3,
            'skill_level' => 'intermediate',
            'status' => 'active',
            'employment_type' => 'full_time',
            'work_location' => 'store',
            'start_date' => '2024-01-01',
            'monthly_salary' => 6000000,
        ]);

        $empBUser = User::factory()->create(['name' => 'Dodi StoreB']);
        $empB = EmployeeProfile::create([
            'user_id' => $empBUser->id,
            'code' => 'EMP-SB',
            'identity_number' => '3171000000002222',
            'phone' => '+6281222222222',
            'date_of_birth' => '1994-01-01',
            'gender' => 'male',
            'hobby' => 'Sports',
            'place_of_birth' => 'Jakarta',
            'address' => 'Jl. B',
            'city' => 'Jakarta',
            'postal_code' => '12345',
        ]);
        JobInformation::create([
            'employee_id' => $empB->id,
            'store_id' => $storeB->id,
            'job_title' => 'Sales Associate',
            'years_experience' => 2,
            'skill_level' => 'junior',
            'status' => 'active',
            'employment_type' => 'full_time',
            'work_location' => 'store',
            'start_date' => '2024-01-01',
            'monthly_salary' => 5000000,
        ]);

        $validType = \App\Enums\ProjectType::cases()[0]->value;

        // 1. Eligible members for Store A returns Rina with name + job_title (and excludes Store B employee)
        $eligRes = $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v1/projects/eligible-members?store_id={$storeA->id}&type={$validType}");

        $eligRes->assertStatus(200);
        $members = $eligRes->json('data') ?? [];
        $this->assertCount(1, $members);
        $this->assertSame('Rina StoreA', $members[0]['name']);
        $this->assertSame('Store Supervisor', $members[0]['job_title']);
        $this->assertSame('Rina StoreA', $members[0]['user']['name']);

        // 2. Adding out-of-scope Store B member to Store A project is rejected (422)
        $rejectRes = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/projects', [
                'store_id' => $storeA->id,
                'name' => 'Promo PIM',
                'type' => $validType,
                'status' => 'planned',
                'start_date' => now()->addDays(2)->toDateString(),
                'project_leader_id' => $empA->id,
                'member_ids' => [$empA->id, $empB->id],
            ]);

        $rejectRes->assertStatus(422)
            ->assertJsonValidationErrors(['member_ids']);

        // 3. Creating project without priority and with valid Store A member succeeds (201)
        $okRes = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/projects', [
                'store_id' => $storeA->id,
                'name' => 'Promo PIM Valid',
                'type' => $validType,
                'status' => 'planned',
                'start_date' => now()->addDays(2)->toDateString(),
                'project_leader_id' => $empA->id,
                'member_ids' => [$empA->id],
            ]);

        $okRes->assertStatus(201);
        $this->assertNull($okRes->json('data.priority'));
    }
}
