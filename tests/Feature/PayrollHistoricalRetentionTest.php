<?php

namespace Tests\Feature;

use App\Interfaces\PayrollRepositoryInterface;
use App\Interfaces\ReportRepositoryInterface;
use App\Models\EmployeeProfile;
use App\Models\JobInformation;
use App\Models\Store;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class PayrollHistoricalRetentionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->seed([RoleSeeder::class, PermissionSeeder::class, RolePermissionSeeder::class]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function test_paid_payroll_keeps_deleted_employee_in_recap_detail_and_stats_while_new_payroll_excludes_them(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-20 10:00:00', 'Asia/Jakarta'));

        try {
            $store = Store::create([
                'code' => 'HO-HIST',
                'name' => 'Head Office',
                'brand' => 'Toys City',
                'city' => 'Jakarta',
                'type' => Store::TYPE_HEAD_OFFICE,
                'is_active' => true,
            ]);

            $finance = User::factory()->create(['email' => 'fin-hist@example.com']);
            $finance->syncRoles(['finance']);

            // Employee A (will be deleted after Nov 2026 payroll is paid)
            $userA = User::factory()->create(['name' => 'Siti Historis', 'email' => 'siti-hist@example.com']);
            $userA->syncRoles(['employee']);
            $empA = EmployeeProfile::create([
                'user_id' => $userA->id,
                'code' => 'EMP-HIST-01',
                'identity_number' => '3171555500001111',
                'phone' => '081255551111',
                'date_of_birth' => '1994-01-01',
                'gender' => 'female',
                'place_of_birth' => 'Jakarta',
                'address' => 'Jakarta',
                'city' => 'Jakarta',
                'postal_code' => '10110',
            ]);
            JobInformation::create([
                'employee_id' => $empA->id,
                'store_id' => $store->id,
                'job_title' => 'Accountant',
                'years_experience' => 3,
                'status' => 'active',
                'employment_type' => 'full_time',
                'work_location' => 'office',
                'start_date' => '2025-01-01',
                'monthly_salary' => 8000000,
                'skill_level' => 'senior',
            ]);

            // Employee B (stays active for next month payroll)
            $userB = User::factory()->create(['name' => 'Andi Aktif', 'email' => 'andi-hist@example.com']);
            $userB->syncRoles(['employee']);
            $empB = EmployeeProfile::create([
                'user_id' => $userB->id,
                'code' => 'EMP-HIST-02',
                'identity_number' => '3171555500002222',
                'phone' => '081255552222',
                'date_of_birth' => '1995-01-01',
                'gender' => 'male',
                'place_of_birth' => 'Jakarta',
                'address' => 'Jakarta',
                'city' => 'Jakarta',
                'postal_code' => '10110',
            ]);
            JobInformation::create([
                'employee_id' => $empB->id,
                'store_id' => $store->id,
                'job_title' => 'Staff',
                'years_experience' => 1,
                'status' => 'active',
                'employment_type' => 'full_time',
                'work_location' => 'office',
                'start_date' => '2025-01-01',
                'monthly_salary' => 5000000,
                'skill_level' => 'intermediate',
            ]);

            $payrollRepo = app(PayrollRepositoryInterface::class);
            $novPayroll = $payrollRepo->generatePayroll('2026-11');
            $novPayroll->forceFill(['status' => 'paid', 'payment_date' => '2026-11-28'])->save();

            $statsBefore = $payrollRepo->getPayrollStatistics((string) $novPayroll->id);
            $recapBefore = app(ReportRepositoryInterface::class)->getPayrollReport(['payroll_id' => $novPayroll->id], $finance);
            $this->assertSame(2, $recapBefore['summary']['total_employees_paid']);

            // Soft-delete Employee A (also soft-deletes userA)
            $empA->delete();
            $this->assertSoftDeleted('employee_profiles', ['id' => $empA->id]);
            $this->assertSoftDeleted('users', ['id' => $userA->id]);

            // 1. Rekap Gaji for Nov 2026 STILL includes Siti Historis with same totals and status 'deleted'
            $recapAfter = app(ReportRepositoryInterface::class)->getPayrollReport(['payroll_id' => $novPayroll->id], $finance);
            $this->assertSame(2, $recapAfter['summary']['total_employees_paid']);
            $this->assertEquals($recapBefore['summary']['total_net_salary'], $recapAfter['summary']['total_net_salary']);
            $sitiRow = collect($recapAfter['employees'])->firstWhere('employee_id', $empA->id);
            $this->assertNotNull($sitiRow);
            $this->assertSame('Siti Historis', $sitiRow['name']);
            $this->assertSame('deleted', $sitiRow['employee_account_status']);

            // 2. Payroll Detail endpoint & statistics STILL include Siti Historis
            Sanctum::actingAs($finance);
            $detailRes = $this->getJson("/api/v1/payrolls/{$novPayroll->id}/details?row_per_page=50")->assertOk();
            $this->assertCount(2, $detailRes->json('data.data'));
            $sitiDetail = collect($detailRes->json('data.data'))->firstWhere('employee_id', $empA->id);
            $this->assertNotNull($sitiDetail);
            $this->assertSame('Siti Historis', $sitiDetail['employee_name']);
            $this->assertSame('deleted', $sitiDetail['employee_account_status']);

            cache()->flush();
            $statsAfter = $payrollRepo->getPayrollStatistics((string) $novPayroll->id);
            $this->assertSame($statsBefore['total_employees'], $statsAfter['total_employees']);
            $this->assertEquals($statsBefore['total_amount'], $statsAfter['total_amount']);

            // 3. Generating a NEW payroll (Dec 2026) excludes deleted Employee A
            $decPayroll = $payrollRepo->generatePayroll('2026-12');
            $decEmployeeIds = $decPayroll->payrollDetails()->pluck('employee_id')->all();
            $this->assertNotContains($empA->id, $decEmployeeIds);
            $this->assertContains($empB->id, $decEmployeeIds);
        } finally {
            Carbon::setTestNow();
        }
    }
}
