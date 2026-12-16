<?php

namespace App\Models;

use App\Enums\ProjectPriority;
use App\Enums\ProjectStatus;
use App\Enums\ProjectType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Validation\ValidationException;

class Project extends Model
{
    use HasFactory, SoftDeletes;

    public const SALES_ELIGIBLE_TYPES = [
        ProjectType::EVENT_EXHIBITION->value,
        ProjectType::PROMO_CAMPAIGN->value,
        ProjectType::STORE_OPENING->value,
    ];

    protected static function booted(): void
    {
        static::saving(function (Project $project) {
            if ($project->type !== null && $project->type !== '') {
                $validTypes = array_column(ProjectType::cases(), 'value');
                $typeVal = $project->type instanceof ProjectType ? $project->type->value : (string) $project->type;
                if (! in_array($typeVal, $validTypes, true)) {
                    throw ValidationException::withMessages([
                        'type' => ["Invalid project type '{$typeVal}'. Allowed: ".implode(', ', $validTypes)],
                    ]);
                }
            }

            if ($project->priority !== null && $project->priority !== '') {
                $validPriorities = array_column(ProjectPriority::cases(), 'value');
                $priorityVal = $project->priority instanceof ProjectPriority ? $project->priority->value : (string) $project->priority;
                if (! in_array($priorityVal, $validPriorities, true)) {
                    throw ValidationException::withMessages([
                        'priority' => ["Invalid project priority '{$priorityVal}'. Allowed: ".implode(', ', $validPriorities)],
                    ]);
                }
            }

            if ($project->status !== null && $project->status !== '') {
                // Allow canonical ProjectStatus values plus legacy 'planned'/'completed' aliases
                $validStatuses = array_merge(array_column(ProjectStatus::cases(), 'value'), ['planned', 'completed']);
                $statusVal = $project->status instanceof ProjectStatus ? $project->status->value : (string) $project->status;
                if (! in_array($statusVal, $validStatuses, true)) {
                    throw ValidationException::withMessages([
                        'status' => ["Invalid project status '{$statusVal}'. Allowed: ".implode(', ', array_column(ProjectStatus::cases(), 'value'))],
                    ]);
                }
            }
        });
    }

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
        'finished_at',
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
            'finished_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    /**
     * Compute effective project status dynamically from dates (except manual Cancelled / legacy Completed).
     *
     * Rules:
     * - cancelled -> 'cancelled'
     * - legacy completed -> 'finished'
     * - today < start_date -> 'upcoming'
     * - end_date present and today > end_date -> 'finished'
     * - otherwise (start_date <= today <= end_date, or end_date null) -> 'ongoing'
     */
    public function computedStatus(): string
    {
        $raw = (string) $this->status;
        if ($raw === 'cancelled') {
            return 'cancelled';
        }
        if ($raw === 'completed' || $this->finished_at !== null) {
            return 'finished';
        }

        $today = now('Asia/Jakarta')->toDateString();
        $start = $this->start_date?->format('Y-m-d');
        $end = $this->end_date?->format('Y-m-d');

        if ($start && $today < $start) {
            return 'upcoming';
        }
        if ($end && $today > $end) {
            return 'finished';
        }

        return 'ongoing';
    }

    public function computedStatusLabel(): string
    {
        return match ($this->computedStatus()) {
            'upcoming' => 'Upcoming',
            'ongoing' => 'Ongoing',
            'finished' => 'Finished',
            'cancelled' => 'Cancelled',
            default => ucfirst($this->computedStatus()),
        };
    }

    public function isReadOnlyStatus(): bool
    {
        return in_array($this->computedStatus(), ['finished', 'cancelled'], true);
    }

    public function supportsSalesTarget(): bool
    {
        return in_array((string) $this->type, self::SALES_ELIGIBLE_TYPES, true);
    }

    public function scopeWithComputedStatus(Builder $query, string $status): Builder
    {
        $today = now('Asia/Jakarta')->toDateString();
        $normalized = match (strtolower($status)) {
            'planned' => 'upcoming',
            'completed' => 'finished',
            default => strtolower($status),
        };

        return match ($normalized) {
            'cancelled' => $query->where('status', 'cancelled'),
            'upcoming' => $query->whereNotIn('status', ['cancelled', 'completed'])
                ->whereNull('finished_at')
                ->whereDate('start_date', '>', $today),
            'finished' => $query->where('status', '!=', 'cancelled')
                ->where(function (Builder $q) use ($today) {
                    $q->where('status', 'completed')
                        ->orWhereNotNull('finished_at')
                        ->orWhere(function (Builder $dq) use ($today) {
                            $dq->whereNotNull('end_date')
                                ->whereDate('end_date', '<', $today);
                        });
                }),
            'ongoing' => $query->whereNotIn('status', ['cancelled', 'completed'])
                ->whereNull('finished_at')
                ->whereDate('start_date', '<=', $today)
                ->where(function (Builder $q) use ($today) {
                    $q->whereNull('end_date')
                        ->orWhereDate('end_date', '>=', $today);
                }),
            default => $query->where('status', $normalized),
        };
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
