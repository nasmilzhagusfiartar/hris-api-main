<?php

namespace Tests\Feature;

use App\Models\BankInformation;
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

class UserLocationConsistencyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        $this->seed(PermissionSeeder::class);
        $this->seed(RolePermissionSeeder::class);
    }

    private function createUserAtStore(string $name, string $role, Store $store, string $workLocation = 'office'): array
    {
        $seq = random_int(100000, 999999);
        $user = User::factory()->create([
            'name' => $name,
            'email' => strtolower(str_replace(' ', '.', $name)).".{$seq}@test.local",
            'is_active' => true,
        ]);
        $user->assignRole($role);

        $emp = EmployeeProfile::create([
            'user_id' => $user->id,
            'code' => "EMP-LOC-{$seq}",
            'identity_number' => '3171000000'.$seq,
            'phone' => '081234'.$seq,
            'date_of_birth' => '1993-04-12',
            'gender' => 'female',
            'place_of_birth' => 'Jakarta',
            'address' => 'Jl. Lokasi',
            'city' => 'Jakarta',
            'postal_code' => '10110',
            'nationality' => 'Indonesia',
        ]);

        JobInformation::create([
            'employee_id' => $emp->id,
            'job_title' => ucfirst($role),
            'store_id' => $store->id,
            'years_experience' => 2,
            'status' => 'active',
            'employment_type' => 'full_time',
            'work_location' => $workLocation,
            'start_date' => '2024-01-01',
            'monthly_salary' => 6000000,
            'skill_level' => 'intermediate',
        ]);

        BankInformation::create([
            'employee_id' => $emp->id,
            'bank_name' => 'bca',
            'account_number' => '9999'.$seq,
            'account_holder_name' => $name,
        ]);

        return [$user->fresh(), $emp];
    }

    public function test_my_profile_and_auth_me_return_real_location_name_for_store_and_head_office_roles(): void
    {
        $headOffice = Store::firstOrCreate(
            ['code' => 'HO-01'],
            [
                'name' => 'Head Office',
                'brand' => 'HIP',
                'city' => 'Jakarta',
                'type' => Store::TYPE_HEAD_OFFICE,
                'is_active' => true,
            ]
        );

        $pimStore = Store::create([
            'code' => 'STR-PIM',
            'name' => 'Toys City Pondok Indah Mall',
            'brand' => 'Toys City',
            'city' => 'Jakarta Selatan',
            'type' => Store::TYPE_STORE,
            'is_active' => true,
        ]);

        [$managerUser, $managerEmp] = $this->createUserAtStore('Manager PIM', 'manager', $pimStore, 'office');
        [$employeeUser] = $this->createUserAtStore('Staff PIM', 'employee', $pimStore, 'store');
        [$hrUser] = $this->createUserAtStore('HR HO', 'hr', $headOffice, 'office');
        [$financeUser] = $this->createUserAtStore('Finance HO', 'finance', $headOffice, 'office');
        [$securityUser] = $this->createUserAtStore('Security HO', 'security', $headOffice, 'office');
        [$adminUser] = $this->createUserAtStore('Admin HO', 'admin', $headOffice, 'office');

        // Store users (manager & employee) must see exact store name on BOTH /me and /my-profile
        foreach ([$managerUser, $employeeUser] as $storeUser) {
            Sanctum::actingAs($storeUser);

            $this->getJson('/api/v1/me')
                ->assertStatus(200)
                ->assertJsonPath('data.store_name', 'Toys City Pondok Indah Mall')
                ->assertJsonPath('data.employee_profile.job_information.store.id', $pimStore->id)
                ->assertJsonPath('data.employee_profile.job_information.store.name', 'Toys City Pondok Indah Mall')
                ->assertJsonPath('data.employee_profile.job_information.store.type', 'store');

            $this->getJson('/api/v1/my-profile')
                ->assertStatus(200)
                ->assertJsonPath('data.job_information.store.id', $pimStore->id)
                ->assertJsonPath('data.job_information.store.name', 'Toys City Pondok Indah Mall')
                ->assertJsonPath('data.job_information.store.type', 'store');
        }

        // Head Office users (hr, finance, security, admin) must see "Head Office" on BOTH /me and /my-profile
        foreach ([$hrUser, $financeUser, $securityUser, $adminUser] as $hoUser) {
            Sanctum::actingAs($hoUser);

            $this->getJson('/api/v1/me')
                ->assertStatus(200)
                ->assertJsonPath('data.store_name', 'Head Office')
                ->assertJsonPath('data.employee_profile.job_information.store.id', $headOffice->id)
                ->assertJsonPath('data.employee_profile.job_information.store.name', 'Head Office')
                ->assertJsonPath('data.employee_profile.job_information.store.type', 'head_office');

            $this->getJson('/api/v1/my-profile')
                ->assertStatus(200)
                ->assertJsonPath('data.job_information.store.id', $headOffice->id)
                ->assertJsonPath('data.job_information.store.name', 'Head Office')
                ->assertJsonPath('data.job_information.store.type', 'head_office');
        }

        // Admin viewing employee detail also receives real job_information.store
        Sanctum::actingAs($adminUser);
        $this->getJson("/api/v1/employees/{$managerEmp->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.job_information.store.name', 'Toys City Pondok Indah Mall')
            ->assertJsonPath('data.job_information.store.type', 'store');
    }
}
