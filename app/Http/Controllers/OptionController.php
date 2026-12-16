<?php

namespace App\Http\Controllers;

use App\Helpers\ResponseHelper;
use App\Interfaces\OptionRepositoryInterface;

class OptionController extends Controller
{
    private OptionRepositoryInterface $optionRepository;

    public function __construct(OptionRepositoryInterface $optionRepository)
    {
        $this->optionRepository = $optionRepository;
    }

    public function getDepartments()
    {
        try {
            $departments = $this->optionRepository->getDepartmentOptions();

            return ResponseHelper::jsonResponse(
                true,
                'Department options retrieved successfully',
                $departments,
                200
            );
        } catch (\Throwable $e) {
            return ResponseHelper::jsonResponse(
                false,
                'Failed to retrieve department options',
                null,
                500
            );
        }
    }

    public function getEmploymentTypes()
    {
        try {
            $employmentTypes = $this->optionRepository->getEmploymentTypeOptions();

            return ResponseHelper::jsonResponse(
                true,
                'Employment type options retrieved successfully',
                $employmentTypes,
                200
            );
        } catch (\Throwable $e) {
            return ResponseHelper::jsonResponse(
                false,
                'Failed to retrieve employment type options',
                null,
                500
            );
        }
    }

    public function getJobStatuses()
    {
        try {
            $jobStatuses = $this->optionRepository->getJobStatusOptions();

            return ResponseHelper::jsonResponse(
                true,
                'Job status options retrieved successfully',
                $jobStatuses,
                200
            );
        } catch (\Throwable $e) {
            return ResponseHelper::jsonResponse(
                false,
                'Failed to retrieve job status options',
                null,
                500
            );
        }
    }

    public function getTaskPriorities()
    {
        try {
            $taskPriorities = $this->optionRepository->getTaskPriorityOptions();

            return ResponseHelper::jsonResponse(
                true,
                'Task priority options retrieved successfully',
                $taskPriorities,
                200
            );
        } catch (\Throwable $e) {
            return ResponseHelper::jsonResponse(
                false,
                'Failed to retrieve task priority options',
                null,
                500
            );
        }
    }

    public function getTaskStatuses()
    {
        try {
            $taskStatuses = $this->optionRepository->getTaskStatusOptions();

            return ResponseHelper::jsonResponse(
                true,
                'Task status options retrieved successfully',
                $taskStatuses,
                200
            );
        } catch (\Throwable $e) {
            return ResponseHelper::jsonResponse(
                false,
                'Failed to retrieve task status options',
                null,
                500
            );
        }
    }

    public function getLeaveTypes()
    {
        try {
            $leaveTypes = $this->optionRepository->getLeaveTypeOptions();

            return ResponseHelper::jsonResponse(
                true,
                'Leave type options retrieved successfully',
                $leaveTypes,
                200
            );
        } catch (\Throwable $e) {
            return ResponseHelper::jsonResponse(
                false,
                'Failed to retrieve leave type options',
                null,
                500
            );
        }
    }

    public function getWorkLocations()
    {
        try {
            $workLocations = $this->optionRepository->getWorkLocationOptions();

            return ResponseHelper::jsonResponse(
                true,
                'Work location options retrieved successfully',
                $workLocations,
                200
            );
        } catch (\Throwable $e) {
            return ResponseHelper::jsonResponse(
                false,
                'Failed to retrieve work location options',
                null,
                500
            );
        }
    }

    public function getSkillLevels()
    {
        try {
            $skillLevels = $this->optionRepository->getSkillLevelOptions();

            return ResponseHelper::jsonResponse(
                true,
                'Skill level options retrieved successfully',
                $skillLevels,
                200
            );
        } catch (\Throwable $e) {
            return ResponseHelper::jsonResponse(
                false,
                'Failed to retrieve skill level options',
                null,
                500
            );
        }
    }

    public function getProjectTypes()
    {
        return ResponseHelper::jsonResponse(
            true,
            'Project type options retrieved successfully',
            array_map(fn (\App\Enums\ProjectType $c) => $c->toArray(), \App\Enums\ProjectType::cases()),
            200
        );
    }

    public function getProjectStatuses()
    {
        return ResponseHelper::jsonResponse(
            true,
            'Project status options retrieved successfully',
            array_map(fn (\App\Enums\ProjectStatus $c) => $c->toArray(), \App\Enums\ProjectStatus::cases()),
            200
        );
    }

    /**
     * Lightweight active store/location options for filter dropdowns (Reports, Payroll, etc.).
     */
    public function getStores()
    {
        try {
            $stores = \App\Models\Store::query()
                ->where('is_active', true)
                ->orderBy('name')
                ->get(['id', 'name', 'code', 'type']);

            return ResponseHelper::jsonResponse(
                true,
                'Store options retrieved successfully',
                $stores,
                200
            );
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    /**
     * Distinct vendor names for report filters (scoped to managed stores for Manager).
     */
    public function getVendors(\Illuminate\Http\Request $request)
    {
        try {
            $user = $request->user();
            $query = \App\Models\JobInformation::query()
                ->whereRaw("LOWER(employment_type) = 'vendor'")
                ->whereNotNull('vendor_name')
                ->where('vendor_name', '!=', '');

            if ($user && $user->isStoreHead() && ! $user->hasAnyRole(['super-admin', 'admin', 'hr', 'finance'])) {
                $managedIds = $user->managedStoreIds();
                $query->whereIn('store_id', empty($managedIds) ? [-1] : $managedIds);
            }

            $vendors = $query
                ->distinct()
                ->orderBy('vendor_name')
                ->pluck('vendor_name')
                ->map(fn ($v) => trim((string) $v))
                ->filter()
                ->unique()
                ->values()
                ->all();

            return ResponseHelper::jsonResponse(
                true,
                'Vendor options retrieved successfully',
                $vendors,
                200
            );
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }
}
