<?php

namespace App\Http\Controllers;

use App\Helpers\ResponseHelper;
use App\Http\Requests\LeaveRequestStoreRequest;
use App\Http\Resources\LeaveRequestResource;
use App\Http\Resources\PaginateResource;
use App\Interfaces\LeaveRequestRepositoryInterface;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Spatie\Permission\Middleware\PermissionMiddleware;

class LeaveRequestController extends Controller implements HasMiddleware
{
    private LeaveRequestRepositoryInterface $leaveRequestRepository;

    public function __construct(LeaveRequestRepositoryInterface $leaveRequestRepository)
    {
        $this->leaveRequestRepository = $leaveRequestRepository;
    }

    public static function middleware()
    {
        return [
            new Middleware(PermissionMiddleware::using(['leave-request-list|leave-request-approve']), only: ['index', 'getAllPaginated', 'show']),
            new Middleware(PermissionMiddleware::using(['leave-request-create']), only: ['store']),
            new Middleware(PermissionMiddleware::using(['leave-request-approve']), only: ['approve', 'reject']),
            new Middleware(PermissionMiddleware::using(['leave-request-my-requests']), only: ['getMyLeaveRequests']),
        ];
    }

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        $validated = $request->validate([
            'search' => 'nullable|string|max:150',
            'status' => 'nullable|string|in:pending,approved,rejected',
            'leave_type' => 'nullable|string|in:'.implode(',', array_column(\App\Enums\LeaveType::cases(), 'value')),
            'store_id' => 'nullable|integer|min:1',
            'department_id' => 'nullable|integer|min:1',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date',
            'limit' => 'nullable|integer|min:1|max:500',
        ]);

