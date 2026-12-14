<?php

use App\Enums\Department;
use App\Enums\TeamStatus;
use App\Models\Attendance;
use App\Models\EmployeeProfile;
use App\Models\JobInformation;
use App\Models\LeaveRequest;
use App\Models\Team;
use App\Models\TeamMember;
use App\Models\User;
use App\Notifications\LeaveRequestCreated;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['scout.driver' => 'null']);
    $this->seed(RoleSeeder::class);
    $this->seed(PermissionSeeder::class);
    $this->seed(RolePermissionSeeder::class);
});

test('manager only sees attendance report for employees in their managed team while HR sees all employees', function () {
    $hrUser = User::factory()->create(['name' => 'HR User', 'email' => 'hr.test@example.com']);
    $hrUser->assignRole('hr');

    $managerUser = User::factory()->create(['name' => 'Manager A', 'email' => 'manager.a@example.com']);
    $managerUser->assignRole('manager');

    $otherManagerUser = User::factory()->create(['name' => 'Manager B', 'email' => 'manager.b@example.com']);
    $otherManagerUser->assignRole('manager');

    $storeA = \App\Models\Store::create([
        'name' => 'Store Alpha',
        'code' => 'STR-ALPHA',
        'brand' => 'Toys City',
        'city' => 'Jakarta',
        'is_active' => true,
        'head_user_id' => $managerUser->id,
    ]);
    $storeB = \App\Models\Store::create([
        'name' => 'Store Beta',
        'code' => 'STR-BETA',
        'brand' => 'Toys City',
        'city' => 'Bandung',
        'is_active' => true,
        'head_user_id' => $otherManagerUser->id,
    ]);

    $teamA = Team::create([
        'name' => 'Team Alpha',
        'icon' => 'team-icons/activity.png',
        'expected_size' => 5,
        'department' => Department::IT,
        'status' => TeamStatus::ACTIVE,
        'team_lead_id' => $managerUser->id,
        'responsibilities' => ['Build backend services'],
    ]);

    $teamB = Team::create([
        'name' => 'Team Beta',
        'icon' => 'team-icons/activity.png',
        'expected_size' => 5,
        'department' => Department::IT,
        'status' => TeamStatus::ACTIVE,
        'team_lead_id' => $otherManagerUser->id,
        'responsibilities' => ['Manage financial reports'],
    ]);

    $empUserA = User::factory()->create(['name' => 'Alice Alpha', 'email' => 'alice@example.com']);
    $empUserA->assignRole('employee');
    $empProfileA = EmployeeProfile::create([
        'user_id' => $empUserA->id,
        'code' => 'EMP-A01',
        'identity_number' => '1111111111111111',
        'phone' => '0811111111',
        'date_of_birth' => '1995-01-01',
        'gender' => 'female',
        'place_of_birth' => 'Jakarta',
        'address' => 'Jakarta',
        'city' => 'Jakarta',
        'postal_code' => '10110',
    ]);
    JobInformation::create([
        'employee_id' => $empProfileA->id,
        'store_id' => $storeA->id,
        'job_title' => 'Backend Engineer',
        'team_id' => $teamA->id,
        'years_experience' => 3,
        'status' => 'active',
        'employment_type' => 'full_time',
        'work_location' => 'office',
        'start_date' => '2024-01-01',
        'monthly_salary' => 10000000,
        'skill_level' => 'mid',
    ]);
    TeamMember::create([
        'team_id' => $teamA->id,
        'employee_id' => $empProfileA->id,
        'joined_at' => now(),
    ]);

    $empUserB = User::factory()->create(['name' => 'Bob Beta', 'email' => 'bob@example.com']);
    $empUserB->assignRole('employee');
    $empProfileB = EmployeeProfile::create([
        'user_id' => $empUserB->id,
        'code' => 'EMP-B01',
        'identity_number' => '2222222222222222',
        'phone' => '0822222222',
        'date_of_birth' => '1995-02-02',
        'gender' => 'male',
        'place_of_birth' => 'Bandung',
        'address' => 'Bandung',
        'city' => 'Bandung',
        'postal_code' => '40111',
    ]);
    JobInformation::create([
        'employee_id' => $empProfileB->id,
        'store_id' => $storeB->id,
        'job_title' => 'Accountant',
        'team_id' => $teamB->id,
        'years_experience' => 2,
        'status' => 'active',
        'employment_type' => 'full_time',
        'work_location' => 'office',
        'start_date' => '2024-01-01',
        'monthly_salary' => 9000000,
        'skill_level' => 'mid',
    ]);
    TeamMember::create([
        'team_id' => $teamB->id,
        'employee_id' => $empProfileB->id,
        'joined_at' => now(),
    ]);

    Attendance::create([
        'employee_id' => $empProfileA->id,
        'date' => now()->toDateString(),
        'check_in' => now()->setTime(8, 30),
        'status' => 'present',
    ]);

    Attendance::create([
        'employee_id' => $empProfileB->id,
        'date' => now()->toDateString(),
        'check_in' => now()->setTime(9, 15),
        'status' => 'late',
    ]);

    // 1. Chart endpoint is disabled (404), while repository/export respects Manager scope
    Sanctum::actingAs($managerUser);
    $this->getJson('/api/v1/reports/attendance')->assertStatus(404);

    $repo = app(\App\Interfaces\ReportRepositoryInterface::class);
    $managerSummary = $repo->getAttendanceReport([
        'start_date' => now()->subDays(7)->toDateString(),
        'end_date' => now()->toDateString(),
    ], $managerUser)['employees_summary'];
    expect($managerSummary)->toHaveCount(1);
    expect($managerSummary[0]['name'])->toBe('Alice Alpha');

    // 2. HR sees both Alice Alpha and Bob Beta in bounded export (historical 'late' is still counted in attendance_rate, Excel omits 'Late')
    Sanctum::actingAs($hrUser);
    $this->getJson('/api/v1/reports/attendance')->assertStatus(404);

    $hrSummary = $repo->getAttendanceReport([
        'start_date' => now()->subDays(7)->toDateString(),
        'end_date' => now()->toDateString(),
    ], $hrUser)['employees_summary'];
    expect($hrSummary)->toHaveCount(2);

    $exportHeadings = (new \App\Exports\AttendanceReportExport($hrSummary))->headings();
    expect($exportHeadings)->not->toContain('Late')
        ->and($exportHeadings)->toContain('Hadir')
        ->and($exportHeadings)->toContain('Alfa');

    // Bounded attendance export enforces required dates and max 31 days
    $this->getJson('/api/v1/reports/attendance/export?format=xlsx')->assertStatus(422);
    $this->getJson('/api/v1/reports/attendance/export?format=xlsx&start_date='.now()->subDays(40)->toDateString().'&end_date='.now()->toDateString())
        ->assertStatus(422);
    $this->get('/api/v1/reports/attendance/export?format=xlsx&start_date='.now()->subDays(7)->toDateString().'&end_date='.now()->toDateString())
        ->assertStatus(200);

    // 3. Employee is forbidden from exporting reports
    Sanctum::actingAs($empUserA);
    $this->getJson('/api/v1/reports/attendance/export?format=xlsx&start_date='.now()->subDays(7)->toDateString().'&end_date='.now()->toDateString())
        ->assertStatus(403);
});

