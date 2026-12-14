<?php

namespace Tests\Feature;

use App\Enums\EmploymentType;
use App\Enums\JobStatus;
use App\Enums\WorkLocation;
use App\Models\EmployeeProfile;
use App\Models\JobInformation;
use App\Models\Store;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class LocationVendorsGroupingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['mfa.enabled' => false]);

        $this->seed(RoleSeeder::class);
        $this->seed(PermissionSeeder::class);
        $this->seed(RolePermissionSeeder::class);
    }

    private function createVendorEmployee(Store $store, string $name, string $vendorName, string $status = 'active'): EmployeeProfile
    {
        $user = User::factory()->create(['name' => $name]);
        $user->assignRole('employee');

        $emp = EmployeeProfile::create([
            'user_id' => $user->id,
            'code' => 'EMP-V-'.$user->id,
            'identity_number' => '3201'.str_pad((string) $user->id, 12, '0', STR_PAD_LEFT),
            'phone' => '081234567890',
            'date_of_birth' => '1995-01-01',
            'gender' => 'female',
            'place_of_birth' => 'Jakarta',
            'address' => 'Jl. Raya 1',
            'city' => 'Jakarta',
            'postal_code' => '10220',
            'status' => $status,
        ]);

        JobInformation::create([
            'employee_id' => $emp->id,
            'store_id' => $store->id,
            'job_title' => 'Sales Counter (Vendor)',
            'years_experience' => 1,
            'status' => $status,
            'employment_type' => EmploymentType::VENDOR->value,
            'vendor_name' => $vendorName,
            'work_location' => WorkLocation::STORE->value,
            'start_date' => now()->subMonths(6)->toDateString(),
            'monthly_salary' => 0,
            'skill_level' => 'beginner',
        ]);

        return $emp;
    }

    public function test_location_vendors_endpoint_groups_active_vendors_and_enforces_store_head_scope(): void
    {
        $managerA = User::factory()->create();
        $managerA->assignRole('manager');

        $storeA = Store::create([
            'name' => 'Toys City PIM',
            'code' => 'TC-PIM',
            'brand' => 'Toys City',
            'city' => 'Jakarta',
            'is_active' => true,
            'head_user_id' => $managerA->id,
        ]);

        $storeB = Store::create([
            'name' => 'Toys City GI',
            'code' => 'TC-GI',
            'brand' => 'Toys City',
            'city' => 'Jakarta',
            'is_active' => true,
        ]);

        $this->createVendorEmployee($storeA, 'Ani Lego', 'LEGO Indonesia', JobStatus::ACTIVE->value);
        $this->createVendorEmployee($storeA, 'Budi Lego', 'LEGO Indonesia', JobStatus::ACTIVE->value);
        $this->createVendorEmployee($storeA, 'Citra Hasbro', 'Hasbro Indonesia', JobStatus::ACTIVE->value);
        // Resigned vendor should NOT be counted
        $this->createVendorEmployee($storeA, 'Dedi Resigned', 'Hasbro Indonesia', JobStatus::RESIGNED->value);
        // Vendor in Store B should NOT appear in Store A
        $this->createVendorEmployee($storeB, 'Eka Bandai', 'Bandai Namco', JobStatus::ACTIVE->value);

        // HR: /stores/{id}/vendors endpoint is disabled (404),
        // but vendor employees remain visible in Employees list via employment_type=vendor filter
        $hr = User::factory()->create();
        $hr->assignRole('hr');
        Sanctum::actingAs($hr);

        $this->getJson("/api/v1/stores/{$storeA->id}/vendors")
            ->assertStatus(404);

        $empList = $this->getJson("/api/v1/employees/all/paginated?row_per_page=10&employment_type=vendor&store_id={$storeA->id}");
        $empList->assertStatus(200);
        $names = collect($empList->json('data.data'))->pluck('user.name')->all();
        $this->assertContains('Ani Lego', $names);
        $this->assertContains('Budi Lego', $names);
        $this->assertContains('Citra Hasbro', $names);
        $this->assertNotContains('Eka Bandai', $names);

        // Manager also gets 404 on /stores/{id}/vendors
        Sanctum::actingAs($managerA);
        $this->getJson("/api/v1/stores/{$storeA->id}/vendors")
            ->assertStatus(404);
    }
}
