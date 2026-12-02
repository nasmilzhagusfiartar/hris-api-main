<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Department extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'code',
        'name',
        'description',
        'is_active',
        'sort_order',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'sort_order' => 'integer',
    ];

    public function jobInformations(): HasMany
    {
        return $this->hasMany(JobInformation::class, 'department_id');
    }

    public function activeJobInformations(): HasMany
    {
        return $this->hasMany(JobInformation::class, 'department_id')
            ->where('status', '!=', 'resigned')
            ->whereHas('employee', function ($q) {
                $q->whereNull('deleted_at');
            });
    }
}
