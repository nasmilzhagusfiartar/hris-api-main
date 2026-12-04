<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class EmployeeFamilyMember extends Model
{
    use HasFactory, SoftDeletes;

    public const RELATIONSHIPS = ['spouse', 'child', 'parent', 'sibling'];

    protected $fillable = [
        'employee_id',
        'name',
        'relationship',
        'date_of_birth',
        'occupation',
        'phone',
        'is_dependent',
    ];

    protected function casts(): array
    {
        return [
            'date_of_birth' => 'date',
            'is_dependent' => 'boolean',
        ];
    }

    public function employee()
    {
        return $this->belongsTo(EmployeeProfile::class, 'employee_id');
    }
}
