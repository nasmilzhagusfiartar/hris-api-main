<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Department;
use App\Models\EmployeeProfile;
use App\Models\JobInformation;
use App\Models\LeaveRequest;
use App\Models\Payroll;
use App\Models\PayrollDetail;
use App\Models\User;
use Database\Seeders\DepartmentSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DepartmentFilterConsistencyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['features.global_search' => true]);

        $this->seed(RoleSeeder::class);
        $this->seed(PermissionSeeder::class);
        $this->seed(RolePermissionSeeder::class);
        $this->seed(DepartmentSeeder::class);
    }

    private function makeEmployee(string $name, Department $dept, string $jobTitle): EmployeeProfile
    {
        $user = User::factory()->create(['name' => $name]);
        $user->assignRole('employee');

        $emp = EmployeeProfile::create([
            'user_id' => $user->id,
            'code' => 'EMP-'.strtoupper(substr(md5($name), 0, 6)),
            'identity_number' => '317401'.random_int(1000000000, 9999999999),
            'phone' => '0812'.random_int(10000000, 99999999),
            'date_of_birth' => '1995-05-05',
            'gender' => 'male',
            'hobby' => 'Reading',
            'place_of_birth' => 'Jakarta',
            'address' => 'Jakarta',
            'city' => 'Jakarta',
            'postal_code' => '12345',
        ]);

        JobInformation::create([
            'employee_id' => $emp->id,
            'job_title' => $jobTitle,
            'department_id' => $dept->id,
            'department' => strtolower($dept->code),
            'years_experience' => 2,
            'skill_level' => 'mid',
            'status' => 'active',
            'employment_type' => 'full_time',
            'work_location' => 'office',
            'start_date' => now()->subYear()->format('Y-m-d'),
            'monthly_salary' => 6000000,
        ]);

        return $emp;
    }

    public function test_department_id_filters_employees_payroll_details_reports_attendance_leave_and_search(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('super-admin');

        $itDept = Department::where('code', 'IT')->firstOrFail();
        $salesDept = Department::where('code', 'SALES')->firstOrFail();

        $empIt = $this->makeEmployee('Alpha IT Engineer', $itDept, 'EDP / IT Support');
        $empSales = $this->makeEmployee('Alpha Sales Officer', $salesDept, 'Supervisor');

        // Payroll + details
        $payroll = Payroll::create([
            'salary_month' => now()->startOfMonth()->format('Y-m-d'),
            'status' => 'pending',
        ]);
        PayrollDetail::create([
            'payroll_id' => $payroll->id,
            'employee_id' => $empIt->id,
            'original_salary' => 6000000,
            'final_salary' => 6000000,
            'working_days' => 22,
            'attended_days' => 22,
            'sick_days' => 0,
            'absent_days' => 0,
        ]);
        PayrollDetail::create([
            'payroll_id' => $payroll->id,
            'employee_id' => $empSales->id,
            'original_salary' => 6000000,
            'final_salary' => 6000000,
            'working_days' => 22,
            'attended_days' => 22,
            'sick_days' => 0,
            'absent_days' => 0,
        ]);

        // Attendance
        Attendance::create([
            'employee_id' => $empIt->id,
            'date' => now()->format('Y-m-d'),
            'check_in' => now()->setTime(8, 0),
            'status' => 'present',
        ]);
        Attendance::create([
            'employee_id' => $empSales->id,
            'date' => now()->format('Y-m-d'),
            'check_in' => now()->setTime(8, 5),
            'status' => 'present',
        ]);

        // Leave Requests
        LeaveRequest::create([
            'employee_id' => $empIt->id,
            'leave_type' => 'annual_leave',
            'start_date' => now()->addDays(2)->format('Y-m-d'),
            'end_date' => now()->addDays(3)->format('Y-m-d'),
            'total_days' => 2,
            'reason' => 'Vacation',
            'status' => 'pending',
        ]);
        LeaveRequest::create([
            'employee_id' => $empSales->id,
            'leave_type' => 'annual_leave',
            'start_date' => now()->addDays(4)->format('Y-m-d'),
            'end_date' => now()->addDays(5)->format('Y-m-d'),
            'total_days' => 2,
            'reason' => 'Family',
            'status' => 'pending',
        ]);

        Sanctum::actingAs($admin);

        // 1. Employees paginated by department_id
        $empRes = $this->getJson("/api/v1/employees/all/paginated?row_per_page=10&department_id={$itDept->id}");
        $empRes->assertStatus(200);
        $empIds = collect($empRes->json('data.data'))->pluck('id')->all();
        $this->assertEquals([$empIt->id], $empIds);

        // 2. Payroll details by department_id & position
        $payRes = $this->getJson("/api/v1/payrolls/{$payroll->id}/details?per_page=50&department_id={$itDept->id}");
        $payRes->assertStatus(200);
        $payEmpIds = collect($payRes->json('data.data'))->pluck('employee.id')->all();
        $this->assertEquals([$empIt->id], $payEmpIds);

        $posRes = $this->getJson("/api/v1/payrolls/{$payroll->id}/details?per_page=50&position=Supervisor");
        $posRes->assertStatus(200);
        $posEmpIds = collect($posRes->json('data.data'))->pluck('employee.id')->all();
        $this->assertEquals([$empSales->id], $posEmpIds);

        // 3. Reports (payroll recap export) by department_id
        $repData = app(\App\Interfaces\ReportRepositoryInterface::class)->getPayrollReport([
            'payroll_id' => $payroll->id,
            'department_id' => $itDept->id,
        ], auth()->user());
        $this->assertSame(1, $repData['summary']['total_employees_paid']);
        $this->get("/api/v1/reports/payroll/export?format=pdf&payroll_id={$payroll->id}&department_id={$itDept->id}")
            ->assertStatus(200);

        // 4. Attendance paginated by department_id
        $attRes = $this->getJson("/api/v1/attendances/all/paginated?row_per_page=10&department_id={$salesDept->id}");
        $attRes->assertStatus(200);
        $attEmpIds = collect($attRes->json('data.data'))->pluck('employee.id')->all();
        $this->assertEquals([$empSales->id], $attEmpIds);

        // 5. Leave requests paginated by department_id
        $leaveRes = $this->getJson("/api/v1/leave-requests/all/paginated?row_per_page=10&department_id={$itDept->id}");
        $leaveRes->assertStatus(200);
        $leaveEmpIds = collect($leaveRes->json('data.data'))->pluck('employee.id')->all();
        $this->assertEquals([$empIt->id], $leaveEmpIds);

        // 6. Global Search by department_id
        $searchRes = $this->getJson("/api/v1/search?q=Alpha&department_id={$itDept->id}");
        $searchRes->assertStatus(200);
        $searchEmpTitles = collect($searchRes->json('data.items'))
            ->where('category', 'Employees')
            ->pluck('title')
            ->all();
        $this->assertEquals(['Alpha IT Engineer'], $searchEmpTitles);
    }
}
