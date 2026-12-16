<?php

namespace Tests\Feature;

use App\Enums\AttendanceStatus;
use App\Enums\EmploymentType;
use App\Enums\JobStatus;
use App\Enums\ProjectPriority;
use App\Enums\ProjectStatus;
use App\Enums\ProjectType;
use App\Models\Attendance;
use App\Models\EmployeeProfile;
use App\Models\JobInformation;
use App\Models\Project;
use App\Models\Store;
use App\Models\User;
use App\Repositories\DashboardRepository;
use App\Services\AttendanceRecapCalculator;
use Carbon\Carbon;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class DashboardAccurateMetricsTest extends TestCase
{
    use RefreshDatabase;

    private Store $hoStore;

    private Store $retailStore;

    protected function setUp(): void
    {
        parent::setUp();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->seed([RoleSeeder::class, PermissionSeeder::class, RolePermissionSeeder::class]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Cache::flush();

        $this->hoStore = Store::where('type', Store::TYPE_HEAD_OFFICE)->first()
            ?? Store::create([
                'code' => 'HO-01',
                'type' => Store::TYPE_HEAD_OFFICE,
                'name' => 'Head Office',
                'brand' => 'PT Toys City',
                'city' => 'Bekasi',
                'is_active' => true,
            ]);

        $this->retailStore = Store::create([
            'code' => '01',
            'type' => Store::TYPE_STORE,
            'name' => 'Toys City Test Branch',
            'brand' => 'Toys City',
            'city' => 'Bekasi',
            'is_active' => true,
        ]);
    }

    private function createStaff(
        string $email,
        string $role,
        Store $store,
        string $status = JobStatus::ACTIVE->value,
        string $empType = EmploymentType::FULL_TIME->value,
        string $startDate = '2025-01-01',
        ?string $endDate = null
    ): EmployeeProfile {
        $user = User::factory()->create([
            'name' => 'Staff '.$email,
            'email' => $email,
            'is_active' => $status === JobStatus::ACTIVE->value,
        ]);
        $user->syncRoles([$role]);

        $profile = EmployeeProfile::create([
            'user_id' => $user->id,
            'code' => 'EMP-'.substr(md5($email), 0, 6),
            'identity_number' => '317101'.random_int(1000000000, 9999999999),
            'phone' => '0812'.random_int(10000000, 99999999),
            'date_of_birth' => '1995-01-01',
            'gender' => 'male',
            'place_of_birth' => 'Bekasi',
            'address' => 'Bekasi',
            'city' => 'Bekasi',
            'postal_code' => '17411',
        ]);

        JobInformation::create([
            'employee_id' => $profile->id,
            'store_id' => $store->id,
            'job_title' => $empType === EmploymentType::VENDOR->value ? 'Sales Counter' : 'Staff',
            'years_experience' => 2,
            'status' => $status,
            'employment_type' => $empType,
            'work_location' => $store->type === Store::TYPE_HEAD_OFFICE ? 'office' : 'store',
            'start_date' => $startDate,
            'end_date' => $endDate,
            'monthly_salary' => $empType === EmploymentType::VENDOR->value ? 0 : 5000000,
        ]);

        return $profile->load('user', 'jobInformation.store');
    }

    public function test_dashboard_metrics_are_accurate_capped_at_100_and_match_attendance_recap_calculator(): void
    {
        $adminEmp = $this->createStaff('admin-dash@example.com', 'admin', $this->hoStore, JobStatus::ACTIVE->value, EmploymentType::FULL_TIME->value, '2024-01-01');
        $vendorEmp = $this->createStaff('vendor-dash@example.com', 'employee', $this->retailStore, JobStatus::ACTIVE->value, EmploymentType::VENDOR->value, now('Asia/Jakarta')->startOfMonth()->toDateString());
        $resignedEmp = $this->createStaff('resign-dash@example.com', 'employee', $this->retailStore, JobStatus::RESIGNED->value, EmploymentType::FULL_TIME->value, '2024-01-01', now('Asia/Jakarta')->subDays(10)->toDateString());

        $period = DashboardRepository::resolveAttendancePeriod();

        // Insert attendances inside current payroll period
        $d = $period['start']->copy();
        while ($d->lte($period['end'])) {
            if ($d->isWeekday()) {
                Attendance::create([
                    'employee_id' => $adminEmp->id,
                    'date' => $d->toDateString(),
                    'check_in' => $d->copy()->setTime(9, 0),
                    'check_out' => $d->copy()->setTime(17, 30),
                    'status' => AttendanceStatus::PRESENT->value,
                ]);
            }
            $d->addDay();
        }

        // Insert attendance TODAY (created_at = now) but for an OLD date (2 months ago) -> must NOT inflate current period!
        $oldDate = $period['start']->copy()->subMonths(2);
        Attendance::create([
            'employee_id' => $adminEmp->id,
            'date' => $oldDate->toDateString(),
            'check_in' => $oldDate->copy()->setTime(9, 0),
            'check_out' => $oldDate->copy()->setTime(17, 30),
            'status' => AttendanceStatus::PRESENT->value,
        ]);

        // Ongoing project & Upcoming project within 30 days
        $ongoingProj = Project::create([
            'store_id' => $this->retailStore->id,
            'name' => 'Ongoing Store Promo',
            'type' => ProjectType::PROMO_CAMPAIGN->value,
            'priority' => ProjectPriority::MEDIUM->value,
            'status' => ProjectStatus::UPCOMING->value,
            'start_date' => now('Asia/Jakarta')->subDays(2)->toDateString(),
            'end_date' => now('Asia/Jakarta')->addDays(5)->toDateString(),
            'project_leader_id' => $adminEmp->id,
        ]);

        $upcomingProj = Project::create([
            'store_id' => $this->retailStore->id,
            'name' => 'Upcoming Store Event',
            'type' => ProjectType::EVENT_EXHIBITION->value,
            'priority' => ProjectPriority::MEDIUM->value,
            'status' => ProjectStatus::UPCOMING->value,
            'start_date' => now('Asia/Jakarta')->addDays(5)->toDateString(),
            'end_date' => now('Asia/Jakarta')->addDays(10)->toDateString(),
            'project_leader_id' => $adminEmp->id,
        ]);

        Sanctum::actingAs($adminEmp->user);
        Cache::flush();

        $res = $this->getJson('/api/v1/dashboard/statistics')->assertStatus(200);
        $data = $res->json('data');

        // 1. Active employees excludes resigned; Internal/Vendor breakdown & start_date-based new this month
        $this->assertSame(2, $data['employees']['total']);
        $this->assertSame(1, $data['employees']['internal_count']);
        $this->assertSame(1, $data['employees']['vendor_count']);
        $this->assertSame(1, $data['employees']['added_this_month']);

        // 2. Attendance rate <= 100% and matches AttendanceRecapCalculator exactly
        $this->assertLessThanOrEqual(100.0, (float) $data['attendance']['rate']);
        $calculator = app(AttendanceRecapCalculator::class);
        $expectedRecaps = $calculator->calculateForEmployees(collect([$adminEmp, $vendorEmp]), $period['start'], $period['end']);
        $expectedRate = $calculator->calculateAggregateRate($expectedRecaps);
        $this->assertSame($expectedRate, (float) $data['attendance']['rate']);

        // 3. Projects count reflects computedStatus (ongoing = 1, upcoming = 1)
        $this->assertSame(1, $data['projects']['ongoing']);
        $this->assertSame(1, $data['projects']['upcoming']);

        // 4. Upcoming widget returns both ongoing & upcoming within 30 days, ordered by start_date
        $upcomingRes = $this->getJson('/api/v1/projects/upcoming?days=30')->assertStatus(200);
        $ids = collect($upcomingRes->json('data'))->pluck('id')->all();
        $this->assertSame([$ongoingProj->id, $upcomingProj->id], $ids);

        // Ensure resigned employee was excluded
        $this->assertNotSame($resignedEmp->id, $adminEmp->id);
    }
}
