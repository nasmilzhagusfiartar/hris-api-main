<?php

namespace App\Http\Resources;

use App\Enums\ProjectStatus;
use App\Enums\ProjectType;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;

class ProjectResource extends JsonResource
{
    /**
     * Determine if the requesting user is authorized to view the project budget.
     * Allowed: super-admin, admin, finance, and Store Head who owns this project's store.
     */
    private function canViewBudget(Request $request): bool
    {
        $user = $request->user();
        if (! $user) {
            return false;
        }

        if ($user->hasAnyRole(['super-admin', 'admin', 'finance'])) {
            return true;
        }

        if ($user->isStoreHead() && $this->store_id !== null) {
            return in_array((int) $this->store_id, array_map('intval', $user->managedStoreIds()), true);
        }

        return false;
    }

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $tasksCount = $this->relationLoaded('tasks') ? $this->tasks->count() : (int) ($this->tasks_count ?? 0);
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
            'venue' => $this->venue,
            'priority' => $this->priority,
            'status' => $this->status,
            'status_label' => $statusEnum?->label() ?? ucwords(str_replace('_', ' ', (string) $this->status)),
            'is_read_only' => $this->isReadOnlyStatus(),
            'start_date' => $this->start_date instanceof \DateTimeInterface ? $this->start_date->format('Y-m-d') : $this->start_date,
            'end_date' => $this->end_date instanceof \DateTimeInterface ? $this->end_date->format('Y-m-d') : $this->end_date,
            'description' => $this->description,
            'photo' => $photoPath ? Storage::disk('public')->url($photoPath) : null,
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

        if ($this->canViewBudget($request)) {
            $data['budget'] = $this->budget !== null ? (float) (string) $this->budget : null;
        }

        return $data;
    }
}
