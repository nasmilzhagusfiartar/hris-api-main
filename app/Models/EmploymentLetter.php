<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EmploymentLetter extends Model
{
    protected $fillable = [
        'employee_profile_id',
        'letter_number',
        'issued_at',
        'signer_name',
        'signer_title',
        'issued_by',
    ];

    protected function casts(): array
    {
        return [
            'issued_at' => 'date',
        ];
    }

    public function employeeProfile()
    {
        return $this->belongsTo(EmployeeProfile::class, 'employee_profile_id')->withTrashed();
    }

    public function issuer()
    {
        return $this->belongsTo(User::class, 'issued_by')->withTrashed();
    }
}
