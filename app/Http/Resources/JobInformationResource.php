<?php

namespace App\Http\Resources;

use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class JobInformationResource extends JsonResource
{
    public static function formatTenure(?Carbon $startDate, ?Carbon $endDate = null): string
    {
        if (! $startDate) {
            return '-';
        }

        $end = $endDate ?: Carbon::now('Asia/Jakarta');
        if ($end->lt($startDate)) {
            return '0 months';
        }

        $diff = $startDate->diff($end);
        $parts = [];
        if ($diff->y > 0) {
            $parts[] = $diff->y.' '.($diff->y === 1 ? 'year' : 'years');
        }
        if ($diff->m > 0) {
            $parts[] = $diff->m.' '.($diff->m === 1 ? 'month' : 'months');
        }
        if (empty($parts)) {
            return $diff->d > 0 ? $diff->d.' '.($diff->d === 1 ? 'day' : 'days') : '< 1 month';
        }

        return implode(' ', $parts);
    }

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $deptModel = $this->relationLoaded('departmentModel')
            ? $this->departmentModel
            : ($this->department_id ? $this->departmentModel()->first() : null);

        return [
            'id' => $this->id,
            'job_title' => $this->job_title,
            'team' => new TeamResource($this->whenLoaded('team')),
            'department_id' => $this->department_id,
            'department_name' => $deptModel?->name ?? $this->department,
            'department_detail' => $deptModel ? [
                'id' => $deptModel->id,
                'code' => $deptModel->code,
                'name' => $deptModel->name,
                'is_active' => (bool) $deptModel->is_active,
            ] : null,
            'department' => $deptModel?->name ?? $this->department,
            'store_id' => $this->store_id,
            'store' => $this->whenLoaded('store', function () {
                return $this->store ? [
                    'id' => $this->store->id,
                    'code' => $this->store->code,
                    'name' => $this->store->name,
                    'type' => $this->store->type,
                    'brand' => $this->store->brand,
                    'city' => $this->store->city,
                ] : null;
            }),
            'years_experience' => $this->years_experience,
            'tenure' => self::formatTenure($this->start_date, $this->end_date),
            'tenure_at_hip' => self::formatTenure($this->start_date, $this->end_date),
            'status' => $this->status,
            'employment_type' => $this->employment_type,
            'vendor_name' => $this->vendor_name,
            'work_location' => $this->work_location,
            'start_date' => $this->start_date,
            'end_date' => $this->end_date?->format('Y-m-d'),
            'monthly_salary' => $this->monthly_salary,
            'skill_level' => $this->skill_level,
        ];
    }
}
