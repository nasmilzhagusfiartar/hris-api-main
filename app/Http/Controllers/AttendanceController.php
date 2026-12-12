<?php

namespace App\Http\Controllers;

use App\Helpers\ResponseHelper;
use App\Http\Requests\AttendanceCheckInRequest;
use App\Http\Requests\AttendanceCheckOutRequest;
use App\Http\Resources\AttendanceResource;
use App\Http\Resources\PaginateResource;
use App\Interfaces\AttendanceRepositoryInterface;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Spatie\Permission\Middleware\PermissionMiddleware;

class AttendanceController extends Controller implements HasMiddleware
{
    private AttendanceRepositoryInterface $attendanceRepository;

    public function __construct(AttendanceRepositoryInterface $attendanceRepository)
    {
        $this->attendanceRepository = $attendanceRepository;
    }

    public static function middleware()
    {
        return [
            new Middleware(PermissionMiddleware::using(['attendance-list']), only: ['index', 'getAllPaginated', 'show', 'store', 'update', 'destroy', 'getStatistics', 'getTeamWeeklyAttendance']),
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
            $attendances = $this->attendanceRepository->getAll(
                $validated['search'] ?? null,
                $validated['date'] ?? null,
                isset($validated['limit']) ? (int) $validated['limit'] : null,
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

        try {
            $attendance = $this->attendanceRepository->checkIn($data);

            return ResponseHelper::jsonResponse(true, 'Check-in Successful', new AttendanceResource($attendance), 201);
        } catch (\Throwable $e) {
            return ResponseHelper::handleException($e, 400);
        }
    }

    public function checkOut(AttendanceCheckOutRequest $request)
    {
        $data = $request->validated();

        try {
            $attendance = $this->attendanceRepository->checkOut($data);

            return ResponseHelper::jsonResponse(true, 'Check-out Successful', new AttendanceResource($attendance), 200);
        } catch (\Throwable $e) {
            return ResponseHelper::handleException($e, 400);
        }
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
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    public function getMyWeeklyAttendance(Request $request, \App\Services\WeeklyAttendanceService $service)
    {
        $validated = $request->validate([
            'week_start' => ['nullable', 'date'],
        ]);

        try {
            $data = $service->getMyWeekly($request->user(), $validated['week_start'] ?? null);

            return ResponseHelper::jsonResponse(true, 'Weekly attendance retrieved successfully', $data, 200);
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    public function getTeamWeeklyAttendance(Request $request, \App\Services\WeeklyAttendanceService $service)
    {
        $validated = $request->validate([
            'week_start' => ['nullable', 'date'],
            'store_id' => ['nullable', 'integer', 'min:1'],
            'search' => ['nullable', 'string', 'max:150'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);

        try {
            $data = $service->getTeamWeekly(
                $request->user(),
                $validated['week_start'] ?? null,
                isset($validated['store_id']) ? (int) $validated['store_id'] : null,
                $validated['search'] ?? null,
                isset($validated['limit']) ? (int) $validated['limit'] : 50
            );

            return ResponseHelper::jsonResponse(true, 'Team weekly attendance retrieved successfully', $data, 200);
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }
}
