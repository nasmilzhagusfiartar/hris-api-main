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
        private ProjectAccessService $accessService
    ) {}

    public static function middleware(): array
    {
        return [
            new Middleware(PermissionMiddleware::using(['project-list|project-create|project-edit|project-delete']), only: ['index', 'getAllPaginated', 'show', 'getStatistics', 'upcoming', 'eligibleMembers']),
            new Middleware(PermissionMiddleware::using(['project-create']), only: ['store']),
            new Middleware(PermissionMiddleware::using(['project-edit']), only: ['update']),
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
