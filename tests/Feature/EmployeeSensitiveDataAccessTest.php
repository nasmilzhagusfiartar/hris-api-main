<?php

namespace Tests\Feature;

use App\Models\BankInformation;
use App\Models\EmployeeProfile;
use App\Models\JobInformation;
use App\Models\Store;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class EmployeeSensitiveDataAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $this->seed(RolePermissionSeeder::class);
    }

    private function makeUser(string $role, string $code, Store $store): array
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole($role);

        $profile = EmployeeProfile::create([
            'user_id' => $user->id,
            'code' => $code,
            'identity_number' => '31749999'.str_pad((string) $user->id, 8, '0', STR_PAD_LEFT),
            'phone' => '08128888'.str_pad((string) $user->id, 4, '0', STR_PAD_LEFT),
            'date_of_birth' => '1993-03-03',
            'gender' => 'male',
            'religion' => 'Islam',
            'blood_type' => 'O',
            'hobby' => 'Reading',
            'place_of_birth' => 'Jakarta',
            'address' => 'Jl. Test',
            'city' => 'Jakarta',
            'postal_code' => '12345',
        ]);

        JobInformation::create([
            'employee_id' => $profile->id,
            'store_id' => $store->id,
            'job_title' => 'Staff',
            'years_experience' => 2,
            'employment_type' => 'full_time',
            'work_location' => 'office',
            'start_date' => '2024-01-01',
            'monthly_salary' => 6000000,
            'status' => 'active',
            'skill_level' => 'intermediate',
        ]);

        BankInformation::create([
            'employee_id' => $profile->id,
            'bank_name' => 'BCA',
            'account_number' => '55556666'.str_pad((string) $user->id, 4, '0', STR_PAD_LEFT),
            'account_holder_name' => $user->name,
            'account_type' => 'savings',
        ]);

        return [$user, $profile];
    }

    public function test_admin_and_hr_can_reveal_sensitive_data_while_manager_finance_employee_get_403(): void
    {
        $store = Store::create([
            'name' => 'Store Sens',
            'code' => 'SENS-01',
            'brand' => 'Toys City',
            'city' => 'Jakarta',
            'type' => Store::TYPE_STORE,
            'is_active' => true,
        ]);

        [$admin] = $this->makeUser('admin', 'ADM-S', $store);
        [$hr] = $this->makeUser('hr', 'HR-S', $store);
        [$manager] = $this->makeUser('manager', 'MGR-S', $store);
        [$finance] = $this->makeUser('finance', 'FIN-S', $store);
        [$employee, $targetProfile] = $this->makeUser('employee', 'EMP-S', $store);

        // Admin can reveal sensitive data & export PDF with show_full_sensitive=1
        Sanctum::actingAs($admin);
        $this->getJson("/api/v1/employees/{$targetProfile->id}/sensitive-data")
            ->assertOk()
            ->assertJsonPath('data.identity_number', $targetProfile->identity_number);
        $this->getJson("/api/v1/employees/{$targetProfile->id}")
            ->assertOk()
            ->assertJsonPath('data.can_reveal_sensitive', true)
            ->assertJsonPath('data.religion', 'Islam');
        $this->get("/api/v1/employees/{$targetProfile->id}/export-pdf?show_full_sensitive=1")
            ->assertOk();

        // HR can reveal sensitive data & export PDF with show_full_sensitive=1
        Sanctum::actingAs($hr);
        $this->getJson("/api/v1/employees/{$targetProfile->id}/sensitive-data")
            ->assertOk()
            ->assertJsonPath('data.identity_number', $targetProfile->identity_number);
        $this->get("/api/v1/employees/{$targetProfile->id}/export-pdf?show_full_sensitive=1")
            ->assertOk();

        // Manager, Finance, Employee -> 403
        foreach ([$manager, $finance, $employee] as $blocked) {
            Sanctum::actingAs($blocked);
            $this->getJson("/api/v1/employees/{$targetProfile->id}/sensitive-data")
                ->assertStatus(403);
        }
    }
}