test('settings endpoints enforce role permissions for company vs personal settings', function () {
    $hrUser = User::factory()->create([
        'password' => Hash::make('oldpassword123'),
    ]);
    $hrUser->assignRole('hr');

    $employeeUser = User::factory()->create([
        'password' => Hash::make('empsecret123'),
    ]);
    $employeeUser->assignRole('employee');

    // HR can read settings, but company settings update endpoint is disabled (404)
    Sanctum::actingAs($hrUser);
    $this->getJson('/api/v1/settings')
        ->assertStatus(200)
        ->assertJsonStructure(['data' => ['company', 'notifications']]);

    $this->putJson('/api/v1/settings/company', [
        'name' => 'TC HRIS Corp',
        'email' => 'contact@toyscity.co.id',
        'timezone' => 'Asia/Jakarta',
        'work_days_per_week' => 5,
    ])->assertStatus(404);

    // Employee can read settings and change own password; company & notification update endpoints are disabled (404)
    Sanctum::actingAs($employeeUser);
    $this->getJson('/api/v1/settings')->assertStatus(200);

    $this->putJson('/api/v1/settings/company', [
        'name' => 'Hacked Corp',
        'email' => 'hack@example.com',
        'timezone' => 'Asia/Jakarta',
        'work_days_per_week' => 5,
    ])->assertStatus(404);

    // Email notification preferences endpoint is disabled (404)
    $this->putJson('/api/v1/settings/notifications', [
        'email_leave_request' => false,
        'push_task_assigned' => true,
    ])->assertStatus(404);

    $this->postJson('/api/v1/settings/change-password', [
        'current_password' => 'empsecret123',
        'new_password' => 'NewSecret456',
        'new_password_confirmation' => 'NewSecret456',
    ])->assertStatus(200);
});

