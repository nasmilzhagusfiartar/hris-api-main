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

class GlobalSearchAndProjectBudgetTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->seed([RoleSeeder::class, PermissionSeeder::class, RolePermissionSeeder::class]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function test_global_search_returns_404_when_feature_flag_is_disabled(): void
    {
        config(['features.global_search' => false]);

        $admin = User::factory()->create(['email' => 'admin-gs@example.com']);
        $admin->syncRoles(['admin']);

        Sanctum::actingAs($admin);

        $this->getJson('/api/v1/search?q=test')->assertStatus(404);
    }

    public function test_project_api_ignores_budget_and_target_sales_on_input_and_omits_them_in_response(): void
    {
        $admin = User::factory()->create(['email' => 'admin-proj-fin@example.com']);
        $admin->syncRoles(['admin']);

        $store = Store::create([
            'code' => 'PRJ-FIN',
            'name' => 'Store Finance Hide',
            'brand' => 'TC',
            'city' => 'Jakarta',
            'type' => Store::TYPE_STORE,
            'is_active' => true,
        ]);

        Sanctum::actingAs($admin);

        $res = $this->postJson('/api/v1/projects', [
            'store_id' => $store->id,
            'name' => 'Grand Exhibition',
            'type' => 'event_exhibition',
            'start_date' => now()->addDays(5)->toDateString(),
            'end_date' => now()->addDays(10)->toDateString(),
            'budget' => 50000000,
            'target_sales' => 200000000,
        ])->assertStatus(201);

        $res->assertJsonMissingPath('data.budget')
            ->assertJsonMissingPath('data.target_sales')
            ->assertJsonPath('data.can_view_financials', false);

        $projectId = $res->json('data.id');
        $this->assertDatabaseHas('projects', [
            'id' => $projectId,
            'budget' => null,
            'target_sales' => null,
        ]);
    }
}
