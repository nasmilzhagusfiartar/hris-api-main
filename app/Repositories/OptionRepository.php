<?php

namespace App\Repositories;

use App\Enums\EmploymentType;
use App\Enums\JobStatus;
use App\Enums\LeaveType;
use App\Enums\SkillLevel;
use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use App\Enums\WorkLocation;
use App\Interfaces\OptionRepositoryInterface;
use App\Models\Department as DepartmentModel;

class OptionRepository implements OptionRepositoryInterface
{
    /**
     * Get all active department options from master data ordered by sort_order
     */
    public function getDepartmentOptions(): array
    {
        return DepartmentModel::query()
            ->where('is_active', true)
            ->whereHas('activeJobInformations')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get(['id', 'code', 'name'])
            ->map(fn (DepartmentModel $dept) => [
                'id' => $dept->id,
                'code' => $dept->code,
                'name' => $dept->name,
                'value' => (string) $dept->id,
                'label' => $dept->name,
            ])
            ->values()
            ->all();
    }

    public function getEmploymentTypeOptions(): array
    {
        return $this->mapEnumToOptions(EmploymentType::cases());
    }

    public function getJobStatusOptions(): array
    {
        return $this->mapEnumToOptions(JobStatus::cases());
    }

    public function getTaskPriorityOptions(): array
    {
        return $this->mapEnumToOptions(TaskPriority::cases());
    }

    public function getTaskStatusOptions(): array
    {
        return $this->mapEnumToOptions(TaskStatus::cases());
    }

    public function getLeaveTypeOptions(): array
    {
        return $this->mapEnumToOptions(LeaveType::cases());
    }

    public function getWorkLocationOptions(): array
    {
        return $this->mapEnumToOptions(WorkLocation::cases());
    }

    public function getSkillLevelOptions(): array
    {
        return $this->mapEnumToOptions(SkillLevel::cases());
    }

    /**
     * Map enum cases to options array with value and label
     */
    private function mapEnumToOptions(array $cases): array
    {
        return array_map(fn ($case) => [
            'value' => $case->value,
            'label' => $case->label(),
        ], $cases);
    }
}
