<?php

namespace Tests\Feature;

use App\Models\Store;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class StoreAutoCodeAndSortingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->seed([RoleSeeder::class, PermissionSeeder::class, RolePermissionSeeder::class]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $admin = User::factory()->create(['email' => 'admin-store-code@example.com', 'is_active' => true]);
        $admin->syncRoles(['admin']);
        Sanctum::actingAs($admin);
    }

    public function test_create_store_without_code_generates_unique_sequential_codes_and_update_preserves_code(): void
    {
        // Clear any migration-seeded default stores for deterministic assertions
        Store::withTrashed()->forceDelete();

        // Head Office without code -> HO-01
        $hoRes = $this->postJson('/api/v1/stores', [
            'type' => Store::TYPE_HEAD_OFFICE,
            'name' => 'Head Office',
            'city' => 'Bekasi',
        ])->assertStatus(201);
        $this->assertSame('HO-01', $hoRes->json('data.code'));

        // First store without code -> 01
        $s1Res = $this->postJson('/api/v1/stores', [
            'type' => Store::TYPE_STORE,
            'name' => 'Toys City Zeta',
            'city' => 'Jakarta Selatan',
        ])->assertStatus(201);
        $s1Id = $s1Res->json('data.id');
        $this->assertSame('01', $s1Res->json('data.code'));

        // Second store without code -> 02
        $s2Res = $this->postJson('/api/v1/stores', [
            'type' => Store::TYPE_STORE,
            'name' => 'Toys City Alpha',
            'city' => 'Bandung',
        ])->assertStatus(201);
        $this->assertSame('02', $s2Res->json('data.code'));

        // Update store without sending code -> preserves '01'
        $updRes = $this->putJson("/api/v1/stores/{$s1Id}", [
            'name' => 'Toys City Zeta Updated',
            'city' => 'Jakarta Selatan',
        ])->assertStatus(200);
        $this->assertSame('01', $updRes->json('data.code'));

        // List ordering: Head Office first, then stores A-Z
        $listRes = $this->getJson('/api/v1/stores/all/paginated?row_per_page=20')
            ->assertStatus(200);
        $names = collect($listRes->json('data.data'))->pluck('name')->all();
        $this->assertSame(['Head Office', 'Toys City Alpha', 'Toys City Zeta Updated'], $names);
    }
}
