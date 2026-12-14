<?php

namespace Tests\Feature;

use App\Models\Store;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DepartmentComboboxTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $this->seed(RolePermissionSeeder::class);
    }

    public function test_departments_crud_and_options_endpoints_return_404(): void
    {
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole('admin');
        Sanctum::actingAs($admin);

        $this->getJson('/api/v1/options/departments')->assertStatus(404);
        $this->getJson('/api/v1/departments')->assertStatus(404);
        $this->postJson('/api/v1/departments', ['name' => 'IT'])->assertStatus(404);
    }

    public function test_department_fields_are_ignored_on_employee_create(): void
    {
        $hr = User::factory()->create(['is_active' => true]);
        $hr->assignRole('hr');
        Sanctum::actingAs($hr);

        $store = Store::create([
            'name' => 'Head Office',
            'code' => 'HO-DEPT-TEST',
            'brand' => 'Toys City',
            'city' => 'Bekasi',
            'type' => 'head_office',
            'is_active' => true,
        ]);

        $res = $this->postJson('/api/v1/employees', [
            'name' => 'Budi Santoso',
            'email' => 'budi.nodept@example.com',
            'password' => 'Secret123!',
            'password_confirmation' => 'Secret123!',
            'roles' => ['employee'],
            'identity_number' => '3174000011112222',
            'phone' => '081234567891',
            'date_of_birth' => '1995-05-05',
            'gender' => 'male',
            'hobby' => 'Reading',
            'place_of_birth' => 'Jakarta',
            'address' => 'Jl. Mawar 1',
            'city' => 'Jakarta',
            'postal_code' => '12345',
            'educations' => [
                [
                    'level' => 's1',
                    'institution' => 'Universitas Indonesia',
                    'major' => 'Informatika',
                    'start_year' => 2014,
                    'graduation_year' => 2018,
                    'is_highest' => true,
                ],
            ],
            'emergency_contacts' => [
                [
                    'full_name' => 'Siti Santoso',
                    'relationship' => 'Spouse',
                    'phone' => '081234567899',
                ],
            ],
            'job_title' => 'Staff',
            'store_id' => $store->id,
            'department_id' => 999999,
            'department_name' => 'Nonexistent Dept',
            'years_experience' => 2,
            'status' => 'active',
            'employment_type' => 'full_time',
            'work_location' => 'office',
            'start_date' => '2025-01-01',
            'monthly_salary' => 5000000,
            'skill_level' => 'intermediate',
            'bank_name' => 'bca',
            'account_number' => '987654321001',
            'account_holder_name' => 'Budi Santoso',
            'account_type' => 'savings',
        ]);

        $res->assertStatus(201);
        $this->assertDatabaseHas('job_information', [
            'job_title' => 'Staff',
            'department_id' => null,
        ]);
        $this->assertDatabaseMissing('departments', [
            'name' => 'Nonexistent Dept',
        ]);
    }
}
