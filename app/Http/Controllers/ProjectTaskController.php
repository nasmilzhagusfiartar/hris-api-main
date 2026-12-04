<?php

namespace App\Http\Controllers;

use App\Helpers\ResponseHelper;
use App\Http\Requests\ProjectTaskStoreRequest;
use App\Http\Requests\ProjectTaskUpdateRequest;
use App\Http\Resources\PaginateResource;
use App\Http\Resources\ProjectTaskResource;
use App\Interfaces\ProjectTaskRepositoryInterface;
use App\Models\Project;
use App\Models\ProjectTask;
use App\Services\ProjectAccessService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Middleware\PermissionMiddleware;

class ProjectTaskController extends Controller implements HasMiddleware
{
    public function __construct(
        private ProjectTaskRepositoryInterface $projectTaskRepository,
        private ProjectAccessService $accessService
    ) {}

    public static function middleware(): array
    {
        return [
            new Middleware(PermissionMiddleware::using(['task-list|task-create|task-edit|task-delete']), only: ['index', 'getAllPaginated', 'getByProject', 'getByProjectPaginated', 'show']),
            new Middleware(PermissionMiddleware::using(['task-create']), only: ['store']),
            new Middleware(PermissionMiddleware::using(['task-edit']), only: ['update']),
            new Middleware(PermissionMiddleware::using(['task-delete']), only: ['destroy']),
        ];
    }

