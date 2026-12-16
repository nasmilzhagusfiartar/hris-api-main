<?php

namespace Tests\Feature;

use App\Enums\EmploymentType;
use App\Enums\JobStatus;
use App\Models\EmployeeProfile;
use App\Models\JobInformation;
use App\Models\Payroll;
use App\Models\PayrollDetail;
use App\Models\Store;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class PayrollDashboardStatisticsTest extends TestCase
{
    use RefreshDatabase;

    public function test_payroll_statistics_reflects_latest_16_15_period_draft_count_paid_this_year_and_excludes_soft_deleted(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->seed([RoleSeeder::class, PermissionSeeder::class, RolePermissionSeeder::class]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $finance = User::factory()->create(['email' => 'fin-stats@example.com', 'is_active' => true]);
        $finance->syncRoles(['finance']);
        Sanctum::actingAs($finance);

        $store = Store::create([
            'code' => 'PR-01',
            'type' => Store::TYPE_STORE,
            'name' => 'Toys City Payroll Test',
            'brand' => 'Toys City',
            'city' => 'Bekasi',
            'is_active' => true,
        ]);

        $empUser = User::factory()->create(['name' => 'Staff Payroll', 'email' => 'emp-pr@example.com', 'is_active' => true]);
        $empUser->syncRoles(['employee']);
        $emp = EmployeeProfile::create([
            'user_id' => $empUser->id,
            'code' => 'EMP-PR-01',
            'identity_number' => '3171090909900001',
            'phone' => '081200090001',
            'date_of_birth' => '1994-01-01',
            'gender' => 'male',
            'place_of_birth' => 'Bekasi',
            'address' => 'Bekasi',
            'city' => 'Bekasi',
            'postal_code' => '17411',
        ]);
        JobInformation::create([
            'employee_id' => $emp->id,
            'store_id' => $store->id,
            'job_title' => 'Kasir',
            'years_experience' => 2,
            'status' => JobStatus::ACTIVE->value,
            'employment_type' => EmploymentType::FULL_TIME->value,
            'work_location' => 'store',
            'start_date' => '2024-01-01',
            'monthly_salary' => 5500000,
        ]);

        $year = now('Asia/Jakarta')->year;

        // 1. Paid payroll (16 Oct - 15 Nov)
        $paidPayroll = Payroll::create([
            'salary_month' => "{$year}-11-01",
            'period_start' => "{$year}-10-16",
            'period_end' => "{$year}-11-15",
            'status' => Payroll::STATUS_PAID,
            'pay_date' => "{$year}-11-25",
        ]);
        PayrollDetail::create([
            'payroll_id' => $paidPayroll->id,
            'employee_id' => $emp->id,
            'original_salary' => 5500000,
            'final_salary' => 5200000,
            'working_days' => 26,
            'attended_days' => 25,
            'absent_days' => 1,
            'deduction_amount' => 300000,
        ]);

        // 2. Latest Draft payroll (16 Nov - 15 Dec)
        $draftPayroll = Payroll::create([
            'salary_month' => "{$year}-12-01",
            'period_start' => "{$year}-11-16",
            'period_end' => "{$year}-12-15",
            'status' => Payroll::STATUS_DRAFT,
        ]);
        PayrollDetail::create([
            'payroll_id' => $draftPayroll->id,
            'employee_id' => $emp->id,
            'original_salary' => 5500000,
            'final_salary' => 5500000,
            'working_days' => 26,
            'attended_days' => 26,
            'absent_days' => 0,
            'deduction_amount' => 0,
        ]);

        // 3. Soft-deleted draft payroll -> must NOT be counted
        $deletedPayroll = Payroll::create([
            'salary_month' => "{$year}-09-01",
            'period_start' => "{$year}-08-16",
            'period_end' => "{$year}-09-15",
            'status' => Payroll::STATUS_DRAFT,
        ]);
        $deletedPayroll->delete();

        $res = $this->getJson('/api/v1/payrolls/statistics')->assertStatus(200);
        $data = $res->json('data');

        $this->assertArrayNotHasKey('salary_change', $data);
        $this->assertSame($draftPayroll->id, $data['latest_payroll']['id']);
        $this->assertSame("16 Nov – 15 Dec {$year}", $data['latest_payroll']['period_label']);
        $this->assertSame('draft', $data['latest_payroll']['status']);
        $this->assertEquals(5500000, $data['latest_payroll']['total_amount']);
        $this->assertSame(1, $data['latest_payroll']['employee_count']);
        $this->assertSame(1, $data['draft_payrolls']);
        $this->assertSame(1, $data['paid_this_year']['count']);
        $this->assertEquals(5200000, $data['paid_this_year']['total_amount']);
    }
}
