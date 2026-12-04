<?php

namespace Tests\Feature;

use App\Models\EmployeeProfile;
use App\Models\JobInformation;
use App\Models\Store;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class HeadOfficeRoleLocationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Store $headOffice;

    private Store $storeA;

    private Store $storeB;

    protected function setUp(): void
    {
        parent::setUp();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->seed([RoleSeeder::class, PermissionSeeder::class, RolePermissionSeeder::class]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->admin = User::factory()->create(['is_active' => true]);
        $this->admin->syncRoles(['admin']);

        $this->headOffice = Store::firstOrCreate(
            ['code' => 'HO-ROLE-TEST'],
            ['name' => 'Head Office', 'type' => Store::TYPE_HEAD_OFFICE, 'brand' => 'HIP', 'city' => 'Jakarta', 'is_active' => true]
        );
        $this->storeA = Store::create([
            'name' => 'Store Alpha',
            'code' => 'STA-01',
            'type' => Store::TYPE_STORE,
            'brand' => 'Toys City',
            'city' => 'Jakarta',
            'is_active' => true,
        ]);
        $this->storeB = Store::create([
            'name' => 'Store Beta',
            'code' => 'STB-01',
            'type' => Store::TYPE_STORE,
            'brand' => 'Toys City',
            'city' => 'Bandung',
            'is_active' => true,
        ]);
    }

    private function baseEmployeePayload(string $email, string $nik, string $accNo, int $storeId, string $role): array
    {
        return [
            'name' => 'Role Rule User',
            'email' => $email,
            'password' => 'Password123!',
            'roles' => [$role],
            'identity_number' => $nik,
            'phone' => '081234567890',
            'date_of_birth' => '1995-01-01',
            'gender' => 'female',
            'place_of_birth' => 'Jakarta',
            'address' => 'Jl. Sudirman',
            'city' => 'Jakarta',
            'postal_code' => '10110',
            'job_title' => 'Staff',
            'store_id' => $storeId,
            'status' => 'active',
            'employment_type' => 'full_time',
            'work_location' => 'office',
            'start_date' => '2026-01-01',
            'monthly_salary' => 6000000,
            'bank_name' => 'bca',
            'account_number' => $accNo,
            'account_holder_name' => 'Role Rule User',
            'educations' => [
                ['level' => 's1', 'institution' => 'UI', 'start_year' => 2013, 'end_year' => 2017, 'is_highest' => true],
            ],
            'emergency_contacts' => [
                ['full_name' => 'Parent', 'relationship' => 'Parent', 'phone' => '081200009999'],
            ],
        ];
    }

    public function test_hr_and_finance_roles_require_head_office_and_store_manager_cannot_view_other_stores(): void
    {
        // 1. Assign hr to store employee -> 422
        $badCreate = $this->actingAs($this->admin, 'sanctum')->postJson(
            '/api/v1/employees',
            $this->baseEmployeePayload('hr.store@example.com', '3174090000000001', '1111222233', $this->storeA->id, 'hr')
        );
        $badCreate->assertStatus(422)
            ->assertJsonValidationErrors(['roles']);
        $this->assertStringContainsString(
            'HR and Finance roles can only be assigned to Head Office employees.',
            implode(' ', $badCreate->json('errors.roles') ?? [])
        );

        // 2. Assign hr to Head Office employee -> 201
        $goodCreate = $this->actingAs($this->admin, 'sanctum')->postJson(
            '/api/v1/employees',
            $this->baseEmployeePayload('hr.ho@example.com', '3174090000000002', '1111222244', $this->headOffice->id, 'hr')
        );
        $goodCreate->assertStatus(201);
        $hrEmpId = $goodCreate->json('data.id');

        // 3. Move HR employee location from Head Office to Store -> 422
        $moveBad = $this->actingAs($this->admin, 'sanctum')->putJson("/api/v1/employees/{$hrEmpId}", [
            'store_id' => $this->storeA->id,
        ]);
        $moveBad->assertStatus(422)
            ->assertJsonValidationErrors(['store_id']);

        // 4. Store manager of Store A cannot open Location Detail of Store B -> 403
        $manager = User::factory()->create(['is_active' => true]);
        $manager->syncRoles(['manager']);
        $this->storeA->update(['head_user_id' => $manager->id]);
        $mgrProfile = EmployeeProfile::create([
            'user_id' => $manager->id,
            'code' => 'EMP-MGR-A',
            'identity_number' => '3174090000000003',
            'phone' => '081200008888',
            'date_of_birth' => '1990-01-01',
            'gender' => 'male',
            'place_of_birth' => 'Jakarta',
            'address' => 'Jl. Test',
            'city' => 'Jakarta',
            'postal_code' => '10110',
        ]);
        JobInformation::create([
            'employee_id' => $mgrProfile->id,
            'store_id' => $this->storeA->id,
            'job_title' => 'Kepala Toko',
            'years_experience' => 3,
            'skill_level' => 'senior',
            'status' => 'active',
            'employment_type' => 'full_time',
            'work_location' => 'store',
            'start_date' => '2025-01-01',
            'monthly_salary' => 8000000,
        ]);

        $this->actingAs($manager, 'sanctum')
            ->getJson("/api/v1/stores/{$this->storeA->id}")
            ->assertOk();

        $this->actingAs($manager, 'sanctum')
            ->getJson("/api/v1/stores/{$this->storeB->id}")
            ->assertStatus(403);
    }
}
