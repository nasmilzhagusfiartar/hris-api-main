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
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class RbacRevocationTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    private User $admin;

    private User $finance;

    private User $manager;

    private User $employee;

    protected function setUp(): void
    {
        parent::setUp();
        config(['features.global_search' => true]);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->seed([RoleSeeder::class, PermissionSeeder::class, RolePermissionSeeder::class]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $store = Store::create([
            'code' => 'RBAC-S1',
            'type' => Store::TYPE_STORE,
            'name' => 'RBAC Test Store',
            'brand' => 'Toys City',
            'city' => 'Jakarta',
            'is_active' => true,
        ]);

        $this->superAdmin = User::factory()->create(['email' => 'rbac-sa@example.com', 'is_active' => true]);
        $this->superAdmin->syncRoles(['super-admin']);

        $this->admin = User::factory()->create(['email' => 'rbac-admin@example.com', 'is_active' => true]);
        $this->admin->syncRoles(['admin']);

        $this->finance = User::factory()->create(['email' => 'rbac-fin@example.com', 'is_active' => true]);
        $this->finance->syncRoles(['finance']);

        $this->manager = User::factory()->create(['email' => 'rbac-mgr@example.com', 'is_active' => true]);
        $this->manager->syncRoles(['manager']);
        $store->update(['head_user_id' => $this->manager->id]);

        $this->employee = User::factory()->create(['email' => 'rbac-emp@example.com', 'is_active' => true]);
        $this->employee->syncRoles(['employee']);

        $profile = EmployeeProfile::create([
            'user_id' => $this->employee->id,
            'code' => 'EMP2026770001',
            'identity_number' => '3171770000000001',
            'phone' => '081277000001',
            'date_of_birth' => '1996-01-01',
            'gender' => 'male',
            'place_of_birth' => 'Jakarta',
            'address' => 'Jl. Test',
            'city' => 'Jakarta',
            'postal_code' => '10110',
        ]);
        JobInformation::create([
            'employee_id' => $profile->id,
            'job_title' => 'Staff',
            'store_id' => $store->id,
            'years_experience' => 1,
            'status' => 'active',
            'employment_type' => 'full_time',
            'work_location' => 'store',
            'start_date' => now()->subMonth()->toDateString(),
            'monthly_salary' => 5000000,
            'skill_level' => 'intermediate',
        ]);
    }

    public function test_manager_has_zero_payroll_permissions_and_receives_403_on_payroll_endpoints(): void
    {
        $managerRole = Role::where('name', 'manager')->firstOrFail();
        $payrollPerms = $managerRole->permissions()
            ->where('name', 'like', 'payroll-%')
            ->pluck('name')
            ->all();
        $this->assertEmpty($payrollPerms, 'Manager must not have any payroll-* permissions.');

        Sanctum::actingAs($this->manager);

        $this->getJson('/api/v1/payrolls')->assertStatus(403);
        $this->getJson('/api/v1/payrolls/all/paginated?row_per_page=10')->assertStatus(403);
        $this->getJson('/api/v1/payrolls/statistics')->assertStatus(403);
        $this->postJson('/api/v1/payrolls/generate', ['salary_month' => now()->format('Y-m')])->assertStatus(403);
        $this->getJson('/api/v1/reports/payroll/export?format=pdf')->assertStatus(403);

        // Manager still has normal non-payroll access
        $this->getJson('/api/v1/dashboard/statistics')->assertStatus(200);
        $this->get('/api/v1/reports/attendance/export?format=pdf&start_date='.now()->subDays(7)->toDateString().'&end_date='.now()->toDateString())->assertStatus(200);

        // Super-admin, admin, and finance still retain payroll access
        foreach ([$this->superAdmin, $this->admin, $this->finance] as $allowed) {
            Sanctum::actingAs($allowed);
            $this->getJson('/api/v1/payrolls/all/paginated?row_per_page=10')->assertStatus(200);
            $this->get('/api/v1/reports/payroll/export?format=pdf')->assertStatus(200);
        }
    }

    public function test_employee_cannot_access_employee_directory_endpoints_but_self_service_works(): void
    {
        $employeeRole = Role::where('name', 'employee')->firstOrFail();
        $employeeDirPerms = $employeeRole->permissions()
            ->where('name', 'like', 'employee-%')
            ->pluck('name')
            ->all();
        $this->assertEmpty($employeeDirPerms, 'Employee must not have any employee-* directory permissions.');

        Sanctum::actingAs($this->employee);

        $this->getJson('/api/v1/employees')->assertStatus(403);
        $this->getJson('/api/v1/employees/all/paginated?row_per_page=10')->assertStatus(403);

        // Self-service & dashboard endpoints remain fully functional; global search is restricted (403)
        $this->getJson('/api/v1/my-profile')->assertStatus(200);
        $this->getJson('/api/v1/my-team/projects')->assertStatus(404);
        $this->getJson('/api/v1/dashboard/my-statistics')->assertStatus(200);
        $this->getJson('/api/v1/dashboard/quick-action-counts')->assertStatus(200);
        $this->getJson('/api/v1/search?q=test')->assertStatus(403);
    }
}
