<?php

namespace App\Http\Controllers;

use App\Enums\Department;
use App\Enums\EmploymentType;
use App\Enums\JobStatus;
use App\Enums\WorkLocation;
use App\Helpers\ResponseHelper;
use App\Http\Requests\EmployeeProfileStoreRequest;
use App\Http\Requests\EmployeeProfileUpdateRequest;
use App\Http\Resources\EmployeeProfileResource;
use App\Http\Resources\PaginateResource;
use App\Http\Resources\ProjectResource;
use App\Http\Resources\TeamMemberResource;
use App\Http\Resources\TeamResource;
use App\Http\Resources\UserResource;
use App\Interfaces\EmployeeProfileRepositoryInterface;
use App\Models\EmployeeProfile;
use App\Services\EmployeeProfilePdfService;
use App\Services\MfaAuditLogger;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Symfony\Component\HttpKernel\Exception\HttpException;

class EmployeeProfileController extends Controller implements HasMiddleware
{
    private EmployeeProfileRepositoryInterface $employeeProfileRepository;

    private EmployeeProfilePdfService $pdfService;

    private MfaAuditLogger $auditLogger;

    public function __construct(
        EmployeeProfileRepositoryInterface $employeeProfileRepository,
        EmployeeProfilePdfService $pdfService,
        MfaAuditLogger $auditLogger
    ) {
        $this->employeeProfileRepository = $employeeProfileRepository;
        $this->pdfService = $pdfService;
        $this->auditLogger = $auditLogger;
    }

