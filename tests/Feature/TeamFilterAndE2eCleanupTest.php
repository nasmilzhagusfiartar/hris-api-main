<?php

namespace Tests\Feature;

use App\Enums\Department;
use App\Enums\TeamStatus;
use App\Models\BrandScan;
use App\Models\Store;
use App\Models\Team;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class TeamFilterAndE2eCleanupTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['features.teams' => true]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->seed([RoleSeeder::class, PermissionSeeder::class, RolePermissionSeeder::class]);
        \Spatie\Permission\Models\Role::findByName('hr', 'sanctum')->givePermissionTo(['team-list', 'team-create', 'team-edit']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function test_teams_endpoint_filters_by_store_and_active_status_and_excludes_soft_deleted_stores(): void
    {
        $hr = User::factory()->create();
        $hr->assignRole('hr');

        $storeA = Store::create([
            'name' => 'Store Alpha',
            'code' => 'ST-A',
            'type' => 'store',
            'brand' => 'Toys City',
            'city' => 'Jakarta',
            'is_active' => true,
        ]);

        $storeB = Store::create([
            'name' => 'Store Beta',
            'code' => 'ST-B',
            'type' => 'store',
            'brand' => 'Toys City',
            'city' => 'Bandung',
            'is_active' => true,
        ]);

        $deletedStore = Store::create([
            'name' => 'Deleted Store',
            'code' => 'ST-DEL',
            'type' => 'store',
            'brand' => 'Toys City',
            'city' => 'Surabaya',
            'is_active' => true,
        ]);

        $dept = Department::cases()[0];

        $activeTeamA = Team::create([
            'name' => 'Cashier Alpha',
            'department' => $dept,
            'status' => TeamStatus::ACTIVE,
            'store_id' => $storeA->id,
        ]);

        $nonActiveStatus = collect(TeamStatus::cases())->first(fn ($c) => $c !== TeamStatus::ACTIVE);

        Team::create([
            'name' => 'Inactive Alpha',
            'department' => $dept,
            'status' => $nonActiveStatus,
            'store_id' => $storeA->id,
        ]);

        Team::create([
            'name' => 'Cashier Beta',
            'department' => $dept,
            'status' => TeamStatus::ACTIVE,
            'store_id' => $storeB->id,
        ]);

        Team::create([
            'name' => 'Orphan Team',
            'department' => $dept,
            'status' => TeamStatus::ACTIVE,
            'store_id' => $deletedStore->id,
        ]);

        $deletedStore->delete(); // soft-delete parent store

        $res = $this->actingAs($hr, 'sanctum')
            ->getJson("/api/v1/teams?store_id={$storeA->id}&status=active");

        $res->assertOk();
        $ids = collect($res->json('data'))->pluck('id')->all();
        $this->assertSame([$activeTeamA->id], $ids);

        // Even without store_id, orphan team from soft-deleted store must not appear
        $allRes = $this->actingAs($hr, 'sanctum')->getJson('/api/v1/teams?status=active');
        $allRes->assertOk();
        $names = collect($allRes->json('data'))->pluck('name')->all();
        $this->assertNotContains('Orphan Team', $names);
    }

    public function test_e2e_cleanup_removes_soft_deleted_e2e_stores_and_orphan_teams_without_touching_real_data(): void
    {
        $dept = Department::cases()[0];

        $realStore = Store::create([
            'name' => 'Real Store Jakarta',
            'code' => 'REAL-01',
            'type' => 'store',
            'brand' => 'Toys City',
            'city' => 'Jakarta',
            'is_active' => true,
        ]);

        $realTeam = Team::create([
            'name' => 'Operations',
            'department' => $dept,
            'status' => TeamStatus::ACTIVE,
            'store_id' => $realStore->id,
        ]);

        $e2eStore = Store::create([
            'name' => 'E2E-Store 99999',
            'code' => 'E2E-99999',
            'type' => 'store',
            'brand' => 'Toys City',
            'city' => 'Jakarta',
            'is_active' => true,
        ]);

        $orphanTeam = Team::create([
            'name' => 'Cashier',
            'department' => $dept,
            'status' => TeamStatus::ACTIVE,
            'store_id' => $e2eStore->id,
        ]);

        // Simulate soft-delete by scenario 14
        $e2eStore->delete();

        BrandScan::create([
            'domain' => 'e2e-test-999.example.com',
            'status' => 'completed',
            'total_found' => 0,
        ]);

        Artisan::call('e2e:cleanup');

        $this->assertDatabaseHas('stores', ['id' => $realStore->id]);
        $this->assertDatabaseHas('teams', ['id' => $realTeam->id]);
        $this->assertDatabaseMissing('stores', ['id' => $e2eStore->id]);
        $this->assertDatabaseMissing('teams', ['id' => $orphanTeam->id]);
        $this->assertDatabaseMissing('brand_scans', ['domain' => 'e2e-test-999.example.com']);
    }
}
