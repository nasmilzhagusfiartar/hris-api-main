<?php

namespace Tests\Feature;

use App\Enums\EmploymentType;
use App\Enums\JobStatus;
use App\Enums\LeaveType;
use App\Models\EmployeeProfile;
use App\Models\JobInformation;
use App\Models\LeaveRequest;
use App\Models\Store;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class ManagerHeadOfficeScopeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->seed([RoleSeeder::class, PermissionSeeder::class, RolePermissionSeeder::class]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function test_manager_placed_at_head_office_cannot_view_ho_employees_or_approve_their_leave(): void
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

        // Manager mistakenly assigned to Head Office (and even set as head_user_id)
        $mgrUser = User::factory()->create(['name' => 'HO Manager', 'email' => 'mgr-ho@example.com', 'is_active' => true]);
        $mgrUser->syncRoles(['manager']);
        $headOffice->update(['head_user_id' => $mgrUser->id]);

        $mgrProfile = EmployeeProfile::create([
            'user_id' => $mgrUser->id,
            'code' => 'EMP-MGR-HO',
            'identity_number' => '3171030303900001',
            'phone' => '081230000001',
            'date_of_birth' => '1990-01-01',
            'gender' => 'male',
            'place_of_birth' => 'Jakarta',
            'address' => 'Bekasi',
            'city' => 'Bekasi',
            'postal_code' => '17411',
        ]);
        JobInformation::create([
            'employee_id' => $mgrProfile->id,
            'store_id' => $headOffice->id,
            'job_title' => 'Operations Manager',
            'years_experience' => 5,
            'status' => JobStatus::ACTIVE->value,
            'employment_type' => EmploymentType::FULL_TIME->value,
            'work_location' => 'office',
            'start_date' => '2022-01-01',
            'monthly_salary' => 12000000,
        ]);

        // Regular Head Office employee with a pending leave request
        $hoEmpUser = User::factory()->create(['name' => 'HO Staff', 'email' => 'staff-ho@example.com', 'is_active' => true]);
        $hoEmpUser->syncRoles(['employee']);
        $hoEmpProfile = EmployeeProfile::create([
            'user_id' => $hoEmpUser->id,
            'code' => 'EMP-STF-HO',
            'identity_number' => '3171030303900002',
            'phone' => '081230000002',
            'date_of_birth' => '1995-01-01',
            'gender' => 'female',
            'place_of_birth' => 'Jakarta',
            'address' => 'Bekasi',
            'city' => 'Bekasi',
            'postal_code' => '17411',
        ]);
        JobInformation::create([
            'employee_id' => $hoEmpProfile->id,
            'store_id' => $headOffice->id,
            'job_title' => 'Admin Staff',
            'years_experience' => 2,
            'status' => JobStatus::ACTIVE->value,
            'employment_type' => EmploymentType::FULL_TIME->value,
            'work_location' => 'office',
            'start_date' => '2024-01-01',
            'monthly_salary' => 6000000,
        ]);

        $leave = LeaveRequest::create([
            'employee_id' => $hoEmpProfile->id,
            'leave_type' => LeaveType::ANNUAL_LEAVE->value,
            'start_date' => '2026-12-21',
            'end_date' => '2026-12-22',
            'total_days' => 2,
            'reason' => 'Family event',
            'status' => 'pending',
        ]);

        // managedStoreIds and scopedStoreIds must both exclude Head Office -> empty array
        $this->assertSame([], $mgrUser->fresh()->managedStoreIds());
        $this->assertSame([], $mgrUser->fresh()->scopedStoreIds());

        Sanctum::actingAs($mgrUser);

        // Cannot list HO employees
        $list = $this->getJson('/api/v1/employees/all/paginated?row_per_page=10')->assertStatus(200);
        $this->assertCount(0, $list->json('data.data'));

        // Cannot view HO employee detail
        $this->getJson("/api/v1/employees/{$hoEmpProfile->id}")->assertStatus(403);

        // Cannot approve HO employee's leave request
        $this->postJson("/api/v1/leave-requests/approve/{$leave->id}")->assertStatus(403);
    }
}
