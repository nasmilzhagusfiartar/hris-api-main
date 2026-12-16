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

class ProjectHeadOfficeScopeTest extends TestCase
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

    private function createEmployee(Store $store, string $employmentType = EmploymentType::FULL_TIME->value): EmployeeProfile
    {
        $n = $this->seq++;
        $user = User::factory()->create([
            'name' => "Proj Emp {$n}",
            'email' => "proj-ho-{$n}@example.com",
            'is_active' => true,
        ]);
        $user->syncRoles(['employee']);

        $profile = EmployeeProfile::create([
            'user_id' => $user->id,
            'code' => sprintf('EMP-PHO-%03d', $n),
            'identity_number' => sprintf('317102020290%04d', $n),
            'phone' => sprintf('08122000%04d', $n),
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
            'job_title' => $employmentType === EmploymentType::VENDOR->value ? 'Sales Counter (Vendor)' : 'Kasir',
            'years_experience' => 2,
            'status' => JobStatus::ACTIVE->value,
            'employment_type' => $employmentType,
            'work_location' => 'store',
            'start_date' => '2024-01-01',
            'monthly_salary' => $employmentType === EmploymentType::VENDOR->value ? 0 : 6000000,
            'skill_level' => 'mid',
        ]);

        return $profile;
    }

    public function test_head_office_project_accepts_members_from_all_locations_while_store_project_rejects_other_stores(): void
    {
        $headOffice = Store::where('type', Store::TYPE_HEAD_OFFICE)->first()
            ?? Store::create([
                'code' => 'HO-01',
                'type' => Store::TYPE_HEAD_OFFICE,
                'name' => 'Head Office',
                'brand' => 'PT Toys City',
                'city' => 'Bekasi',
                'is_active' => true,
            ]);

        $storeA = Store::create([
            'code' => 'TC-A',
            'type' => Store::TYPE_STORE,
            'name' => 'Toys City Alpha',
            'brand' => 'Toys City',
            'city' => 'Jakarta',
            'is_active' => true,
        ]);

        $storeB = Store::create([
            'code' => 'TC-B',
            'type' => Store::TYPE_STORE,
            'name' => 'Toys City Beta',
            'brand' => 'Toys City',
            'city' => 'Bandung',
            'is_active' => true,
        ]);

        $empHO = $this->createEmployee($headOffice);
        $empStoreA = $this->createEmployee($storeA);
        $empStoreBVendor = $this->createEmployee($storeB, EmploymentType::VENDOR->value);

        $admin = User::factory()->create(['email' => 'admin-proj-scope@example.com', 'is_active' => true]);
        $admin->syncRoles(['admin']);
        Sanctum::actingAs($admin);

        // 1. Eligible members for Head Office includes employees from all stores + vendors
        $eligibleHo = $this->getJson("/api/v1/projects/eligible-members?store_id={$headOffice->id}")
            ->assertStatus(200);
        $eligibleHoIds = collect($eligibleHo->json('data'))->pluck('id')->all();
        $this->assertContains($empHO->id, $eligibleHoIds);
        $this->assertContains($empStoreA->id, $eligibleHoIds);
        $this->assertContains($empStoreBVendor->id, $eligibleHoIds);

        // 2. Creating a Head Office project with members from Store A & Vendor Store B succeeds
        $this->postJson('/api/v1/projects', [
            'store_id' => $headOffice->id,
            'name' => 'National Year-End Campaign',
            'type' => 'event_exhibition',
            'start_date' => '2026-12-20',
            'end_date' => '2026-12-30',
            'project_leader_id' => $empStoreA->id,
            'member_ids' => [$empHO->id, $empStoreA->id, $empStoreBVendor->id],
        ])->assertStatus(201);

        // 3. Creating a Store A project with a member from Store B is rejected (422)
        $this->postJson('/api/v1/projects', [
            'store_id' => $storeA->id,
            'name' => 'Store A Promo',
            'type' => 'promo_campaign',
            'start_date' => '2026-12-20',
            'end_date' => '2026-12-25',
            'project_leader_id' => $empStoreA->id,
            'member_ids' => [$empStoreA->id, $empStoreBVendor->id],
        ])->assertStatus(422);
    }
}
