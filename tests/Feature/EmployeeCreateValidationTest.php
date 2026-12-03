<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Store;
use App\Models\User;
use Database\Seeders\DepartmentSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class EmployeeCreateValidationTest extends TestCase
{
    use RefreshDatabase;

    private User $hr;

    private Store $store;

    private Department $department;

    protected function setUp(): void
    {
        parent::setUp();

        config(['mfa.enabled' => false]);

        $this->seed(RoleSeeder::class);
        $this->seed(PermissionSeeder::class);
        $this->seed(RolePermissionSeeder::class);
        $this->seed(DepartmentSeeder::class);

        $this->hr = User::factory()->create();
        $this->hr->assignRole('hr');

        $this->store = Store::create([
            'name' => 'Head Office Jakarta',
            'code' => 'HO-JKT',
            'brand' => 'HIP',
            'city' => 'Jakarta',
            'is_active' => true,
        ]);

        $this->department = Department::first();
    }

    private function validPayload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Budi Santoso',
            'email' => 'budi.santoso@example.com',
            'password' => 'SecretPass123!',
            'roles' => ['employee'],
            'identity_number' => '3201012345678901',
            'npwp' => '12.345.678.9-012.345',
            'bpjs_health_number' => '0001234567890',
            'bpjs_employment_number' => '12345678901',
            'phone' => '081234567890',
            'date_of_birth' => '1994-06-15',
            'gender' => 'male',
            'marital_status' => 'married',
            'number_of_dependents' => 2,
            'hobby' => '',
            'place_of_birth' => 'Jakarta',
            'address' => 'Jl. Sudirman No. 10',
            'domicile_address' => 'Jl. Sudirman No. 10',
            'city' => 'Jakarta',
            'postal_code' => '10220',
            'nationality' => 'Indonesia',
            'religion' => 'Islam',
            'blood_type' => 'O',
            'job_title' => 'Kasir',
            'department_id' => $this->department->id,
            'store_id' => $this->store->id,
            'years_experience' => '',
            'status' => 'active',
            'employment_type' => 'full_time',
            'work_location' => 'office',
            'start_date' => '2026-01-10',
            'monthly_salary' => '6500000',
            'skill_level' => '',
            'bank_name' => 'bca',
            'account_number' => '8881112223',
            'account_holder_name' => 'Budi Santoso',
            'bank_branch' => '',
            'educations' => [
                [
                    'level' => 's1',
                    'institution' => 'Universitas Indonesia',
                    'major' => 'Management',
                    'start_year' => 2012,
                    'end_year' => 2016,
                    'gpa' => 3.65,
                    'is_highest' => true,
                ],
            ],
            'work_experiences' => [
                [
                    'company_name' => 'PT Retail Maju',
                    'position' => 'Senior Cashier',
                    'start_month_year' => '2020-01',
                    'end_month_year' => '',
                    'job_description' => 'Handling POS',
                    'reason_for_leaving' => '',
                ],
            ],
            'family_members' => [
                [
                    'name' => 'Siti Aminah',
                    'relationship' => 'spouse',
                    'date_of_birth' => '1995-03-10',
                    'occupation' => 'Teacher',
                    'is_dependent' => true,
                ],
            ],
            'certifications' => [
                [
                    'name' => 'Retail Management',
                    'issuer' => 'BNSP',
                    'issued_date' => '2023-05-01',
                    'expiry_date' => '2028-05-01',
                    'certificate_number' => 'CERT-001',
                ],
            ],
            'emergency_contacts' => [
                [
                    'full_name' => 'Siti Aminah',
                    'relationship' => 'Spouse',
                    'phone' => '081299997777',
                    'email' => 'siti@example.com',
                ],
            ],
            'preferred_language' => '',
            'additional_notes' => '',
        ], $overrides);
    }

    public function test_create_employee_with_complete_payload_returns_201(): void
    {
        Sanctum::actingAs($this->hr);

        $response = $this->postJson('/api/v1/employees', $this->validPayload());

        $response->assertStatus(201);
        $this->assertDatabaseHas('users', ['email' => 'budi.santoso@example.com']);
        $this->assertDatabaseHas('employee_profiles', [
            'identity_number' => '3201012345678901',
            'npwp' => '123456789012345',
        ]);
        $this->assertDatabaseHas('bank_information', [
            'account_number' => '8881112223',
        ]);
    }

    public function test_create_employee_with_npwp_equal_to_16_digit_nik_returns_201(): void
    {
        Sanctum::actingAs($this->hr);

        $nik = '3201098765432109';
        $response = $this->postJson('/api/v1/employees', $this->validPayload([
            'email' => 'nik.npwp@example.com',
            'identity_number' => $nik,
            'npwp' => $nik,
            'account_number' => '8881112224',
        ]));

        $response->assertStatus(201);
        $this->assertDatabaseHas('employee_profiles', [
            'identity_number' => $nik,
            'npwp' => $nik,
        ]);
    }

    public function test_create_vendor_employee_with_zero_salary_and_duplicate_account_validation(): void
    {
        Sanctum::actingAs($this->hr);

        $vendorPayload = $this->validPayload([
            'email' => 'vendor.sales@example.com',
            'identity_number' => '3201098765432199',
            'npwp' => '3201098765432199',
            'employment_type' => 'vendor',
            'vendor_name' => 'Hasbro Indonesia',
            'monthly_salary' => 0,
            'account_number' => '8881112225',
        ]);

        $created = $this->postJson('/api/v1/employees', $vendorPayload);
        $created->assertStatus(201);

        // Duplicate account number must return 422 (not 500)
        $dup = $this->postJson('/api/v1/employees', $this->validPayload([
            'email' => 'another.emp@example.com',
            'identity_number' => '3201098765432188',
            'account_number' => '8881112225',
        ]));
        $dup->assertStatus(422)->assertJsonValidationErrors(['account_number']);

        // Updating the same employee keeping their own account number returns 200
        $employeeId = $created->json('data.id');
        $updatePayload = $vendorPayload;
        unset($updatePayload['password']);
        $updatePayload['name'] = 'Vendor Sales Updated';
        $updatePayload['account_holder_name'] = 'Vendor Sales Updated';
        $this->putJson("/api/v1/employees/{$employeeId}", $updatePayload)->assertStatus(200);
    }
}
