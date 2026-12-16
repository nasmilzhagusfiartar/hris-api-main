<?php

namespace Tests\Feature;

use App\Enums\ProjectPriority;
use App\Enums\ProjectStatus;
use App\Enums\ProjectType;
use App\Models\Project;
use App\Models\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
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

    public function test_project_model_rejects_invalid_type_on_save(): void
    {
        $store = $this->makeStore();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Invalid project type 'store_renovation'");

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

    public function test_project_model_rejects_invalid_priority_on_save(): void
    {
        $store = $this->makeStore();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Invalid project priority 'urgent'");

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

    public function test_project_model_rejects_invalid_status_on_save(): void
    {
        $store = $this->makeStore();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Invalid project status 'archived'");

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
}
