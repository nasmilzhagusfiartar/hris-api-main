<?php

namespace App\Http\Controllers;

use App\Helpers\ResponseHelper;
use App\Models\Attendance;
use App\Models\Department;
use App\Models\EmployeeProfile;
use App\Models\LeaveRequest;
use App\Models\Project;
use App\Models\ProjectTask;
use App\Models\Team;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SearchController extends Controller
{
    private function enumValue(mixed $value): string
    {
        if ($value instanceof \BackedEnum) {
            return (string) $value->value;
        }
        if ($value instanceof \UnitEnum) {
            return $value->name;
        }

        return (string) ($value ?? '');
    }

    private function formatEnumLabel(mixed $value): string
    {
        if (is_object($value) && method_exists($value, 'label')) {
            return (string) $value->label();
        }

        return ucwords(str_replace('_', ' ', $this->enumValue($value)));
    }

    /**
     * Global search across HRIS modules filtered by user role and permissions.
     * Restricted to roles with cross-employee data access (super-admin, admin, hr, manager, finance).
     */
    public function search(Request $request): JsonResponse
    {
        $user = $request->user();

        $hasCrossEmployeeRole = $user->hasAnyRole(['super-admin', 'admin', 'hr', 'manager', 'finance']);
        $hasListPermission = $user->hasAnyPermission([
            'employee-list',
            'team-list',
            'leave-request-list',
            'attendance-list',
            'payroll-list',
        ]);

        if (! $hasCrossEmployeeRole && ! $hasListPermission) {
            return ResponseHelper::jsonResponse(
                false,
                'You do not have permission to use global search.',
                null,
                403
            );
        }

        $validated = $request->validate([
            'q' => ['required', 'string', 'min:2', 'max:100'],
            'department_id' => ['nullable', 'integer', 'min:1'],
            'department' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'string', 'max:50'],
        ]);

        $keyword = trim($validated['q']);
        $departmentId = isset($validated['department_id']) ? (int) $validated['department_id'] : null;
        $departmentRaw = ! empty($validated['department']) && $validated['department'] !== 'All Departments'
            ? trim($validated['department'])
            : null;

        if (! $departmentId && $departmentRaw !== null) {
            if (ctype_digit($departmentRaw)) {
                $departmentId = (int) $departmentRaw;
            } else {
                $foundDept = Department::query()
                    ->whereRaw('LOWER(code) = ?', [strtolower($departmentRaw)])
                    ->orWhereRaw('LOWER(name) = ?', [strtolower($departmentRaw)])
                    ->first();
                $departmentId = $foundDept?->id;
            }
        }
        $departmentModel = $departmentId ? Department::find($departmentId) : null;
        $departmentSlug = $departmentModel ? strtolower($departmentModel->code) : ($departmentRaw ? strtolower($departmentRaw) : null);

        $status = ! empty($validated['status']) && $validated['status'] !== 'All Status'
            ? strtolower(trim($validated['status']))
            : null;

        $scopedStoreIds = method_exists($user, 'scopedStoreIds') ? $user->scopedStoreIds() : null;

        $results = [];

        // 1. Employees
        if ($user->hasAnyRole(['super-admin', 'manager', 'admin', 'hr']) || $user->can('employee-list')) {
            $employeesQuery = EmployeeProfile::with(['user', 'jobInformation.team'])
                ->when($scopedStoreIds !== null, function ($q) use ($scopedStoreIds) {
                    $q->whereHas('jobInformation', fn ($jq) => $jq->whereIn('store_id', $scopedStoreIds));
                })
                ->where(function ($q) use ($keyword) {
                    $q->where('code', 'like', "%{$keyword}%")
                        ->orWhere('phone', 'like', "%{$keyword}%")
                        ->orWhereHas('user', function ($uq) use ($keyword) {
                            $uq->where('name', 'like', "%{$keyword}%")
                                ->orWhere('email', 'like', "%{$keyword}%");
                        })
                        ->orWhereHas('jobInformation', function ($jq) use ($keyword) {
                            $jq->where('job_title', 'like', "%{$keyword}%");
                        });
                });

            if ($departmentId) {
                $employeesQuery->whereHas('jobInformation', function ($jq) use ($departmentId) {
                    $jq->where('department_id', $departmentId);
                });
            } elseif ($departmentSlug) {
                $employeesQuery->whereHas('jobInformation.departmentModel', function ($dq) use ($departmentSlug) {
                    $dq->whereRaw('LOWER(code) = ?', [$departmentSlug])
                        ->orWhereRaw('LOWER(name) = ?', [$departmentSlug]);
                });
            }

            if ($status) {
                $employeesQuery->whereHas('jobInformation', function ($jq) use ($status) {
                    $jq->whereRaw('LOWER(status) = ?', [$status]);
                });
            }

            $employees = $employeesQuery->limit(10)->get();

            foreach ($employees as $emp) {
                $photo = $emp->user?->profile_photo;
                $results[] = [
                    'category' => 'Employees',
                    'id' => $emp->id,
                    'title' => $emp->user?->name ?? $emp->code,
                    'subtitle' => trim(($emp->jobInformation?->job_title ?? 'Employee').' • '.($emp->code ?? '')),
                    'avatar' => \App\Helpers\StorageUrlHelper::imageUrl($photo),
                    'route' => [
                        'name' => 'admin.employees.detail',
                        'params' => ['id' => $emp->id],
                    ],
                ];
            }
        }

        // 2. Teams & Departments
        if ($user->hasAnyRole(['super-admin', 'manager', 'admin', 'hr']) || $user->can('team-list')) {
            $teamsQuery = Team::with('leader')
                ->when($scopedStoreIds !== null, fn ($q) => $q->whereIn('store_id', $scopedStoreIds))
                ->where(function ($q) use ($keyword) {
                    $q->where('name', 'like', "%{$keyword}%")
                        ->orWhere('department', 'like', "%{$keyword}%")
                        ->orWhere('description', 'like', "%{$keyword}%");
                });

            if ($departmentSlug) {
                $teamsQuery->where(function ($tq) use ($departmentSlug, $departmentModel) {
                    $tq->whereRaw('LOWER(department) = ?', [$departmentSlug]);
                    if ($departmentModel) {
                        $tq->orWhereRaw('LOWER(department) = ?', [strtolower($departmentModel->name)]);
                    }
                });
            }

            if ($status) {
                $teamsQuery->whereRaw('LOWER(status) = ?', [$status]);
            }

            $teams = $teamsQuery->limit(10)->get();

            foreach ($teams as $team) {
                $results[] = [
                    'category' => 'Teams & Departments',
                    'id' => $team->id,
                    'title' => $team->name,
                    'subtitle' => $this->formatEnumLabel($team->department).' • '.$this->formatEnumLabel($team->status),
                    'avatar' => \App\Helpers\StorageUrlHelper::imageUrl($team->icon),
                    'route' => [
                        'name' => 'admin.team.detail',
                        'params' => ['id' => $team->id],
                    ],
                ];
            }
        }

        // 3. Projects
        if ($user->hasAnyRole(['super-admin', 'manager', 'admin', 'hr', 'finance']) || $user->can('project-list')) {
            $projectsQuery = Project::query()
                ->when($scopedStoreIds !== null, fn ($q) => $q->whereIn('store_id', $scopedStoreIds))
                ->where(function ($q) use ($keyword) {
                    $q->where('name', 'like', "%{$keyword}%")
                        ->orWhere('description', 'like', "%{$keyword}%")
                        ->orWhere('type', 'like', "%{$keyword}%");
                });

            if ($status) {
                $projectsQuery->withComputedStatus($status);
            }

            $projects = $projectsQuery->limit(10)->get();

            foreach ($projects as $project) {
                $results[] = [
                    'category' => 'Projects',
                    'id' => $project->id,
                    'title' => $project->name,
                    'subtitle' => $project->computedStatusLabel(),
                    'avatar' => \App\Helpers\StorageUrlHelper::imageUrl($project->photo),
                    'route' => ['name' => 'admin.projects.detail', 'params' => ['id' => $project->id]],
                ];
            }
        }

        // 4. Tasks
        if ($user->hasAnyRole(['super-admin', 'manager', 'admin', 'hr']) || $user->can('task-list')) {
            $tasksQuery = ProjectTask::with('project')
                ->when($scopedStoreIds !== null, function ($q) use ($scopedStoreIds) {
                    $q->whereHas('project', fn ($pq) => $pq->whereIn('store_id', $scopedStoreIds));
                })
                ->where(function ($q) use ($keyword) {
                    $q->where('name', 'like', "%{$keyword}%")
                        ->orWhere('description', 'like', "%{$keyword}%");
                });

            if ($status) {
                $tasksQuery->whereRaw('LOWER(status) = ?', [$status]);
            }

            $tasks = $tasksQuery->limit(10)->get();
            foreach ($tasks as $task) {
                $results[] = [
                    'category' => 'Tasks',
                    'id' => $task->id,
                    'title' => $task->name,
                    'subtitle' => ($task->project?->name ?? 'Project').' • '.$this->formatEnumLabel($task->status),
                    'route' => $task->project_id
                        ? ['name' => 'admin.projects.detail', 'params' => ['id' => $task->project_id]]
                        : ['name' => 'admin.projects'],
                ];
            }
        }

        // 5. Leave Requests
        if ($user->hasAnyRole(['super-admin', 'manager', 'admin', 'hr']) || $user->can('leave-request-list')) {
            $leavesQuery = LeaveRequest::with('employee.user')
                ->when($scopedStoreIds !== null, function ($q) use ($scopedStoreIds) {
                    $q->whereHas('employee.jobInformation', fn ($jq) => $jq->whereIn('store_id', $scopedStoreIds));
                })
                ->where(function ($q) use ($keyword) {
                    $q->where('leave_type', 'like', "%{$keyword}%")
                        ->orWhere('reason', 'like', "%{$keyword}%")
                        ->orWhere('status', 'like', "%{$keyword}%")
                        ->orWhereHas('employee.user', function ($uq) use ($keyword) {
                            $uq->where('name', 'like', "%{$keyword}%");
                        });
                });

            if ($status) {
                $leavesQuery->whereRaw('LOWER(status) = ?', [$status]);
            }

            $leaves = $leavesQuery->orderByDesc('created_at')->limit(10)->get();
            foreach ($leaves as $leave) {
                $results[] = [
                    'category' => 'Leave Requests',
                    'id' => $leave->id,
                    'title' => ($leave->employee?->user?->name ?? 'Employee').' — '.$this->formatEnumLabel($leave->leave_type),
                    'subtitle' => ($leave->start_date?->format('d M Y') ?? '').' • '.$this->formatEnumLabel($leave->status),
                    'route' => ['name' => 'admin.attendances'],
                ];
            }
        }

        // 6. Attendance
        if ($user->hasAnyRole(['super-admin', 'manager', 'admin', 'hr']) || $user->can('attendance-list')) {
            $attQuery = Attendance::with('employee.user')
                ->when($scopedStoreIds !== null, function ($q) use ($scopedStoreIds) {
                    $q->whereHas('employee.jobInformation', fn ($jq) => $jq->whereIn('store_id', $scopedStoreIds));
                })
                ->where(function ($q) use ($keyword) {
                    $q->where('status', 'like', "%{$keyword}%")
                        ->orWhere('notes', 'like', "%{$keyword}%")
                        ->orWhereHas('employee.user', function ($uq) use ($keyword) {
                            $uq->where('name', 'like', "%{$keyword}%");
                        });
                })
                ->orderByDesc('date')
                ->limit(10)
                ->get();

            foreach ($attQuery as $att) {
                $results[] = [
                    'category' => 'Attendance',
                    'id' => $att->id,
                    'title' => ($att->employee?->user?->name ?? 'Employee').' — '.$this->formatEnumLabel($att->status),
                    'subtitle' => $att->date?->format('d M Y') ?? '',
                    'route' => ['name' => 'admin.attendances'],
                ];
            }
        }

        $grouped = collect($results)->groupBy('category')->toArray();

        return ResponseHelper::jsonResponse(true, 'Search Results Retrieved Successfully', [
            'query' => $keyword,
            'total' => count($results),
            'items' => $results,
            'grouped' => $grouped,
        ], 200);
    }
}
