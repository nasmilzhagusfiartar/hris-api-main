<?php

namespace Tests\Feature;

use App\Models\EmployeeProfile;
use App\Models\JobInformation;
use App\Models\LeaveRequest;
use App\Models\Store;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class JobTitleAndLeaveCacheTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $this->seed(RolePermissionSeeder::class);
    }

    public function test_changing_user_role_does_not_overwrite_job_title_and_me_returns_latest_job_title(): void
    {
        $store = Store::firstOrCreate(['code' => 'HO-01'], [
            'name' => 'Head Office',
            'type' => 'head_office',
            'brand' => 'PT Toys City',
            'city' => 'Bekasi',
            'is_active' => true,
        ]);

        $user = User::factory()->create(['name' => 'Reza Pratama', 'is_active' => true]);
        $user->assignRole('admin');
        $emp = EmployeeProfile::factory()->create(['user_id' => $user->id]);
        JobInformation::create([
            'employee_id' => $emp->id,
            'store_id' => $store->id,
            'job_title' => 'Operations Coordinator',
            'years_experience' => 2,
            'work_location' => 'office',
            'monthly_salary' => 6000000,
            'employment_type' => 'full_time',
            'status' => 'active',
            'start_date' => now()->subYear()->toDateString(),
        ]);

        // Change role from admin -> employee
        $user->syncRoles(['employee']);

        Sanctum::actingAs($user->fresh());
        $meRes = $this->getJson('/api/v1/me')->assertStatus(200);
        $this->assertSame('Operations Coordinator', $meRes->json('data.job_title'));
        $this->assertSame(['employee'], $meRes->json('data.roles'));
    }

    public function test_approved_annual_leave_immediately_updates_balance_and_sick_leave_does_not_deduct(): void
    {
        $store = Store::firstOrCreate(['code' => 'HO-01'], [
            'name' => 'Head Office',
            'type' => 'head_office',
            'brand' => 'PT Toys City',
            'city' => 'Bekasi',
            'is_active' => true,
        ]);

        $hr = User::factory()->create(['is_active' => true]);
        $hr->assignRole('hr');

        $empUser = User::factory()->create(['is_active' => true]);
        $empUser->assignRole('employee');
        $emp = EmployeeProfile::factory()->create(['user_id' => $empUser->id]);
        JobInformation::create([
            'employee_id' => $emp->id,
            'store_id' => $store->id,
            'job_title' => 'Staff',
            'years_experience' => 2,
            'work_location' => 'office',
            'monthly_salary' => 5000000,
            'employment_type' => 'full_time',
            'status' => 'active',
            'start_date' => now()->subYears(2)->toDateString(),
        ]);

        // Warm employee dashboard cache first
        Sanctum::actingAs($empUser);
        $this->getJson('/api/v1/dashboard/my-statistics')
            ->assertStatus(200)
            ->assertJsonPath('data.leave_balance', 12);

        // Submit 2-day annual leave (Monday–Tuesday next week)
        $mon = now()->next(\Carbon\Carbon::MONDAY);
        $tue = $mon->copy()->addDay();
        $leaveRes = $this->postJson('/api/v1/leave-requests', [
            'leave_type' => 'annual_leave',
            'start_date' => $mon->toDateString(),
            'end_date' => $tue->toDateString(),
            'reason' => 'Family vacation',
        ])->assertStatus(201);
        $leaveId = $leaveRes->json('data.id');

        // HR approves
        Sanctum::actingAs($hr);
        $this->postJson("/api/v1/leave-requests/approve/{$leaveId}")->assertStatus(200);

        // Employee immediately sees 10 remaining (no stale cache)
        Sanctum::actingAs($empUser);
        $this->getJson('/api/v1/dashboard/my-statistics')
            ->assertStatus(200)
            ->assertJsonPath('data.leave_balance', 10);

        $attStats = $this->getJson('/api/v1/my-attendance-statistics')->assertStatus(200);
        $this->assertSame(10, $attStats->json('data.leave_balance'));
        $this->assertNotEmpty($attStats->json('data.period_label'));

        // Approved sick leave (2 days) must NOT deduct annual leave balance
        $thu = $mon->copy()->addDays(3);
        $fri = $mon->copy()->addDays(4);
        LeaveRequest::create([
            'employee_id' => $emp->id,
            'leave_type' => 'sick_leave',
            'start_date' => $thu->toDateString(),
            'end_date' => $fri->toDateString(),
            'total_days' => 2,
            'reason' => 'Flu',
            'status' => LeaveRequest::STATUS_APPROVED,
        ]);

        $this->getJson('/api/v1/my-attendance-statistics')
            ->assertStatus(200)
            ->assertJsonPath('data.leave_balance', 10);
    }
}
