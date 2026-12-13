<?php

namespace Tests\Feature;

use App\DTOs\JobInformationDto;
use App\Models\Department;
use App\Models\EmployeeProfile;
use App\Models\JobInformation;
use App\Models\Store;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class DepartmentComboboxTest extends TestCase
{
    use RefreshDatabase;

    private Store $hoStore;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->seed([RoleSeeder::class, PermissionSeeder::class, RolePermissionSeeder::class]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->hoStore = Store::create([
            'code' => 'HO-DEPT',
            'name' => 'Head Office',
            'brand' => 'TC',
            'city' => 'Jakarta',
            'type' => Store::TYPE_HEAD_OFFICE,
            'is_active' => true,
        ]);
    }

    public function test_departments_crud_endpoints_return_404_when_flag_disabled_while_options_stays_active(): void
    {
        config(['features.departments_crud' => false]);

        $admin = User::factory()->create(['email' => 'admin-dept-flag@example.com']);
        $admin->syncRoles(['admin']);

        Sanctum::actingAs($admin);

        $this->getJson('/api/v1/departments')->assertStatus(404);
        $this->postJson('/api/v1/departments', ['code' => 'NEW', 'name' => 'New Dept'])->assertStatus(404);
        $this->getJson('/api/v1/options/departments')->assertOk();
    }

    public function test_combobox_normalizes_and_deduplicates_case_insensitive_department_names_and_logs_audit(): void
    {
        $hr = User::factory()->create(['email' => 'hr-dept-cb@example.com']);
        $hr->syncRoles(['hr']);

        Sanctum::actingAs($hr);

        // Create 3 employees using "Quality Assurance", "quality assurance", and "  Quality  Assurance  " -> must produce exactly ONE department
        $variants = ['Quality Assurance', 'quality assurance', '  Quality  Assurance  '];
        $deptIds = [];

        foreach ($variants as $i => $variant) {
            $n = $i + 1;
            $dto = JobInformationDto::fromArray([
                'employee_id' => (string) $n,
                'job_title' => 'Developer',
                'department_name' => $variant,
                'store_id' => $this->hoStore->id,
                'years_experience' => 2,
                'status' => 'active',
                'employment_type' => 'full_time',
                'work_location' => 'office',
                'start_date' => '2025-01-01',
                'monthly_salary' => 8000000,
                'skill_level' => 'intermediate',
            ]);
            $deptIds[] = $dto->department_id;
        }

        $this->assertCount(1, array_unique($deptIds));
        $this->assertSame(1, Department::whereRaw('LOWER(TRIM(name)) = ?', ['quality assurance'])->count());
        $this->assertTrue(DB::table('audit_logs')->where('event', 'department_created')->exists());
    }

    public function test_options_departments_only_returns_departments_with_at_least_one_active_employee(): void
    {
        $unusedDept = Department::create([
            'code' => 'UNUSED_DEPT',
            'name' => 'Unused Department',
            'is_active' => true,
            'sort_order' => 1,
        ]);

        $usedDept = Department::create([
            'code' => 'USED_DEPT',
            'name' => 'Used Department',
            'is_active' => true,
            'sort_order' => 2,
        ]);

        $empUser = User::factory()->create(['email' => 'emp-used-dept@example.com']);
        $empUser->syncRoles(['employee']);
        $profile = EmployeeProfile::create([
            'user_id' => $empUser->id,
            'code' => 'EMP-UD-01',
            'identity_number' => '3171000077770001',
            'phone' => '081277770001',
            'date_of_birth' => '1995-01-01',
            'gender' => 'male',
            'place_of_birth' => 'Jakarta',
            'address' => 'Jl. Dept',
            'city' => 'Jakarta',
            'postal_code' => '10110',
        ]);
        JobInformation::create([
            'employee_id' => $profile->id,
            'store_id' => $this->hoStore->id,
            'department_id' => $usedDept->id,
            'job_title' => 'Staff',
            'years_experience' => 1,
            'status' => 'active',
            'employment_type' => 'full_time',
            'work_location' => 'office',
            'start_date' => '2025-01-01',
            'monthly_salary' => 6000000,
            'skill_level' => 'intermediate',
        ]);

        $hr = User::factory()->create(['email' => 'hr-opt-dept@example.com']);
        $hr->syncRoles(['hr']);
        Sanctum::actingAs($hr);

        $res = $this->getJson('/api/v1/options/departments')->assertOk();
        $ids = collect($res->json('data'))->pluck('id')->all();

        $this->assertContains($usedDept->id, $ids);
        $this->assertNotContains($unusedDept->id, $ids);
    }

    public function test_non_hr_or_admin_role_cannot_create_new_department_via_combobox(): void
    {
        $manager = User::factory()->create(['email' => 'mgr-nodept@example.com']);
        $manager->syncRoles(['manager']);

        Sanctum::actingAs($manager);

        $this->expectException(HttpException::class);

        JobInformationDto::fromArray([
            'employee_id' => '99',
            'job_title' => 'Staff',
            'department_name' => 'Brand New Unauthorized Dept',
            'store_id' => $this->hoStore->id,
            'years_experience' => 1,
            'status' => 'active',
            'employment_type' => 'full_time',
            'work_location' => 'office',
            'start_date' => '2025-01-01',
            'monthly_salary' => 5000000,
            'skill_level' => 'beginner',
        ]);
    }
}