    public function index(Request $request)
    {
        try {
            $tasks = $this->projectTaskRepository->getAll(
                $request->search,
                $request->project_id ? (int) $request->project_id : null,
                $request->limit ? (int) $request->limit : null,
                true
            );

            return ResponseHelper::jsonResponse(true, 'Tasks Retrieved Successfully', ProjectTaskResource::collection($tasks), 200);
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    public function getAllPaginated(Request $request)
    {
        $validated = $request->validate([
            'search' => 'nullable|string',
            'project_id' => 'nullable|integer',
            'row_per_page' => 'required|integer|min:1',
        ]);

        try {
            $tasks = $this->projectTaskRepository->getAllPaginated(
                $validated['search'] ?? null,
                isset($validated['project_id']) ? (int) $validated['project_id'] : null,
                (int) $validated['row_per_page']
            );

            return ResponseHelper::jsonResponse(true, 'Tasks Retrieved Successfully', PaginateResource::make($tasks, ProjectTaskResource::class), 200);
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    public function getByProject(Request $request, int $projectId)
    {
        try {
            $project = Project::findOrFail($projectId);
            if (! $this->accessService->canViewProject($request->user(), $project)) {
                return ResponseHelper::jsonResponse(false, 'Forbidden', null, 403);
            }

            $tasks = $this->projectTaskRepository->getByProjectId($projectId);

            return ResponseHelper::jsonResponse(true, 'Project Tasks Retrieved Successfully', ProjectTaskResource::collection($tasks), 200);
        } catch (ModelNotFoundException $e) {
            return ResponseHelper::jsonResponse(false, 'Project Not Found', null, 404);
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    public function store(ProjectTaskStoreRequest $request)
    {
        $validated = $request->validated();

        try {
            $project = Project::findOrFail((int) $validated['project_id']);
            $user = $request->user();

            if (! $this->accessService->canManageProjectTasks($user, $project)) {
                $msg = $project->isReadOnlyStatus()
                    ? 'Tasks cannot be added because this project is completed or cancelled.'
                    : 'You do not have permission to create tasks for this project.';

                return ResponseHelper::jsonResponse(false, $msg, null, 403);
            }

            if (! empty($validated['assignee_id'])) {
                if (! $this->accessService->isActiveProjectMember($project, (int) $validated['assignee_id'])) {
                    throw ValidationException::withMessages([
                        'assignee_id' => ['Task assignee must be an active member of this project.'],
                    ]);
                }
            }

            $task = $this->projectTaskRepository->create($validated);

            return ResponseHelper::jsonResponse(true, 'Task Created Successfully', new ProjectTaskResource($task), 201);
        } catch (ValidationException $e) {
            throw $e;
        } catch (ModelNotFoundException $e) {
            return ResponseHelper::jsonResponse(false, 'Project Not Found', null, 404);
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    public function show(Request $request, string $id)
    {
        try {
            $task = $this->projectTaskRepository->getById($id);
            if (! $task->project || ! $this->accessService->canViewProject($request->user(), $task->project)) {
                return ResponseHelper::jsonResponse(false, 'Forbidden', null, 403);
            }

            return ResponseHelper::jsonResponse(true, 'Task Retrieved Successfully', new ProjectTaskResource($task), 200);
        } catch (ModelNotFoundException $e) {
            return ResponseHelper::jsonResponse(false, 'Task Not Found', null, 404);
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    public function update(ProjectTaskUpdateRequest $request, string $id)
    {
        $validated = $request->validated();
        $user = $request->user();

        try {
            $existing = ProjectTask::with('project')->findOrFail($id);
            $project = $existing->project;

            if (! $project) {
                return ResponseHelper::jsonResponse(false, 'Project Not Found', null, 404);
            }

            $canManage = $this->accessService->canManageProjectTasks($user, $project);
            $canUpdateOwnStatus = $this->accessService->canUpdateOwnTaskStatus($user, $project, $existing);

            if (! $canManage && ! $canUpdateOwnStatus) {
                $msg = $project->isReadOnlyStatus()
                    ? 'Tasks cannot be modified because this project is completed or cancelled.'
                    : 'You do not have permission to update this task.';

                return ResponseHelper::jsonResponse(false, $msg, null, 403);
            }

            // Regular project member (assignee) may only update status of their own task
            if (! $canManage) {
                $nonStatusKeys = array_diff(array_keys($validated), ['status']);
                if (! empty($nonStatusKeys)) {
                    return ResponseHelper::jsonResponse(false, 'You can only update the status of tasks assigned to you.', null, 403);
                }
            } elseif (! empty($validated['assignee_id'])) {
                if (! $this->accessService->isActiveProjectMember($project, (int) $validated['assignee_id'])) {
                    throw ValidationException::withMessages([
                        'assignee_id' => ['Task assignee must be an active member of this project.'],
                    ]);
                }
            }

            // Enforce task status transition state machine & PIC/owner review rules
            if (array_key_exists('status', $validated) && $validated['status'] !== $existing->status) {
                $from = (string) $existing->status;
                $to = (string) $validated['status'];

                $allowedTransitions = [
                    'todo' => ['in_progress', 'cancelled'],
                    'in_progress' => ['review', 'cancelled'],
                    'review' => ['done', 'in_progress', 'cancelled'],
                    'done' => [],
                    'cancelled' => [],
                ];

                if (! in_array($to, $allowedTransitions[$from] ?? [], true)) {
                    return ResponseHelper::jsonResponse(
                        false,
                        "Invalid task status transition from '{$from}' to '{$to}'.",
                        null,
                        422
                    );
                }

                // Only PIC or project owner may approve (review -> done), return (review -> in_progress), or cancel
                $requiresReviewer = ($from === 'review' && in_array($to, ['done', 'in_progress'], true))
                    || $to === 'cancelled';

                if ($requiresReviewer && ! $canManage) {
                    return ResponseHelper::jsonResponse(
                        false,
                        'Only the project PIC or project owner can approve, return, or cancel tasks.',
                        null,
                        403
                    );
                }

                // Clear review_note when moving forward to review or done unless explicitly supplied
                if ($to === 'done' && ! array_key_exists('review_note', $validated)) {
                    $validated['review_note'] = null;
                }
            }

            $task = $this->projectTaskRepository->update($id, $validated);

            return ResponseHelper::jsonResponse(true, 'Task Updated Successfully', new ProjectTaskResource($task), 200);
        } catch (ValidationException $e) {
            throw $e;
        } catch (ModelNotFoundException $e) {
            return ResponseHelper::jsonResponse(false, 'Task Not Found', null, 404);
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    public function destroy(Request $request, string $id)
    {
        try {
            $existing = ProjectTask::with('project')->findOrFail($id);
            $project = $existing->project;

            if (! $project || ! $this->accessService->canManageProjectTasks($request->user(), $project)) {
                $msg = $project && $project->isReadOnlyStatus()
                    ? 'Tasks cannot be deleted because this project is completed or cancelled.'
                    : 'You do not have permission to delete this task.';

                return ResponseHelper::jsonResponse(false, $msg, null, 403);
            }

            $this->projectTaskRepository->delete($id);

            return ResponseHelper::jsonResponse(true, 'Task Deleted Successfully', null, 200);
        } catch (ModelNotFoundException $e) {
            return ResponseHelper::jsonResponse(false, 'Task Not Found', null, 404);
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }
}