        try {
            $limit = isset($validated['limit']) ? (int) $validated['limit'] : 100;
            $leaveRequests = $this->leaveRequestRepository->getAll(
                $validated['search'] ?? null,
                $limit,
                true,
                $validated['status'] ?? null,
                $validated['leave_type'] ?? null,
                isset($validated['store_id']) ? (int) $validated['store_id'] : null,
                isset($validated['department_id']) ? (int) $validated['department_id'] : null,
                $validated['start_date'] ?? null,
                $validated['end_date'] ?? null
            );

            return ResponseHelper::jsonResponse(true, 'Leave Requests Retrieved Successfully', LeaveRequestResource::collection($leaveRequests), 200);
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    public function getAllPaginated(Request $request)
    {
        $validated = $request->validate([
            'search' => 'nullable|string|max:150',
            'status' => 'nullable|string|in:pending,approved,rejected',
            'leave_type' => 'nullable|string|in:'.implode(',', array_column(\App\Enums\LeaveType::cases(), 'value')),
            'store_id' => 'nullable|integer|min:1',
            'department_id' => 'nullable|integer|min:1',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date',
            'row_per_page' => 'required|integer|min:1|max:100',
        ]);

        try {
            $leaveRequests = $this->leaveRequestRepository->getAllPaginated(
                $validated['search'] ?? null,
                (int) $validated['row_per_page'],
                $validated['status'] ?? null,
                $validated['leave_type'] ?? null,
                isset($validated['store_id']) ? (int) $validated['store_id'] : null,
                isset($validated['department_id']) ? (int) $validated['department_id'] : null,
                $validated['start_date'] ?? null,
                $validated['end_date'] ?? null
            );

            return ResponseHelper::jsonResponse(true, 'Leave Requests Retrieved Successfully', PaginateResource::make($leaveRequests, LeaveRequestResource::class), 200);
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    public function calculateDays(Request $request)
    {
        $validated = $request->validate([
            'start_date' => 'required|date',
            'end_date' => 'required|date|after_or_equal:start_date',
        ]);

        $employee = $request->user()?->employeeProfile;
        if (! $employee) {
            return ResponseHelper::jsonResponse(false, 'Employee profile not found.', null, 404);
        }

        $employee->loadMissing('jobInformation.store');
        $start = \Carbon\Carbon::parse($validated['start_date'])->startOfDay();
        $end = \Carbon\Carbon::parse($validated['end_date'])->startOfDay();

        /** @var \App\Services\LeaveBalanceService $balanceService */
        $balanceService = app(\App\Services\LeaveBalanceService::class);
        $totalDays = $balanceService->countWorkingDays($employee, $start, $end);
        $yearBreakdown = $balanceService->splitDaysByYear($employee, $start, $end);
        $workLocation = $employee->jobInformation?->work_location ?: ($employee->jobInformation?->store?->type === 'head_office' ? 'office' : 'store');

        return ResponseHelper::jsonResponse(true, 'Leave days calculated successfully', [
            'start_date' => $start->toDateString(),
            'end_date' => $end->toDateString(),
            'total_days' => $totalDays,
            'work_location' => $workLocation,
            'year_breakdown' => $yearBreakdown,
        ], 200);
    }

    public function getMyLeaveRequests(Request $request)
    {
        try {
            $leaveRequests = $this->leaveRequestRepository->getMyLeaveRequests();

            return ResponseHelper::jsonResponse(true, 'My Leave Requests Retrieved Successfully', LeaveRequestResource::collection($leaveRequests), 200);
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(LeaveRequestStoreRequest $request)
    {
        $data = $request->validated();

        try {
            $leaveRequest = $this->leaveRequestRepository->store($data);

            return ResponseHelper::jsonResponse(true, 'Leave Request Created Successfully', new LeaveRequestResource($leaveRequest), 201);
        } catch (\Illuminate\Validation\ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return ResponseHelper::handleException($e, 400);
        }
    }

    /**
     * Display the specified resource.
     */
    public function show(string $id)
    {
        try {
            $leaveRequest = $this->leaveRequestRepository->getById($id);

            return ResponseHelper::jsonResponse(true, 'Leave Request Retrieved Successfully', new LeaveRequestResource($leaveRequest), 200);
        } catch (ModelNotFoundException $e) {
            return ResponseHelper::jsonResponse(false, 'Leave Request Not Found', null, 404);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            return ResponseHelper::jsonResponse(false, $e->getMessage(), null, $e->getStatusCode());
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    public function approve(Request $request, string $id)
    {
        $validated = $request->validate([
            'note' => 'nullable|string|max:500',
            'decision_note' => 'nullable|string|max:500',
        ]);
        $note = $validated['decision_note'] ?? $validated['note'] ?? null;

        try {
            $leaveRequest = $this->leaveRequestRepository->approve($id, $note);

            return ResponseHelper::jsonResponse(true, 'Leave Request Approved Successfully', new LeaveRequestResource($leaveRequest), 200);
        } catch (\Illuminate\Validation\ValidationException $e) {
            throw $e;
        } catch (ModelNotFoundException $e) {
            return ResponseHelper::jsonResponse(false, 'Leave Request Not Found', null, 404);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            return ResponseHelper::jsonResponse(false, $e->getMessage(), null, $e->getStatusCode());
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    public function reject(Request $request, string $id)
    {
        // Support both `reason` and `decision_note` payload keys
        $rawReason = $request->input('reason', $request->input('decision_note'));
        $request->merge(['reason' => is_string($rawReason) ? trim($rawReason) : $rawReason]);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:10', 'max:500'],
        ], [
            'reason.required' => 'Rejection reason is required.',
            'reason.min' => 'Rejection reason must be at least 10 characters.',
        ]);

        try {
            $leaveRequest = $this->leaveRequestRepository->reject($id, $validated['reason']);

            return ResponseHelper::jsonResponse(true, 'Leave Request Rejected Successfully', new LeaveRequestResource($leaveRequest), 200);
        } catch (\Illuminate\Validation\ValidationException $e) {
            throw $e;
        } catch (ModelNotFoundException $e) {
            return ResponseHelper::jsonResponse(false, 'Leave Request Not Found', null, 404);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            return ResponseHelper::jsonResponse(false, $e->getMessage(), null, $e->getStatusCode());
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }
}
