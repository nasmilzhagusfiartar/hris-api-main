<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class PayrollDetail extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'payroll_id',
        'employee_id',
        'employee_name_snapshot',
        'employee_code_snapshot',
        'employee_location_snapshot',
        'employee_job_title_snapshot',
        'original_salary',
        'final_salary',
        'working_days',
        'attended_days',
        'late_days',
        'sick_days',
        'permission_days',
        'leave_days',
        'absent_days',
        'deduction_amount',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'original_salary' => 'decimal:2',
            'final_salary' => 'decimal:2',
            'deduction_amount' => 'decimal:2',
        ];
    }

    public function payroll()
    {
        return $this->belongsTo(Payroll::class);
    }

    public function employee()
    {
        return $this->belongsTo(EmployeeProfile::class, 'employee_id')->withTrashed();
    }

    public function resolveEmployeeAccountStatus(): string
    {
        $emp = $this->employee;
        if (! $emp || $emp->trashed()) {
            return 'deleted';
        }

        $user = $emp->relationLoaded('user')
            ? $emp->user
            : $emp->user()->withTrashed()->first();

        if (! $user || $user->trashed()) {
            return 'deleted';
        }

        $jobStatus = $emp->jobInformation?->status;
        $jobStatusVal = $jobStatus instanceof \BackedEnum ? strtolower($jobStatus->value) : strtolower((string) $jobStatus);
        if ($user->is_active === false || in_array($jobStatusVal, ['resigned', 'inactive', 'terminated'], true)) {
            return 'inactive';
        }

        return 'active';
    }
}