    public static function middleware()
    {
        return [
            new Middleware(PermissionMiddleware::using(['employee-list|employee-create|employee-edit|employee-delete']), only: ['index', 'getAllPaginated', 'show', 'getStatistics']),
            new Middleware(PermissionMiddleware::using(['employee-list|employee-create|employee-edit|employee-delete|profile-view']), only: ['getPerformanceStatistics']),
            new Middleware(PermissionMiddleware::using(['employee-create']), only: ['store']),
            new Middleware(PermissionMiddleware::using(['employee-edit']), only: ['update']),
            new Middleware(PermissionMiddleware::using(['employee-delete']), only: ['destroy']),
            new Middleware(PermissionMiddleware::using(['employee-export']), only: ['exportPdf']),
            new Middleware(PermissionMiddleware::using(['profile-view']), only: ['getMyProfile', 'exportMyProfilePdf']),
            new Middleware(PermissionMiddleware::using(['team-view']), only: ['getMyTeam', 'getMyTeamMembers', 'getMyTeamProjects']),
        ];
    }

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request): JsonResponse
    {
        try {
            $employees = $this->employeeProfileRepository->getAll(
                $request->search,
                $request->status,
                $request->type ?? $request->employment_type,
                $request->work_location,
                $request->project_id,
                $request->limit,
                true,
                $request->department_id ? (string) $request->department_id : $request->department,
                $request->store_id,
                $request->vendor_name
            );

            return ResponseHelper::jsonResponse(true, 'Employee Retrieved Successfully', EmployeeProfileResource::collection($employees), 200);
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    public function getAllPaginated(Request $request): JsonResponse
    {
        $request = $request->validate([
            'search' => 'nullable|string|max:150',
            'status' => 'nullable|string|in:'.implode(',', array_column(JobStatus::cases(), 'value')),
            'type' => 'nullable|string|in:'.implode(',', array_column(EmploymentType::cases(), 'value')),
            'employment_type' => 'nullable|string|in:'.implode(',', array_column(EmploymentType::cases(), 'value')),
            'work_location' => 'nullable|string|in:'.implode(',', array_column(WorkLocation::cases(), 'value')),
            'project_id' => 'nullable|integer|min:1',
            'department_id' => 'nullable|integer|min:1',
            'department' => 'nullable|string|max:100',
            'store_id' => 'nullable|integer|min:1',
            'vendor_name' => 'nullable|string|max:120',
            'row_per_page' => 'required|integer|min:1|max:100',
        ]);

        try {
            $employees = $this->employeeProfileRepository->getAllPaginated(
                $request['search'] ?? null,
                $request['status'] ?? null,
                $request['type'] ?? $request['employment_type'] ?? null,
                $request['work_location'] ?? null,
                $request['project_id'] ?? null,
                $request['row_per_page'],
                isset($request['department_id']) ? (string) $request['department_id'] : ($request['department'] ?? null),
                isset($request['store_id']) ? (string) $request['store_id'] : null,
                $request['vendor_name'] ?? null
            );

            return ResponseHelper::jsonResponse(true, 'Employee Retrieved Successfully', PaginateResource::make($employees, EmployeeProfileResource::class), 200);
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(EmployeeProfileStoreRequest $request): JsonResponse
    {
        $request = $request->validated();

        try {
            $employee = $this->employeeProfileRepository->create($request);

            return ResponseHelper::jsonResponse(true, 'Employee Created Successfully', new EmployeeProfileResource($employee), 201);
        } catch (HttpException $e) {
            return ResponseHelper::jsonResponse(false, $e->getMessage(), null, $e->getStatusCode());
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    /**
     * Display the specified resource.
     */
    public function show(string $id): JsonResponse
    {
        try {
            $employee = $this->employeeProfileRepository->getById($id);

            return ResponseHelper::jsonResponse(true, 'Employee Retrieved Successfully', new EmployeeProfileResource($employee), 200);
        } catch (ModelNotFoundException $e) {
            return ResponseHelper::jsonResponse(false, 'Employee Not Found', null, 404);
        } catch (HttpException $e) {
            return ResponseHelper::jsonResponse(false, $e->getMessage(), null, $e->getStatusCode());
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(EmployeeProfileUpdateRequest $request, string $id): JsonResponse
    {
        $request = $request->validated();

        try {
            $employee = $this->employeeProfileRepository->update($id, $request);

            return ResponseHelper::jsonResponse(true, 'Employee Updated Successfully', new EmployeeProfileResource($employee), 200);
        } catch (ModelNotFoundException $e) {
            return ResponseHelper::jsonResponse(false, 'Employee Not Found', null, 404);
        } catch (HttpException $e) {
            return ResponseHelper::jsonResponse(false, $e->getMessage(), null, $e->getStatusCode());
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(string $id): JsonResponse
    {
        try {
            $this->employeeProfileRepository->delete($id);

            return ResponseHelper::jsonResponse(true, 'Employee Deleted Successfully', null, 200);
        } catch (ModelNotFoundException $e) {
            return ResponseHelper::jsonResponse(false, 'Employee Not Found', null, 404);
        } catch (HttpException $e) {
            return ResponseHelper::jsonResponse(false, $e->getMessage(), null, $e->getStatusCode());
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    /**
     * Get employee statistics
     */
    public function getStatistics(Request $request): JsonResponse
    {
        try {
            $storeId = $request->query('store_id') ? (int) $request->query('store_id') : null;
            $statistics = $this->employeeProfileRepository->getStatistics($storeId);

            return ResponseHelper::jsonResponse(true, 'Employee statistics fetched successfully', $statistics, 200);
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    /**
     * Get employee performance statistics
     */
    public function getPerformanceStatistics(string $id): JsonResponse
    {
        try {
            $statistics = $this->employeeProfileRepository->getPerformanceStatistics($id);

            return ResponseHelper::jsonResponse(true, 'Employee performance statistics fetched successfully', $statistics, 200);
        } catch (ModelNotFoundException $e) {
            return ResponseHelper::jsonResponse(false, 'Employee Not Found', null, 404);
        } catch (HttpException $e) {
            return ResponseHelper::jsonResponse(false, $e->getMessage(), null, $e->getStatusCode());
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    /**
     * Get my profile (authenticated employee)
     */
    public function getMyProfile(): JsonResponse
    {
        try {
            $employee = $this->employeeProfileRepository->getMyProfile();

            return ResponseHelper::jsonResponse(true, 'Employee Profile Retrieved Successfully', new EmployeeProfileResource($employee), 200);
        } catch (ModelNotFoundException $e) {
            // Gracefully handle system accounts (e.g. super-admin, manager) that do not have an EmployeeProfile row
            $user = auth()->user();
            if ($user) {
                $user->loadMissing('roles');

                return ResponseHelper::jsonResponse(true, 'User Profile Retrieved Successfully', [
                    'id' => null,
                    'code' => '-',
                    'identity_number' => '-',
                    'phone' => '-',
                    'date_of_birth' => null,
                    'gender' => '-',
                    'hobby' => '-',
                    'place_of_birth' => '-',
                    'address' => '-',
                    'city' => '-',
                    'postal_code' => '-',
                    'preferred_language' => '-',
                    'additional_notes' => null,
                    'user' => new UserResource($user),
                    'team' => null,
                    'job_information' => null,
                    'bank_information' => null,
                    'emergency_contacts' => [],
                ], 200);
            }

            return ResponseHelper::jsonResponse(false, 'Employee Profile Not Found', null, 404);
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    /**
     * Get my team (authenticated employee)
     */
    public function getMyTeam(): JsonResponse
    {
        try {
            $team = $this->employeeProfileRepository->getMyTeam();

            if (! $team) {
                return ResponseHelper::jsonResponse(
                    true,
                    'You are not assigned to any team yet. Please contact HR.',
                    null,
                    200
                );
            }

            return ResponseHelper::jsonResponse(true, 'Team Retrieved Successfully', new TeamResource($team), 200);
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    /**
     * Get my team members (authenticated employee)
     */
    public function getMyTeamMembers(): JsonResponse
    {
        try {
            $members = $this->employeeProfileRepository->getMyTeamMembers();

            return ResponseHelper::jsonResponse(true, 'Team members Retrieved Successfully', TeamMemberResource::collection($members), 200);
        } catch (ModelNotFoundException $e) {
            return ResponseHelper::jsonResponse(false, 'Team Not Found', null, 404);
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    /**
     * Get my team projects (authenticated employee)
     */
    public function getMyTeamProjects(): JsonResponse
    {
        try {
            $projects = $this->employeeProfileRepository->getMyTeamProjects();

            return ResponseHelper::jsonResponse(true, 'Team projects Retrieved Successfully', ProjectResource::collection($projects), 200);
        } catch (ModelNotFoundException $e) {
            return ResponseHelper::jsonResponse(false, 'Team Not Found', null, 404);
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    /**
     * Export an employee profile as a printable A4 PDF document.
     */
    public function exportPdf(Request $request, string $id): Response|JsonResponse
    {
        $validated = $request->validate([
            'include_salary' => 'nullable|boolean',
            'show_full_sensitive' => 'nullable|boolean',
        ]);

        try {
            $actor = $request->user();
            $employee = EmployeeProfile::with(['user.roles', 'jobInformation.store', 'jobInformation.team', 'educations', 'emergencyContacts', 'bankInformation'])
                ->findOrFail($id);

            if ($actor->isStoreHead()) {
                $managedStoreIds = $actor->managedStoreIds();
                $employeeStoreId = $employee->jobInformation?->store_id;
                if (! $employeeStoreId || ! in_array((int) $employeeStoreId, array_map('intval', $managedStoreIds), true)) {
                    return ResponseHelper::jsonResponse(
                        false,
                        'You do not have permission to export employees outside your store.',
                        null,
                        403
                    );
                }
            }

            $result = $this->pdfService->generate($employee, $actor, $request, [
                'include_salary' => filter_var($validated['include_salary'] ?? false, FILTER_VALIDATE_BOOLEAN),
                'show_full_sensitive' => filter_var($validated['show_full_sensitive'] ?? false, FILTER_VALIDATE_BOOLEAN),
                'is_self_export' => false,
            ]);

            return response($result['content'], 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'attachment; filename="'.$result['filename'].'"',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        } catch (ModelNotFoundException $e) {
            return ResponseHelper::jsonResponse(false, 'Employee Not Found', null, 404);
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    /**
     * Export the authenticated user's own employee profile as a PDF document.
     */
    public function exportMyProfilePdf(Request $request): Response|JsonResponse
    {
        try {
            $actor = $request->user();
            $employee = EmployeeProfile::with(['user.roles', 'jobInformation.store', 'jobInformation.team', 'educations', 'emergencyContacts', 'bankInformation'])
                ->where('user_id', $actor->id)
                ->firstOrFail();

            $result = $this->pdfService->generate($employee, $actor, $request, [
                'include_salary' => false,
                'show_full_sensitive' => false,
                'is_self_export' => true,
            ]);

            return response($result['content'], 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'attachment; filename="'.$result['filename'].'"',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        } catch (ModelNotFoundException $e) {
            return ResponseHelper::jsonResponse(false, 'Employee Profile Not Found', null, 404);
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    /**
     * Reveal full sensitive biodata (NIK, NPWP, BPJS, Bank Account) for super-admin/hr only, with audit log.
     */
    public function getSensitiveData(Request $request, string $id): JsonResponse
    {
        $actor = $request->user();
        if (! $actor || ! $actor->hasAnyRole(['super-admin', 'hr'])) {
            return ResponseHelper::jsonResponse(
                false,
                'Only Super Admin and HR are authorized to view full sensitive data.',
                null,
                403
            );
        }

        try {
            $employee = EmployeeProfile::with(['bankInformation'])->findOrFail($id);

            $this->auditLogger->log(
                'sensitive_data_viewed',
                $actor,
                $request,
                [
                    'employee_profile_id' => $employee->id,
                    'employee_code' => $employee->code,
                    'target_user_id' => $employee->user_id,
                    'actor_id' => $actor->id,
                    'actor_name' => $actor->name,
                    'ip_address' => $request->ip() ?: '127.0.0.1',
                    'viewed_at' => now('Asia/Jakarta')->toIso8601String(),
                ],
                200
            );

            return ResponseHelper::jsonResponse(true, 'Sensitive data retrieved successfully', [
                'identity_number' => $employee->identity_number,
                'npwp' => $employee->npwp,
                'bpjs_health_number' => $employee->bpjs_health_number,
                'bpjs_employment_number' => $employee->bpjs_employment_number,
                'account_number' => $employee->bankInformation?->account_number,
            ], 200);
        } catch (ModelNotFoundException $e) {
            return ResponseHelper::jsonResponse(false, 'Employee Not Found', null, 404);
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }
}
