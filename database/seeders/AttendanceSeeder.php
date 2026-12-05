<?php

namespace Database\Seeders;

use App\Models\Attendance;
use App\Models\EmployeeProfile;
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class AttendanceSeeder extends Seeder
{
    /**
     * Run the database seeds.
     *
     * NOTE: Simplified to generate minimal data for payroll testing.
     * Only processes first 5,000 employees instead of all 500k.
     */
    public function run(): void
    {
        DB::connection()->disableQueryLog();

        $employeeLimit = 500;

        $this->command->info("Starting attendance seeding for {$employeeLimit} employees (current month)...");
        $this->command->newLine();

        $startTime = microtime(true);
        $totalRecords = 0;

        // Get work days for current month
        $workDays = $this->getWorkDaysInMonth();
        $this->command->info('Work days in month: '.count($workDays));

        // Get limited set of employees for payroll testing
        $employees = EmployeeProfile::limit($employeeLimit)->get();

        $progressBar = $this->command->getOutput()->createProgressBar($employees->count());
        $progressBar->start();

        $attendanceBatch = [];

        foreach ($employees as $employee) {
            foreach ($workDays as $date) {
                // Random attendance status (75% present, 10% sick, 10% permission, 5% absent — shift-based, no late status)
                $rand = rand(1, 100);
                if ($rand <= 75) {
                    $status = 'present';
                } elseif ($rand <= 85) {
                    $status = 'sick';
                } elseif ($rand <= 95) {
                    $status = 'permission';
                } else {
                    $status = 'absent';
                }

                // Generate check-in/check-out times for present (shift-based)
                $checkIn = null;
                $checkOut = null;

                if ($status === 'present') {
                    $startHour = rand(8, 10);
                    $startMin = rand(0, 59);
                    $checkIn = $date.' '.sprintf('%02d:%02d:00', $startHour, $startMin);
                    $checkOut = $date.' '.sprintf('%02d:%02d:00', $startHour + 9, $startMin);
                }

                $attendanceBatch[] = [
                    'employee_id' => $employee->id,
                    'date' => $date,
                    'status' => $status,
                    'check_in' => $checkIn,
                    'check_out' => $checkOut,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];

                // Bulk insert every 1000 records to avoid memory issues
                if (count($attendanceBatch) >= 1000) {
                    DB::table('attendances')->insert($attendanceBatch);
                    $totalRecords += count($attendanceBatch);
                    $attendanceBatch = [];
                }
            }

            $progressBar->advance();
        }

        // Insert remaining records
        if (! empty($attendanceBatch)) {
            DB::table('attendances')->insert($attendanceBatch);
            $totalRecords += count($attendanceBatch);
        }

        $progressBar->finish();
        $this->command->newLine(2);

        $endTime = microtime(true);
        $duration = round($endTime - $startTime, 2);

        $this->command->info("✓ Successfully created {$totalRecords} attendance records!");
        $this->command->info("✓ Employees: {$employees->count()}");
        $this->command->info('✓ Work days: '.count($workDays));
        $this->command->info("✓ Time taken: {$duration} seconds");
        $this->command->info('✓ Average: '.round($totalRecords / $duration, 2).' records/second');
    }

    /**
     * Get all work days (Monday-Saturday, excluding Sunday) in current month
     */
    private function getWorkDaysInMonth(): array
    {
        $workDays = [];
        $month = Carbon::now()->startOfMonth();
        $endOfMonth = Carbon::now()->endOfMonth();
        $currentDate = $month->copy();

        while ($currentDate->lte($endOfMonth)) {
            // Include Monday-Saturday (exclude Sunday only)
            if (! $currentDate->isSunday()) {
                $workDays[] = $currentDate->format('Y-m-d');
            }
            $currentDate->addDay();
        }

        return $workDays;
    }
}
