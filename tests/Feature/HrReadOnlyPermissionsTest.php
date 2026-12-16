<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\Store;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class HrReadOnlyPermissionsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $this->seed(RolePermissionSeeder::class);
    }

    public function test_hr_is_read_only_on_projects_and_locations_and_blocked_from_payroll_recap(): void
    {
        $hr = User::factory()->create(['is_active' => true]);
        $hr->assignRole('hr');

        $store = Store::firstOrCreate(['code' => 'HO-01'], [
            'name' => 'Head Office',
            'type' => 'head_office',
            'brand' => 'PT Toys City',
            'city' => 'Bekasi',
            'is_active' => true,
        ]);

        $project = Project::create([
            'store_id' => $store->id,
            'name' => 'Annual Expo',
            'type' => 'event_exhibition',
            'status' => 'upcoming',
            'priority' => 'medium',
            'start_date' => now()->addDays(5)->toDateString(),
            'end_date' => now()->addDays(10)->toDateString(),
        ]);

        Sanctum::actingAs($hr);

        // Projects: can list & view, cannot create/edit/delete
        $this->getJson('/api/v1/projects/all/paginated?row_per_page=10')->assertStatus(200);
        $this->getJson("/api/v1/projects/{$project->id}")->assertStatus(200);
        $this->postJson('/api/v1/projects', [
            'store_id' => $store->id,
            'name' => 'Unauthorized HR Project',
            'type' => 'event_exhibition',
            'start_date' => now()->addDays(5)->toDateString(),
        ])->assertStatus(403);
        $this->putJson("/api/v1/projects/{$project->id}", ['name' => 'Edited'])->assertStatus(403);
        $this->deleteJson("/api/v1/projects/{$project->id}")->assertStatus(403);

        // Locations: can list & view, cannot create/edit/delete
        $this->getJson('/api/v1/stores')->assertStatus(200);
        $this->getJson("/api/v1/stores/{$store->id}")->assertStatus(200);
        $this->postJson('/api/v1/stores', [
            'name' => 'New Store',
            'type' => 'store',
            'city' => 'Jakarta',
        ])->assertStatus(403);
        $this->putJson("/api/v1/stores/{$store->id}", ['name' => 'Edited Store'])->assertStatus(403);
        $this->deleteJson("/api/v1/stores/{$store->id}")->assertStatus(403);

        // Reports: HR blocked from Payroll Recap (403), still allowed on Attendance Recap & Employee Data
        $this->getJson('/api/v1/reports/payroll/export?format=xlsx')->assertStatus(403);
        $this->get('/api/v1/reports/employees/export?format=xlsx')->assertStatus(200);
        $this->get('/api/v1/reports/attendance/export?format=xlsx&start_date='.now()->subDays(7)->toDateString().'&end_date='.now()->toDateString())->assertStatus(200);
    }
}
