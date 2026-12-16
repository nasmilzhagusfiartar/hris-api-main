<?php

namespace App\Console\Commands;

use App\Enums\AccountType;
use App\Enums\AttendanceStatus;
use App\Enums\BankName;
use App\Enums\EducationLevel;
use App\Enums\EmploymentType;
use App\Enums\Gender;
use App\Enums\JobStatus;
use App\Enums\LeaveType;
use App\Enums\ProjectPriority;
use App\Enums\ProjectStatus;
use App\Enums\ProjectType;
use App\Enums\SkillLevel;
use App\Enums\WorkLocation;
use App\Models\LeaveRequest;
use App\Models\Payroll;
use App\Models\ProfileChangeRequest;
use App\Models\Store;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class CheckEnumsCommand extends Command
{
    protected $signature = 'data:check-enums';

    protected $description = 'Read-only audit of enum-backed columns across main tables to detect out-of-range values';

    public function handle(): int
    {
        $checks = [
            ['table' => 'projects', 'column' => 'type', 'allowed' => array_column(ProjectType::cases(), 'value')],
            ['table' => 'projects', 'column' => 'status', 'allowed' => array_column(ProjectStatus::cases(), 'value')],
            ['table' => 'projects', 'column' => 'priority', 'allowed' => array_column(ProjectPriority::cases(), 'value')],
            ['table' => 'job_information', 'column' => 'status', 'allowed' => array_column(JobStatus::cases(), 'value')],
            ['table' => 'job_information', 'column' => 'employment_type', 'allowed' => array_column(EmploymentType::cases(), 'value')],
            ['table' => 'job_information', 'column' => 'work_location', 'allowed' => array_column(WorkLocation::cases(), 'value')],
            ['table' => 'job_information', 'column' => 'skill_level', 'allowed' => array_column(SkillLevel::cases(), 'value')],
            ['table' => 'employee_profiles', 'column' => 'gender', 'allowed' => array_column(Gender::cases(), 'value')],
            ['table' => 'bank_information', 'column' => 'bank_name', 'allowed' => array_column(BankName::cases(), 'value')],
            ['table' => 'bank_information', 'column' => 'account_type', 'allowed' => array_column(AccountType::cases(), 'value')],
            ['table' => 'employee_educations', 'column' => 'level', 'allowed' => array_column(EducationLevel::cases(), 'value')],
            ['table' => 'attendances', 'column' => 'status', 'allowed' => array_column(AttendanceStatus::cases(), 'value')],
            ['table' => 'leave_requests', 'column' => 'leave_type', 'allowed' => array_column(LeaveType::cases(), 'value')],
            ['table' => 'leave_requests', 'column' => 'status', 'allowed' => LeaveRequest::VALID_STATUSES],
            ['table' => 'profile_change_requests', 'column' => 'status', 'allowed' => ProfileChangeRequest::STATUSES],
            ['table' => 'payrolls', 'column' => 'status', 'allowed' => Payroll::VALID_STATUSES],
            ['table' => 'stores', 'column' => 'type', 'allowed' => Store::TYPES],
        ];

        $findings = [];
        $checkedColumns = 0;

        foreach ($checks as $check) {
            $table = $check['table'];
            $column = $check['column'];
            $allowed = $check['allowed'];

            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
                continue;
            }

            $checkedColumns++;

            $rows = DB::table($table)
                ->select($column, DB::raw('COUNT(*) as total'))
                ->whereNotNull($column)
                ->where($column, '!=', '')
                ->whereNotIn($column, $allowed)
                ->groupBy($column)
                ->orderByDesc('total')
                ->get();

            foreach ($rows as $row) {
                $findings[] = [
                    'table' => $table,
                    'column' => $column,
                    'value' => (string) $row->{$column},
                    'count' => (int) $row->total,
                ];
            }
        }

        if (empty($findings)) {
            $this->info("OK: Semua {$checkedColumns} kolom enum di tabel utama valid (0 nilai di luar daftar valid).");

            return self::SUCCESS;
        }

        $this->warn('Ditemukan nilai di luar daftar enum valid:');
        $this->table(['Table', 'Column', 'Invalid Value', 'Count'], $findings);

        return self::SUCCESS;
    }
}
