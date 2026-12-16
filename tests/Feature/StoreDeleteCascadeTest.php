<?php

namespace Tests\Feature;

use App\Enums\TeamStatus;
use App\Models\EmployeeProfile;
use App\Models\JobInformation;
use App\Models\Store;
use App\Models\Team;
use App\Models\TeamMember;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class StoreDeleteCascadeTest extends TestCase
{
    use RefreshDatabase;

    private User $hr;

    protected function setUp(): void
    {
        parent::setUp();
        config(['features.teams' => true]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->seed([RoleSeeder::class, PermissionSeeder::class, RolePermissionSeeder::class]);
        \Spatie\Permission\Models\Role::findByName('hr', 'sanctum')->givePermissionTo(['team-list', 'team-create', 'team-edit', 'team-delete']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->hr = User::factory()->create(['is_active' => true]);
        $this->hr->syncRoles(['admin']);
    }

    public function test_deleting_location_without_active_employees_cascades_soft_delete_to_teams_and_ends_memberships(): void
    {
        $createRes = $this->actingAs($this->hr, 'sanctum')->postJson('/api/v1/stores', [
            'name' => 'Cascade Test Store',
            'code' => 'CASC-01',
            'type' => 'store',
            'brand' => 'Toys City',
            'city' => 'Jakarta',
            'is_active' => true,
        ]);
        $createRes->assertStatus(201);
        $storeId = $createRes->json('data.id');

        $teams = Team::where('store_id', $storeId)->get();
        $this->assertCount(6, $teams);

        // Attach a historical/inactive employee to one team to verify membership left_at gets set
        $empUser = User::factory()->create(['is_active' => true]);
        $empProfile = EmployeeProfile::create([
            'user_id' => $empUser->id,
            'code' => 'EMP-CASC-1',
            'identity_number' => '3201010000112233',
            'phone' => '081200001111',
            'date_of_birth' => '1995-01-01',
            'gender' => 'male',
            'place_of_birth' => 'Jakarta',
            'address' => 'Jl. Test',
            'city' => 'Jakarta',
            'postal_code' => '10110',
        ]);
        $membership = TeamMember::create([
            'team_id' => $teams->first()->id,
            'employee_id' => $empProfile->id,
            'joined_at' => now()->subMonths(2),
            'left_at' => null,
        ]);

        // Delete location
        $delRes = $this->actingAs($this->hr, 'sanctum')->deleteJson("/api/v1/stores/{$storeId}");
        $delRes->assertOk();

        // Store and all 6 teams must be soft-deleted
        $this->assertSoftDeleted('stores', ['id' => $storeId]);
        foreach ($teams as $t) {
            $this->assertSoftDeleted('teams', ['id' => $t->id]);
        }

        // Active team membership must have left_at populated
        $membership->refresh();
        $this->assertNotNull($membership->left_at);

        // Restoring the store must also restore the teams deleted alongside it
        $store = Store::withTrashed()->findOrFail($storeId);
        $store->restore();
        foreach ($teams as $t) {
            $this->assertNotSoftDeleted('teams', ['id' => $t->id]);
        }
    }

    public function test_deleting_location_with_active_employees_is_rejected_and_teams_remain_active(): void
    {
        $createRes = $this->actingAs($this->hr, 'sanctum')->postJson('/api/v1/stores', [
            'name' => 'Active Emp Store',
            'code' => 'ACT-01',
            'type' => 'store',
            'brand' => 'Toys City',
            'city' => 'Bandung',
            'is_active' => true,
        ]);
        $createRes->assertStatus(201);
        $storeId = $createRes->json('data.id');

        $empUser = User::factory()->create(['is_active' => true]);
        $empProfile = EmployeeProfile::create([
            'user_id' => $empUser->id,
            'code' => 'EMP-ACT-1',
            'identity_number' => '3201010000445566',
            'phone' => '081200002222',
            'date_of_birth' => '1996-02-02',
            'gender' => 'female',
            'place_of_birth' => 'Bandung',
            'address' => 'Jl. Braga',
            'city' => 'Bandung',
            'postal_code' => '40111',
        ]);

        JobInformation::create([
            'employee_id' => $empProfile->id,
            'store_id' => $storeId,
            'job_title' => 'Kasir',
            'years_experience' => 1,
            'skill_level' => 'intermediate',
            'status' => 'active',
            'employment_type' => 'full_time',
            'work_location' => 'store',
            'start_date' => '2026-01-01',
            'monthly_salary' => 5000000,
        ]);

        $delRes = $this->actingAs($this->hr, 'sanctum')->deleteJson("/api/v1/stores/{$storeId}");
        $delRes->assertStatus(422);

        $this->assertNotSoftDeleted('stores', ['id' => $storeId]);
        $this->assertSame(6, Team::where('store_id', $storeId)->where('status', TeamStatus::ACTIVE)->count());
    }
}
