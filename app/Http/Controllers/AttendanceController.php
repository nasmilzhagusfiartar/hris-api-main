<?php

namespace App\Http\Controllers;

use App\Helpers\ResponseHelper;
use App\Http\Requests\AttendanceCheckInRequest;
use App\Http\Requests\AttendanceCheckOutRequest;
use App\Http\Resources\AttendanceResource;
use App\Http\Resources\PaginateResource;
use App\Interfaces\AttendanceRepositoryInterface;
use App\Models\Attendance;
use App\Services\AttendancePhotoService;
use App\Services\MfaAuditLogger;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Spatie\Permission\Middleware\PermissionMiddleware;

class AttendanceController extends Controller implements HasMiddleware
{
    private AttendanceRepositoryInterface $attendanceRepository;

    private AttendancePhotoService $photoService;

    private MfaAuditLogger $auditLogger;

    public function __construct(
        AttendanceRepositoryInterface $attendanceRepository,
        AttendancePhotoService $photoService,
        MfaAuditLogger $auditLogger
    ) {
        $this->attendanceRepository = $attendanceRepository;
        $this->photoService = $photoService;
        $this->auditLogger = $auditLogger;
    }

    public static function middleware()
    {
        return [
            new Middleware(PermissionMiddleware::using(['attendance-list']), only: ['index', 'getAllPaginated', 'show', 'store', 'update', 'destroy', 'getStatistics']),
            new Middleware(PermissionMiddleware::using(['attendance-check-in']), only: ['checkIn']),
            new Middleware(PermissionMiddleware::using(['attendance-check-out']), only: ['checkOut']),
            new Middleware(PermissionMiddleware::using(['attendance-last-attendance']), only: ['getLastAttendance']),
            new Middleware(PermissionMiddleware::using(['attendance-my-attendances']), only: ['getMyAttendances', 'getMyAttendanceStatistics', 'getMyWeeklyAttendance']),
        ];
    }

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        $validated = $request->validate([
            'search' => 'nullable|string|max:150',
            'date' => 'nullable|date',
            'status' => 'nullable|string|in:present,late,absent,half_day,sick_leave,annual_leave,sick,permission,on_leave',
            'store_id' => 'nullable|integer|min:1',
            'department_id' => 'nullable|integer|min:1',
            'incomplete_checkout' => 'nullable|boolean',
            'limit' => 'nullable|integer|min:1|max:500',
        ]);

