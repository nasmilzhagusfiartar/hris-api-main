<?php

namespace Tests\Feature;

use App\Interfaces\PayrollRepositoryInterface;
use App\Interfaces\ReportRepositoryInterface;
use App\Models\Attendance;
use App\Models\EmployeeProfile;
use App\Models\JobInformation;
use App\Models\LeaveRequest;
use App\Models\Store;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class AttendanceRecapReportAlignmentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->seed([RoleSeeder::class, PermissionSeeder::class, RolePermissionSeeder::class]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function test_attendance_recap_matches_payroll_absent_days_handles_approved_leave_and_new_hire_start_date(): void
    {
        // Fix "today" after payroll period Nov 2026 (16 Oct 2026 - 15 Nov 2026)
        Carbon::setTestNow(Carbon::parse('2026-11-20 10:00:00', 'Asia/Jakarta'));

        try {
            $store = Store::create([
                'code' => 'HO-ALN',
                'name' => 'Head Office',
                'brand' => 'Toys City',
                'city' => 'Jakarta',
                'type' => Store::TYPE_HEAD_OFFICE,
                'is_active' => true,
            ]);

            $hr = User::factory()->create(['email' => 'hr-align@example.com']);
            $hr->syncRoles(['hr']);

            // 1. Employee A: zero attendance, zero leave -> Alfa == working_days
            $userA = User::factory()->create(['name' => 'Alpha Absent', 'email' => 'alpha-abs@example.com']);
            $userA->syncRoles(['employee']);
            $empA = EmployeeProfile::create([
                'user_id' => $userA->id,
                'code' => 'EMP-ALN-01',
                'identity_number' => '3171000100010001',
                'phone' => '081200010001',
                'date_of_birth' => '1995-01-01',
                'gender' => 'male',
                'place_of_birth' => 'Jakarta',
                'address' => 'Jakarta',
                'city' => 'Jakarta',
                'postal_code' => '10110',
            ]);
            JobInformation::create([
                'employee_id' => $empA->id,
                'store_id' => $store->id,
                'job_title' => 'Staff',
                'years_experience' => 2,
                'status' => 'active',
                'employment_type' => 'full_time',
                'work_location' => 'office',
                'start_date' => '2025-01-01',
                'monthly_salary' => 6000000,
                'skill_level' => 'intermediate',
            ]);

            // 2. Employee B: has 2 days approved annual leave + 1 day present -> approved leave is NOT counted as Alfa
            $userB = User::factory()->create(['name' => 'Beta Leave', 'email' => 'beta-lv@example.com']);
            $userB->syncRoles(['employee']);
            $empB = EmployeeProfile::create([
                'user_id' => $userB->id,
                'code' => 'EMP-ALN-02',
                'identity_number' => '3171000100010002',
                'phone' => '081200010002',
                'date_of_birth' => '1995-02-02',
                'gender' => 'female',
                'place_of_birth' => 'Jakarta',
                'address' => 'Jakarta',
                'city' => 'Jakarta',
                'postal_code' => '10110',
            ]);
            JobInformation::create([
                'employee_id' => $empB->id,
                'store_id' => $store->id,
                'job_title' => 'Staff',
                'years_experience' => 2,
                'status' => 'active',
                'employment_type' => 'full_time',
                'work_location' => 'office',
                'start_date' => '2025-01-01',
                'monthly_salary' => 6000000,
                'skill_level' => 'intermediate',
            ]);

            Attendance::create([
                'employee_id' => $empB->id,
                'date' => '2026-10-19', // Monday
                'check_in' => '2026-10-19 08:30:00',
                'check_out' => '2026-10-19 17:30:00',
                'status' => 'present',
            ]);

            LeaveRequest::create([
                'employee_id' => $empB->id,
                'leave_type' => 'annual_leave',
                'start_date' => '2026-10-20', // Tue
                'end_date' => '2026-10-21',   // Wed (2 working days)
                'total_days' => 2,
                'reason' => 'Cuti tahunan',
                'status' => 'approved',
            ]);

            // 3. Employee C: new hire starting mid-period (2026-11-09, Monday -> 5 working days in period: Nov 9..13)
            $userC = User::factory()->create(['name' => 'Charlie NewHire', 'email' => 'charlie-nh@example.com']);
            $userC->syncRoles(['employee']);
            $empC = EmployeeProfile::create([
                'user_id' => $userC->id,
                'code' => 'EMP-ALN-03',
                'identity_number' => '3171000100010003',
                'phone' => '081200010003',
                'date_of_birth' => '1998-03-03',
                'gender' => 'male',
                'place_of_birth' => 'Jakarta',
                'address' => 'Jakarta',
                'city' => 'Jakarta',
                'postal_code' => '10110',
            ]);
            JobInformation::create([
                'employee_id' => $empC->id,
                'store_id' => $store->id,
                'job_title' => 'Junior Staff',
                'years_experience' => 0,
                'status' => 'active',
                'employment_type' => 'full_time',
                'work_location' => 'office',
                'start_date' => '2026-11-09',
                'monthly_salary' => 5000000,
                'skill_level' => 'beginner',
            ]);

            // Generate payroll for Nov 2026 (period 2026-10-16 .. 2026-11-15)
            $payroll = app(PayrollRepositoryInterface::class)->generatePayroll('2026-11');
            $details = $payroll->payrollDetails->keyBy('employee_id');

            // Generate attendance report for the exact same period
            $report = app(ReportRepositoryInterface::class)->getAttendanceReport([
                'start_date' => '2026-10-16',
                'end_date' => '2026-11-15',
            ], $hr);

            $byEmp = collect($report['employees_summary'])->keyBy('employee_id');

            // Employee A: Alfa == working_days == payroll absent_days
            $this->assertGreaterThan(0, $byEmp[$empA->id]['working_days']);
            $this->assertSame($byEmp[$empA->id]['working_days'], $byEmp[$empA->id]['absent']);
            $this->assertSame((int) $details[$empA->id]->absent_days, $byEmp[$empA->id]['absent']);
            $this->assertSame(0.0, (float) $byEmp[$empA->id]['attendance_rate']);

            // Employee B: 2 approved leave days are NOT counted as Alfa, Alfa matches payroll absent_days
            $this->assertSame(2, $byEmp[$empB->id]['leave']);
            $this->assertSame(1, $byEmp[$empB->id]['present']);
            $this->assertSame($byEmp[$empB->id]['working_days'] - 3, $byEmp[$empB->id]['absent']);
            $this->assertSame((int) $details[$empB->id]->absent_days, $byEmp[$empB->id]['absent']);

            // Employee C: new hire starts 2026-11-09 -> only 5 working days (Mon-Fri Nov 9..13)
            $this->assertSame(5, $byEmp[$empC->id]['working_days']);
            $this->assertSame(5, $byEmp[$empC->id]['absent']);
            $this->assertSame((int) $details[$empC->id]->absent_days, $byEmp[$empC->id]['absent']);
        } finally {
            Carbon::setTestNow();
        }
    }
}
