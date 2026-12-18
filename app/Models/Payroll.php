<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Payroll extends Model
{
    use HasFactory, SoftDeletes;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_PENDING = 'pending';

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_PAID = 'paid';

    public const STATUS_CANCELLED = 'cancelled';

    public const VALID_STATUSES = [
        self::STATUS_DRAFT,
        self::STATUS_PENDING,
        self::STATUS_PROCESSING,
        self::STATUS_PAID,
        self::STATUS_CANCELLED,
    ];

    /** Transient generation metadata (not DB columns). */
    public int $skippedZeroSalaryCount = 0;

    public bool $isEarlyGeneration = false;

    protected $fillable = [
        'salary_month',
        'period_start',
        'period_end',
        'pay_date',
        'payment_date',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'salary_month' => 'date',
            'period_start' => 'date',
            'period_end' => 'date',
            'pay_date' => 'date',
            'payment_date' => 'date',
        ];
    }

    public function payrollDetails()
    {
        return $this->hasMany(PayrollDetail::class);
    }
}
