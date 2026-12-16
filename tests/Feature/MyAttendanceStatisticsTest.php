<?php

namespace Tests\Feature;

use App\Models\Attendance;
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

class MyAttendanceStatisticsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->seed([RoleSeeder::class, PermissionSeeder::class, RolePermissionSeeder::class]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function test_my_attendance_statistics_returns_null_average_hours_without_data_and_computes_real_average(): void
    {
        $store = Store::create([
            'name' => 'Store Att Test',
            'code' => 'SAT-01',
            'brand' => 'HIP',
            'type' => Store::TYPE_STORE,
            'city' => 'Jakarta',
            'is_active' => true,
        ]);

        $user = User::factory()->create(['is_active' => true]);
        $user->syncRoles(['employee']);

        $emp = EmployeeProfile::create([
            'user_id' => $user->id,
            'code' => 'EMP-ATT-0001',
            'identity_number' => '3171000000008801',
            'phone' => '081288001122',
            'date_of_birth' => '1994-01-01',
            'gender' => 'female',
            'place_of_birth' => 'Jakarta',
            'address' => 'Jl. Att',
            'city' => 'Jakarta',
            'postal_code' => '10110',
        ]);

        JobInformation::create([
            'employee_id' => $emp->id,
            'job_title' => 'Cashier',
            'store_id' => $store->id,
            'years_experience' => 1,
            'status' => 'active',
            'employment_type' => 'full_time',
            'work_location' => 'store',
            'start_date' => '2024-01-01',
            'monthly_salary' => 5000000,
            'skill_level' => 'intermediate',
        ]);

        Sanctum::actingAs($user);

        // 1. No attendance records this month -> average_hours must be null, leave_balance = 12
        $emptyRes = $this->getJson('/api/v1/my-attendance-statistics')->assertStatus(200);
        $this->assertSame(0, $emptyRes->json('data.present_days'));
        $this->assertNull($emptyRes->json('data.average_hours'));
        $this->assertSame(12, $emptyRes->json('data.leave_balance'));

        // 2. Add 2 complete attendance days (8h and 9h => avg 8.5h) + 1 incomplete day (no check_out, ignored for avg)
        // Use dates inside BOTH the current 16-15 payroll period and current calendar month
        $today = now('Asia/Jakarta')->startOfDay();
        $baseDay = $today->day >= 16 ? $today->copy()->day(16) : $today->copy()->startOfMonth();
        $d1 = $baseDay->toDateString();
        $d2 = $baseDay->copy()->addDay()->toDateString();
        $d3 = $baseDay->copy()->addDays(2)->toDateString();

        Attendance::create([
            'employee_id' => $emp->id,
            'date' => $d1,
            'check_in' => "{$d1} 08:00:00",
            'check_out' => "{$d1} 16:00:00",
            'status' => 'present',
        ]);
        Attendance::create([
            'employee_id' => $emp->id,
            'date' => $d2,
            'check_in' => "{$d2} 08:00:00",
            'check_out' => "{$d2} 17:00:00",
            'status' => 'present',
        ]);
        Attendance::create([
            'employee_id' => $emp->id,
            'date' => $d3,
            'check_in' => "{$d3} 08:30:00",
            'check_out' => null,
            'status' => 'present',
        ]);

        // Add 2 days approved annual leave this year -> leave_balance = 10
        LeaveRequest::create([
            'employee_id' => $emp->id,
            'leave_type' => 'annual_leave',
            'start_date' => now()->addDays(5)->toDateString(),
            'end_date' => now()->addDays(6)->toDateString(),
            'total_days' => 2,
            'reason' => 'Family vacation',
            'status' => 'approved',
        ]);

        $res = $this->getJson('/api/v1/my-attendance-statistics')->assertStatus(200);
        $this->assertSame(3, $res->json('data.present_days'));
        $this->assertEquals(8.5, $res->json('data.average_hours'));
        $this->assertSame(10, $res->json('data.leave_balance'));

        // Dashboard /dashboard/my-statistics returns matching total_hours_worked (8+9=17h) and leave_balance (10)
        $dashRes = $this->getJson('/api/v1/dashboard/my-statistics')->assertStatus(200);
        $this->assertEquals(17.0, $dashRes->json('data.total_hours_worked'));
        $this->assertSame(10, $dashRes->json('data.leave_balance'));
        $this->assertTrue($dashRes->json('data.leave_eligible'));
    }
}
