<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payroll_details', function (Blueprint $table) {
            if (! Schema::hasColumn('payroll_details', 'employee_name_snapshot')) {
                $table->string('employee_name_snapshot')->nullable()->after('employee_id');
            }
            if (! Schema::hasColumn('payroll_details', 'employee_code_snapshot')) {
                $table->string('employee_code_snapshot', 100)->nullable()->after('employee_name_snapshot');
            }
            if (! Schema::hasColumn('payroll_details', 'employee_location_snapshot')) {
                $table->string('employee_location_snapshot')->nullable()->after('employee_code_snapshot');
            }
            if (! Schema::hasColumn('payroll_details', 'employee_job_title_snapshot')) {
                $table->string('employee_job_title_snapshot')->nullable()->after('employee_location_snapshot');
            }
        });

        // Backfill snapshots for existing payroll_details (including soft-deleted employees/users)
        $rows = DB::table('payroll_details as pd')
            ->leftJoin('employee_profiles as ep', 'ep.id', '=', 'pd.employee_id')
            ->leftJoin('users as u', 'u.id', '=', 'ep.user_id')
            ->leftJoin('job_information as ji', 'ji.employee_id', '=', 'ep.id')
            ->leftJoin('stores as s', 's.id', '=', 'ji.store_id')
            ->whereNull('pd.employee_name_snapshot')
            ->get([
                'pd.id',
                'u.name as user_name',
                'ep.code as emp_code',
                's.name as store_name',
                'ji.job_title',
            ]);

        foreach ($rows as $row) {
            DB::table('payroll_details')
                ->where('id', $row->id)
                ->update([
                    'employee_name_snapshot' => $row->user_name,
                    'employee_code_snapshot' => $row->emp_code,
                    'employee_location_snapshot' => $row->store_name ?: 'Head Office',
                    'employee_job_title_snapshot' => $row->job_title,
                ]);
        }
    }

    public function down(): void
    {
        Schema::table('payroll_details', function (Blueprint $table) {
            $cols = array_filter([
                'employee_name_snapshot',
                'employee_code_snapshot',
                'employee_location_snapshot',
                'employee_job_title_snapshot',
            ], fn (string $c) => Schema::hasColumn('payroll_details', $c));

            if (! empty($cols)) {
                $table->dropColumn($cols);
            }
        });
    }
};
