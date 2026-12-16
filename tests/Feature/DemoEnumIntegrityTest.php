<?php

namespace Tests\Feature;

use App\Enums\AccountType;
use App\Enums\ProjectPriority;
use App\Enums\ProjectStatus;
use App\Enums\ProjectType;
use App\Models\Project;
use App\Models\Store;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class DemoEnumIntegrityTest extends TestCase
{
    use RefreshDatabase;

    private function makeStore(): Store
    {
        return Store::create([
            'code' => 'TST-01',
            'type' => Store::TYPE_STORE,
            'name' => 'Test Store',
            'brand' => 'Toys City',
            'city' => 'Bekasi',
            'is_active' => true,
        ]);
    }

    public function test_project_model_rejects_invalid_type_with_validation_exception(): void
    {
        $store = $this->makeStore();

        $this->expectException(ValidationException::class);

        Project::create([
            'store_id' => $store->id,
            'name' => 'Invalid Type Project',
            'type' => 'store_renovation',
            'priority' => ProjectPriority::MEDIUM->value,
            'status' => ProjectStatus::UPCOMING->value,
            'start_date' => '2026-12-20',
            'end_date' => '2026-12-25',
        ]);
    }

    public function test_project_model_rejects_invalid_priority_with_validation_exception(): void
    {
        $store = $this->makeStore();

        $this->expectException(ValidationException::class);

        Project::create([
            'store_id' => $store->id,
            'name' => 'Invalid Priority Project',
            'type' => ProjectType::RENOVATION->value,
            'priority' => 'urgent',
            'status' => ProjectStatus::UPCOMING->value,
            'start_date' => '2026-12-20',
            'end_date' => '2026-12-25',
        ]);
    }

    public function test_project_model_rejects_invalid_status_with_validation_exception(): void
    {
        $store = $this->makeStore();

        $this->expectException(ValidationException::class);

        Project::create([
            'store_id' => $store->id,
            'name' => 'Invalid Status Project',
            'type' => ProjectType::RENOVATION->value,
            'priority' => ProjectPriority::MEDIUM->value,
            'status' => 'archived',
            'start_date' => '2026-12-20',
            'end_date' => '2026-12-25',
        ]);
    }

    public function test_project_model_accepts_valid_enum_values_and_check_enums_passes(): void
    {
        $store = $this->makeStore();

        $project = Project::create([
            'store_id' => $store->id,
            'name' => 'Valid Renovation Project',
            'type' => ProjectType::RENOVATION->value,
            'priority' => ProjectPriority::HIGH->value,
            'status' => ProjectStatus::UPCOMING->value,
            'start_date' => '2026-12-20',
            'end_date' => '2026-12-25',
        ]);

        $this->assertDatabaseHas('projects', [
            'id' => $project->id,
            'type' => 'renovation',
        ]);

        $this->artisan('data:check-enums')
            ->expectsOutputToContain('OK:')
            ->assertExitCode(0);
    }

    public function test_normalized_legacy_project_can_be_updated_without_error(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->seed([RoleSeeder::class, PermissionSeeder::class, RolePermissionSeeder::class]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $admin = User::factory()->create(['email' => 'admin-norm@example.com', 'is_active' => true]);
        $admin->syncRoles(['admin']);
        Sanctum::actingAs($admin);

        $store = $this->makeStore();

        // Simulate legacy rows inserted before normalization
        $projectId = DB::table('projects')->insertGetId([
            'store_id' => $store->id,
            'name' => 'Legacy Planned Event',
            'type' => ProjectType::EVENT_EXHIBITION->value,
            'priority' => ProjectPriority::MEDIUM->value,
            'status' => 'planned',
            'start_date' => now()->addDays(5)->toDateString(),
            'end_date' => now()->addDays(10)->toDateString(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Run normalization migration logic
        $migration = require database_path('migrations/2026_12_16_120000_normalize_legacy_enum_values.php');
        $migration->up();

        $this->assertDatabaseHas('projects', [
            'id' => $projectId,
            'status' => ProjectStatus::UPCOMING->value,
        ]);

        // Updating normalized project via API succeeds with 200
        $this->putJson("/api/v1/projects/{$projectId}", [
            'store_id' => $store->id,
            'name' => 'Legacy Planned Event Updated',
            'type' => ProjectType::RENOVATION->value,
            'start_date' => now()->addDays(5)->toDateString(),
            'end_date' => now()->addDays(12)->toDateString(),
        ])->assertStatus(200)
            ->assertJsonPath('data.name', 'Legacy Planned Event Updated')
            ->assertJsonPath('data.type', ProjectType::RENOVATION->value);

        $this->artisan('data:check-enums')
            ->expectsOutputToContain('OK:')
            ->assertExitCode(0);
    }
}
