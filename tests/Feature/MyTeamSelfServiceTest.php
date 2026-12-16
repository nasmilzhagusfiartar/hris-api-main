<?php

namespace Tests\Feature;

use App\Models\EmployeeProfile;
use App\Models\JobInformation;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\Store;
use App\Models\Team;
use App\Models\TeamMember;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class MyTeamSelfServiceTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();
        config(['features.teams' => true]);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->seed([RoleSeeder::class, PermissionSeeder::class, RolePermissionSeeder::class]);
        \Spatie\Permission\Models\Role::findByName('employee', 'sanctum')->givePermissionTo(['team-view']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->store = Store::create([
            'code' => 'MT-S1',
            'type' => Store::TYPE_STORE,
            'name' => 'Store MyTeam GI',
            'brand' => 'Toys City',
            'city' => 'Jakarta',
            'is_active' => true,
        ]);

        $this->team = Team::create([
            'store_id' => $this->store->id,
            'name' => 'Sales Floor Team',
            'department' => 'sales',
            'expected_size' => 10,
            'status' => 'active',
        ]);
    }

    private function makeEmployee(string $email, ?int $teamId, string $employmentType = 'full_time'): array
    {
        $user = User::factory()->create(['email' => $email, 'is_active' => true]);
        $user->syncRoles(['employee']);

        $seq = (string) random_int(1000, 9999);
        $profile = EmployeeProfile::create([
            'user_id' => $user->id,
            'code' => 'EMP202655'.$seq,
            'identity_number' => '317155000000'.$seq,
            'phone' => '08125500'.$seq,
            'date_of_birth' => '1995-05-05',
            'gender' => 'male',
            'place_of_birth' => 'Jakarta',
            'address' => 'Jl. Test',
            'city' => 'Jakarta',
            'postal_code' => '10110',
        ]);

        JobInformation::create([
            'employee_id' => $profile->id,
            'job_title' => $employmentType === 'vendor' ? 'Vendor SPG' : 'Sales Staff',
            'store_id' => $this->store->id,
            'team_id' => $teamId,
            'years_experience' => 1,
            'status' => 'active',
            'employment_type' => $employmentType,
            'work_location' => 'store',
            'start_date' => now()->subMonths(2)->toDateString(),
            'monthly_salary' => 5000000,
            'skill_level' => 'intermediate',
        ]);

        if ($teamId) {
            TeamMember::create([
                'team_id' => $teamId,
                'employee_id' => $profile->id,
                'joined_at' => now()->subMonth(),
            ]);
        }

        return [$user, $profile];
    }

    public function test_employee_with_team_sees_team_store_active_members_and_active_projects(): void
    {
        [$user, $profile] = $this->makeEmployee('emp-team@example.com', $this->team->id);
        [, $formerProfile] = $this->makeEmployee('emp-former@example.com', $this->team->id);
        TeamMember::where('employee_id', $formerProfile->id)->update(['left_at' => now()->subDay()]);

        $activeProj = Project::create([
            'store_id' => $this->store->id,
            'name' => 'Bazaar Aktif',
            'type' => 'event_exhibition',
            'priority' => 'high',
            'status' => 'ongoing',
            'start_date' => now()->toDateString(),
            'end_date' => now()->addDays(5)->toDateString(),
            'project_leader_id' => $profile->id,
        ]);
        ProjectMember::create([
            'project_id' => $activeProj->id,
            'employee_id' => $profile->id,
            'role' => 'PIC',
            'joined_at' => now(),
        ]);

        $completedProj = Project::create([
            'store_id' => $this->store->id,
            'name' => 'Bazaar Selesai',
            'type' => 'event_exhibition',
            'priority' => 'low',
            'status' => 'completed',
            'start_date' => now()->subMonth()->toDateString(),
            'end_date' => now()->subWeeks(2)->toDateString(),
            'project_leader_id' => $profile->id,
        ]);
        ProjectMember::create([
            'project_id' => $completedProj->id,
            'employee_id' => $profile->id,
            'role' => 'PIC',
            'joined_at' => now()->subMonth(),
        ]);

        Sanctum::actingAs($user);

        $teamRes = $this->getJson('/api/v1/my-team')->assertStatus(200);
        $this->assertEquals('Sales Floor Team', $teamRes->json('data.name'));
        $this->assertEquals('Store MyTeam GI', $teamRes->json('data.store.name'));

        // Only active members (former member excluded)
        $membersRes = $this->getJson('/api/v1/my-team/members')->assertStatus(200);
        $this->assertCount(1, $membersRes->json('data'));

        // Only active (planned/ongoing) projects
        $projectsRes = $this->getJson('/api/v1/my-team/projects')->assertStatus(200);
        $this->assertCount(1, $projectsRes->json('data'));
        $this->assertEquals('Bazaar Aktif', $projectsRes->json('data.0.name'));
    }

    public function test_employee_without_team_gets_clean_200_empty_state_never_500(): void
    {
        [$user] = $this->makeEmployee('emp-noteam@example.com', null);

        Sanctum::actingAs($user);

        $this->getJson('/api/v1/my-team')
            ->assertStatus(200)
            ->assertJsonPath('data', null);

        $this->getJson('/api/v1/my-team/members')
            ->assertStatus(200)
            ->assertJsonPath('data', []);

        $this->getJson('/api/v1/my-team/projects')
            ->assertStatus(200)
            ->assertJsonPath('data', []);
    }

    public function test_vendor_employee_can_access_my_team_cleanly(): void
    {
        [$vendorUser] = $this->makeEmployee('vendor-team@example.com', $this->team->id, 'vendor');

        Sanctum::actingAs($vendorUser);

        $this->getJson('/api/v1/my-team')
            ->assertStatus(200)
            ->assertJsonPath('data.name', 'Sales Floor Team');

        $this->getJson('/api/v1/my-team/members')->assertStatus(200);
        $this->getJson('/api/v1/my-team/projects')->assertStatus(200);
    }

    public function test_account_without_employee_profile_gets_clean_empty_state_never_500(): void
    {
        $sa = User::factory()->create(['email' => 'sa-myteam@example.com', 'is_active' => true]);
        $sa->syncRoles(['super-admin']);

        Sanctum::actingAs($sa);

        $this->getJson('/api/v1/my-team')
            ->assertStatus(200)
            ->assertJsonPath('data', null);

        $this->getJson('/api/v1/my-team/members')
            ->assertStatus(200)
            ->assertJsonPath('data', []);

        $this->getJson('/api/v1/my-team/projects')
            ->assertStatus(200)
            ->assertJsonPath('data', []);
    }
}
