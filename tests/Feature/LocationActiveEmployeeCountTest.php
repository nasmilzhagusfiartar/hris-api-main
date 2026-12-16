<?php

namespace Tests\Feature;

use App\Enums\EmploymentType;
use App\Enums\JobStatus;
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

class LocationActiveEmployeeCountTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 1;

    protected function setUp(): void
    {
        parent::setUp();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->seed([RoleSeeder::class, PermissionSeeder::class, RolePermissionSeeder::class]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function createStaff(
        Store $store,
        string $role = 'employee',
        string $jobStatus = JobStatus::ACTIVE->value,
        string $employmentType = EmploymentType::FULL_TIME->value,
        string $jobTitle = 'Kasir',
        bool $userActive = true,
        bool $softDeleteProfile = false,
        bool $softDeleteUser = false,
    ): EmployeeProfile {
        $n = $this->seq++;
        $user = User::factory()->create([
            'name' => "Staff {$n}",
            'email' => "loc-count-{$n}@example.com",
            'is_active' => $userActive,
        ]);
        $user->syncRoles([$role]);

        $profile = EmployeeProfile::create([
            'user_id' => $user->id,
            'code' => sprintf('EMP-LC-%03d', $n),
            'identity_number' => sprintf('317101010190%04d', $n),
            'phone' => sprintf('08121000%04d', $n),
            'date_of_birth' => '1995-01-01',
            'gender' => 'male',
            'place_of_birth' => 'Jakarta',
            'address' => 'Jakarta',
            'city' => 'Jakarta',
            'postal_code' => '10110',
        ]);

        JobInformation::create([
            'employee_id' => $profile->id,
            'store_id' => $store->id,
            'job_title' => $jobTitle,
            'years_experience' => 2,
            'status' => $jobStatus,
            'employment_type' => $employmentType,
            'work_location' => 'office',
            'start_date' => '2024-01-01',
            'monthly_salary' => $employmentType === EmploymentType::VENDOR->value ? 0 : 6000000,
            'skill_level' => 'mid',
        ]);

        if ($softDeleteProfile) {
            $profile->delete();
        }
        if ($softDeleteUser) {
            $user->delete();
        }

        return $profile;
    }

    public function test_active_employee_count_is_consistent_across_list_detail_and_breakdown(): void
    {
        config(['features.teams' => false]);

        $store = Store::create([
            'code' => 'TC-CONSIST',
            'type' => Store::TYPE_STORE,
            'name' => 'Toys City Consistency Mall',
            'brand' => 'Toys City',
            'city' => 'Jakarta',
            'is_active' => true,
        ]);

        // 3 genuinely active staff (2 internal + 1 vendor)
        $this->createStaff($store, 'employee', JobStatus::ACTIVE->value, EmploymentType::FULL_TIME->value, 'Kasir');
        $this->createStaff($store, 'manager', JobStatus::ACTIVE->value, EmploymentType::FULL_TIME->value, 'Kepala Toko');
        $this->createStaff($store, 'employee', JobStatus::ACTIVE->value, EmploymentType::VENDOR->value, 'Sales Counter (Vendor)');

        // Must NOT be counted:
        $this->createStaff($store, 'employee', JobStatus::ACTIVE->value, EmploymentType::FULL_TIME->value, 'Kasir', true, true, false); // soft-deleted profile
        $this->createStaff($store, 'employee', JobStatus::ACTIVE->value, EmploymentType::FULL_TIME->value, 'Kasir', false, false, false); // inactive user
        $this->createStaff($store, 'employee', JobStatus::ACTIVE->value, EmploymentType::FULL_TIME->value, 'Kasir', true, false, true); // soft-deleted user
        $this->createStaff($store, 'employee', JobStatus::RESIGNED->value, EmploymentType::FULL_TIME->value, 'Kasir'); // resigned
        $this->createStaff($store, 'super-admin', JobStatus::ACTIVE->value, EmploymentType::FULL_TIME->value, 'System Admin'); // hidden role
        $this->createStaff($store, 'security', JobStatus::ACTIVE->value, EmploymentType::FULL_TIME->value, 'Security Analyst'); // hidden role

        $hr = User::factory()->create(['email' => 'hr-loc-count@example.com', 'is_active' => true]);
        $hr->syncRoles(['hr']);
        Sanctum::actingAs($hr);

        // 1. Detail endpoint
        $detail = $this->getJson("/api/v1/stores/{$store->id}")->assertStatus(200);
        $detail->assertJsonPath('data.active_employees_count', 3)
            ->assertJsonPath('data.internal_employees_count', 2)
            ->assertJsonPath('data.vendor_employees_count', 1);

        $breakdownSum = collect($detail->json('data.job_title_breakdown'))->sum('count');
        $this->assertSame(3, $breakdownSum);
        $this->assertArrayNotHasKey('teams', $detail->json('data'));

        // 2. Paginated list endpoint
        $paginated = $this->getJson('/api/v1/stores/all/paginated?row_per_page=10&search=Consistency')
            ->assertStatus(200);
        $paginated->assertJsonPath('data.data.0.active_employees_count', 3);

        // 3. Index list endpoint
        $index = $this->getJson('/api/v1/stores?search=Consistency')
            ->assertStatus(200);
        $index->assertJsonPath('data.0.active_employees_count', 3);
    }

    public function test_create_and_update_store_without_brand_defaults_and_preserves_existing_brand(): void
    {
        $admin = User::factory()->create(['email' => 'admin-brand-test@example.com', 'is_active' => true]);
        $admin->syncRoles(['admin']);
        Sanctum::actingAs($admin);

        // 1. Create store without brand -> defaults to "Toys City"
        $storeRes = $this->postJson('/api/v1/stores', [
            'type' => Store::TYPE_STORE,
            'name' => 'Toys City Senayan City',
            'city' => 'Jakarta',
            'is_active' => true,
        ])->assertStatus(201);
        $storeRes->assertJsonPath('data.brand', 'Toys City');

        // 2. Create head_office without brand -> defaults to "PT Toys City"
        Store::where('type', Store::TYPE_HEAD_OFFICE)->delete();
        $hoRes = $this->postJson('/api/v1/stores', [
            'type' => Store::TYPE_HEAD_OFFICE,
            'name' => 'Head Office',
            'city' => 'Bekasi',
            'is_active' => true,
        ])->assertStatus(201);
        $hoRes->assertJsonPath('data.brand', 'PT Toys City');

        // 3. Update existing store without sending brand -> preserves existing brand
        $hoId = $hoRes->json('data.id');
        Store::where('id', $hoId)->update(['brand' => 'PT Hero Intiputra']);

        $updateRes = $this->putJson("/api/v1/stores/{$hoId}", [
            'name' => 'Head Office Updated',
            'city' => 'Bekasi',
        ])->assertStatus(200);
        $updateRes->assertJsonPath('data.brand', 'PT Hero Intiputra');

        // 4. Legacy "Intex Indonesia" brand is rejected on new store creation
        $this->postJson('/api/v1/stores', [
            'type' => Store::TYPE_STORE,
            'name' => 'Invalid Brand Store',
            'brand' => 'Intex Indonesia',
            'city' => 'Jakarta',
        ])->assertStatus(422)->assertJsonValidationErrors(['brand']);
    }
}
