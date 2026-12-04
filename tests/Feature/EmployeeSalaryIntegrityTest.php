<?php

namespace Tests\Feature;

use App\Helpers\ResponseHelper;
use App\Models\EmployeeProfile;
use App\Models\JobInformation;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class EmployeeSalaryIntegrityTest extends TestCase
{
    use RefreshDatabase;

    private User $hr;

    protected function setUp(): void
    {
        parent::setUp();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->seed([RoleSeeder::class, PermissionSeeder::class, RolePermissionSeeder::class]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->hr = User::factory()->create(['is_active' => true]);
        $this->hr->syncRoles(['hr']);
    }

    public function test_edit_employee_without_changing_salary_preserves_salary_and_rejects_excessive_values(): void
    {
        $empUser = User::factory()->create(['is_active' => true]);
        $empUser->syncRoles(['employee']);
        $emp = EmployeeProfile::create([
            'user_id' => $empUser->id,
            'code' => 'EMP-SAL-01',
            'identity_number' => '3174011122330001',
            'phone' => '081200001111',
            'date_of_birth' => '1995-01-01',
            'gender' => 'female',
            'place_of_birth' => 'Jakarta',
            'address' => 'Jl. Test',
            'city' => 'Jakarta',
            'postal_code' => '10110',
        ]);
        JobInformation::create([
            'employee_id' => $emp->id,
            'job_title' => 'Kasir',
            'years_experience' => 1,
            'skill_level' => 'intermediate',
            'status' => 'active',
            'employment_type' => 'full_time',
            'work_location' => 'store',
            'start_date' => '2026-01-01',
            'monthly_salary' => 6000000,
        ]);

        // 1. Edit only role/phone without sending monthly_salary -> salary stays 6000000
        $this->actingAs($this->hr, 'sanctum')->putJson("/api/v1/employees/{$emp->id}", [
            'phone' => '081200002222',
            'roles' => ['manager'],
        ])->assertOk();

        $this->assertEquals(6000000.0, (float) $emp->fresh()->jobInformation->monthly_salary);

        // 2. Edit monthly_salary to 6000000 -> saved as 6000000 (not 600000000)
        $this->actingAs($this->hr, 'sanctum')->putJson("/api/v1/employees/{$emp->id}", [
            'monthly_salary' => 6000000,
        ])->assertOk();

        $this->assertEquals(6000000.0, (float) $emp->fresh()->jobInformation->monthly_salary);

        // 3. Excessive monthly_salary (> 1,000,000,000) -> 422
        $this->actingAs($this->hr, 'sanctum')->putJson("/api/v1/employees/{$emp->id}", [
            'monthly_salary' => 60000000000,
        ])->assertStatus(422)->assertJsonValidationErrors(['monthly_salary']);
    }

    public function test_average_salary_includes_only_active_non_vendor_employees_and_db_errors_never_leak_sql(): void
    {
        // Active internal: 6,000,000 and 8,000,000 -> avg = 7,000,000
        foreach ([6000000, 8000000] as $idx => $sal) {
            $u = User::factory()->create(['is_active' => true]);
            $p = EmployeeProfile::create([
                'user_id' => $u->id,
                'code' => "EMP-AVG-{$idx}",
                'identity_number' => "317401112233100{$idx}",
                'phone' => '081200001111',
                'date_of_birth' => '1995-01-01',
                'gender' => 'male',
                'place_of_birth' => 'Jakarta',
                'address' => 'Jl. Test',
                'city' => 'Jakarta',
                'postal_code' => '10110',
            ]);
            JobInformation::create([
                'employee_id' => $p->id,
                'job_title' => 'Staff',
                'years_experience' => 1,
                'skill_level' => 'intermediate',
                'status' => 'active',
                'employment_type' => 'full_time',
                'work_location' => 'office',
                'start_date' => '2026-01-01',
                'monthly_salary' => $sal,
            ]);
        }

        // Vendor (should be excluded) & Resigned (should be excluded)
        foreach ([['vendor', 'active', 99000000], ['full_time', 'resigned', 50000000]] as $idx => [$type, $st, $sal]) {
            $u = User::factory()->create(['is_active' => true]);
            $p = EmployeeProfile::create([
                'user_id' => $u->id,
                'code' => "EMP-EX-{$idx}",
                'identity_number' => "317401112233200{$idx}",
                'phone' => '081200001111',
                'date_of_birth' => '1995-01-01',
                'gender' => 'male',
                'place_of_birth' => 'Jakarta',
                'address' => 'Jl. Test',
                'city' => 'Jakarta',
                'postal_code' => '10110',
            ]);
            JobInformation::create([
                'employee_id' => $p->id,
                'job_title' => 'Staff',
                'years_experience' => 1,
                'skill_level' => 'intermediate',
                'status' => $st,
                'employment_type' => $type,
                'work_location' => 'office',
                'start_date' => '2026-01-01',
                'monthly_salary' => $sal,
            ]);
        }

        $statsRes = $this->actingAs($this->hr, 'sanctum')->getJson('/api/v1/employees/statistics');
        $statsRes->assertOk();
        $this->assertEquals(7000000.0, (float) $statsRes->json('data.average_salary'));

        // Database QueryException must return generic message even when APP_DEBUG=true
        config(['app.debug' => true]);
        Route::get('/api/v1/_test-sql-boom', function () {
            throw new QueryException('mysql', 'update job_information set monthly_salary = ?', [60000000000], new \Exception('SQLSTATE[22003]: Out of range'));
        });

        $boom = $this->getJson('/api/v1/_test-sql-boom')->assertStatus(500);
        $boom->assertJsonPath('message', ResponseHelper::GENERIC_SERVER_ERROR);
        $this->assertStringNotContainsString('SQLSTATE', (string) $boom->json('message'));
    }
}
