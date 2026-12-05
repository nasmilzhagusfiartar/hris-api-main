<?php

namespace App\Http\Requests;

use App\Enums\ProjectPriority;
use App\Enums\ProjectStatus;
use App\Enums\ProjectType;
use Illuminate\Foundation\Http\FormRequest;

class ProjectStoreRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if ($this->has('use_checklist_template')) {
            $this->merge([
                'use_checklist_template' => filter_var($this->input('use_checklist_template'), FILTER_VALIDATE_BOOLEAN),
            ]);
        }
    }

    public function rules(): array
    {
        return [
            'store_id' => ['required', 'integer', 'exists:stores,id'],
            'name' => ['required', 'string', 'max:255'],
            'type' => ['required', 'string', 'in:'.implode(',', array_column(ProjectType::cases(), 'value'))],
            'venue' => ['nullable', 'string', 'max:255'],
            'priority' => ['nullable', 'string', 'in:'.implode(',', array_column(ProjectPriority::cases(), 'value'))],
            'status' => ['nullable', 'string', 'in:planned,upcoming,ongoing,completed,finished,cancelled'],
            'start_date' => ['required', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
            'description' => ['nullable', 'string'],
            'photo' => ['nullable', 'image', 'mimes:jpeg,png,jpg,webp', 'max:2048', new \App\Rules\SafeImageFile],
            'budget' => ['nullable', 'numeric', 'min:0', 'max:999999999999'],
            'target_sales' => ['nullable', 'numeric', 'min:0', 'max:999999999999'],
            'project_leader_id' => ['nullable', 'integer', 'exists:employee_profiles,id'],
            'member_ids' => ['nullable', 'array'],
            'member_ids.*' => ['integer', 'exists:employee_profiles,id'],
            'members' => ['nullable', 'array'],
            'members.*.employee_id' => ['required', 'integer', 'exists:employee_profiles,id'],
            'members.*.duty' => ['nullable', 'string', 'max:100'],
            'member_duties' => ['nullable', 'array'],
            'member_duties.*' => ['nullable', 'string', 'max:100'],
            'teams' => ['nullable', 'array'],
            'teams.*' => ['integer', 'exists:teams,id'],
            'use_checklist_template' => ['nullable', 'boolean'],
            'checklist_tasks' => ['nullable', 'array'],
            'checklist_tasks.*' => ['string', 'max:255'],
        ];
    }
}
