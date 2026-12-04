<?php

namespace App\Http\Resources;

use App\Enums\ProjectStatus;
use App\Enums\ProjectType;
use App\Helpers\StorageUrlHelper;
use App\Services\ProjectAccessService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ProjectResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $user = $request->user();
        $accessService = app(ProjectAccessService::class);

        $tasksCount = $this->relationLoaded('tasks')
            ? $this->tasks->where('status', '!=', 'cancelled')->count()
            : (int) ($this->tasks_count ?? 0);
        $completedTasksCount = $this->relationLoaded('tasks')
            ? $this->tasks->where('status', 'done')->count()
            : (int) ($this->completed_tasks_count ?? 0);
        $progress = $tasksCount > 0 ? (int) round(($completedTasksCount / $tasksCount) * 100) : 0;

        $photoPath = $this->photo;
        if ($photoPath && str_contains($photoPath, '/storage/')) {
            $photoPath = ltrim(substr($photoPath, strpos($photoPath, '/storage/') + 9), '/');
        }

        $typeEnum = ProjectType::tryFrom((string) $this->type);
        $statusEnum = ProjectStatus::tryFrom((string) $this->status);

        $isOwner = $user ? $accessService->canManageProject($user, $this->store_id) : false;
        $isPic = $user ? $accessService->isProjectPic($user, $this->resource) : false;
        $canViewFinancials = $user ? $accessService->canViewFinancials($user, $this->resource) : false;

        $data = [
            'id' => $this->id,
            'store_id' => $this->store_id,
            'store' => $this->whenLoaded('store', function () {
                return $this->store ? [
                    'id' => $this->store->id,
                    'code' => $this->store->code,
                    'name' => $this->store->name,
                    'brand' => $this->store->brand,
                    'city' => $this->store->city,
                    'type' => $this->store->type,
                ] : null;
            }),
            'name' => $this->name,
            'type' => $this->type,
            'type_label' => $typeEnum?->label() ?? ucwords(str_replace('_', ' ', (string) $this->type)),
            'supports_sales_target' => $this->supportsSalesTarget(),
            'venue' => $this->venue,
            'priority' => $this->priority,
            'status' => $this->status,
            'status_label' => $statusEnum?->label() ?? ucwords(str_replace('_', ' ', (string) $this->status)),
            'is_read_only' => $this->isReadOnlyStatus(),
            'is_overdue' => $this->isOverdue(),
            'is_owner' => $isOwner,
            'is_pic' => $isPic,
            'can_start' => ! $this->isReadOnlyStatus() && (string) $this->status === 'planned' && ($isOwner || $isPic),
            'can_complete' => ! $this->isReadOnlyStatus() && ($isOwner || $isPic),
            'can_cancel' => ! $this->isReadOnlyStatus() && $isOwner,
            'can_view_financials' => $canViewFinancials,
            'start_date' => $this->start_date instanceof \DateTimeInterface ? $this->start_date->format('Y-m-d') : $this->start_date,
            'end_date' => $this->end_date instanceof \DateTimeInterface ? $this->end_date->format('Y-m-d') : $this->end_date,
            'started_at' => $this->started_at?->toIso8601String(),
            'completed_at' => $this->completed_at?->toIso8601String(),
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            'cancellation_reason' => $this->cancellation_reason,
            'description' => $this->description,
            'photo' => StorageUrlHelper::imageUrl($photoPath),
            'progress' => $progress,
            'tasks_count' => $tasksCount,
            'completed_tasks_count' => $completedTasksCount,
            'members_count' => $this->relationLoaded('activeMembers')
                ? $this->activeMembers->count()
                : (int) ($this->active_members_count ?? 0),
            'project_leader_id' => $this->project_leader_id,
            'leader' => $this->whenLoaded('projectLeader', fn () => $this->projectLeader ? new EmployeeProfileResource($this->projectLeader) : null),
            'members' => ProjectMemberResource::collection($this->whenLoaded('activeMembers')),
            'teams' => TeamResource::collection($this->whenLoaded('teams')),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];

        if ($canViewFinancials) {
            $data['budget'] = $this->budget !== null ? (float) (string) $this->budget : null;
            $data['actual_cost'] = $this->actual_cost !== null ? (float) (string) $this->actual_cost : null;
            $data['target_sales'] = $this->target_sales !== null ? (float) (string) $this->target_sales : null;
            $data['actual_sales'] = $this->actual_sales !== null ? (float) (string) $this->actual_sales : null;
            $data['cost_notes'] = $this->cost_notes;
        }

        return $data;
    }
}
