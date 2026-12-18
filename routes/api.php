<?php

use App\Http\Controllers\AccountSecurityController;
use App\Http\Controllers\AttendanceController;
use App\Http\Controllers\AuditLogController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\BrandScanController;
use App\Http\Controllers\BreachCheckController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DepartmentController;
use App\Http\Controllers\DnsMonitorController;
use App\Http\Controllers\EmployeeImportController;
use App\Http\Controllers\EmployeeProfileController;
use App\Http\Controllers\LeaveRequestController;
use App\Http\Controllers\MfaController;
use App\Http\Controllers\MonitoredDomainController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\OptionController;
use App\Http\Controllers\PayrollController;
use App\Http\Controllers\PermissionController;
use App\Http\Controllers\ProfileChangeRequestController;
use App\Http\Controllers\ProjectController;
use App\Http\Controllers\ProjectTaskController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\RoleController;
use App\Http\Controllers\SearchController;
use App\Http\Controllers\SettingController;
use App\Http\Controllers\StoreController;
use App\Http\Controllers\TeamController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'active.user', 'password.changed', 'mfa.enrolled', 'feature:global_search'])->get('search', [SearchController::class, 'search']);

Route::prefix('v1')
    ->group(function () {

        Route::get('health', function () {
            return response()->json([
                'status' => 'ok',
                'message' => 'HRIS API is running smoothly!',
                'timestamp' => now()->toIso8601String(),
            ]);
        });

        Route::post('login', [AuthController::class, 'login'])->middleware('throttle:login');
        Route::post('login/mfa-verify', [AuthController::class, 'mfaVerify'])->middleware('throttle:5,1');

        Route::middleware(['auth:sanctum', 'active.user'])->group(function () {
            // Allowed even when MFA enrollment is pending for enforced roles
            Route::get('me', [AuthController::class, 'me']);
            Route::put('me', [AuthController::class, 'updateProfile']);
            Route::post('logout', [AuthController::class, 'logout']);

            // MFA self-service endpoints
            Route::get('mfa/status', [MfaController::class, 'status']);
            Route::post('mfa/setup', [MfaController::class, 'setup']);
            Route::post('mfa/enable', [MfaController::class, 'enable']);
            Route::post('mfa/disable', [MfaController::class, 'disable']);
            Route::post('mfa/recovery-codes/regenerate', [MfaController::class, 'regenerateRecoveryCodes']);

            // Allowed even when MFA setup is required or password change is enforced
            Route::post('settings/change-password', [SettingController::class, 'changePassword']);

            // All other endpoints require password change completion and MFA enrollment if enforced
            Route::middleware(['password.changed', 'mfa.enrolled'])->group(function () {
                // Admin MFA reset
                Route::post('users/{user}/mfa/reset', [MfaController::class, 'resetUser']);

                // Account Security (Incident Response: Lock / Unlock / Reset MFA)
                Route::get('account-security/users', [AccountSecurityController::class, 'index']);
                Route::post('account-security/users/{user}/lock', [AccountSecurityController::class, 'lock']);
                Route::post('account-security/users/{user}/unlock', [AccountSecurityController::class, 'unlock']);
                Route::post('account-security/users/{user}/reset-mfa', [AccountSecurityController::class, 'resetMfa']);
                Route::post('account-security/users/{user}/reset-password', [AccountSecurityController::class, 'resetPassword']);

            // Teams routes (hidden when FEATURE_TEAMS=false -> 404)
            Route::middleware('feature:teams')->group(function () {
                Route::get('teams/statistics', [TeamController::class, 'getStatistics']);
                Route::get('teams/all/paginated', [TeamController::class, 'getAllPaginated']);
                Route::get('teams/{team}/statistics', [TeamController::class, 'getTeamStatistics']);
                Route::get('teams/{team}/chart-data', [TeamController::class, 'getTeamChartData']);
                Route::post('teams/{team}/add-member', [TeamController::class, 'addMember']);
                Route::post('teams/{team}/remove-member', [TeamController::class, 'removeMember']);
                Route::apiResource('teams', TeamController::class);
                Route::post('stores/{id}/generate-default-teams', [StoreController::class, 'generateDefaultTeams']);
                Route::get('my-team', [EmployeeProfileController::class, 'getMyTeam']);
                Route::get('my-team/members', [EmployeeProfileController::class, 'getMyTeamMembers']);
                Route::get('my-team/projects', [EmployeeProfileController::class, 'getMyTeamProjects']);
            });

            // Stores CRUD routes (super-admin, admin, hr; manager scoped to assigned store)
            Route::get('stores/all/paginated', [StoreController::class, 'getAllPaginated']);
            Route::apiResource('stores', StoreController::class);

            Route::middleware('feature:departments_crud')->group(function () {
                Route::patch('departments/{id}/toggle-active', [DepartmentController::class, 'toggleActive']);
                Route::apiResource('departments', DepartmentController::class);
            });

            Route::get('my-profile', [EmployeeProfileController::class, 'getMyProfile']);
            Route::put('my-profile', [ProfileChangeRequestController::class, 'updateMyDirectProfile']);
            Route::post('my-profile/photo', [AuthController::class, 'uploadProfilePhoto'])->middleware('throttle:10,60');
            Route::delete('my-profile/photo', [AuthController::class, 'deleteProfilePhoto'])->middleware('throttle:10,60');
            Route::get('my-profile/change-requests', [ProfileChangeRequestController::class, 'myRequests']);
            Route::post('my-profile/change-requests', [ProfileChangeRequestController::class, 'store'])->middleware('throttle:10,60');
            Route::post('my-profile/change-requests/{id}/cancel', [ProfileChangeRequestController::class, 'cancel']);

            Route::get('profile-change-requests', [ProfileChangeRequestController::class, 'index']);
            Route::get('profile-change-requests/pending-count', [ProfileChangeRequestController::class, 'pendingCount']);
            Route::get('profile-change-requests/{id}', [ProfileChangeRequestController::class, 'show']);
            Route::get('profile-change-requests/{id}/sensitive-data', [ProfileChangeRequestController::class, 'sensitiveData'])->middleware('throttle:20,1');
            Route::post('profile-change-requests/{id}/approve', [ProfileChangeRequestController::class, 'approve']);
            Route::post('profile-change-requests/{id}/reject', [ProfileChangeRequestController::class, 'reject']);
            Route::get('profile-change-requests/{id}/attachments/{attachmentId}', [ProfileChangeRequestController::class, 'downloadAttachment']);
            Route::get('employees/statistics', [EmployeeProfileController::class, 'getStatistics']);
            // Performance statistics disabled -> 404
            Route::get('employees/{id}/export-pdf', [EmployeeProfileController::class, 'exportPdf'])->middleware('throttle:10,1');
            Route::get('employees/{id}/sensitive-data', [EmployeeProfileController::class, 'getSensitiveData'])->middleware('throttle:20,1');
            Route::get('employees/{id}/employment-letter', [\App\Http\Controllers\EmploymentLetterController::class, 'show']);
            Route::post('employees/{id}/employment-letter', [\App\Http\Controllers\EmploymentLetterController::class, 'store'])->middleware('throttle:20,1');
            Route::put('employees/{id}/employment-letter/signer', [\App\Http\Controllers\EmploymentLetterController::class, 'updateSigner'])->middleware('throttle:20,1');
            Route::get('employees/{id}/employment-letter/download', [\App\Http\Controllers\EmploymentLetterController::class, 'download'])->middleware('throttle:20,1');
            Route::get('employees/all/paginated', [EmployeeProfileController::class, 'getAllPaginated']);
            Route::get('employees/import/template', [EmployeeImportController::class, 'downloadTemplate']);
            Route::post('employees/import/preview', [EmployeeImportController::class, 'preview'])->middleware('throttle:10,60');
            Route::post('employees/import/validate-rows', [EmployeeImportController::class, 'validateRows'])->middleware('throttle:30,60');
            Route::post('employees/import/commit', [EmployeeImportController::class, 'commit'])->middleware('throttle:10,60');
            Route::get('employees/import/{token}/credentials', [EmployeeImportController::class, 'downloadCredentials']);
            Route::get('employees/import/{token}/errors', [EmployeeImportController::class, 'downloadErrors']);
            Route::apiResource('employees', EmployeeProfileController::class);

            Route::get('projects/statistics', [ProjectController::class, 'getStatistics']);
            Route::get('projects/upcoming', [ProjectController::class, 'upcoming']);
            Route::get('projects/eligible-members', [ProjectController::class, 'eligibleMembers']);
            Route::get('projects/all/paginated', [ProjectController::class, 'getAllPaginated']);
            Route::post('projects/{id}/finish', [ProjectController::class, 'markFinished']);
            Route::post('projects/{id}/cancel', [ProjectController::class, 'cancel']);
            Route::apiResource('projects', ProjectController::class);

            Route::middleware('feature:project_tasks')->group(function () {
                Route::apiResource('project-tasks', ProjectTaskController::class);
                Route::get('project-tasks/all/paginated', [ProjectTaskController::class, 'getAllPaginated']);
            });

            Route::get('attendances/all/paginated', [AttendanceController::class, 'getAllPaginated']);
            Route::get('attendances/statistics', [AttendanceController::class, 'getStatistics']);
            Route::get('attendances/weekly', fn () => \App\Helpers\ResponseHelper::jsonResponse(false, 'Endpoint not available.', null, 404));
            Route::get('my-attendances', [AttendanceController::class, 'getMyAttendances']);
            Route::get('my-attendances/weekly', fn () => \App\Helpers\ResponseHelper::jsonResponse(false, 'Endpoint not available.', null, 404));
            Route::get('my-attendance-statistics', [AttendanceController::class, 'getMyAttendanceStatistics']);
            Route::get('attendances/last-attendance', [AttendanceController::class, 'getLastAttendance']);
            Route::post('attendances/check-in', [AttendanceController::class, 'checkIn']);
            Route::post('attendances/check-out', [AttendanceController::class, 'checkOut']);
            Route::get('attendances/{id}/photo/{type}', [AttendanceController::class, 'showPhoto'])
                ->whereIn('type', ['in', 'out']);
            Route::apiResource('attendances', AttendanceController::class);

            Route::get('leave-requests/calculate-days', [LeaveRequestController::class, 'calculateDays']);
            Route::get('leave-requests/all/paginated', [LeaveRequestController::class, 'getAllPaginated']);
            Route::apiResource('leave-requests', LeaveRequestController::class);
            Route::get('my-leave-requests', [LeaveRequestController::class, 'getMyLeaveRequests']);
            Route::post('leave-requests/approve/{id}', [LeaveRequestController::class, 'approve']);
            Route::post('leave-requests/reject/{id}', [LeaveRequestController::class, 'reject']);

            // Payroll routes
            Route::get('my-payslips', [PayrollController::class, 'getMyPayslips']);
            Route::get('my-payslips/{id}', [PayrollController::class, 'getMyPayslip']);
            Route::get('my-payslips/{id}/download', [PayrollController::class, 'downloadMyPayslip'])->middleware('throttle:10,1');
            Route::get('payrolls/statistics', [PayrollController::class, 'getStatistics']);
            Route::get('payrolls/all/paginated', [PayrollController::class, 'getAllPaginated']);
            Route::post('payrolls/generate', [PayrollController::class, 'generate']);
            Route::get('payrolls/{id}/statistics', [PayrollController::class, 'getPayrollStatistics']);
            Route::get('payrolls/{id}/details', [PayrollController::class, 'getDetails']); // Paginated details
            Route::get('payrolls/{id}/export-excel', [PayrollController::class, 'exportExcel']);
            Route::post('payrolls/{id}/mark-as-paid', [PayrollController::class, 'markAsPaid']);
            Route::put('payroll-details/{id}', [PayrollController::class, 'updateDetail']);
            Route::apiResource('payrolls', PayrollController::class)->only(['index', 'show']);

            // Options routes (options/departments disabled -> 404)
            Route::get('options/stores', [OptionController::class, 'getStores']);
            Route::get('options/vendors', [OptionController::class, 'getVendors']);
            Route::get('options/employment-types', [OptionController::class, 'getEmploymentTypes']);
            Route::get('options/job-statuses', [OptionController::class, 'getJobStatuses']);
            Route::get('options/task-priorities', [OptionController::class, 'getTaskPriorities']);
            Route::get('options/task-statuses', [OptionController::class, 'getTaskStatuses']);
            Route::get('options/leave-types', [OptionController::class, 'getLeaveTypes']);
            Route::get('options/work-locations', [OptionController::class, 'getWorkLocations']);
            Route::get('options/skill-levels', [OptionController::class, 'getSkillLevels']);
            Route::get('options/project-types', [OptionController::class, 'getProjectTypes']);
            Route::get('options/project-statuses', [OptionController::class, 'getProjectStatuses']);

            // Dashboard & Global Search routes
            Route::get('search', [SearchController::class, 'search'])->middleware('feature:global_search');
            Route::get('dashboard/statistics', [DashboardController::class, 'getStatistics']);
            Route::get('dashboard/my-statistics', [DashboardController::class, 'getEmployeeStatistics']);
            Route::get('dashboard/security-statistics', [DashboardController::class, 'getSecurityStatistics']);
            Route::get('dashboard/quick-action-counts', [DashboardController::class, 'getQuickActionCounts']);

            // RBAC routes (Roles & Permissions)
            Route::get('roles/all/paginated', [RoleController::class, 'getAllPaginated']);
            Route::post('roles/{id}/assign-permissions', [RoleController::class, 'assignPermissions']);
            Route::apiResource('roles', RoleController::class);

            Route::get('permissions/grouped', [PermissionController::class, 'getGrouped']);
            Route::get('permissions/all/paginated', [PermissionController::class, 'getAllPaginated']);
            Route::apiResource('permissions', PermissionController::class);

            // CTI / OSINT routes
            Route::post('cti/breach-checks', [BreachCheckController::class, 'check']);
            Route::post('cti/breach-checks/check-all', [BreachCheckController::class, 'checkAll']);
            Route::get('cti/breach-checks/all/paginated', [BreachCheckController::class, 'getAllPaginated']);
            Route::get('cti/breach-checks/export/excel', [BreachCheckController::class, 'exportExcel'])
                ->middleware('throttle:10,1');

            Route::middleware('feature:brand_protection')->group(function () {
                Route::get('cti/monitored-domains/options', [MonitoredDomainController::class, 'options']);
                Route::get('cti/monitored-domains', [MonitoredDomainController::class, 'index']);
                Route::get('cti/monitored-domains/{id}', [MonitoredDomainController::class, 'show']);
                Route::post('cti/monitored-domains', [MonitoredDomainController::class, 'store']);
                Route::put('cti/monitored-domains/{id}', [MonitoredDomainController::class, 'update']);
                Route::patch('cti/monitored-domains/{id}/toggle-active', [MonitoredDomainController::class, 'toggleActive']);
                Route::delete('cti/monitored-domains/{id}', [MonitoredDomainController::class, 'destroy']);

                Route::post('cti/brand-scans', [BrandScanController::class, 'store']);
                Route::get('cti/brand-scans/latest', [BrandScanController::class, 'latest']);
                Route::get('cti/brand-scans/{id}', [BrandScanController::class, 'show']);
                Route::post('cti/brand-scan-results/{id}/urlscan', [BrandScanController::class, 'submitUrlscan']);
                Route::get('cti/brand-scan-results/{id}/urlscan', [BrandScanController::class, 'getUrlscan']);

                Route::get('cti/dns-monitor', [DnsMonitorController::class, 'index']);
                Route::post('cti/dns-monitor/refresh', [DnsMonitorController::class, 'refresh'])->middleware('throttle:5,1');
                Route::get('cti/resolve-ip', [DnsMonitorController::class, 'resolveIp'])->middleware('throttle:30,1');
            });

            Route::get('cti/audit-logs', [AuditLogController::class, 'index']);
            Route::get('cti/audit-logs/export', [AuditLogController::class, 'export'])
                ->middleware('throttle:10,1');
            Route::get('audit-logs/export', [AuditLogController::class, 'export'])
                ->middleware('throttle:10,1');

            // Reports export center routes (chart/summary endpoints disabled -> 404)
            Route::get('reports/attendance/export', [ReportController::class, 'exportAttendance'])
                ->middleware('throttle:10,1');
            Route::get('reports/attendance/export-excel', [ReportController::class, 'exportAttendanceExcel'])
                ->middleware('throttle:10,1');
            Route::get('reports/employees/export', [ReportController::class, 'exportEmployees'])
                ->middleware('throttle:10,1');
            Route::get('reports/payroll/periods', [ReportController::class, 'payrollPeriods']);
            Route::get('reports/payroll/export', [ReportController::class, 'exportPayroll'])
                ->middleware('throttle:10,1');

            // Settings routes (company & notification email preferences disabled -> 404)
            Route::get('settings', [SettingController::class, 'index']);

            // Notifications routes
            Route::get('notifications', [NotificationController::class, 'index']);
            Route::get('notifications/unread-count', [NotificationController::class, 'unreadCount']);
            Route::patch('notifications/read-all', [NotificationController::class, 'markAllAsRead']);
            Route::patch('notifications/{id}/read', [NotificationController::class, 'markAsRead']);
            });
        });
    });
