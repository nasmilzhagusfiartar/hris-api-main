<?php

namespace Tests\Feature;

use App\Enums\EmploymentType;
use App\Enums\JobStatus;
use App\Enums\LeaveType;
use App\Models\EmployeeProfile;
use App\Models\JobInformation;
use App\Models\LeaveRequest;
use App\Models\ProfileChangeRequest;
use App\Models\Store;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class LeaveRequestFilterAndScopeTest extends TestCase
{
    use RefreshDatabase;

    private Store $storeA;

    private Store $storeB;

    protected function setUp(): void
    {
        parent::setUp();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->seed([RoleSeeder::class, PermissionSeeder::class, RolePermissionSeeder::class]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->storeA = Store::create([
            'code' => 'LR-A',
            'type' => Store::TYPE_STORE,
            'name' => 'Toys City Store A',
            'brand' => 'Toys City',
            'city' => 'Bekasi',
            'is_active' => true,
        ]);

        $this->storeB = Store::create([
            'code' => 'LR-B',
            'type' => Store::TYPE_STORE,
            'name' => 'Toys City Store B',
            'brand' => 'Toys City',
            'city' => 'Bogor',
            'is_active' => true,
        ]);
    }

    private function createStaff(string $name, string $email, string $role, Store $store): EmployeeProfile
    {
        $user = User::factory()->create([
            'name' => $name,
            'email' => $email,
            'is_active' => true,
        ]);
        $user->syncRoles([$role]);

        $profile = EmployeeProfile::create([
            'user_id' => $user->id,
            'code' => 'EMP-'.substr(md5($email), 0, 6),
            'identity_number' => '317102'.random_int(1000000000, 9999999999),
            'phone' => '0812'.random_int(10000000, 99999999),
            'date_of_birth' => '1994-01-01',
            'gender' => 'male',
            'place_of_birth' => 'Bekasi',
            'address' => 'Bekasi',
            'city' => 'Bekasi',
            'postal_code' => '17411',
        ]);

        JobInformation::create([
            'employee_id' => $profile->id,
            'store_id' => $store->id,
            'job_title' => $role === 'manager' ? 'Kepala Toko' : 'Kasir',
            'years_experience' => 2,
            'status' => JobStatus::ACTIVE->value,
            'employment_type' => EmploymentType::FULL_TIME->value,
            'work_location' => 'store',
            'start_date' => '2024-01-01',
            'monthly_salary' => 5500000,
        ]);

        return $profile->load('user', 'jobInformation.store');
    }

    public function test_paginated_leave_requests_filters_by_status_type_store_date_and_enforces_manager_scope(): void
    {
        $hr = $this->createStaff('HR Officer', 'hr-lr@example.com', 'hr', $this->storeA);
        $mgrA = $this->createStaff('Manager A', 'mgra-lr@example.com', 'manager', $this->storeA);
        $this->storeA->update(['head_user_id' => $mgrA->user_id]);
        $staffA = $this->createStaff('Budi Store A', 'staffa-lr@example.com', 'employee', $this->storeA);
        $staffB = $this->createStaff('Siti Store B', 'staffb-lr@example.com', 'employee', $this->storeB);

        $lrMgrA = LeaveRequest::create([
            'employee_id' => $mgrA->id,
            'leave_type' => LeaveType::ANNUAL_LEAVE->value,
            'start_date' => '2026-12-20',
            'end_date' => '2026-12-21',
            'total_days' => 2,
            'reason' => 'Manager leave',
            'status' => LeaveRequest::STATUS_PENDING,
        ]);

        $lrStaffAPending = LeaveRequest::create([
            'employee_id' => $staffA->id,
            'leave_type' => LeaveType::SICK_LEAVE->value,
            'start_date' => '2026-12-22',
            'end_date' => '2026-12-23',
            'total_days' => 2,
            'reason' => 'Flu',
            'status' => LeaveRequest::STATUS_PENDING,
        ]);

        $lrStaffBApproved = LeaveRequest::create([
            'employee_id' => $staffB->id,
            'leave_type' => LeaveType::ANNUAL_LEAVE->value,
            'start_date' => '2026-11-10',
            'end_date' => '2026-11-11',
            'total_days' => 2,
            'reason' => 'Family trip',
            'status' => LeaveRequest::STATUS_APPROVED,
        ]);

        // 1. Manager A does NOT see own leave in approval queue, ONLY sees staff A pending leave (can_decide = true)
        Sanctum::actingAs($mgrA->user);
        $mgrRes = $this->getJson('/api/v1/leave-requests/all/paginated?row_per_page=10&status=pending')
            ->assertStatus(200);
        $mgrItems = collect($mgrRes->json('data.data'))->keyBy('id');
        $this->assertCount(1, $mgrItems);
        $this->assertArrayNotHasKey($lrMgrA->id, $mgrItems);
        $this->assertTrue($mgrItems[$lrStaffAPending->id]['can_decide']);

        // Manager A filtering by Store B returns empty
        $this->getJson("/api/v1/leave-requests/all/paginated?row_per_page=10&store_id={$this->storeB->id}")
            ->assertStatus(200)
            ->assertJsonCount(0, 'data.data');

        // 2. HR sees all locations (excluding own requests) and can filter by store_id, leave_type, status, and date range
        Sanctum::actingAs($hr->user);
        $this->getJson('/api/v1/leave-requests/all/paginated?row_per_page=10&status=pending&leave_type=sick_leave')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.id', $lrStaffAPending->id);

        $this->getJson('/api/v1/leave-requests/all/paginated?row_per_page=10&start_date=2026-11-01&end_date=2026-11-30')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.id', $lrStaffBApproved->id);

        // 3. HR does NOT see own profile change request in review list or pending-count, but sees staff's change request
        $hrOwnPcr = ProfileChangeRequest::create([
            'employee_profile_id' => $hr->id,
            'requested_by' => $hr->user_id,
            'section' => ProfileChangeRequest::SECTION_PERSONAL_IDENTITY,
            'changes' => [['field' => 'marital_status', 'old_value' => 'single', 'new_value' => 'married']],
            'payload' => ['marital_status' => 'married'],
            'status' => ProfileChangeRequest::STATUS_PENDING,
        ]);
        $staffPcr = ProfileChangeRequest::create([
            'employee_profile_id' => $staffA->id,
            'requested_by' => $staffA->user_id,
            'section' => ProfileChangeRequest::SECTION_PERSONAL_IDENTITY,
            'changes' => [['field' => 'marital_status', 'old_value' => 'single', 'new_value' => 'married']],
            'payload' => ['marital_status' => 'married'],
            'status' => ProfileChangeRequest::STATUS_PENDING,
        ]);

        $pcrListRes = $this->getJson('/api/v1/profile-change-requests?status=pending')
            ->assertStatus(200);
        $pcrIds = collect($pcrListRes->json('data.data'))->pluck('id')->all();
        $this->assertNotContains($hrOwnPcr->id, $pcrIds);
        $this->assertContains($staffPcr->id, $pcrIds);

        $this->getJson('/api/v1/profile-change-requests/pending-count')
            ->assertStatus(200)
            ->assertJsonPath('data.pending_count', 1);
    }
}
