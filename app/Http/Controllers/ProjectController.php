<?php

namespace App\Http\Controllers;

use App\Enums\ProjectStatus;
use App\Enums\ProjectType;
use App\Helpers\ResponseHelper;
use App\Http\Middleware\EnsureProjectMembership;
use App\Http\Requests\ProjectStoreRequest;
use App\Http\Requests\ProjectUpdateRequest;
use App\Http\Resources\PaginateResource;
use App\Http\Resources\ProjectResource;
use App\Interfaces\ProjectRepositoryInterface;
use App\Models\Project;
use App\Services\MfaAuditLogger;
use App\Services\ProjectAccessService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Middleware\PermissionMiddleware;

class ProjectController extends Controller implements HasMiddleware
{
    public function __construct(
        private ProjectRepositoryInterface $projectRepository,
        private ProjectAccessService $accessService,
        private MfaAuditLogger $auditLogger
    ) {}

    public static function middleware(): array
    {
        return [
            new Middleware(PermissionMiddleware::using(['project-list|project-create|project-edit|project-delete']), only: ['index', 'getAllPaginated', 'show', 'getStatistics', 'upcoming', 'eligibleMembers', 'update', 'applyChecklistTemplate', 'markFinished']),
            new Middleware(PermissionMiddleware::using(['project-create']), only: ['store']),
            new Middleware(PermissionMiddleware::using(['project-edit|project-delete']), only: ['cancel']),
            new Middleware(PermissionMiddleware::using(['project-delete']), only: ['destroy']),
            new Middleware(EnsureProjectMembership::class, only: ['show']),
        ];
    }

