<?php

namespace App\Repositories;

use App\DTOs\LeaveRequestDto;
use App\Interfaces\LeaveRequestRepositoryInterface;
use App\Models\LeaveRequest;
use App\Services\EmailService;
use App\Services\LeaveBalanceService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class LeaveRequestRepository implements LeaveRequestRepositoryInterface
{
    public function __construct(
        private EmailService $emailService,
        private LeaveBalanceService $leaveBalanceService
    ) {}

    public function getAll(
        ?string $search,
        ?int $limit,
        bool $execute,
        ?string $status = null,
        ?string $leaveType = null,
        ?int $storeId = null,
        ?int $departmentId = null,
        ?string $startDate = null,
        ?string $endDate = null
    ) {
        $authUser = Auth::user();
        $managedStoreIds = $authUser ? $authUser->scopedStoreIds() : null;
        $ownEmployeeId = $authUser?->employeeProfile?->id;

        $query = LeaveRequest::with(['employee.user.roles', 'employee.jobInformation.store', 'approver.user', 'decider'])
            ->when($ownEmployeeId, fn ($q) => $q->where('employee_id', '!=', $ownEmployeeId))
            ->when($managedStoreIds !== null, function ($q) use ($managedStoreIds) {
                $q->whereHas('employee.jobInformation', function ($jq) use ($managedStoreIds) {
                    $jq->whereIn('store_id', $managedStoreIds);
                });
            })
            ->when($storeId !== null, function ($q) use ($storeId, $managedStoreIds) {
                if ($managedStoreIds !== null && ! in_array($storeId, $managedStoreIds, true)) {
                    $q->whereRaw('1 = 0');

                    return;
                }
                $q->whereHas('employee.jobInformation', function ($jq) use ($storeId) {
                    $jq->where('store_id', $storeId);
                });
            })
            ->when($departmentId !== null, function ($q) use ($departmentId) {
                $q->whereHas('employee.jobInformation', function ($jq) use ($departmentId) {
                    $jq->where('department_id', $departmentId);
                });
            })
            ->when($status !== null && $status !== '', function ($q) use ($status) {
                $q->where('status', $status);
            })
            ->when($leaveType !== null && $leaveType !== '', function ($q) use ($leaveType) {
                $q->where('leave_type', $leaveType);
            })
            ->when($startDate !== null && $startDate !== '', function ($q) use ($startDate) {
                $q->whereDate('end_date', '>=', $startDate);
            })
            ->when($endDate !== null && $endDate !== '', function ($q) use ($endDate) {
                $q->whereDate('start_date', '<=', $endDate);
            })
            ->where(function ($query) use ($search) {
                if ($search) {
                    $query->search($search);
                }
            })
            ->orderBy('created_at', 'desc');

        if ($limit) {
            $query->take($limit);
        }

        if ($execute) {
            return $query->get();
        }

        return $query;
    }

    public function getAllPaginated(
        ?string $search,
        int $rowPerPage,
        ?string $status = null,
        ?string $leaveType = null,
        ?int $storeId = null,
        ?int $departmentId = null,
        ?string $startDate = null,
        ?string $endDate = null
    ) {
        $query = $this->getAll(
            $search,
            null,
            false,
            $status,
            $leaveType,
            $storeId,
            $departmentId,
            $startDate,
            $endDate
        );

        return $query->paginate($rowPerPage);
    }

    public function getById(
        string $id
    ) {
        $leaveRequest = LeaveRequest::with(['employee.user.roles', 'employee.jobInformation.store', 'approver.user', 'decider'])
            ->findOrFail($id);

        $authUser = Auth::user();
        if ($authUser) {
            $isOrgWide = $authUser->hasAnyRole(['super-admin', 'admin', 'hr']);
            if (! $isOrgWide) {
                if (($scopedStoreIds = $authUser->scopedStoreIds()) !== null) {
                    $empStoreId = $leaveRequest->employee?->jobInformation?->store_id;
                    if ($empStoreId === null || ! in_array((int) $empStoreId, $scopedStoreIds, true)) {
                        throw new \Symfony\Component\HttpKernel\Exception\HttpException(403, 'You do not have permission to view this leave request.');
                    }
                } else {
                    $myEmployeeId = $authUser->employeeProfile?->id;
                    if (! $myEmployeeId || (int) $leaveRequest->employee_id !== (int) $myEmployeeId) {
                        throw new \Symfony\Component\HttpKernel\Exception\HttpException(403, 'You do not have permission to view this leave request.');
                    }
                }
            }
        }

        return $leaveRequest;
    }

    public function getMyLeaveRequests()
    {
        $employeeId = Auth::user()?->employeeProfile?->id;
        if (! $employeeId) {
            return collect();
        }

        return LeaveRequest::with(['employee.user', 'employee.jobInformation.store', 'approver.user', 'decider'])
            ->where('employee_id', $employeeId)
            ->orderBy('created_at', 'desc')
            ->get();
    }

    public function store(array $data)
    {
        return DB::transaction(function () use ($data) {
            $employee = Auth::user()?->employeeProfile;
            $employeeId = $employee?->id;
            if (! $employeeId) {
                throw new \Symfony\Component\HttpKernel\Exception\HttpException(422, 'Employee profile not found for this account.');
            }

            // Always bind strictly to authenticated employee & force pending status
            $data['employee_id'] = (string) $employeeId;
            $data['status'] = 'pending';
            unset($data['approved_by']);

            $startDate = Carbon::parse($data['start_date']);
            $endDate = Carbon::parse($data['end_date']);

            // Prevent overlapping pending/approved leave requests ONLY for this authenticated employee
            $hasOverlap = LeaveRequest::where('employee_id', $employeeId)
                ->whereIn('status', ['pending', 'approved'])
                ->whereDate('start_date', '<=', $endDate->toDateString())
                ->whereDate('end_date', '>=', $startDate->toDateString())
                ->exists();

            if ($hasOverlap) {
                throw new \Exception('You already have a pending or approved leave request overlapping these dates.');
            }

            $leaveTypeVal = $data['leave_type'] instanceof \BackedEnum
                ? (string) $data['leave_type']->value
                : (string) ($data['leave_type'] ?? '');

            if ($leaveTypeVal === 'annual_leave') {
                $data['total_days'] = $this->leaveBalanceService->assertCanRequestAnnualLeave(
                    $employee,
                    $startDate,
                    $endDate
                );
            } else {
                $workingDays = $this->leaveBalanceService->countWorkingDays($employee, $startDate, $endDate);
                $data['total_days'] = $workingDays > 0 ? $workingDays : ($startDate->diffInDays($endDate) + 1);
            }

            $leaveRequestDto = LeaveRequestDto::fromArray($data);
            $leaveRequest = LeaveRequest::create($leaveRequestDto->toArray());

            DB::afterCommit(function () use ($leaveRequest) {
                \App\Repositories\DashboardRepository::forgetEmployeeStatisticsCache((int) $leaveRequest->employee_id);
                $this->emailService->sendLeaveRequestCreatedNotification($leaveRequest);
            });

            return $leaveRequest;
        });
    }

    public function approve(string $id, ?string $note = null)
    {
        return DB::transaction(function () use ($id, $note) {
            $leaveRequest = $this->getById($id);
            $this->assertCanManageLeaveRequest($leaveRequest);

            if ($leaveRequest->status !== LeaveRequest::STATUS_PENDING) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'status' => ['Only pending leave requests can be approved.'],
                ]);
            }

            $this->leaveBalanceService->assertCanApproveAnnualLeave($leaveRequest);

            $trimmedNote = $note !== null && trim($note) !== '' ? trim($note) : null;
            $leaveRequest->update([
                'status' => LeaveRequest::STATUS_APPROVED,
                'approved_by' => Auth::user()?->employeeProfile?->id,
                'decision_note' => $trimmedNote,
                'decided_by' => Auth::id(),
                'decided_at' => now(),
            ]);

            $leaveRequest->load(['employee.user.roles', 'employee.jobInformation.store', 'approver.user', 'decider']);

            DB::afterCommit(function () use ($leaveRequest) {
                \App\Repositories\DashboardRepository::forgetEmployeeStatisticsCache((int) $leaveRequest->employee_id);
                $this->emailService->sendLeaveRequestApprovedNotification($leaveRequest);
            });

            return $leaveRequest;
        });
    }

    public function reject(string $id, string $reason)
    {
        return DB::transaction(function () use ($id, $reason) {
            $leaveRequest = $this->getById($id);
            $this->assertCanManageLeaveRequest($leaveRequest);

            if ($leaveRequest->status !== LeaveRequest::STATUS_PENDING) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'status' => ['Only pending leave requests can be rejected.'],
                ]);
            }

            $leaveRequest->update([
                'status' => LeaveRequest::STATUS_REJECTED,
                'approved_by' => Auth::user()?->employeeProfile?->id,
                'decision_note' => trim($reason),
                'decided_by' => Auth::id(),
                'decided_at' => now(),
            ]);

            \App\Repositories\DashboardRepository::forgetEmployeeStatisticsCache((int) $leaveRequest->employee_id);

            $leaveRequest->load(['employee.user.roles', 'employee.jobInformation.store', 'approver.user', 'decider']);

            DB::afterCommit(function () use ($leaveRequest) {
                $this->emailService->sendLeaveRequestRejectedNotification($leaveRequest);
            });

            return $leaveRequest;
        });
    }

    private function assertCanManageLeaveRequest(LeaveRequest $leaveRequest): void
    {
        $authUser = Auth::user();
        if (! $authUser) {
            return;
        }

        $requesterUser = $leaveRequest->employee?->user;
        $isGlobalApprover = $authUser->hasAnyRole(['super-admin', 'admin', 'hr']);

        // Manager cannot approve or reject their own leave request
        if ($requesterUser && (int) $requesterUser->id === (int) $authUser->id && ! $isGlobalApprover) {
            throw new \Symfony\Component\HttpKernel\Exception\HttpException(
                403,
                'You cannot approve or reject your own leave request.'
            );
        }

        // Leave requests from users with 'manager' role can only be approved/rejected by HR or Admin
        if ($requesterUser && $requesterUser->hasRole('manager') && ! $isGlobalApprover) {
            throw new \Symfony\Component\HttpKernel\Exception\HttpException(
                403,
                'Leave requests from managers can only be approved or rejected by HR or Admin.'
            );
        }

        $managedStoreIds = $authUser->scopedStoreIds();
        if ($managedStoreIds === null) {
            return;
        }
        $employeeStoreId = $leaveRequest->employee?->jobInformation?->store_id;

        if ($employeeStoreId === null || ! in_array((int) $employeeStoreId, $managedStoreIds, true)) {
            throw new \Symfony\Component\HttpKernel\Exception\HttpException(
                403,
                'You can only approve or reject leave requests for employees in your store.'
            );
        }
    }
}