test('all notifications use database channel only without sending mail', function () {
    \Illuminate\Support\Facades\Mail::fake();

    $user = User::factory()->create();
    $user->assignRole('employee');

    $profile = EmployeeProfile::create([
        'user_id' => $user->id,
        'code' => 'EMP-MAIL01',
        'identity_number' => '3333444455556666',
        'phone' => '081234567890',
        'date_of_birth' => '1995-01-01',
        'gender' => 'male',
        'place_of_birth' => 'Jakarta',
        'address' => 'Jakarta',
        'city' => 'Jakarta',
        'postal_code' => '10110',
    ]);

    $leave = \App\Models\LeaveRequest::create([
        'employee_id' => $profile->id,
        'leave_type' => 'annual_leave',
        'start_date' => now()->addDays(2)->toDateString(),
        'end_date' => now()->addDays(3)->toDateString(),
        'total_days' => 2,
        'reason' => 'Family trip',
        'status' => 'pending',
    ]);

    $payroll = \App\Models\Payroll::create([
        'salary_month' => now()->format('Y-m-01'),
        'status' => 'paid',
    ]);
    $payrollDetail = \App\Models\PayrollDetail::create([
        'payroll_id' => $payroll->id,
        'employee_id' => $profile->id,
        'original_salary' => 5000000,
        'final_salary' => 5000000,
        'working_days' => 22,
        'attended_days' => 22,
        'sick_days' => 0,
        'absent_days' => 0,
    ]);

    $notifications = [
        new \App\Notifications\LeaveRequestCreated($leave),
        new \App\Notifications\LeaveRequestApproved($leave),
        new \App\Notifications\LeaveRequestRejected($leave),
        new \App\Notifications\PayrollPaid($payrollDetail),
        new \App\Notifications\AccountUnlockedNotification(true),
    ];

    foreach ($notifications as $notification) {
        expect($notification->via($user))->toBe(['database']);
        $user->notifyNow($notification);
    }

    expect($user->notifications()->count())->toBe(count($notifications));
    \Illuminate\Support\Facades\Mail::assertNothingSent();
});

test('database notifications endpoints return unread count and mark notifications as read', function () {
    $user = User::factory()->create();
    $user->assignRole('employee');

    $profile = EmployeeProfile::create([
        'user_id' => $user->id,
        'code' => 'EMP-N01',
        'identity_number' => '3333333333333333',
        'phone' => '0833333333',
        'date_of_birth' => '1996-03-03',
        'gender' => 'male',
        'place_of_birth' => 'Surabaya',
        'address' => 'Surabaya',
        'city' => 'Surabaya',
        'postal_code' => '60111',
    ]);

    $leave = LeaveRequest::create([
        'employee_id' => $profile->id,
        'leave_type' => 'annual_leave',
        'start_date' => now()->addDays(2)->toDateString(),
        'end_date' => now()->addDays(4)->toDateString(),
        'total_days' => 3,
        'reason' => 'Liburan keluarga',
        'status' => 'pending',
    ]);

    $user->notify(new LeaveRequestCreated($leave));

    Sanctum::actingAs($user);

    // 1. Check unread count = 1
    $this->getJson('/api/v1/notifications/unread-count')
        ->assertStatus(200)
        ->assertJsonPath('data.unread_count', 1);

    // 2. Fetch paginated notifications
    $listRes = $this->getJson('/api/v1/notifications');
    $listRes->assertStatus(200)
        ->assertJsonCount(1, 'data.data');

    $notifId = $listRes->json('data.data.0.id');

    // 3. Mark single notification as read
    $this->patchJson("/api/v1/notifications/{$notifId}/read")
        ->assertStatus(200)
        ->assertJsonPath('data.is_read', true);

    $this->getJson('/api/v1/notifications/unread-count')
        ->assertStatus(200)
        ->assertJsonPath('data.unread_count', 0);

    // 4. Send another notification and mark all as read
    $user->notify(new LeaveRequestCreated($leave));
    $this->getJson('/api/v1/notifications/unread-count')
        ->assertJsonPath('data.unread_count', 1);

    $this->patchJson('/api/v1/notifications/read-all')
        ->assertStatus(200);

    $this->getJson('/api/v1/notifications/unread-count')
        ->assertJsonPath('data.unread_count', 0);
});