    public function index(Request $request): JsonResponse
    {
        try {
            $projects = $this->projectRepository->getAll(
                $request->search,
                $request->status,
                $request->limit ? (int) $request->limit : null,
                true,
                $request->store_id ? (int) $request->store_id : null,
                $request->type,
                $request->start_date,
                $request->end_date
            );

            return ResponseHelper::jsonResponse(true, 'Projects Retrieved Successfully', ProjectResource::collection($projects), 200);
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    public function getAllPaginated(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'search' => 'nullable|string',
            'status' => 'nullable|string|in:planned,upcoming,ongoing,completed,finished,cancelled',
            'type' => 'nullable|string|in:'.implode(',', array_column(ProjectType::cases(), 'value')),
            'store_id' => 'nullable|integer|exists:stores,id',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date',
            'row_per_page' => 'required|integer|min:1',
        ]);

        try {
            $projects = $this->projectRepository->getAllPaginated(
                $validated['search'] ?? null,
                $validated['status'] ?? null,
                (int) $validated['row_per_page'],
                isset($validated['store_id']) ? (int) $validated['store_id'] : null,
                $validated['type'] ?? null,
                $validated['start_date'] ?? null,
                $validated['end_date'] ?? null
            );

            return ResponseHelper::jsonResponse(true, 'Projects Retrieved Successfully', PaginateResource::make($projects, ProjectResource::class), 200);
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    public function store(ProjectStoreRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $user = $request->user();

        if (! $this->accessService->canManageProject($user, (int) $validated['store_id'])) {
            return ResponseHelper::jsonResponse(false, 'You do not have permission to create projects for this location.', null, 403);
        }

        try {
            $project = $this->projectRepository->create($validated);

            $this->auditLogger->log('project_created', $user, $request, [
                'project_id' => $project->id,
                'project_name' => $project->name,
                'store_id' => $project->store_id,
                'type' => $project->type,
                'start_date' => $project->start_date?->format('Y-m-d'),
                'end_date' => $project->end_date?->format('Y-m-d'),
            ], 201);

            return ResponseHelper::jsonResponse(true, 'Project Created Successfully', new ProjectResource($project), 201);
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    public function show(string $id): JsonResponse
    {
        try {
            $project = $this->projectRepository->getById($id);

            return ResponseHelper::jsonResponse(true, 'Project Retrieved Successfully', new ProjectResource($project), 200);
        } catch (ModelNotFoundException $e) {
            return ResponseHelper::jsonResponse(false, 'Project Not Found', null, 404);
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    public function update(ProjectUpdateRequest $request, string $id): JsonResponse
    {
        $validated = $request->validated();
        $user = $request->user();

        try {
            $existing = Project::findOrFail($id);
            $targetStoreId = isset($validated['store_id']) ? (int) $validated['store_id'] : $existing->store_id;
            $isOwner = $this->accessService->canManageProject($user, $existing->store_id)
                && $this->accessService->canManageProject($user, $targetStoreId);
            $isPic = $this->accessService->isProjectPic($user, $existing);

            if (! $isOwner && ! $isPic) {
                return ResponseHelper::jsonResponse(false, 'You do not have permission to modify this project.', null, 403);
            }

            // PIC (non-owner) may only manage project members/duties when project is not read-only
            if (! $isOwner && $isPic) {
                if ($existing->isReadOnlyStatus()) {
                    return ResponseHelper::jsonResponse(false, 'Finished or cancelled projects are read-only.', null, 422);
                }
                $nonMemberKeys = array_diff(array_keys($validated), ['member_ids', 'members', 'member_duties']);
                if (! empty($nonMemberKeys)) {
                    return ResponseHelper::jsonResponse(false, 'As PIC, you can only manage project members and tasks.', null, 403);
                }
            }

            // Finished or cancelled projects are read-only, except project owner may still update description
            if ($existing->isReadOnlyStatus()) {
                $nonDescriptionKeys = array_diff(array_keys($validated), ['description']);
                if (! empty($nonDescriptionKeys)) {
                    return ResponseHelper::jsonResponse(
                        false,
                        'Finished or cancelled projects are read-only. Only description can be updated.',
                        null,
                        422
                    );
                }
            }

            $project = $this->projectRepository->update($id, $validated);

            return ResponseHelper::jsonResponse(true, 'Project Updated Successfully', new ProjectResource($project), 200);
        } catch (ModelNotFoundException $e) {
            return ResponseHelper::jsonResponse(false, 'Project Not Found', null, 404);
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        try {
            $existing = Project::findOrFail($id);
            $user = $request->user();
            $isFullAdmin = $this->accessService->isFullAdmin($user);
            $isOwner = $this->accessService->canManageProject($user, $existing->store_id);

            if (! $isFullAdmin && ! $isOwner) {
                return ResponseHelper::jsonResponse(false, 'You do not have permission to delete this project.', null, 403);
            }

            $computedStatus = $existing->computedStatus();
            if (! $isFullAdmin && ! in_array($computedStatus, ['upcoming', 'cancelled'], true)) {
                return ResponseHelper::jsonResponse(
                    false,
                    'Only Upcoming or Cancelled projects can be deleted. Ongoing or Finished projects can only be deleted by Admin or Super Admin.',
                    null,
                    422
                );
            }

            $this->projectRepository->delete($id);

            $this->auditLogger->log('project_deleted', $user, $request, [
                'project_id' => $existing->id,
                'project_name' => $existing->name,
                'store_id' => $existing->store_id,
                'status_at_deletion' => $computedStatus,
            ], 200);

            return ResponseHelper::jsonResponse(true, 'Project Deleted Successfully', null, 200);
        } catch (ModelNotFoundException $e) {
            return ResponseHelper::jsonResponse(false, 'Project Not Found', null, 404);
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    /**
     * POST /api/v1/projects/{id}/finish
     * Mark an Upcoming or Ongoing project as Finished (project owner or PIC).
     */
    public function markFinished(Request $request, string $id): JsonResponse
    {
        try {
            $project = Project::findOrFail($id);
            $user = $request->user();

            $isOwner = $this->accessService->canManageProject($user, $project->store_id);
            $isPic = $this->accessService->isProjectPic($user, $project);

            if (! $isOwner && ! $isPic) {
                return ResponseHelper::jsonResponse(false, 'Only the project owner or PIC can mark this project as finished.', null, 403);
            }

            if ($project->isReadOnlyStatus()) {
                return ResponseHelper::jsonResponse(false, 'This project is already finished or cancelled.', null, 422);
            }

            $now = now();
            $project->update([
                'status' => 'completed',
                'finished_at' => $now,
                'completed_at' => $project->completed_at ?? $now,
            ]);

            $this->auditLogger->log('project_marked_finished', $user, $request, [
                'project_id' => $project->id,
                'project_name' => $project->name,
                'store_id' => $project->store_id,
                'finished_at' => $now->toIso8601String(),
            ], 200);

            $fresh = $this->projectRepository->getById((string) $project->id);

            return ResponseHelper::jsonResponse(true, 'Project marked as finished.', new ProjectResource($fresh), 200);
        } catch (ModelNotFoundException $e) {
            return ResponseHelper::jsonResponse(false, 'Project Not Found', null, 404);
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    /**
     * POST /api/v1/projects/{id}/cancel
     * Cancel a project (project owner only). Reason is optional.
     */
    public function cancel(Request $request, string $id): JsonResponse
    {
        try {
            $project = Project::findOrFail($id);
            $user = $request->user();

            if (! $this->accessService->canManageProject($user, $project->store_id)) {
                return ResponseHelper::jsonResponse(false, 'Only the project owner can cancel this project.', null, 403);
            }

            if ($project->isReadOnlyStatus()) {
                return ResponseHelper::jsonResponse(false, 'This project is already finished or cancelled.', null, 422);
            }

            $validated = $request->validate([
                'cancellation_reason' => ['nullable', 'string', 'max:1000'],
            ]);

            $reason = isset($validated['cancellation_reason']) && trim((string) $validated['cancellation_reason']) !== ''
                ? trim((string) $validated['cancellation_reason'])
                : null;

            $project->update([
                'status' => 'cancelled',
                'cancelled_at' => now(),
                'cancellation_reason' => $reason,
            ]);

            $this->auditLogger->log('project_cancelled', $user, $request, [
                'project_id' => $project->id,
                'project_name' => $project->name,
                'store_id' => $project->store_id,
                'cancellation_reason' => $reason,
            ], 200);

            $fresh = $this->projectRepository->getById((string) $project->id);

            return ResponseHelper::jsonResponse(true, 'Project cancelled successfully.', new ProjectResource($fresh), 200);
        } catch (ValidationException $e) {
            throw $e;
        } catch (ModelNotFoundException $e) {
            return ResponseHelper::jsonResponse(false, 'Project Not Found', null, 404);
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    /**
     * POST /api/v1/projects/{id}/apply-checklist-template
     * Optional action for PIC or project owner to populate tasks from the project type's checklist template.
     */
    public function applyChecklistTemplate(Request $request, string $id): JsonResponse
    {
        try {
            $project = Project::with('tasks')->findOrFail($id);
            $user = $request->user();

            if (! $this->accessService->canManageProjectTasks($user, $project)) {
                $msg = $project->isReadOnlyStatus()
                    ? 'Tasks cannot be added because this project is finished or cancelled.'
                    : 'Only the project PIC or project owner can apply checklist templates.';

                return ResponseHelper::jsonResponse(false, $msg, null, $project->isReadOnlyStatus() ? 422 : 403);
            }

            $templateTitles = ProjectType::checklistTemplateFor((string) $project->type);
            $existingNames = $project->tasks->pluck('name')->map(fn ($n) => strtolower(trim((string) $n)))->all();

            $createdCount = 0;
            foreach ($templateTitles as $title) {
                if (in_array(strtolower(trim($title)), $existingNames, true)) {
                    continue;
                }
                \App\Models\ProjectTask::create([
                    'project_id' => $project->id,
                    'name' => $title,
                    'priority' => 'medium',
                    'status' => 'todo',
                ]);
                $createdCount++;
            }

            $fresh = $this->projectRepository->getById((string) $project->id);

            return ResponseHelper::jsonResponse(
                true,
                $createdCount > 0 ? "Added {$createdCount} template task(s)." : 'All template tasks already exist.',
                new ProjectResource($fresh),
                200
            );
        } catch (ModelNotFoundException $e) {
            return ResponseHelper::jsonResponse(false, 'Project Not Found', null, 404);
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    public function getStatistics(): JsonResponse
    {
        try {
            $statistics = $this->projectRepository->getStatistics();

            return ResponseHelper::jsonResponse(true, 'Project Statistics Retrieved Successfully', $statistics, 200);
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    public function upcoming(Request $request): JsonResponse
    {
        try {
            $days = max(1, min(90, (int) $request->query('days', 30)));
            $projects = $this->projectRepository->getUpcoming($days);

            return ResponseHelper::jsonResponse(true, 'Upcoming Events Retrieved Successfully', ProjectResource::collection($projects), 200);
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    public function eligibleMembers(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'store_id' => 'required|integer|exists:stores,id',
            'type' => 'nullable|string',
        ]);

        $user = $request->user();
        if (! $this->accessService->canManageProject($user, (int) $validated['store_id'])) {
            return ResponseHelper::jsonResponse(false, 'You do not have permission to select members for this location.', null, 403);
        }

        try {
            $employees = $this->accessService
                ->eligibleEmployeesQuery((int) $validated['store_id'], $validated['type'] ?? null)
                ->get()
                ->map(fn ($emp) => [
                    'id' => $emp->id,
                    'code' => $emp->code,
                    'name' => $emp->user?->name,
                    'email' => $emp->user?->email,
                    'profile_photo' => \App\Helpers\StorageUrlHelper::imageUrl($emp->user?->profile_photo),
                    'job_title' => $emp->jobInformation?->job_title,
                    'work_location' => $emp->jobInformation?->work_location,
                    'store_id' => $emp->jobInformation?->store_id,
                    'store_name' => $emp->jobInformation?->store?->name,
                    'is_event_staff' => ($emp->jobInformation?->work_location instanceof \BackedEnum
                        ? $emp->jobInformation->work_location->value
                        : (string) $emp->jobInformation?->work_location) === 'event',
                    'user' => [
                        'id' => $emp->user?->id,
                        'name' => $emp->user?->name,
                        'email' => $emp->user?->email,
                        'profile_photo' => \App\Helpers\StorageUrlHelper::imageUrl($emp->user?->profile_photo),
                    ],
                    'job_information' => [
                        'job_title' => $emp->jobInformation?->job_title,
                        'work_location' => $emp->jobInformation?->work_location instanceof \BackedEnum
                            ? $emp->jobInformation->work_location->value
                            : (string) $emp->jobInformation?->work_location,
                        'store_id' => $emp->jobInformation?->store_id,
                        'store' => $emp->jobInformation?->store ? [
                            'id' => $emp->jobInformation->store->id,
                            'name' => $emp->jobInformation->store->name,
                            'type' => $emp->jobInformation->store->type,
                        ] : null,
                    ],
                ]);

            return ResponseHelper::jsonResponse(true, 'Eligible Members Retrieved Successfully', $employees, 200);
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }
}
