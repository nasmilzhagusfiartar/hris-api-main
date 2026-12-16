<?php

namespace App\Services;

use App\Models\EmployeeProfile;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\ProjectTask;
use App\Models\Store;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

class ProjectAccessService
{
    public function isFullAdmin(User $user): bool
    {
        return $user->hasAnyRole(['super-admin', 'admin']);
    }

    public function canManageAllLocations(User $user): bool
    {
        return $user->hasAnyRole(['super-admin', 'admin']);
    }

    public function isReadOnlyRole(User $user): bool
    {
        return ! $this->canManageAllLocations($user) && $user->hasAnyRole(['finance', 'hr']);
    }

    public function canViewProject(User $user, Project $project): bool
    {
        if ($user->hasAnyRole(['super-admin', 'admin', 'hr', 'finance'])) {
            return true;
        }

        if ($user->isStoreHead()) {
            return $project->store_id !== null
                && in_array((int) $project->store_id, array_map('intval', $user->managedStoreIds()), true);
        }

        $employeeId = $user->employeeProfile?->id;
        if (! $employeeId) {
            return false;
        }

        if ((int) $project->project_leader_id === (int) $employeeId) {
            return true;
        }

        return ProjectMember::query()
            ->where('project_id', $project->id)
            ->where('employee_id', $employeeId)
            ->whereNull('left_at')
            ->exists();
    }

    /**
     * Whether user can create/edit/delete projects or manage members/tasks for the given store_id.
     */
    public function canManageProject(User $user, ?int $storeId): bool
    {
        if ($this->canManageAllLocations($user)) {
            return true;
        }

        if ($this->isReadOnlyRole($user)) {
            return false;
        }

        if ($user->isStoreHead()) {
            return $storeId !== null
                && in_array((int) $storeId, array_map('intval', $user->managedStoreIds()), true);
        }

        return false;
    }

    public function isProjectPic(User $user, Project $project): bool
    {
        $employeeId = $user->employeeProfile?->id;

        return $employeeId !== null
            && $project->project_leader_id !== null
            && (int) $project->project_leader_id === (int) $employeeId;
    }

    /**
     * Whether user can start or complete this project (PIC or project owner).
     */
    public function canStartOrCompleteProject(User $user, Project $project): bool
    {
        if ($project->isReadOnlyStatus()) {
            return false;
        }

        return $this->canManageProject($user, $project->store_id) || $this->isProjectPic($user, $project);
    }

    /**
     * Whether user can cancel this project (project owner only).
     */
    public function canCancelProject(User $user, Project $project): bool
    {
        if ($project->isReadOnlyStatus()) {
            return false;
        }

        return $this->canManageProject($user, $project->store_id);
    }

    /**
     * Whether user can view project financial data (budget, actual_cost, target_sales, actual_sales).
     * Allowed: project owner, PIC, hr, finance, admin, super-admin.
     */
    public function canViewFinancials(User $user, Project $project): bool
    {
        if ($user->hasAnyRole(['super-admin', 'admin', 'hr', 'finance'])) {
            return true;
        }

        if ($this->canManageProject($user, $project->store_id)) {
            return true;
        }

        return $this->isProjectPic($user, $project);
    }

    /**
     * Whether user can create/edit/delete any task on a project (respecting completed/cancelled lock).
     * Allowed: project owner OR PIC (when project is not completed/cancelled).
     */
    public function canManageProjectTasks(User $user, Project $project): bool
    {
        if ($project->isReadOnlyStatus()) {
            return false;
        }

        return $this->canManageProject($user, $project->store_id) || $this->isProjectPic($user, $project);
    }

    /**
     * Whether an employee member can update the status of their own assigned task.
     */
    public function canUpdateOwnTaskStatus(User $user, Project $project, ProjectTask $task): bool
    {
        if ($project->isReadOnlyStatus()) {
            return false;
        }

        if ($this->canManageProject($user, $project->store_id) || $this->isProjectPic($user, $project)) {
            return true;
        }

        if ($this->isReadOnlyRole($user)) {
            return false;
        }

        $employeeId = $user->employeeProfile?->id;
        if (! $employeeId || (int) $task->assignee_id !== (int) $employeeId) {
            return false;
        }

        return $this->isActiveProjectMember($project, $employeeId);
    }

    public function isActiveProjectMember(Project $project, int $employeeId): bool
    {
        if ((int) $project->project_leader_id === $employeeId) {
            return true;
        }

        return ProjectMember::query()
            ->where('project_id', $project->id)
            ->where('employee_id', $employeeId)
            ->whereNull('left_at')
            ->exists();
    }

    /**
     * Query active employees eligible to join a project at $storeId.
     * - Head Office project: ALL active employees from all locations (including vendors).
     * - Store project: active employees at $storeId + Head Office.
     * When projectType is event_exhibition, employees with work_location='event' are prioritized first.
     */
    public function eligibleEmployeesQuery(int $storeId, ?string $projectType = null): Builder
    {
        $targetStore = Store::find($storeId);
        $isHeadOfficeProject = $targetStore && $targetStore->type === Store::TYPE_HEAD_OFFICE;

        $allowedStoreIds = [];
        if (! $isHeadOfficeProject) {
            $headOfficeIds = Store::query()
                ->where('type', Store::TYPE_HEAD_OFFICE)
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();

            $allowedStoreIds = array_values(array_unique(array_merge([$storeId], $headOfficeIds)));
        }

        $query = EmployeeProfile::query()
            ->with(['user:id,name,email,profile_photo,is_active', 'jobInformation.store:id,code,name,type'])
            ->whereHas('user', fn (Builder $u) => $u->where('is_active', true))
            ->whereHas('jobInformation', function (Builder $j) use ($isHeadOfficeProject, $allowedStoreIds) {
                $j->where('status', 'active');
                if (! $isHeadOfficeProject) {
                    $j->where(function (Builder $sq) use ($allowedStoreIds) {
                        $sq->whereIn('store_id', $allowedStoreIds)
                            ->orWhereNull('store_id');
                    });
                }
            });

        if (in_array($projectType, ['event_exhibition', 'bazaar'], true)) {
            $query->leftJoin('job_information as ji_sort', 'ji_sort.employee_id', '=', 'employee_profiles.id')
                ->select('employee_profiles.*')
                ->orderByRaw("CASE WHEN ji_sort.work_location = 'event' THEN 0 ELSE 1 END ASC")
                ->orderBy('employee_profiles.id');
        } else {
            $query->orderBy('employee_profiles.id');
        }

        return $query;
    }

    /**
     * Validate that every employee ID is active and belongs to $storeId or Head Office.
     *
     * @param  list<int>  $employeeIds
     */
    public function assertEligibleEmployees(int $storeId, array $employeeIds, string $errorField = 'member_ids'): void
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $employeeIds))));
        if (empty($ids)) {
            return;
        }

        $eligibleCount = $this->eligibleEmployeesQuery($storeId)
            ->whereIn('employee_profiles.id', $ids)
            ->count();

        if ($eligibleCount !== count($ids)) {
            throw ValidationException::withMessages([
                $errorField => ['All selected members and project leader must be active employees assigned to this project location or Head Office.'],
            ]);
        }
    }
}
