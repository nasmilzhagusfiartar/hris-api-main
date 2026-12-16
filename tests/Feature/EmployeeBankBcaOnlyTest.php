<?php

namespace Tests\Feature;

use App\Enums\BankName;
use App\Enums\EmploymentType;
use App\Enums\JobStatus;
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
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class EmployeeBankBcaOnlyTest extends TestCase
{
    use RefreshDatabase;

    private User $hr;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->seed([RoleSeeder::class, PermissionSeeder::class, RolePermissionSeeder::class]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->hr = User::factory()->create(['email' => 'hr-bca@example.com', 'is_active' => true]);
        $this->hr->syncRoles(['hr']);

        $this->store = Store::create([
            'code' => 'TC-BCA',
            'type' => Store::TYPE_STORE,
            'name' => 'Toys City BCA Test',
            'brand' => 'Toys City',
            'city' => 'Jakarta',
            'is_active' => true,
        ]);
    }

    private function baseCreatePayload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Budi Santoso',
            'email' => 'budi.bca@example.com',
            'password' => 'Password123!',
            'roles' => ['employee'],
            'identity_number' => '3171010101901111',
            'phone' => '081234567890',
            'date_of_birth' => '1995-05-10',
            'gender' => 'male',
            'place_of_birth' => 'Jakarta',
            'address' => 'Jl. Sudirman No 1',
            'city' => 'Jakarta',
            'postal_code' => '10110',
            'job_title' => 'Kasir',
            'store_id' => $this->store->id,
            'years_experience' => 1,
            'status' => JobStatus::ACTIVE->value,
            'employment_type' => EmploymentType::FULL_TIME->value,
            'work_location' => 'store',
            'start_date' => '2025-01-01',
            'monthly_salary' => 5500000,
            'account_number' => '1234567890',
            'account_holder_name' => 'Budi Santoso',
            'educations' => [[
                'level' => 's1',
                'institution' => 'Universitas Indonesia',
                'major' => 'Management',
                'start_year' => 2015,
                'end_year' => 2019,
                'is_highest' => true,
            ]],
            'emergency_contacts' => [[
                'full_name' => 'Siti Santoso',
                'relationship' => 'Mother',
                'phone' => '081234567891',
            ]],
        ], $overrides);
    }

    public function test_create_defaults_bank_to_bca_and_rejects_non_bca_or_non_10_digit_account(): void
    {
        Sanctum::actingAs($this->hr);

        // 1. Create without bank_name -> defaults to BCA
        $res = $this->postJson('/api/v1/employees', $this->baseCreatePayload())
            ->assertStatus(201);
        $empId = $res->json('data.id');
        $this->assertDatabaseHas('bank_information', [
            'employee_id' => $empId,
            'bank_name' => BankName::BCA->value,
            'account_number' => '1234567890',
        ]);

        // 2. Non-BCA bank rejected (422)
        $this->postJson('/api/v1/employees', $this->baseCreatePayload([
            'email' => 'nonbca@example.com',
            'identity_number' => '3171010101902222',
            'bank_name' => 'mandiri',
            'account_number' => '2234567890',
        ]))->assertStatus(422)->assertJsonValidationErrors(['bank_name']);

        // 3. Non-10-digit account rejected (422)
        $this->postJson('/api/v1/employees', $this->baseCreatePayload([
            'email' => 'shortacc@example.com',
            'identity_number' => '3171010101903333',
            'bank_name' => 'BCA',
            'account_number' => '12345678',
        ]))->assertStatus(422)->assertJsonValidationErrors(['account_number']);
    }

    public function test_updating_non_bank_fields_on_legacy_non_bca_employee_succeeds(): void
    {
        $user = User::factory()->create(['name' => 'Legacy Staff', 'email' => 'legacy.bank@example.com', 'is_active' => true]);
        $user->syncRoles(['employee']);
        $profile = EmployeeProfile::create([
            'user_id' => $user->id,
            'code' => 'EMP-LEG-001',
            'identity_number' => '3171010101904444',
            'phone' => '081234567892',
            'date_of_birth' => '1994-03-01',
            'gender' => 'female',
            'place_of_birth' => 'Bandung',
            'address' => 'Jl. Asia Afrika No 1',
            'city' => 'Bandung',
            'postal_code' => '40111',
        ]);
        JobInformation::create([
            'employee_id' => $profile->id,
            'store_id' => $this->store->id,
            'job_title' => 'Kasir',
            'years_experience' => 3,
            'status' => JobStatus::ACTIVE->value,
            'employment_type' => EmploymentType::FULL_TIME->value,
            'work_location' => 'store',
            'start_date' => '2023-01-01',
            'monthly_salary' => 5500000,
        ]);
        BankInformation::create([
            'employee_id' => $profile->id,
            'bank_name' => 'mandiri',
            'account_number' => '1300012345678',
            'account_holder_name' => 'Legacy Staff',
        ]);

        Sanctum::actingAs($this->hr);

        // Updating address/job_title without changing bank succeeds (200)
        $this->putJson("/api/v1/employees/{$profile->id}", [
            'address' => 'Jl. Braga No 99',
            'job_title' => 'Kepala Kasir',
        ])->assertStatus(200);

        $this->assertDatabaseHas('employee_profiles', [
            'id' => $profile->id,
            'address' => 'Jl. Braga No 99',
        ]);
        $this->assertDatabaseHas('bank_information', [
            'employee_id' => $profile->id,
            'bank_name' => 'mandiri',
            'account_number' => '1300012345678',
        ]);

        // Changing bank to another non-BCA (e.g. bni) is rejected (422)
        $this->putJson("/api/v1/employees/{$profile->id}", [
            'bank_name' => 'bni',
        ])->assertStatus(422)->assertJsonValidationErrors(['bank_name']);
    }
}
