<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class EmployeeWorkExperienceResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'company_name' => $this->company_name,
            'position' => $this->position,
            'start_month_year' => $this->start_month_year,
            'end_month_year' => $this->end_month_year,
            'job_description' => $this->job_description,
            'reason_for_leaving' => $this->reason_for_leaving,
        ];
    }
}
