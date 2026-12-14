<?php

namespace Tests\Feature;

use App\Models\EmployeeProfile;
use App\Models\JobInformation;
use App\Models\Store;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TeamsFeatureFlagTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $this->seed(RolePermissionSeeder::class);
    }

    public function test_teams_endpoints_return_404_when_feature_disabled_and_manager_still_manages_store(): void
    {
        $store = Store::create([
            'name' => 'Toys City Flag Store',
            'code' => 'FLG-01',
            'brand' => 'Toys City',
            'city' => 'Jakarta',
            'type' => Store::TYPE_STORE,
            'is_active' => true,
        ]);

        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole('admin');
        Sanctum::actingAs($admin);

        // Teams endpoints return 404 when FEATURE_TEAMS=false
        $this->getJson('/api/v1/teams')->assertStatus(404);
        $this->getJson('/api/v1/teams/all/paginated?row_per_page=10')->assertStatus(404);
        $this->getJson('/api/v1/my-team')->assertStatus(404);
        $this->postJson("/api/v1/stores/{$store->id}/generate-default-teams")->assertStatus(404);

        // Creating a new store does NOT auto-create teams
        $this->postJson('/api/v1/stores', [
            'name' => 'New Store No Teams',
            'code' => 'FLG-02',
            'brand' => 'Toys City',
            'city' => 'Bekasi',
            'type' => Store::TYPE_STORE,
            'is_active' => true,
        ])->assertStatus(201);
        $this->assertDatabaseCount('teams', 0);

        // Manager still accesses own store & scoped employees without team-* permissions
        $mgr = User::factory()->create(['is_active' => true]);
        $mgr->assignRole('manager');
        $mgrProfile = EmployeeProfile::create([
            'user_id' => $mgr->id,
            'code' => 'MGR-FLG',
            'identity_number' => '3174666600000001',
            'phone' => '081266660001',
            'date_of_birth' => '1993-01-01',
            'gender' => 'male',
            'hobby' => 'Reading',
            'place_of_birth' => 'Jakarta',
            'address' => 'Jl. Test',
            'city' => 'Jakarta',
            'postal_code' => '12345',
        ]);
        JobInformation::create([
            'employee_id' => $mgrProfile->id,
            'store_id' => $store->id,
            'job_title' => 'Supervisor',
            'years_experience' => 2,
            'employment_type' => 'full_time',
            'work_location' => 'store',
            'start_date' => '2024-01-01',
            'monthly_salary' => 6000000,
            'status' => 'active',
            'skill_level' => 'intermediate',
        ]);

        Sanctum::actingAs($mgr->fresh(['roles', 'employeeProfile.jobInformation.store']));
        $this->getJson("/api/v1/stores/{$store->id}")->assertOk();
        $this->getJson('/api/v1/employees/all/paginated?row_per_page=10')->assertOk();
    }
}
