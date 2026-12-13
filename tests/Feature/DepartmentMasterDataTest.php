<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\EmployeeProfile;
use App\Models\JobInformation;
use App\Models\Store;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class DepartmentMasterDataTest extends TestCase
{
    use RefreshDatabase;

    private User $hr;

    private User $employee;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();
        config(['features.departments_crud' => true]);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->seed([RoleSeeder::class, PermissionSeeder::class, RolePermissionSeeder::class]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->hr = User::factory()->create(['email' => 'dept-hr@example.com', 'is_active' => true]);
        $this->hr->syncRoles(['hr']);

        $this->employee = User::factory()->create(['email' => 'dept-emp@example.com', 'is_active' => true]);
        $this->employee->syncRoles(['employee']);

        $this->store = Store::create([
            'code' => 'DEPT-S1',
            'type' => Store::TYPE_STORE,
            'name' => 'Dept Store',
            'brand' => 'Toys City',
            'city' => 'Jakarta',
            'is_active' => true,
        ]);
    }

    public function test_default_departments_seeded_and_crud_permissions_enforced(): void
    {
        // 11 default departments seeded by migration
        $this->assertGreaterThanOrEqual(11, Department::count());
        $this->assertDatabaseHas('departments', ['code' => 'MANAGEMENT', 'name' => 'Management']);
        $this->assertDatabaseHas('departments', ['code' => 'ECOMMERCE', 'name' => 'E-Commerce']);

        // Employee gets 403 on CRUD endpoints
        Sanctum::actingAs($this->employee);
        $this->getJson('/api/v1/departments')->assertStatus(403);
        $this->postJson('/api/v1/departments', ['code' => 'LEGAL', 'name' => 'Legal'])->assertStatus(403);

        // HR can create, list, update, toggle-active, and delete unused department
        Sanctum::actingAs($this->hr);
        $createRes = $this->postJson('/api/v1/departments', [
            'code' => 'legal',
            'name' => 'Legal & Compliance',
            'description' => 'Corporate legal affairs',
            'sort_order' => 12,
        ])->assertStatus(201);

        $deptId = $createRes->json('data.id');
        $this->assertEquals('LEGAL', $createRes->json('data.code'));

        // Case-insensitive duplicate code & name rejected with 422
        $this->postJson('/api/v1/departments', [
            'code' => 'legal',
            'name' => 'legal & compliance',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['code', 'name']);

        // Code with spaces rejected with 422
        $this->postJson('/api/v1/departments', [
            'code' => 'BAD CODE',
            'name' => 'Bad Code Dept',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['code']);

        // Update
        $this->putJson("/api/v1/departments/{$deptId}", [
            'name' => 'Legal Affairs',
            'sort_order' => 15,
        ])->assertStatus(200)
            ->assertJsonPath('data.name', 'Legal Affairs');

        // Delete unused department succeeds
        $this->deleteJson("/api/v1/departments/{$deptId}")->assertStatus(200);
    }

    public function test_cannot_delete_department_in_use_deactivated_excluded_from_options_and_filter_by_department_id(): void
    {
        Sanctum::actingAs($this->hr);

        $salesDept = Department::where('code', 'SALES')->firstOrFail();
        $itDept = Department::where('code', 'IT')->firstOrFail();

        $profile = EmployeeProfile::create([
            'user_id' => $this->employee->id,
            'code' => 'EMP2026440001',
            'identity_number' => '3171440000000001',
            'phone' => '081244000001',
            'date_of_birth' => '1995-01-01',
            'gender' => 'male',
            'place_of_birth' => 'Jakarta',
            'address' => 'Jl. Test',
            'city' => 'Jakarta',
            'postal_code' => '10110',
        ]);

        JobInformation::create([
            'employee_id' => $profile->id,
            'job_title' => 'Sales Rep',
            'store_id' => $this->store->id,
            'department_id' => $salesDept->id,
            'department' => 'sales',
            'years_experience' => 1,
            'status' => 'active',
            'employment_type' => 'full_time',
            'work_location' => 'store',
            'start_date' => now()->subMonth()->toDateString(),
            'monthly_salary' => 5000000,
            'skill_level' => 'intermediate',
        ]);

        // Cannot delete department with active employee -> 422
        $this->deleteJson("/api/v1/departments/{$salesDept->id}")
            ->assertStatus(422);

        // Can deactivate it instead -> excluded from GET /api/v1/options/departments
        $this->patchJson("/api/v1/departments/{$salesDept->id}/toggle-active")
            ->assertStatus(200)
            ->assertJsonPath('data.is_active', false);

        $optIds = collect($this->getJson('/api/v1/options/departments')->assertStatus(200)->json('data'))
            ->pluck('id')
            ->all();
        $this->assertNotContains($salesDept->id, $optIds);
        // Department without active employees is also excluded from combobox options
        $this->assertNotContains($itDept->id, $optIds);

        // Existing employee detail still displays department name & filter by department_id works
        $empList = $this->getJson("/api/v1/employees/all/paginated?row_per_page=10&department_id={$salesDept->id}")
            ->assertStatus(200);
        $this->assertCount(1, $empList->json('data.data'));
        $this->assertEquals('Sales', $empList->json('data.data.0.job_information.department_name'));

        $empListIt = $this->getJson("/api/v1/employees/all/paginated?row_per_page=10&department_id={$itDept->id}")
            ->assertStatus(200);
        $this->assertCount(0, $empListIt->json('data.data'));
    }
}
