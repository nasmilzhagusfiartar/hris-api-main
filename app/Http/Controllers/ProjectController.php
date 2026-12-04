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
            new Middleware(PermissionMiddleware::using(['project-list|project-create|project-edit|project-delete']), only: ['index', 'getAllPaginated', 'show', 'getStatistics', 'upcoming', 'eligibleMembers', 'start', 'complete']),
            new Middleware(PermissionMiddleware::using(['project-create']), only: ['store']),
            new Middleware(PermissionMiddleware::using(['project-edit']), only: ['update']),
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
            'status' => 'nullable|string|in:'.implode(',', array_column(ProjectStatus::cases(), 'value')),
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

            if (
                ! $this->accessService->canManageProject($user, $existing->store_id)
                || ! $this->accessService->canManageProject($user, $targetStoreId)
            ) {
                return ResponseHelper::jsonResponse(false, 'You do not have permission to modify this project.', null, 403);
            }

            if ($existing->isReadOnlyStatus()) {
                return ResponseHelper::jsonResponse(false, 'Completed or cancelled projects are read-only and cannot be modified.', null, 422);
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
            if (! $this->accessService->canManageProject($request->user(), $existing->store_id)) {
                return ResponseHelper::jsonResponse(false, 'You do not have permission to delete this project.', null, 403);
            }

            $this->projectRepository->delete($id);

            return ResponseHelper::jsonResponse(true, 'Project Deleted Successfully', null, 200);
        } catch (ModelNotFoundException $e) {
            return ResponseHelper::jsonResponse(false, 'Project Not Found', null, 404);
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    /**
     * POST /api/v1/projects/{id}/start
     * Manually start a planned project early (PIC or project owner).
     */
    public function start(Request $request, string $id): JsonResponse
    {
        try {
            $project = Project::findOrFail($id);
            $user = $request->user();

            if (! $this->accessService->canManageProject($user, $project->store_id) && ! $this->accessService->isProjectPic($user, $project)) {
                return ResponseHelper::jsonResponse(false, 'Only the project PIC or project owner can start this project.', null, 403);
            }

            if ($project->isReadOnlyStatus()) {
                return ResponseHelper::jsonResponse(false, 'Completed or cancelled projects cannot be started.', null, 422);
            }

            if ((string) $project->status !== 'planned') {
                return ResponseHelper::jsonResponse(false, 'Only planned projects can be started.', null, 422);
            }

            $project->update([
                'status' => 'ongoing',
                'started_at' => now(),
            ]);

            $this->auditLogger->log('project_started', $user, $request, [
                'project_id' => $project->id,
                'project_name' => $project->name,
                'store_id' => $project->store_id,
                'trigger' => 'manual',
            ], 200);

            $fresh = $this->projectRepository->getById((string) $project->id);

            return ResponseHelper::jsonResponse(true, 'Project started successfully.', new ProjectResource($fresh), 200);
        } catch (ModelNotFoundException $e) {
            return ResponseHelper::jsonResponse(false, 'Project Not Found', null, 404);
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    /**
     * POST /api/v1/projects/{id}/complete
     * Complete a project (PIC or project owner). Requires all tasks finished and Actual Cost (+ Actual Sales if Target Sales is set).
     */
    public function complete(Request $request, string $id): JsonResponse
    {
        try {
            $project = Project::with('tasks')->findOrFail($id);
            $user = $request->user();

            if (! $this->accessService->canManageProject($user, $project->store_id) && ! $this->accessService->isProjectPic($user, $project)) {
                return ResponseHelper::jsonResponse(false, 'Only the project PIC or project owner can complete this project.', null, 403);
            }

            if ($project->isReadOnlyStatus()) {
                return ResponseHelper::jsonResponse(false, 'This project is already completed or cancelled.', null, 422);
            }

            $unfinished = $project->tasks
                ->whereIn('status', ['todo', 'in_progress', 'review'])
                ->values()
                ->map(fn ($t) => [
                    'id' => $t->id,
                    'name' => $t->name,
                    'status' => $t->status,
                ])
                ->all();

            if (! empty($unfinished)) {
                return ResponseHelper::jsonResponse(
                    false,
                    'Cannot complete project while there are unfinished tasks.',
                    ['unfinished_tasks' => $unfinished],
                    422
                );
            }

            $requiresActualSales = $project->supportsSalesTarget() && $project->target_sales !== null;

            $rules = [
                'actual_cost' => ['required', 'numeric', 'min:0', 'max:999999999999'],
                'actual_sales' => $requiresActualSales
                    ? ['required', 'numeric', 'min:0', 'max:999999999999']
                    : ['nullable', 'numeric', 'min:0', 'max:999999999999'],
                'cost_notes' => ['nullable', 'string', 'max:2000'],
            ];

            $validated = $request->validate($rules, [
                'actual_cost.required' => 'Actual cost is required to complete this project.',
                'actual_sales.required' => 'Actual sales is required because this project has a sales target.',
            ]);

            $actualSales = $project->supportsSalesTarget() && array_key_exists('actual_sales', $validated) && $validated['actual_sales'] !== null
                ? (float) $validated['actual_sales']
                : null;

            $project->update([
                'status' => 'completed',
                'completed_at' => now(),
                'started_at' => $project->started_at ?? now(),
                'actual_cost' => (float) $validated['actual_cost'],
                'actual_sales' => $actualSales,
                'cost_notes' => isset($validated['cost_notes']) && trim((string) $validated['cost_notes']) !== ''
                    ? trim((string) $validated['cost_notes'])
                    : $project->cost_notes,
            ]);

            $this->auditLogger->log('project_completed', $user, $request, [
                'project_id' => $project->id,
                'project_name' => $project->name,
                'store_id' => $project->store_id,
                'actual_cost' => (float) $validated['actual_cost'],
                'actual_sales' => $actualSales,
            ], 200);

            $fresh = $this->projectRepository->getById((string) $project->id);

            return ResponseHelper::jsonResponse(true, 'Project completed successfully.', new ProjectResource($fresh), 200);
        } catch (ValidationException $e) {
            throw $e;
        } catch (ModelNotFoundException $e) {
            return ResponseHelper::jsonResponse(false, 'Project Not Found', null, 404);
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    /**
     * POST /api/v1/projects/{id}/cancel
     * Cancel a project (project owner only). Requires a cancellation reason (min 10 chars).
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
                return ResponseHelper::jsonResponse(false, 'This project is already completed or cancelled.', null, 422);
            }

            $validated = $request->validate([
                'cancellation_reason' => ['required', 'string', 'min:10', 'max:1000'],
            ], [
                'cancellation_reason.required' => 'Cancellation reason is required.',
                'cancellation_reason.min' => 'Cancellation reason must be at least 10 characters.',
            ]);

            $project->update([
                'status' => 'cancelled',
                'cancelled_at' => now(),
                'cancellation_reason' => trim($validated['cancellation_reason']),
            ]);

            $this->auditLogger->log('project_cancelled', $user, $request, [
                'project_id' => $project->id,
                'project_name' => $project->name,
                'store_id' => $project->store_id,
                'cancellation_reason' => trim($validated['cancellation_reason']),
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
                    'store_name' => $emp->jobInformation?->store?->name ?: 'Head Office',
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
