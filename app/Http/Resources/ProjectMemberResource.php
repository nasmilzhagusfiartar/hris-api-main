<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ProjectMemberResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'employee_id' => $this->employee_id,
            'role' => $this->role ?: 'member',
            'duty' => $this->duty,
            'joined_at' => $this->joined_at?->toIso8601String(),
            'left_at' => $this->left_at?->toIso8601String(),
            'employee' => $this->whenLoaded('employee', function () {
                $emp = $this->employee;
                if (! $emp) {
                    return null;
                }

                return [
                    'id' => $emp->id,
                    'code' => $emp->code,
                    'user' => $emp->relationLoaded('user') && $emp->user ? [
                        'id' => $emp->user->id,
                        'name' => $emp->user->name,
                        'email' => $emp->user->email,
                        'profile_photo' => \App\Helpers\StorageUrlHelper::imageUrl($emp->user->profile_photo),
                    ] : null,
                    'job_information' => $emp->relationLoaded('jobInformation') && $emp->jobInformation ? [
                        'job_title' => $emp->jobInformation->job_title,
                        'department' => $emp->jobInformation->department,
                        'work_location' => $emp->jobInformation->work_location,
                        'store_id' => $emp->jobInformation->store_id,
                        'store' => $emp->jobInformation->relationLoaded('store') && $emp->jobInformation->store ? [
                            'id' => $emp->jobInformation->store->id,
                            'name' => $emp->jobInformation->store->name,
                            'type' => $emp->jobInformation->store->type,
                        ] : null,
                    ] : null,
                ];
            }),
        ];
    }
}
