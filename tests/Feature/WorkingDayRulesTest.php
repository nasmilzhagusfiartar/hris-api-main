<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\EmployeeProfile;
use App\Models\JobInformation;
use App\Models\LeaveRequest;
use App\Models\Store;
use App\Models\User;
use App\Services\AttendanceRecapCalculator;
use App\Services\LeaveBalanceService;
use App\Services\WeeklyAttendanceService;
use App\Services\WorkingDayCalculator;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class WorkingDayRulesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'employee', 'guard_name' => 'sanctum']);
    }

    private function createEmployeeWithStore(string $code, string $workLocation, ?string $storeType, string $startDate = '2024-01-01'): EmployeeProfile
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole('employee');

        $store = null;
        if ($storeType !== null) {
            $store = Store::create([
                'name' => 'Loc '.$code,
                'code' => 'LOC-'.$code,
                'brand' => 'Toys City',
                'city' => 'Jakarta',
                'type' => $storeType,
                'is_active' => true,
            ]);
        }

        $profile = EmployeeProfile::create([
            'user_id' => $user->id,
            'code' => $code,
            'identity_number' => '3174'.str_pad((string) $user->id, 12, '0', STR_PAD_LEFT),
            'phone' => '08120000'.str_pad((string) $user->id, 4, '0', STR_PAD_LEFT),
            'date_of_birth' => '1995-01-01',
            'gender' => 'male',
            'hobby' => 'Reading',
            'place_of_birth' => 'Jakarta',
            'address' => 'Jl. Test',
            'city' => 'Jakarta',
            'postal_code' => '12345',
        ]);

        JobInformation::create([
            'employee_id' => $profile->id,
            'store_id' => $store?->id,
            'job_title' => 'Staff',
            'years_experience' => 2,
            'employment_type' => 'full_time',
            'work_location' => $workLocation,
            'start_date' => $startDate,
            'monthly_salary' => 5000000,
            'status' => 'active',
            'skill_level' => 'intermediate',
        ]);

        return $profile->fresh(['user', 'jobInformation.store']);
    }

    public function test_office_vs_store_and_event_working_days_and_alfa_rules(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-20 10:00:00'));

        try {
            $office = $this->createEmployeeWithStore('OFF01', 'office', 'head_office');
            $store = $this->createEmployeeWithStore('STR01', 'store', 'store');
            $event = $this->createEmployeeWithStore('EVT01', 'event', 'event');
            $newHireStore = $this->createEmployeeWithStore('NEW01', 'store', 'store', '2026-12-01');

            // 14 Nov 2026 .. 14 Dec 2026 = 31 calendar days
            // Mon–Fri in 14 Nov..14 Dec 2026: 16-20(5), 23-27(5), 30-4(5), 7-11(5), 14(1) = 21 days
            $start = Carbon::parse('2026-11-14');
            $end = Carbon::parse('2026-12-14');

            // Store staff: present 24 days + 1 approved annual leave = 25 covered -> Alfa = 26 - 25 = 1
            for ($i = 0; $i < 24; $i++) {
                $d = $start->copy()->addDays($i);
                Attendance::create([
                    'employee_id' => $store->id,
                    'date' => $d->toDateString(),
                    'check_in' => $d->copy()->setTime(9, 0),
                    'check_out' => $d->copy()->setTime(18, 0),
                    'status' => 'present',
                ]);
            }
            LeaveRequest::create([
                'employee_id' => $store->id,
                'leave_type' => 'annual_leave',
                'start_date' => '2026-12-10',
                'end_date' => '2026-12-10',
                'total_days' => 1,
                'reason' => 'Personal',
                'status' => 'approved',
            ]);

            // Event staff: present 26 days -> Alfa = 0 (31 days -> 26 working days, NOT 31)
            for ($i = 0; $i < 26; $i++) {
                $d = $start->copy()->addDays($i);
                Attendance::create([
                    'employee_id' => $event->id,
                    'date' => $d->toDateString(),
                    'check_in' => $d->copy()->setTime(10, 0),
                    'check_out' => $d->copy()->setTime(19, 0),
                    'status' => 'present',
                ]);
            }

            /** @var AttendanceRecapCalculator $calc */
            $calc = app(AttendanceRecapCalculator::class);
            $res = $calc->calculateForEmployees(collect([$office, $store, $event, $newHireStore]), $start, $end);

            // Office: 21 Mon-Fri working days, 0 attendance -> 21 Alfa
            $this->assertSame('office', $res[$office->id]['schedule_type']);
            $this->assertSame(21, $res[$office->id]['working_days']);
            $this->assertSame(21, $res[$office->id]['absent_days']);

            // Store: 31 - ceil(31/7) = 26 working days; 24 present + 1 leave -> 1 Alfa
            $this->assertSame('shift', $res[$store->id]['schedule_type']);
            $this->assertSame(26, $res[$store->id]['working_days']);
            $this->assertSame(24, $res[$store->id]['present_days']);
            $this->assertSame(1, $res[$store->id]['leave_days']);
            $this->assertSame(1, $res[$store->id]['absent_days']);

            // Event: same as Store -> 26 working days, 26 present -> 0 Alfa
            $this->assertSame('shift', $res[$event->id]['schedule_type']);
            $this->assertSame(26, $res[$event->id]['working_days']);
            $this->assertSame(26, $res[$event->id]['present_days']);
            $this->assertSame(0, $res[$event->id]['absent_days']);

            // New hire starting 1 Dec 2026 .. 14 Dec 2026 = 14 calendar days -> 14 - ceil(14/7) = 12 working days
            $this->assertSame(12, $res[$newHireStore->id]['working_days']);
            $this->assertSame(12, $res[$newHireStore->id]['absent_days']);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_shift_staff_seven_calendar_days_leave_deducts_six_days(): void
    {
        $store = $this->createEmployeeWithStore('STR02', 'store', 'store', '2024-01-01');
        $office = $this->createEmployeeWithStore('OFF02', 'office', 'head_office', '2024-01-01');

        /** @var WorkingDayCalculator $wdCalc */
        $wdCalc = app(WorkingDayCalculator::class);
        /** @var LeaveBalanceService $leaveService */
        $leaveService = app(LeaveBalanceService::class);

        // Mon 7 Dec .. Sun 13 Dec 2026 (7 calendar days)
        $start = Carbon::parse('2026-12-07');
        $end = Carbon::parse('2026-12-13');

        // Shift: 7 - ceil(7/7) = 6 days
        $this->assertSame(6, $wdCalc->countLeaveDays($store, $start, $end));
        $this->assertSame(6, $leaveService->countWorkingDays($store, $start, $end));

        // Office: Mon-Fri = 5 days
        $this->assertSame(5, $wdCalc->countLeaveDays($office, $start, $end));
        $this->assertSame(5, $leaveService->countWorkingDays($office, $start, $end));

        // Short leave (2 days) for shift staff -> 2 days (not 1)
        $this->assertSame(2, $wdCalc->countLeaveDays($store, Carbon::parse('2026-12-07'), Carbon::parse('2026-12-08')));
    }

    public function test_weekly_attendance_for_shift_staff_uses_off_or_absent_not_absent(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-13 18:00:00', 'Asia/Jakarta'));

        try {
            $store = $this->createEmployeeWithStore('STR03', 'store', 'store');
            $office = $this->createEmployeeWithStore('OFF03', 'office', 'head_office');

            // Present Mon-Fri for store staff (5 days), no attendance Sat-Sun
            foreach (['2026-12-07', '2026-12-08', '2026-12-09', '2026-12-10', '2026-12-11'] as $date) {
                Attendance::create([
                    'employee_id' => $store->id,
                    'date' => $date,
                    'check_in' => $date.' 09:00:00',
                    'check_out' => $date.' 18:00:00',
                    'status' => 'present',
                ]);
            }

            /** @var WeeklyAttendanceService $weekly */
            $weekly = app(WeeklyAttendanceService::class);

            $storeWeekly = $weekly->getMyWeekly($store->user, '2026-12-07');
            $storeRow = $storeWeekly['rows'][0];
            $this->assertSame('shift', $storeRow['schedule_type']);
            $this->assertSame(6, $storeRow['expected_working_days']);
            $this->assertSame(5, $storeRow['summary']['present']);
            $this->assertSame(0, $storeRow['summary']['absent']);
            $this->assertSame(2, $storeRow['summary']['off_or_absent']);

            $officeWeekly = $weekly->getMyWeekly($office->user, '2026-12-07');
            $officeRow = $officeWeekly['rows'][0];
            $this->assertSame('office', $officeRow['schedule_type']);
            $this->assertSame(5, $officeRow['expected_working_days']);
            $this->assertSame(5, $officeRow['summary']['absent']);
            $this->assertSame(2, $officeRow['summary']['non_working']);
        } finally {
            Carbon::setTestNow();
        }
    }
}
