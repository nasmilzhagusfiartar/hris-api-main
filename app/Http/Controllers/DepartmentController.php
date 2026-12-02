<?php

namespace App\Http\Controllers;

use App\Helpers\ResponseHelper;
use App\Http\Resources\DepartmentResource;
use App\Http\Resources\PaginateResource;
use App\Models\Department;
use App\Services\MfaAuditLogger;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Middleware\PermissionMiddleware;

class DepartmentController extends Controller implements HasMiddleware
{
    public function __construct(
        private MfaAuditLogger $auditLogger
    ) {}

    public static function middleware(): array
    {
        return [
            new Middleware(PermissionMiddleware::using(['department-list|department-create|department-edit|department-delete']), only: ['index', 'show']),
            new Middleware(PermissionMiddleware::using(['department-create']), only: ['store']),
            new Middleware(PermissionMiddleware::using(['department-edit']), only: ['update', 'toggleActive']),
            new Middleware(PermissionMiddleware::using(['department-delete']), only: ['destroy']),
        ];
    }

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'search' => 'nullable|string|max:120',
            'is_active' => 'nullable|in:0,1,true,false',
            'row_per_page' => 'nullable|integer|min:1|max:100',
            'all' => 'nullable|in:0,1,true,false',
        ]);

        try {
            $query = Department::query()
                ->withCount('activeJobInformations')
                ->orderBy('sort_order')
                ->orderBy('name');

            if (! empty($validated['search'])) {
                $like = '%'.trim($validated['search']).'%';
                $query->where(function ($q) use ($like) {
                    $q->where('name', 'like', $like)
                        ->orWhere('code', 'like', $like)
                        ->orWhere('description', 'like', $like);
                });
            }

            if (array_key_exists('is_active', $validated) && $validated['is_active'] !== null && $validated['is_active'] !== '') {
                $active = filter_var($validated['is_active'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                if ($active !== null) {
                    $query->where('is_active', $active);
                }
            }

            if (filter_var($validated['all'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                $items = $query->get();

                return ResponseHelper::jsonResponse(true, 'Departments Retrieved Successfully', DepartmentResource::collection($items), 200);
            }

            $perPage = (int) ($validated['row_per_page'] ?? 15);
            $paginated = $query->paginate($perPage);

            return ResponseHelper::jsonResponse(true, 'Departments Retrieved Successfully', PaginateResource::make($paginated, DepartmentResource::class), 200);
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    public function show(string $id): JsonResponse
    {
        try {
            $department = Department::withCount('activeJobInformations')->findOrFail($id);

            return ResponseHelper::jsonResponse(true, 'Department Retrieved Successfully', new DepartmentResource($department), 200);
        } catch (ModelNotFoundException $e) {
            return ResponseHelper::jsonResponse(false, 'Department Not Found', null, 404);
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    public function store(Request $request): JsonResponse
    {
        $rawCode = strtoupper(trim((string) $request->input('code', '')));
        $rawName = trim((string) $request->input('name', ''));
        $request->merge(['code' => $rawCode, 'name' => $rawName]);

        $validated = $request->validate([
            'code' => ['required', 'string', 'max:50', 'regex:/^[A-Z0-9_-]+$/'],
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:500'],
            'is_active' => ['nullable', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:9999'],
        ], [
            'code.regex' => 'Department code must be uppercase letters, numbers, underscores, or hyphens without spaces.',
        ]);

        $this->assertCaseInsensitiveUnique($validated['code'], $validated['name']);

        try {
            $department = Department::create([
                'code' => $validated['code'],
                'name' => $validated['name'],
                'description' => $validated['description'] ?? null,
                'is_active' => $validated['is_active'] ?? true,
                'sort_order' => $validated['sort_order'] ?? ((int) Department::max('sort_order') + 1),
            ]);

            $this->auditLogger->log('department_created', $request->user(), $request, [
                'department_id' => $department->id,
                'code' => $department->code,
                'name' => $department->name,
            ], 201);

            $department->loadCount('activeJobInformations');

            return ResponseHelper::jsonResponse(true, 'Department Created Successfully', new DepartmentResource($department), 201);
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    public function update(Request $request, string $id): JsonResponse
    {
        try {
            $department = Department::findOrFail($id);
        } catch (ModelNotFoundException $e) {
            return ResponseHelper::jsonResponse(false, 'Department Not Found', null, 404);
        }

        if ($request->has('code')) {
            $request->merge(['code' => strtoupper(trim((string) $request->input('code')))]);
        }
        if ($request->has('name')) {
            $request->merge(['name' => trim((string) $request->input('name'))]);
        }

        $validated = $request->validate([
            'code' => ['sometimes', 'required', 'string', 'max:50', 'regex:/^[A-Z0-9_-]+$/'],
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:500'],
            'is_active' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:9999'],
        ], [
            'code.regex' => 'Department code must be uppercase letters, numbers, underscores, or hyphens without spaces.',
        ]);

        $this->assertCaseInsensitiveUnique(
            $validated['code'] ?? $department->code,
            $validated['name'] ?? $department->name,
            $department->id
        );

        try {
            $department->update($validated);
            $department->loadCount('activeJobInformations');

            $this->auditLogger->log('department_updated', $request->user(), $request, [
                'department_id' => $department->id,
                'code' => $department->code,
                'name' => $department->name,
                'is_active' => $department->is_active,
            ], 200);

            return ResponseHelper::jsonResponse(true, 'Department Updated Successfully', new DepartmentResource($department), 200);
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    public function toggleActive(Request $request, string $id): JsonResponse
    {
        try {
            $department = Department::findOrFail($id);
            $department->is_active = ! $department->is_active;
            $department->save();
            $department->loadCount('activeJobInformations');

            $event = $department->is_active ? 'department_activated' : 'department_deactivated';
            $this->auditLogger->log($event, $request->user(), $request, [
                'department_id' => $department->id,
                'code' => $department->code,
                'name' => $department->name,
                'is_active' => $department->is_active,
            ], 200);

            return ResponseHelper::jsonResponse(
                true,
                $department->is_active ? 'Department Activated Successfully' : 'Department Deactivated Successfully',
                new DepartmentResource($department),
                200
            );
        } catch (ModelNotFoundException $e) {
            return ResponseHelper::jsonResponse(false, 'Department Not Found', null, 404);
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        try {
            $department = Department::findOrFail($id);
            $activeCount = $department->activeJobInformations()->count();

            if ($activeCount > 0) {
                return ResponseHelper::jsonResponse(
                    false,
                    "Department cannot be deleted because it is still assigned to {$activeCount} active employee(s). You may deactivate it instead.",
                    null,
                    422
                );
            }

            $meta = [
                'department_id' => $department->id,
                'code' => $department->code,
                'name' => $department->name,
            ];
            $department->delete();

            $this->auditLogger->log('department_deleted', $request->user(), $request, $meta, 200);

            return ResponseHelper::jsonResponse(true, 'Department Deleted Successfully', null, 200);
        } catch (ModelNotFoundException $e) {
            return ResponseHelper::jsonResponse(false, 'Department Not Found', null, 404);
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    private function assertCaseInsensitiveUnique(string $code, string $name, ?int $ignoreId = null): void
    {
        $errors = [];

        $codeExists = Department::withTrashed()
            ->whereRaw('LOWER(code) = ?', [strtolower($code)])
            ->when($ignoreId !== null, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->exists();
        if ($codeExists) {
            $errors['code'] = ['The department code has already been taken.'];
        }

        $nameExists = Department::withTrashed()
            ->whereRaw('LOWER(name) = ?', [strtolower($name)])
            ->when($ignoreId !== null, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->exists();
        if ($nameExists) {
            $errors['name'] = ['The department name has already been taken.'];
        }

        if (! empty($errors)) {
            throw ValidationException::withMessages($errors);
        }
    }
}
