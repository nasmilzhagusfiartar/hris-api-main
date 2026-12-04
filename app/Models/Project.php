<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Project extends Model
{
    use HasFactory, SoftDeletes;

    public const SALES_ELIGIBLE_TYPES = [
        'event_exhibition',
        'bazaar',
        'promo_campaign',
        'store_opening',
    ];

    protected $fillable = [
        'store_id',
        'name',
        'type',
        'venue',
        'priority',
        'status',
        'start_date',
        'end_date',
        'description',
        'photo',
        'budget',
        'actual_cost',
        'target_sales',
        'actual_sales',
        'cost_notes',
        'cancellation_reason',
        'started_at',
        'completed_at',
        'cancelled_at',
        'project_leader_id',
    ];

    protected function casts(): array
    {
        return [
            'budget' => 'decimal:2',
            'actual_cost' => 'decimal:2',
            'target_sales' => 'decimal:2',
            'actual_sales' => 'decimal:2',
            'start_date' => 'date',
            'end_date' => 'date',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function isReadOnlyStatus(): bool
    {
        return in_array((string) $this->status, ['completed', 'cancelled'], true);
    }

    public function supportsSalesTarget(): bool
    {
        return in_array((string) $this->type, self::SALES_ELIGIBLE_TYPES, true);
    }

    public function isOverdue(): bool
    {
        if ($this->isReadOnlyStatus() || ! $this->end_date) {
            return false;
        }

        return $this->end_date->lt(now('Asia/Jakarta')->startOfDay());
    }

    public function scopeSearch(Builder $query, string $search): Builder
    {
        return $query->where(function (Builder $q) use ($search) {
            $q->where('name', 'like', '%'.$search.'%')
                ->orWhere('venue', 'like', '%'.$search.'%')
                ->orWhere('description', 'like', '%'.$search.'%');
        });
    }

    /**
     * Scope projects to what the authenticated user is allowed to view.
     */
    public function scopeAccessibleBy(Builder $query, ?User $user): Builder
    {
        if (! $user) {
            return $query->whereRaw('1 = 0');
        }

        // Super Admin, Admin, HR, Finance can view all projects
        if ($user->hasAnyRole(['super-admin', 'admin', 'hr', 'finance'])) {
            return $query;
        }

        // Store Head (manager): only projects in their managed stores
        if ($user->isStoreHead()) {
            $managedStoreIds = $user->managedStoreIds();

            return empty($managedStoreIds)
                ? $query->whereRaw('1 = 0')
                : $query->whereIn('store_id', $managedStoreIds);
        }

        // Regular employee (or other non-admin): only projects they actively participate in
        $employeeId = $user->employeeProfile?->id;
        if (! $employeeId) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(function (Builder $q) use ($employeeId) {
            $q->where('project_leader_id', $employeeId)
                ->orWhereHas('activeMembers', function (Builder $mq) use ($employeeId) {
                    $mq->where('employee_id', $employeeId);
                });
        });
    }

    public function store()
    {
        return $this->belongsTo(Store::class, 'store_id');
    }

    public function projectLeader()
    {
        return $this->belongsTo(EmployeeProfile::class, 'project_leader_id');
    }

    public function leader()
    {
        return $this->projectLeader();
    }

    public function projectMembers()
    {
        return $this->hasMany(ProjectMember::class);
    }

    public function activeMembers()
    {
        return $this->hasMany(ProjectMember::class)->whereNull('left_at');
    }

    public function members()
    {
        return $this->belongsToMany(EmployeeProfile::class, 'project_members', 'project_id', 'employee_id')
            ->withPivot(['role', 'joined_at', 'left_at'])
            ->wherePivotNull('left_at')
            ->wherePivotNull('deleted_at');
    }

    public function projectTeams()
    {
        return $this->hasMany(ProjectTeam::class);
    }

    public function teams()
    {
        return $this->belongsToMany(Team::class, 'project_teams', 'project_id', 'team_id')
            ->withPivot('assigned_at');
    }

    public function tasks()
    {
        return $this->hasMany(ProjectTask::class);
    }
}
