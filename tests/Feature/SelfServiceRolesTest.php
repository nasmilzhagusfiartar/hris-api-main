<?php

namespace Tests\Feature;

use App\Enums\EmploymentType;
use App\Enums\JobStatus;
use App\Enums\LeaveType;
use App\Enums\WorkLocation;
use App\Models\EmployeeProfile;
use App\Models\JobInformation;
use App\Models\Payroll;
use App\Models\PayrollDetail;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SelfServiceRolesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['mfa.enabled' => false]);

        $this->seed(RoleSeeder::class);
        $this->seed(PermissionSeeder::class);
        $this->seed(RolePermissionSeeder::class);
    }

    private function createUserWithEmployeeProfile(string $role, bool $isVendor = false): array
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        $employee = EmployeeProfile::create([
            'user_id' => $user->id,
            'code' => 'EMP-'.strtoupper(substr($role, 0, 3)).'-'.$user->id,
            'identity_number' => '3201'.str_pad((string) $user->id, 12, '0', STR_PAD_LEFT),
            'phone' => '081234567890',
            'date_of_birth' => '1994-05-15',
            'gender' => 'male',
            'hobby' => 'Reading',
            'place_of_birth' => 'Jakarta',
            'address' => 'Jl. Sudirman No. 1',
            'city' => 'Jakarta',
            'postal_code' => '10220',
            'status' => JobStatus::ACTIVE->value,
        ]);

        JobInformation::create([
            'employee_id' => $employee->id,
            'job_title' => ucfirst($role).' Staff',
            'team_id' => null,
            'years_experience' => 2,
            'status' => JobStatus::ACTIVE->value,
            'employment_type' => $isVendor ? EmploymentType::VENDOR->value : EmploymentType::FULL_TIME->value,
            'work_location' => WorkLocation::OFFICE->value,
            'start_date' => now()->subYear()->toDateString(),
            'monthly_salary' => $isVendor ? 0 : 7500000,
            'skill_level' => 'intermediate',
            'vendor_name' => $isVendor ? 'PT Vendor Test' : null,
        ]);

        return [$user->fresh(['roles', 'employeeProfile.jobInformation']), $employee];
    }

    public function test_all_employee_roles_can_use_full_self_service_suite(): void
    {
        $payroll = Payroll::create([
            'salary_month' => now()->startOfMonth()->toDateString(),
            'period_start' => now()->subMonth()->day(16)->toDateString(),
            'period_end' => now()->day(15)->toDateString(),
            'status' => 'paid',
            'payment_date' => now()->toDateString(),
        ]);

        foreach (['employee', 'hr', 'finance', 'manager', 'admin'] as $role) {
            [$user, $employee] = $this->createUserWithEmployeeProfile($role);

            $detail = PayrollDetail::create([
                'payroll_id' => $payroll->id,
                'employee_id' => $employee->id,
                'original_salary' => 7500000,
                'final_salary' => 7500000,
                'working_days' => 22,
                'attended_days' => 22,
                'deduction_amount' => 0,
            ]);

            Sanctum::actingAs($user);

            // 1. Clock In & Clock Out + Attendance self-service
            \Illuminate\Support\Facades\Storage::fake('local');
            $this->post('/api/v1/attendances/check-in', [
                'check_in_lat' => -6.2088,
                'check_in_long' => 106.8456,
                'photo' => \Illuminate\Http\UploadedFile::fake()->image('in.jpg', 320, 240),
            ], ['Accept' => 'application/json'])->assertStatus(201);

            $this->getJson('/api/v1/attendances/last-attendance')->assertStatus(200);
            $this->getJson('/api/v1/my-attendances')->assertStatus(200);
            $this->getJson('/api/v1/my-attendance-statistics')->assertStatus(200);

            $this->post('/api/v1/attendances/check-out', [
                'check_out_lat' => -6.2088,
                'check_out_long' => 106.8456,
                'photo' => \Illuminate\Http\UploadedFile::fake()->image('out.jpg', 320, 240),
            ], ['Accept' => 'application/json'])->assertStatus(200);

            // 2. My Leave Requests (create + list) — pick upcoming Monday–Tuesday so it always falls on Head Office working days
            $leaveStart = now()->next(\Carbon\Carbon::MONDAY);
            $this->postJson('/api/v1/leave-requests', [
                'leave_type' => LeaveType::ANNUAL_LEAVE->value,
                'start_date' => $leaveStart->toDateString(),
                'end_date' => $leaveStart->copy()->addDay()->toDateString(),
                'total_days' => 2,
                'reason' => "Self-service leave test for {$role}",
                'emergency_contact' => '081234567899',
            ])->assertStatus(201);

            $this->getJson('/api/v1/my-leave-requests')->assertStatus(200);

            // 3. My Payslips (list + detail + PDF download)
            $this->getJson('/api/v1/my-payslips')
                ->assertStatus(200)
                ->assertJsonPath('data.meta.total', 1);

            $this->getJson("/api/v1/my-payslips/{$detail->id}")
                ->assertStatus(200);

            $pdfRes = $this->get("/api/v1/my-payslips/{$detail->id}/download");
            $pdfRes->assertStatus(200);
            $this->assertStringStartsWith('%PDF-', $pdfRes->getContent());

            // 4. My Profile (view; self PDF export disabled -> 404)
            $this->getJson('/api/v1/my-profile')->assertStatus(200);
            $this->get('/api/v1/my-profile/export-pdf')->assertStatus(404);

            // 5. My Team (disabled by FEATURE_TEAMS=false -> 404)
            $this->getJson('/api/v1/my-team')->assertStatus(404);
        }
    }

    public function test_security_role_has_no_attendance_but_keeps_other_self_service(): void
    {
        [$security] = $this->createUserWithEmployeeProfile('security');
        Sanctum::actingAs($security);

        // Attendance endpoints must remain forbidden (403)
        $this->postJson('/api/v1/attendances/check-in', [
            'check_in_lat' => -6.2088,
            'check_in_long' => 106.8456,
        ])->assertStatus(403);
        $this->postJson('/api/v1/attendances/check-out', [
            'check_out_lat' => -6.2088,
            'check_out_long' => 106.8456,
        ])->assertStatus(403);
        $this->getJson('/api/v1/my-attendances')->assertStatus(403);
        $this->getJson('/api/v1/my-attendance-statistics')->assertStatus(403);
        $this->getJson('/api/v1/attendances/last-attendance')->assertStatus(403);

        // Non-attendance self-service works
        $this->getJson('/api/v1/my-leave-requests')->assertStatus(200);
        $this->getJson('/api/v1/my-payslips')->assertStatus(200);
        $this->getJson('/api/v1/my-profile')->assertStatus(200);
        $this->getJson('/api/v1/my-team')->assertStatus(404);
    }

    public function test_vendor_employee_can_clock_in_but_is_blocked_from_payslips_and_leave(): void
    {
        [$vendor] = $this->createUserWithEmployeeProfile('employee', true);
        Sanctum::actingAs($vendor);

        \Illuminate\Support\Facades\Storage::fake('local');
        $this->post('/api/v1/attendances/check-in', [
            'check_in_lat' => -6.2088,
            'check_in_long' => 106.8456,
            'photo' => \Illuminate\Http\UploadedFile::fake()->image('vendor-in.jpg', 320, 240),
        ], ['Accept' => 'application/json'])->assertStatus(201);
        $this->getJson('/api/v1/my-attendances')->assertStatus(200);

        $this->getJson('/api/v1/my-payslips')->assertStatus(403);
        $this->getJson('/api/v1/my-leave-requests')->assertStatus(200);
        $this->postJson('/api/v1/leave-requests', [
            'leave_type' => LeaveType::SICK_LEAVE->value,
            'start_date' => now()->addDays(2)->toDateString(),
            'end_date' => now()->addDays(3)->toDateString(),
            'total_days' => 2,
            'reason' => 'Vendor sick leave allowed',
        ])->assertStatus(201);
    }

    public function test_super_admin_without_employee_profile_handles_self_service_safely(): void
    {
        $superAdmin = User::factory()->create();
        $superAdmin->assignRole('super-admin');
        Sanctum::actingAs($superAdmin);

        $this->getJson('/api/v1/my-attendances')->assertStatus(200);
        $this->getJson('/api/v1/my-attendance-statistics')->assertStatus(200);
        $this->getJson('/api/v1/my-leave-requests')->assertStatus(200);
        $this->getJson('/api/v1/my-payslips')->assertStatus(200)->assertJsonPath('data.meta.total', 0);

        // Must return 422 (not 500) when super-admin has no employee profile
        $this->postJson('/api/v1/attendances/check-in', [
            'check_in_lat' => -6.2088,
            'check_in_long' => 106.8456,
        ])->assertStatus(422);
    }
}
