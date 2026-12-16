<?php

namespace App\Repositories;

use App\DTOs\ProjectDto;
use App\Enums\ProjectType;
use App\Helpers\SafeUploadHelper;
use App\Interfaces\ProjectRepositoryInterface;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\ProjectTask;
use App\Services\ProjectAccessService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class ProjectRepository implements ProjectRepositoryInterface
{
    public function __construct(private ProjectAccessService $accessService) {}

    public function getAll(
        ?string $search,
        ?string $status,
        ?int $limit,
        bool $execute,
        ?int $storeId = null,
        ?string $type = null,
        ?string $startDate = null,
        ?string $endDate = null
    ): Builder|Collection {
        $query = Project::query()
            ->accessibleBy(Auth::user())
            ->with([
                'store',
                'projectLeader.user',
                'projectLeader.jobInformation.store',
                'activeMembers.employee.user',
                'activeMembers.employee.jobInformation.store',
                'tasks',
            ])
            ->withCount('activeMembers')
            ->withCount(['tasks' => fn ($q) => $q->where('status', '!=', 'cancelled')])
            ->withCount(['tasks as completed_tasks_count' => fn ($q) => $q->where('status', 'done')])
            ->when($search, fn (Builder $q) => $q->search($search))
            ->when($status, fn (Builder $q) => $q->withComputedStatus($status))
            ->when($storeId, fn (Builder $q) => $q->where('store_id', $storeId))
            ->when($type, fn (Builder $q) => $q->where('type', $type))
            ->when($startDate, fn (Builder $q) => $q->whereDate('start_date', '>=', $startDate))
            ->when($endDate, fn (Builder $q) => $q->whereDate('start_date', '<=', $endDate))
            ->orderByDesc('created_at');

        if ($limit) {
            $query->take($limit);
        }

        return $execute ? $query->get() : $query;
    }

    public function getAllPaginated(
        ?string $search,
        ?string $status,
        int $rowPerPage,
        ?int $storeId = null,
        ?string $type = null,
        ?string $startDate = null,
        ?string $endDate = null
    ): LengthAwarePaginator {
        return $this->getAll($search, $status, null, false, $storeId, $type, $startDate, $endDate)
            ->paginate($rowPerPage);
    }

    public function getById(string $id): Project
    {
        return Project::with([
            'store',
            'projectLeader.user',
            'projectLeader.jobInformation.store',
            'activeMembers.employee.user',
            'activeMembers.employee.jobInformation.store',
            'teams' => fn ($q) => $q->withCount('members'),
            'tasks.assignee.user',
        ])->findOrFail($id);
    }

    /**
     * Extract member IDs and optional duty map from request payload.
     *
     * @return array{0: list<int>, 1: array<int, ?string>, 2: bool}
     */
    private function extractMembersAndDuties(array $data): array
    {
        $hasMembersInput = array_key_exists('members', $data)
            || array_key_exists('member_ids', $data)
            || array_key_exists('member_duties', $data);

        $memberIds = [];
        $duties = [];

        if (! empty($data['members']) && is_array($data['members'])) {
            foreach ($data['members'] as $entry) {
                if (is_array($entry) && ! empty($entry['employee_id'])) {
                    $empId = (int) $entry['employee_id'];
                    $memberIds[] = $empId;
                    if (array_key_exists('duty', $entry)) {
                        $trimmed = is_string($entry['duty']) ? trim($entry['duty']) : null;
                        $duties[$empId] = $trimmed !== '' ? mb_substr($trimmed, 0, 100) : null;
                    }
                }
            }
        }

        if (! empty($data['member_ids']) && is_array($data['member_ids'])) {
            foreach ($data['member_ids'] as $rawId) {
                $empId = (int) $rawId;
                if ($empId > 0) {
                    $memberIds[] = $empId;
                }
            }
        }

        if (! empty($data['member_duties']) && is_array($data['member_duties'])) {
            foreach ($data['member_duties'] as $rawId => $rawDuty) {
                $empId = (int) $rawId;
                if ($empId > 0) {
                    $trimmed = is_string($rawDuty) ? trim($rawDuty) : null;
                    $duties[$empId] = $trimmed !== '' ? mb_substr($trimmed, 0, 100) : null;
                }
            }
        }

        return [array_values(array_unique($memberIds)), $duties, $hasMembersInput];
    }

    public function create(array $data): Project
    {
        $storeId = (int) $data['store_id'];
        $leaderId = isset($data['project_leader_id']) && $data['project_leader_id'] !== '' ? (int) $data['project_leader_id'] : null;
        [$memberIds, $duties] = $this->extractMembersAndDuties($data);

        if ($leaderId) {
            $this->accessService->assertEligibleEmployees($storeId, [$leaderId], 'project_leader_id');
            if (! in_array($leaderId, $memberIds, true)) {
                $memberIds[] = $leaderId;
            }
        }
        $this->accessService->assertEligibleEmployees($storeId, $memberIds, 'member_ids');

        return DB::transaction(function () use ($data, $leaderId, $memberIds, $duties) {
            $projectDto = ProjectDto::fromArray($data);
            $project = Project::create($projectDto->toArray());

            if (isset($data['photo'])) {
                $photoPath = SafeUploadHelper::storeImage($data['photo'], 'project-photos', 'public');
                $project->update(['photo' => $photoPath]);
            }

            $this->syncMembers($project->id, $memberIds, $leaderId, $duties);

            // Tasks are optional: only create if explicitly requested via checklist_tasks or use_checklist_template=true
            $tasksToCreate = [];
            if (! empty($data['checklist_tasks']) && is_array($data['checklist_tasks'])) {
                $tasksToCreate = array_values(array_filter(array_map('trim', $data['checklist_tasks'])));
            } elseif (! empty($data['use_checklist_template']) && filter_var($data['use_checklist_template'], FILTER_VALIDATE_BOOLEAN)) {
                $tasksToCreate = ProjectType::checklistTemplateFor((string) $project->type);
            }

            foreach ($tasksToCreate as $taskTitle) {
                ProjectTask::create([
                    'project_id' => $project->id,
                    'name' => $taskTitle,
                    'priority' => 'medium',
                    'status' => 'todo',
                ]);
            }

            return $this->getById((string) $project->id);
        });
    }

    public function update(string $id, array $data): Project
    {
        $project = $this->getById($id);
        $targetStoreId = array_key_exists('store_id', $data) && $data['store_id'] !== ''
            ? (int) $data['store_id']
            : (int) $project->store_id;

        $leaderId = array_key_exists('project_leader_id', $data)
            ? ($data['project_leader_id'] !== '' && $data['project_leader_id'] !== null ? (int) $data['project_leader_id'] : null)
            : $project->project_leader_id;

        [$parsedMemberIds, $duties, $hasMemberIds] = $this->extractMembersAndDuties($data);
        $memberIds = $hasMemberIds && (! empty($parsedMemberIds) || array_key_exists('members', $data) || array_key_exists('member_ids', $data))
            ? $parsedMemberIds
            : $project->activeMembers()->pluck('employee_id')->map(fn ($v) => (int) $v)->all();

        if ($leaderId) {
            $this->accessService->assertEligibleEmployees($targetStoreId, [$leaderId], 'project_leader_id');
            if (! in_array($leaderId, $memberIds, true)) {
                $memberIds[] = $leaderId;
            }
        }
        if ($hasMemberIds || array_key_exists('store_id', $data)) {
            $this->accessService->assertEligibleEmployees($targetStoreId, $memberIds, 'member_ids');
        }

        return DB::transaction(function () use ($project, $data, $leaderId, $memberIds, $duties, $hasMemberIds) {
            $projectDto = ProjectDto::fromArrayForUpdate($data, $project);
            $project->update($projectDto->toArray());

            if (isset($data['photo'])) {
                if ($project->photo && Storage::disk('public')->exists($project->photo)) {
                    Storage::disk('public')->delete($project->photo);
                }

                $photoPath = SafeUploadHelper::storeImage($data['photo'], 'project-photos', 'public');
                $project->update(['photo' => $photoPath]);
            }

            if ($hasMemberIds || array_key_exists('project_leader_id', $data)) {
                $this->syncMembers($project->id, $memberIds, $leaderId, $duties);
            }

            return $this->getById((string) $project->id);
        });
    }

    public function delete(string $id): Project
    {
        return DB::transaction(function () use ($id) {
            $project = $this->getById($id);
            $project->delete();

            return $project;
        });
    }

    public function getStatistics(): array
    {
        $projects = Project::query()
            ->accessibleBy(Auth::user())
            ->get(['id', 'status', 'start_date', 'end_date', 'finished_at']);

        $upcoming = 0;
        $ongoing = 0;
        $finished = 0;
        $cancelled = 0;

        foreach ($projects as $p) {
            match ($p->computedStatus()) {
                'upcoming' => $upcoming++,
                'ongoing' => $ongoing++,
                'finished' => $finished++,
                'cancelled' => $cancelled++,
                default => null,
            };
        }

        return [
            'total' => $projects->count(),
            'upcoming' => $upcoming,
            'planned' => $upcoming,
            'ongoing' => $ongoing,
            'active' => $upcoming + $ongoing,
            'finished' => $finished,
            'completed' => $finished,
            'cancelled' => $cancelled,
        ];
    }

    public function getUpcoming(int $days = 30): Collection
    {
        $today = now('Asia/Jakarta')->toDateString();
        $until = now('Asia/Jakarta')->addDays($days)->toDateString();
        $tasksEnabled = (bool) config('features.project_tasks', false);

        $query = Project::query()
            ->accessibleBy(Auth::user())
            ->with(['store', 'projectLeader.user'])
            ->withCount('activeMembers')
            ->whereNotIn('status', ['cancelled', 'completed'])
            ->whereNull('finished_at')
            ->where(function (Builder $q) use ($today, $until) {
                $q->whereBetween('start_date', [$today, $until])
                    ->orWhere(function (Builder $ongoing) use ($today) {
                        $ongoing->whereDate('start_date', '<=', $today)
                            ->where(function (Builder $ed) use ($today) {
                                $ed->whereNull('end_date')->orWhereDate('end_date', '>=', $today);
                            });
                    });
            })
            ->orderBy('start_date')
            ->limit(20);

        if ($tasksEnabled) {
            $query->withCount(['tasks' => fn ($q) => $q->where('status', '!=', 'cancelled')])
                ->withCount(['tasks as completed_tasks_count' => fn ($q) => $q->where('status', 'done')]);
        }

        return $query->get()
            ->filter(fn (Project $p) => in_array($p->computedStatus(), ['upcoming', 'ongoing'], true))
            ->take(10)
            ->values();
    }

    /**
     * Sync active project_members; automatically ensures project_leader_id has role = 'PIC'.
     *
     * @param  list<int>  $memberIds
     */
    private function syncMembers(int $projectId, array $memberIds, ?int $leaderId, array $dutiesByEmployeeId = []): void
    {
        $now = now();
        $targetIds = array_values(array_unique(array_filter(array_merge($memberIds, $leaderId ? [$leaderId] : []))));

        // Mark removed members as left_at = now()
        ProjectMember::where('project_id', $projectId)
            ->whereNull('left_at')
            ->when(! empty($targetIds), fn ($q) => $q->whereNotIn('employee_id', $targetIds))
            ->update(['left_at' => $now]);

        foreach ($targetIds as $empId) {
            $role = ($leaderId !== null && $empId === $leaderId) ? 'PIC' : 'member';
            $hasDuty = array_key_exists($empId, $dutiesByEmployeeId);
            $duty = $hasDuty ? $dutiesByEmployeeId[$empId] : null;

            $existing = ProjectMember::withTrashed()
                ->where('project_id', $projectId)
                ->where('employee_id', $empId)
                ->first();

            if ($existing) {
                if ($existing->trashed()) {
                    $existing->restore();
                }
                $updateAttrs = [
                    'role' => $role,
                    'left_at' => null,
                    'joined_at' => $existing->joined_at ?? $now,
                ];
                if ($hasDuty) {
                    $updateAttrs['duty'] = $duty;
                }
                $existing->update($updateAttrs);
            } else {
                ProjectMember::create([
                    'project_id' => $projectId,
                    'employee_id' => $empId,
                    'role' => $role,
                    'duty' => $duty,
                    'joined_at' => $now,
                    'left_at' => null,
                ]);
            }
        }
    }
}
