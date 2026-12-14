<?php

namespace Tests\Feature;

use App\Models\EmployeeProfile;
use App\Models\JobInformation;
use App\Models\Store;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AuthUserPositionLabelTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $this->seed(RolePermissionSeeder::class);
    }

    public function test_me_returns_vendor_name_for_vendor_and_job_title_for_regular_employee(): void
    {
        $store = Store::create([
            'name' => 'Toys City PIM',
            'code' => 'POS-01',
            'brand' => 'Toys City',
            'city' => 'Jakarta',
            'type' => Store::TYPE_STORE,
            'is_active' => true,
        ]);

        // Vendor employee
        $vendorUser = User::factory()->create(['is_active' => true]);
        $vendorUser->assignRole('employee');
        $vendorProfile = EmployeeProfile::create([
            'user_id' => $vendorUser->id,
            'code' => 'VND-01',
            'identity_number' => '3174777700000001',
            'phone' => '081277770001',
            'date_of_birth' => '1995-01-01',
            'gender' => 'female',
            'hobby' => 'Reading',
            'place_of_birth' => 'Jakarta',
            'address' => 'Jl. Test',
            'city' => 'Jakarta',
            'postal_code' => '12345',
        ]);
        JobInformation::create([
            'employee_id' => $vendorProfile->id,
            'store_id' => $store->id,
            'job_title' => 'Sales Counter (Vendor)',
            'years_experience' => 1,
            'employment_type' => 'vendor',
            'vendor_name' => 'MAP',
            'work_location' => 'store',
            'start_date' => '2025-01-01',
            'monthly_salary' => 0,
            'status' => 'active',
            'skill_level' => 'junior',
        ]);

        Sanctum::actingAs($vendorUser);
        $this->getJson('/api/v1/me')
            ->assertOk()
            ->assertJsonPath('data.is_vendor', true)
            ->assertJsonPath('data.employment_type', 'vendor')
            ->assertJsonPath('data.vendor_name', 'MAP')
            ->assertJsonPath('data.job_title', 'Sales Counter (Vendor)');

        // Regular employee
        $staffUser = User::factory()->create(['is_active' => true]);
        $staffUser->assignRole('manager');
        $staffProfile = EmployeeProfile::create([
            'user_id' => $staffUser->id,
            'code' => 'SUP-01',
            'identity_number' => '3174777700000002',
            'phone' => '081277770002',
            'date_of_birth' => '1992-01-01',
            'gender' => 'male',
            'hobby' => 'Reading',
            'place_of_birth' => 'Jakarta',
            'address' => 'Jl. Test',
            'city' => 'Jakarta',
            'postal_code' => '12345',
        ]);
        JobInformation::create([
            'employee_id' => $staffProfile->id,
            'store_id' => $store->id,
            'job_title' => 'Supervisor',
            'years_experience' => 3,
            'employment_type' => 'full_time',
            'work_location' => 'store',
            'start_date' => '2024-01-01',
            'monthly_salary' => 6500000,
            'status' => 'active',
            'skill_level' => 'intermediate',
        ]);

        Sanctum::actingAs($staffUser);
        $this->getJson('/api/v1/me')
            ->assertOk()
            ->assertJsonPath('data.is_vendor', false)
            ->assertJsonPath('data.employment_type', 'full_time')
            ->assertJsonPath('data.job_title', 'Supervisor')
            ->assertJsonPath('data.vendor_name', null);
    }
}
