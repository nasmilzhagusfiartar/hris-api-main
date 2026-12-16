<?php

namespace Tests\Feature;

use App\Models\EmployeeProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class EmployeeBiodataSecurityTest extends TestCase
{
    use RefreshDatabase;

    private Role $superAdminRole;

    private Role $hrRole;

    private Role $managerRole;

    private Role $employeeRole;

    protected function setUp(): void
    {
        parent::setUp();

        $this->superAdminRole = Role::firstOrCreate(['name' => 'super-admin', 'guard_name' => 'sanctum']);
        $this->hrRole = Role::firstOrCreate(['name' => 'hr', 'guard_name' => 'sanctum']);
        $this->managerRole = Role::firstOrCreate(['name' => 'manager', 'guard_name' => 'sanctum']);
        $this->employeeRole = Role::firstOrCreate(['name' => 'employee', 'guard_name' => 'sanctum']);

        foreach (['employee-list', 'employee-create', 'employee-edit', 'profile-view'] as $perm) {
            $p = Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'sanctum']);
            $this->superAdminRole->givePermissionTo($p);
            $this->hrRole->givePermissionTo($p);
            $this->managerRole->givePermissionTo($p);
        }
        $sensPerm = Permission::firstOrCreate(['name' => 'employee-sensitive-view', 'guard_name' => 'sanctum']);
        $this->superAdminRole->givePermissionTo($sensPerm);
        $this->hrRole->givePermissionTo($sensPerm);
        $this->employeeRole->givePermissionTo(Permission::where('name', 'profile-view')->first());
    }

    private function basePayload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Dewi Lestari',
            'email' => 'dewi.'.uniqid().'@example.com',
            'password' => 'password123',
            'roles' => ['employee'],
            'identity_number' => '317401'.random_int(1000000000, 9999999999),
            'npwp' => '12.345.678.9-012.345',
            'bpjs_health_number' => '0001234567890',
            'bpjs_employment_number' => '19001234567',
            'phone' => '081234567890',
            'date_of_birth' => '1994-03-10',
            'gender' => 'female',
            'marital_status' => 'married',
            'number_of_dependents' => 2,
            'hobby' => 'Cooking',
            'place_of_birth' => 'Surabaya',
            'address' => 'Jl. Pemuda No. 1',
            'domicile_address' => 'Jl. Darmo No. 20',
            'city' => 'Surabaya',
            'postal_code' => '60271',
            'nationality' => 'Indonesia',
            'religion' => 'Islam',
            'blood_type' => 'O',
            'job_title' => 'Store Coordinator',
            'status' => 'active',
            'employment_type' => 'full_time',
            'work_location' => 'store',
            'start_date' => '2024-01-01',
            'monthly_salary' => 6500000,
            'bank_name' => 'bca',
            'account_number' => '1234567890',
            'account_holder_name' => 'Dewi Lestari',
            'educations' => [
                [
                    'level' => 's1',
                    'institution' => 'UNAIR',
                    'start_year' => 2012,
                    'end_year' => 2016,
                    'is_highest' => true,
                ],
            ],
            'emergency_contacts' => [
                [
                    'full_name' => 'Rudi Hartono',
                    'relationship' => 'Spouse',
                    'phone' => '081299881122',
                ],
            ],
            'family_members' => [
                [
                    'name' => 'Rudi Hartono',
                    'relationship' => 'spouse',
                    'date_of_birth' => '1992-07-01',
                    'occupation' => 'Engineer',
                    'is_dependent' => true,
                ],
            ],
            'certifications' => [
                [
                    'name' => 'Retail Safety Cert',
                    'issuer' => 'BNSP',
                    'issued_date' => now()->subYear()->format('Y-m-d'),
                    'expiry_date' => now()->addDays(15)->format('Y-m-d'),
                    'certificate_number' => 'CERT-001',
                ],
            ],
        ], $overrides);
    }

    public function test_npwp_validation_and_automatic_ptkp_calculation(): void
    {
        $this->assertSame('TK/0', EmployeeProfile::computeTaxStatus('single', 0));
        $this->assertSame('K/1', EmployeeProfile::computeTaxStatus('married', 1));
        $this->assertSame('K/3', EmployeeProfile::computeTaxStatus('married', 5)); // clamped to 3
        $this->assertSame('TK/2', EmployeeProfile::computeTaxStatus('divorced', 2));

        $hr = User::factory()->create(['is_active' => true]);
        $hr->assignRole($this->hrRole);
        Sanctum::actingAs($hr);

        // Invalid NPWP (< 15 digits) must fail 422
        $invalidRes = $this->postJson('/api/v1/employees', $this->basePayload(['npwp' => '12345']));
        $invalidRes->assertStatus(422)->assertJsonValidationErrors(['npwp']);

        // Valid 15-digit NPWP (formatted) succeeds and computes K/2
        $validRes = $this->postJson('/api/v1/employees', $this->basePayload([
            'npwp' => '12.345.678.9-012.345',
            'marital_status' => 'married',
            'number_of_dependents' => 2,
        ]));

        $validRes->assertStatus(201)
            ->assertJsonPath('data.tax_status', 'K/2')
            ->assertJsonPath('data.nationality', 'Indonesia')
            ->assertJsonPath('data.family_members.0.name', 'Rudi Hartono')
            ->assertJsonPath('data.certifications.0.is_expiring_soon', true);
    }

    public function test_sensitive_fields_are_masked_in_detail_omitted_in_list_and_role_scoped(): void
    {
        $hr = User::factory()->create(['name' => 'HR Admin', 'is_active' => true]);
        $hr->assignRole($this->hrRole);

        $manager = User::factory()->create(['name' => 'Regular Manager', 'is_active' => true]);
        $manager->assignRole($this->managerRole);

        $store = \App\Models\Store::create([
            'code' => 'TC-BIO-01',
            'type' => \App\Models\Store::TYPE_STORE,
            'name' => 'Toys City Biodata Store',
            'brand' => 'Toys City',
            'city' => 'Surabaya',
            'is_active' => true,
            'head_user_id' => $manager->id,
        ]);

        Sanctum::actingAs($hr);
        $created = $this->postJson('/api/v1/employees', $this->basePayload([
            'store_id' => $store->id,
            'identity_number' => '3174012345670001',
            'npwp' => '1234567890123456',
            'bpjs_health_number' => '0001234567890',
            'bpjs_employment_number' => '19001234567',
            'account_number' => '1234567890',
        ]))->assertStatus(201);

        $empId = $created->json('data.id');

        // 1. List endpoint MUST NOT include sensitive fields
        $listRes = $this->getJson('/api/v1/employees/all/paginated?row_per_page=10')->assertStatus(200);
        $firstItem = $listRes->json('data.data.0');
        $this->assertArrayNotHasKey('identity_number', $firstItem);
        $this->assertArrayNotHasKey('npwp', $firstItem);
        $this->assertArrayNotHasKey('bpjs_health_number', $firstItem);
        $this->assertArrayNotHasKey('bpjs_employment_number', $firstItem);
        $this->assertArrayNotHasKey('religion', $firstItem);
        $this->assertArrayNotHasKey('blood_type', $firstItem);

        // 2. Detail endpoint for HR: sensitive numbers are masked, religion & blood_type visible
        $hrDetail = $this->getJson("/api/v1/employees/{$empId}")->assertStatus(200);
        $hrDetail->assertJsonPath('data.identity_number', '3174********0001')
            ->assertJsonPath('data.npwp', '1234********3456')
            ->assertJsonPath('data.religion', 'Islam')
            ->assertJsonPath('data.blood_type', 'O')
            ->assertJsonPath('data.can_reveal_sensitive', true);

        // 3. Detail endpoint for Manager: religion & blood_type hidden, cannot reveal
        Sanctum::actingAs($manager);
        $mgrDetail = $this->getJson("/api/v1/employees/{$empId}")->assertStatus(200);
        $mgrData = $mgrDetail->json('data');
        $this->assertArrayNotHasKey('religion', $mgrData);
        $this->assertArrayNotHasKey('blood_type', $mgrData);
        $this->assertFalse($mgrData['can_reveal_sensitive']);

        // Manager cannot call reveal endpoint (403)
        $this->getJson("/api/v1/employees/{$empId}/sensitive-data")->assertStatus(403);

        // 4. HR calls reveal endpoint -> gets full data AND Audit Log records sensitive_data_viewed
        Sanctum::actingAs($hr);
        $revealRes = $this->getJson("/api/v1/employees/{$empId}/sensitive-data")->assertStatus(200);
        $revealRes->assertJsonPath('data.identity_number', '3174012345670001')
            ->assertJsonPath('data.npwp', '1234567890123456')
            ->assertJsonPath('data.bpjs_health_number', '0001234567890')
            ->assertJsonPath('data.bpjs_employment_number', '19001234567')
            ->assertJsonPath('data.account_number', '1234567890');

        $auditRow = DB::table('audit_logs')
            ->where('type', 'request')
            ->orderByDesc('sequence')
            ->get()
            ->map(fn ($r) => json_decode((string) $r->content, true))
            ->first(fn ($c) => ($c['mfa_event'] ?? null) === 'sensitive_data_viewed');

        $this->assertNotNull($auditRow);
        $this->assertSame($empId, $auditRow['mfa_meta']['employee_profile_id'] ?? null);
    }
}
