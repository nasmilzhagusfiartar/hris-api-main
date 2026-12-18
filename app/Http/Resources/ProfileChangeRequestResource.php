<?php

namespace App\Http\Resources;

use App\Services\ProfileChangeRequestService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Str;

class ProfileChangeRequestResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $emp = $this->employeeProfile;
        $job = $emp?->jobInformation;
        $changes = is_array($this->changes) ? $this->changes : [];
        $maskedChanges = ProfileChangeRequestService::maskChanges($changes);
        $hasSensitive = collect($maskedChanges)->contains(fn ($c) => ! empty($c['is_sensitive']));

        return [
            'id' => $this->id,
            'employee_profile_id' => $this->employee_profile_id,
            'requested_by' => $this->requested_by,
            'section' => $this->section,
            'section_label' => match ((string) $this->section) {
                'tax_bpjs' => 'Tax & BPJS',
                'personal_identity' => 'Personal Identity',
                'bank_information' => 'Bank Information',
                default => Str::title(str_replace('_', ' ', (string) $this->section)),
            },
            'changes' => $maskedChanges,
            'has_sensitive_fields' => $hasSensitive,
            'payload' => $this->when(
                $this->status === 'rejected' && (int) $this->requested_by === (int) $request->user()?->id,
                $this->payload
            ),
            'employee_note' => $this->employee_note,
            'status' => $this->status,
            'reviewed_by' => $this->reviewed_by,
            'reviewer' => $this->whenLoaded('reviewer', fn () => $this->reviewer ? [
                'id' => $this->reviewer->id,
                'name' => $this->reviewer->name,
                'email' => $this->reviewer->email,
            ] : null),
            'review_note' => $this->review_note,
            'reviewed_at' => $this->reviewed_at?->toIso8601String(),
            'employee' => $this->whenLoaded('employeeProfile', fn () => $emp ? [
                'id' => $emp->id,
                'code' => $emp->code,
                'name' => $emp->user?->name,
                'email' => $emp->user?->email,
                'profile_photo' => \App\Helpers\StorageUrlHelper::imageUrl($emp->user?->profile_photo),
                'job_title' => $job?->job_title,
                'store_id' => $job?->store_id,
                'store_name' => $job?->store?->name,
                'employment_type' => $job?->employment_type instanceof \BackedEnum
                    ? $job->employment_type->value
                    : $job?->employment_type,
            ] : null),
            'attachments' => $this->whenLoaded('attachments', fn () => $this->attachments->map(fn ($att) => [
                'id' => $att->id,
                'original_name' => $att->original_name,
                'mime_type' => $att->mime_type,
                'size_bytes' => (int) $att->size_bytes,
                'is_removed' => $att->file_deleted_at !== null,
                'file_deleted_at' => $att->file_deleted_at?->toIso8601String(),
                'download_url' => $att->file_deleted_at !== null
                    ? null
                    : "/api/v1/profile-change-requests/{$this->id}/attachments/{$att->id}",
            ])->values()->all()),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
