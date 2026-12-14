<?php

namespace Tests\Feature;

use App\Models\Store;
use App\Models\Team;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class StoreGenerateDefaultTeamsTest extends TestCase
{
    use RefreshDatabase;

    private User $hr;

    protected function setUp(): void
    {
        parent::setUp();
        config(['features.teams' => true]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->seed([RoleSeeder::class, PermissionSeeder::class, RolePermissionSeeder::class]);
        \Spatie\Permission\Models\Role::findByName('hr', 'sanctum')->givePermissionTo(['team-list', 'team-create', 'team-edit']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->hr = User::factory()->create(['is_active' => true]);
        $this->hr->syncRoles(['hr']);
    }

    public function test_generate_default_teams_creates_6_teams_and_is_idempotent_without_duplicates(): void
    {
        // Legacy store created directly without default teams
        $store = Store::create([
            'name' => 'Legacy Toys City Store',
            'code' => 'LEG-01',
            'type' => Store::TYPE_STORE,
            'brand' => 'Toys City',
            'city' => 'Jakarta',
            'is_active' => true,
        ]);
        $this->assertSame(0, Team::where('store_id', $store->id)->count());

        // First call: generates all 6 default teams
        $first = $this->actingAs($this->hr, 'sanctum')
            ->postJson("/api/v1/stores/{$store->id}/generate-default-teams");

        $first->assertOk()
            ->assertJsonPath('data.created_count', 6)
            ->assertJsonPath('data.total_teams', 6);
        $this->assertSame(6, Team::where('store_id', $store->id)->count());

        // Second call: creates 0 new teams (no duplicates)
        $second = $this->actingAs($this->hr, 'sanctum')
            ->postJson("/api/v1/stores/{$store->id}/generate-default-teams");

        $second->assertOk()
            ->assertJsonPath('data.created_count', 0)
            ->assertJsonPath('data.total_teams', 6);
        $this->assertSame(6, Team::where('store_id', $store->id)->count());
    }

    public function test_generate_default_teams_rejects_head_office_and_unauthorized_role(): void
    {
        $ho = Store::create([
            'name' => 'Head Office Test',
            'code' => 'HO-TEST-99',
            'type' => Store::TYPE_HEAD_OFFICE,
            'brand' => 'HIP',
            'city' => 'Jakarta',
            'is_active' => true,
        ]);

        $this->actingAs($this->hr, 'sanctum')
            ->postJson("/api/v1/stores/{$ho->id}/generate-default-teams")
            ->assertStatus(422);

        $store = Store::create([
            'name' => 'Auth Check Store',
            'code' => 'AUTH-01',
            'type' => Store::TYPE_STORE,
            'brand' => 'Toys City',
            'city' => 'Jakarta',
            'is_active' => true,
        ]);

        $employee = User::factory()->create(['is_active' => true]);
        $employee->syncRoles(['employee']);

        $this->actingAs($employee, 'sanctum')
            ->postJson("/api/v1/stores/{$store->id}/generate-default-teams")
            ->assertStatus(403);
    }
}
