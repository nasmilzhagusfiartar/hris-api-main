<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class LeaveRequestResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $authUser = $request->user();
        $canDecide = false;
        if ($authUser && $this->status === 'pending' && $authUser->can('leave-request-approve')) {
            $isGlobalApprover = $authUser->hasAnyRole(['super-admin', 'admin', 'hr']);
            $requesterUser = $this->relationLoaded('employee') ? $this->employee?->user : null;

            if ($isGlobalApprover) {
                $canDecide = true;
            } else {
                $isOwn = $requesterUser && (int) $requesterUser->id === (int) $authUser->id;
                $isManagerRequester = $requesterUser && $requesterUser->hasRole('manager');
                $managedStoreIds = method_exists($authUser, 'scopedStoreIds') ? $authUser->scopedStoreIds() : null;
                $empStoreId = $this->relationLoaded('employee') ? $this->employee?->jobInformation?->store_id : null;
                $inScope = $managedStoreIds === null || ($empStoreId !== null && in_array((int) $empStoreId, $managedStoreIds, true));

                $canDecide = ! $isOwn && ! $isManagerRequester && $inScope;
            }
        }

        return [
            'id' => $this->id,
            'employee_id' => $this->employee_id,
            'leave_type' => $this->leave_type,
            'type' => $this->leave_type, // alias for frontend compatibility
            'start_date' => $this->start_date,
            'end_date' => $this->end_date,
            'total_days' => $this->total_days,
            'days' => $this->total_days, // alias for frontend compatibility
            'reason' => $this->reason,
            'emergency_contact' => $this->emergency_contact,
            'status' => $this->status,
            'can_decide' => $canDecide,
            'approved_by' => $this->approved_by,
            'decision_note' => $this->decision_note,
            'decided_at' => $this->decided_at,
            'decided_by' => $this->whenLoaded('decider', function () {
                return $this->decider ? [
                    'id' => $this->decider->id,
                    'name' => $this->decider->name,
                ] : null;
            }),
            'employee' => new EmployeeProfileResource($this->whenLoaded('employee')),
            'employee_leave_balance' => $this->whenLoaded('employee', function () {
                return $this->employee
                    ? app(\App\Services\LeaveBalanceService::class)->getAnnualLeaveSummary($this->employee)
                    : null;
            }),
            'approver' => new EmployeeProfileResource($this->whenLoaded('approver')),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