        try {
            $limit = isset($validated['limit']) ? (int) $validated['limit'] : 100;
            $attendances = $this->attendanceRepository->getAll(
                $validated['search'] ?? null,
                $validated['date'] ?? null,
                $limit,
                true,
                $validated['status'] ?? null,
                isset($validated['store_id']) ? (int) $validated['store_id'] : null,
                isset($validated['department_id']) ? (int) $validated['department_id'] : null,
                ! empty($validated['incomplete_checkout'])
            );

            return ResponseHelper::jsonResponse(true, 'Attendances Retrieved Successfully', AttendanceResource::collection($attendances), 200);
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    public function getAllPaginated(Request $request)
    {
        $validated = $request->validate([
            'search' => 'nullable|string|max:150',
            'date' => 'nullable|date',
            'status' => 'nullable|string|in:present,late,absent,half_day,sick_leave,annual_leave,sick,permission,on_leave',
            'store_id' => 'nullable|integer|min:1',
            'department_id' => 'nullable|integer|min:1',
            'row_per_page' => 'required|integer|min:1|max:100',
        ]);

        try {
            $attendances = $this->attendanceRepository->getAllPaginated(
                $validated['search'] ?? null,
                (int) $validated['row_per_page'],
                $validated['date'] ?? null,
                $validated['status'] ?? null,
                isset($validated['store_id']) ? (int) $validated['store_id'] : null,
                isset($validated['department_id']) ? (int) $validated['department_id'] : null
            );

            return ResponseHelper::jsonResponse(true, 'Attendances Retrieved Successfully', PaginateResource::make($attendances, AttendanceResource::class), 200);
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    public function getMyAttendances()
    {
        try {
            $attendances = $this->attendanceRepository->getMyAttendances();

            return ResponseHelper::jsonResponse(true, 'My Attendances Retrieved Successfully', AttendanceResource::collection($attendances), 200);
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    public function getMyAttendanceStatistics()
    {
        try {
            $statistics = $this->attendanceRepository->getMyAttendanceStatistics();

            return ResponseHelper::jsonResponse(true, 'Attendance Statistics Retrieved Successfully', $statistics, 200);
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    public function getLastAttendance()
    {
        try {
            $attendance = $this->attendanceRepository->getLastAttendanceByEmployee();

            if (! $attendance) {
                return ResponseHelper::jsonResponse(false, 'No attendance data for today', null, 404);
            }

            return ResponseHelper::jsonResponse(true, 'Last Attendance Retrieved Successfully', new AttendanceResource($attendance), 200);
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    public function checkIn(AttendanceCheckInRequest $request)
    {
        $data = $request->validated();
        $storedPhotoPath = null;

        try {
            $storedPhotoPath = $this->photoService->store($request->file('photo'));
            $data['check_in_photo'] = $storedPhotoPath;
            unset($data['photo']);

            $attendance = $this->attendanceRepository->checkIn($data);

            return ResponseHelper::jsonResponse(true, 'Check-in Successful', new AttendanceResource($attendance), 201);
        } catch (\Throwable $e) {
            if ($storedPhotoPath) {
                $this->photoService->delete($storedPhotoPath);
            }

            return ResponseHelper::handleException($e, 400);
        }
    }

    public function checkOut(AttendanceCheckOutRequest $request)
    {
        $data = $request->validated();
        $storedPhotoPath = null;

        try {
            $storedPhotoPath = $this->photoService->store($request->file('photo'));
            $data['check_out_photo'] = $storedPhotoPath;
            unset($data['photo']);

            $attendance = $this->attendanceRepository->checkOut($data);

            return ResponseHelper::jsonResponse(true, 'Check-out Successful', new AttendanceResource($attendance), 200);
        } catch (\Throwable $e) {
            if ($storedPhotoPath) {
                $this->photoService->delete($storedPhotoPath);
            }

            return ResponseHelper::handleException($e, 400);
        }
    }

    /**
     * Serve an attendance selfie photo from private disk with strict role & scope authorization.
     */
    public function showPhoto(Request $request, string $id, string $type)
    {
        if (! in_array($type, ['in', 'out'], true)) {
            return ResponseHelper::jsonResponse(false, 'Invalid photo type.', null, 404);
        }

        $attendance = Attendance::with(['employee.jobInformation'])->find($id);
        if (! $attendance) {
            return ResponseHelper::jsonResponse(false, 'Attendance Not Found', null, 404);
        }

        $actor = $request->user();
        $isOwner = $actor?->employeeProfile && (int) $attendance->employee_id === (int) $actor->employeeProfile->id;
        $isPrivileged = $actor?->hasAnyRole(['super-admin', 'admin', 'hr']);
        $isScopedManager = false;

        if (! $isOwner && ! $isPrivileged && $actor?->hasRole('manager')) {
            $storeId = $attendance->employee?->jobInformation?->store_id;
            $managedStoreIds = $actor->managedStoreIds();
            $isScopedManager = $storeId !== null && in_array((int) $storeId, $managedStoreIds, true);
        }

        if (! $isOwner && ! $isPrivileged && ! $isScopedManager) {
            return ResponseHelper::jsonResponse(false, 'You do not have permission to view this attendance photo.', null, 403);
        }

        $relativePath = $type === 'in' ? $attendance->check_in_photo : $attendance->check_out_photo;
        if (! $relativePath) {
            $msg = $attendance->photo_purged_at
                ? 'Photo removed after retention period.'
                : 'No photo available.';

            return ResponseHelper::jsonResponse(false, $msg, null, 404);
        }

        $bytes = $this->photoService->get($relativePath);
        if ($bytes === null) {
            return ResponseHelper::jsonResponse(false, 'Photo file not found.', null, 404);
        }

        if (! $isOwner) {
            $this->auditLogger->log('attendance_photo_viewed', $actor, $request, [
                'attendance_id' => $attendance->id,
                'employee_id' => $attendance->employee_id,
                'photo_type' => $type,
            ], 200);
        }

        return response($bytes, 200, [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'no-store, no-cache, must-revalidate, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Get attendance statistics for admin
     */
    public function getStatistics()
    {
        try {
            $statistics = $this->attendanceRepository->getStatistics();

            return ResponseHelper::jsonResponse(true, 'Attendance Statistics Retrieved Successfully', $statistics, 200);
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    /**
     * Display the specified resource.
     */
    public function show(string $id)
    {
        try {
            $attendance = $this->attendanceRepository->getById($id);

            return ResponseHelper::jsonResponse(true, 'Attendance Retrieved Successfully', new AttendanceResource($attendance), 200);
        } catch (ModelNotFoundException $e) {
            return ResponseHelper::jsonResponse(false, 'Attendance Not Found', null, 404);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            return ResponseHelper::jsonResponse(false, $e->getMessage(), null, $e->getStatusCode());
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }
}
