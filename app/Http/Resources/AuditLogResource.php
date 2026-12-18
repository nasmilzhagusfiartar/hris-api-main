<?php

namespace App\Http\Resources;

use App\Helpers\UserAgentParser;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;

class AuditLogResource extends JsonResource
{
    /**
     * Indonesian short month names for "13 Nov 2026, 20:09 WIB" formatting.
     */
    private const MONTHS_ID = [
        1 => 'Jan',
        2 => 'Feb',
        3 => 'Mar',
        4 => 'Apr',
        5 => 'Mei',
        6 => 'Jun',
        7 => 'Jul',
        8 => 'Agu',
        9 => 'Sep',
        10 => 'Okt',
        11 => 'Nov',
        12 => 'Des',
    ];

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $content = is_array($this->content)
            ? $this->content
            : (json_decode((string) $this->content, true) ?: []);

        $headers = $content['headers'] ?? [];
        $rawUserAgent = (string) ($headers['user-agent'] ?? $headers['User-Agent'] ?? '');
        $parsedDevice = UserAgentParser::parse($rawUserAgent, is_array($headers) ? $headers : []);

        // Use the IP address recorded safely by Laravel ($request->ip())
        $ipAddress = (string) ($content['ip_address'] ?? '127.0.0.1');

        // Format timestamp in Asia/Jakarta (WIB): "13 Nov 2026, 20:09:15 WIB"
        $createdAtUtc = $this->created_at
            ? Carbon::parse($this->created_at, 'UTC')->setTimezone('Asia/Jakarta')
            : now('Asia/Jakarta');

        $monthName = self::MONTHS_ID[(int) $createdAtUtc->format('n')] ?? $createdAtUtc->format('M');
        $formattedTime = sprintf(
            '%s %s %s, %s WIB',
            $createdAtUtc->format('d'),
            $monthName,
            $createdAtUtc->format('Y'),
            $createdAtUtc->format('H:i:s')
        );

        // User resolution (enriched via controller map if available)
        $contentUser = $content['user'] ?? null;
        $payload = $content['payload'] ?? [];
        $enrichedUser = $this->enriched_user ?? null;

        $userId = $contentUser['id'] ?? ($enrichedUser['id'] ?? null);
        $userEmail = $enrichedUser['email']
            ?? $contentUser['email']
            ?? (is_string($payload['email'] ?? null) ? $payload['email'] : null);
        $userName = $enrichedUser['name']
            ?? $contentUser['name']
            ?? ($userEmail ?: 'System');
        $userRoles = $enrichedUser['roles'] ?? [];
        $primaryRole = ! empty($userRoles)
            ? strtoupper((string) $userRoles[0]) === 'HR'
                ? 'HR'
                : ucfirst((string) $userRoles[0])
            : ($userId ? 'User' : 'Guest');

        $profilePhoto = null;
        if (! empty($enrichedUser['profile_photo'])) {
            $rawPhoto = $enrichedUser['profile_photo'];
            if (filter_var($rawPhoto, FILTER_VALIDATE_URL)) {
                $profilePhoto = $rawPhoto;
            } else {
                $profilePhoto = \App\Helpers\StorageUrlHelper::imageUrl($rawPhoto);
            }
        }

        // Classify activity
        $method = strtoupper((string) ($content['method'] ?? 'GET'));
        $uri = (string) ($content['uri'] ?? '/');
        $statusCode = (int) ($content['response_status'] ?? 200);
        $controllerAction = (string) ($content['controller_action'] ?? '');

        $activity = self::classifyActivity($method, $uri, $statusCode, $controllerAction, $content, $this->event ?? null);

        return [
            'id' => $this->uuid ?? (string) $this->sequence,
            'sequence' => (int) ($this->sequence ?? 0),
            'accessed_at' => $createdAtUtc->toIso8601String(),
            'accessed_at_formatted' => $formattedTime,
            'user' => [
                'id' => $userId,
                'name' => $userName,
                'email' => $userEmail,
                'role' => $primaryRole,
                'roles' => $userRoles,
                'profile_photo' => $profilePhoto,
                'is_deleted' => (bool) ($enrichedUser['is_deleted'] ?? false),
            ],
            'ip_address' => $ipAddress,
            'ip_reputation_links' => \App\Helpers\IpReputationHelper::linksFor($ipAddress),
            'user_agent' => $rawUserAgent,
            'device' => $parsedDevice,
            'category' => ($this->category ?? null) ?: \App\Helpers\AuditCategoryHelper::resolve($this->event ?? ($content['mfa_event'] ?? null), $method, $uri),
            'event' => $this->event ?? ($content['mfa_event'] ?? null),
            'meta' => is_array($content['mfa_meta'] ?? null) ? $content['mfa_meta'] : null,
            'changes' => $content['changes'] ?? ($content['mfa_meta']['changes'] ?? null),
            'activity' => $activity,
            'request' => [
                'method' => $method,
                'uri' => $uri,
                'controller_action' => $controllerAction ?: '-',
                'status_code' => $statusCode,
                'duration_ms' => isset($content['duration']) ? (int) $content['duration'] : null,
                'memory_mb' => isset($content['memory']) ? (float) $content['memory'] : null,
                'hostname' => $content['hostname'] ?? '-',
                'origin' => $headers['origin'] ?? $headers['referer'] ?? '-',
                'response_message' => is_array($content['response'] ?? null)
                    ? ($content['response']['message'] ?? null)
                    : null,
            ],
        ];
    }

    /**
     * Classify HTTP request into structured audit activity.
     *
     * @param  array<string, mixed>  $content
     * @return array{type: string, label: string, description: string, module: string}
     */
    public static function classifyActivity(
        string $method,
        string $uri,
        int $statusCode,
        string $controllerAction,
        array $content = [],
        ?string $dbEvent = null
    ): array {
        $cleanPath = parse_url($uri, PHP_URL_PATH) ?: $uri;
        $module = self::detectModule($cleanPath);

        // 0. Explicit security or named business events
        $namedEvent = ! empty($content['mfa_event']) ? (string) $content['mfa_event'] : ($dbEvent ? (string) $dbEvent : null);
        if (! empty($namedEvent)) {
            $event = $namedEvent;
            $meta = is_array($content['mfa_meta'] ?? null) ? $content['mfa_meta'] : [];

            return match ($event) {
                'mfa_enabled' => [
                    'type' => 'mfa_enabled',
                    'label' => 'MFA Enabled',
                    'description' => 'User enabled TOTP Multi-Factor Authentication',
                    'module' => 'MFA / Authentication',
                ],
                'mfa_disabled' => [
                    'type' => 'mfa_disabled',
                    'label' => 'MFA Disabled',
                    'description' => 'User disabled TOTP Multi-Factor Authentication',
                    'module' => 'MFA / Authentication',
                ],
                'mfa_success' => [
                    'type' => 'mfa_success',
                    'label' => 'MFA Verified',
                    'description' => ($meta['method'] ?? 'totp') === 'recovery_code'
                        ? 'MFA verification succeeded using a recovery code'
                        : 'MFA verification succeeded via TOTP code',
                    'module' => 'MFA / Authentication',
                ],
                'mfa_failed' => [
                    'type' => 'mfa_failed',
                    'label' => 'MFA Failed',
                    'description' => 'Failed MFA verification attempt ('.($meta['remaining_attempts'] ?? 0).' attempt(s) remaining)',
                    'module' => 'MFA / Authentication',
                ],
                'mfa_recovery_used' => [
                    'type' => 'mfa_recovery_used',
                    'label' => 'Recovery Code Used',
                    'description' => 'User signed in with a one-time MFA recovery code ('.($meta['remaining_recovery_codes'] ?? 0).' remaining)',
                    'module' => 'MFA / Authentication',
                ],
                'mfa_locked' => [
                    'type' => 'mfa_locked',
                    'label' => 'MFA Locked',
                    'description' => 'Account locked for '.($meta['lockout_minutes'] ?? 15).' minutes after 5 failed MFA attempts',
                    'module' => 'MFA / Authentication',
                ],
                'mfa_reset' => [
                    'type' => 'mfa_reset',
                    'label' => 'MFA Reset',
                    'description' => 'MFA reset for '.($meta['target_user_email'] ?? 'user').' by '.($meta['reset_by_name'] ?? 'Admin').' ('.($meta['via'] ?? 'admin_api').')',
                    'module' => 'MFA / Authentication',
                ],
                'account_deactivated' => [
                    'type' => 'account_deactivated',
                    'label' => 'Account Deactivated',
                    'description' => 'Account deactivated: '.($meta['reason'] ?? 'status changed'),
                    'module' => 'User Security',
                ],
                'account_reactivated' => [
                    'type' => 'account_reactivated',
                    'label' => 'Account Reactivated',
                    'description' => 'Account reactivated',
                    'module' => 'User Security',
                ],
                'account_locked' => [
                    'type' => 'account_locked',
                    'label' => 'Account locked',
                    'description' => 'Locked account '.($meta['target_email'] ?? ''),
                    'module' => 'Account Security',
                ],
                'account_unlocked' => [
                    'type' => 'account_unlocked',
                    'label' => 'Account unlocked',
                    'description' => 'Unlocked account '.($meta['target_email'] ?? ''),
                    'module' => 'Account Security',
                ],
                'password_reset_by_admin' => [
                    'type' => 'password_reset_by_admin',
                    'label' => 'Password reset by admin',
                    'description' => 'Generated temporary password for '.($meta['target_email'] ?? 'user'),
                    'module' => 'Account Security',
                ],
                'password_changed' => [
                    'type' => 'password_changed',
                    'label' => 'Password changed',
                    'description' => 'User changed account password',
                    'module' => 'Security',
                ],
                'account_temporarily_locked' => [
                    'type' => 'account_temporarily_locked',
                    'label' => 'Login temporarily locked',
                    'description' => 'Account temporarily locked after repeated failed login attempts',
                    'module' => 'Authentication',
                ],
                'login_blocked_locked_account' => [
                    'type' => 'login_blocked_locked_account',
                    'label' => 'Login blocked (locked account)',
                    'description' => 'Sign-in blocked because account is locked',
                    'module' => 'Authentication',
                ],
                'access_denied' => [
                    'type' => 'access_denied',
                    'label' => 'Access denied',
                    'description' => ! empty($meta['detail'])
                        ? sprintf('Denied %s %s (HTTP %d) — %s', $method, $cleanPath, $statusCode, (string) $meta['detail'])
                        : sprintf('Denied %s %s (HTTP %d)', $method, $cleanPath, $statusCode),
                    'module' => $module,
                ],
                'breach_check_exported' => [
                    'type' => 'breach_check_exported',
                    'label' => 'Email breach history exported',
                    'description' => 'Exported email breach check history ('.($meta['total_rows'] ?? 0).' rows)',
                    'module' => 'Email Breach',
                ],
                'employment_letter_generated' => [
                    'type' => 'employment_letter_generated',
                    'label' => 'Employment letter generated',
                    'description' => 'Generated employment verification letter',
                    'module' => 'Employees',
                ],
                'employment_letter_downloaded', 'employment_letter_reused' => [
                    'type' => $event,
                    'label' => 'Employment letter downloaded',
                    'description' => 'Downloaded employment verification letter',
                    'module' => 'Employees',
                ],
                'employee_profile_exported', 'employee_exported' => [
                    'type' => 'employee_profile_exported',
                    'label' => 'Employee profile exported',
                    'description' => 'Exported employee profile PDF',
                    'module' => 'Employees',
                ],
                'leave_requested' => [
                    'type' => 'leave_requested',
                    'label' => 'Leave requested',
                    'description' => 'Submitted a leave request',
                    'module' => 'Leave Requests',
                ],
                'leave_approved' => [
                    'type' => 'leave_approved',
                    'label' => 'Leave approved',
                    'description' => 'Approved employee leave request',
                    'module' => 'Leave Requests',
                ],
                'leave_rejected' => [
                    'type' => 'leave_rejected',
                    'label' => 'Leave rejected',
                    'description' => 'Rejected employee leave request',
                    'module' => 'Leave Requests',
                ],
                'payroll_generated' => [
                    'type' => 'payroll_generated',
                    'label' => 'Payroll generated',
                    'description' => 'Generated new payroll period',
                    'module' => 'Payroll',
                ],
                'payroll_marked_paid' => [
                    'type' => 'payroll_marked_paid',
                    'label' => 'Payroll marked as paid',
                    'description' => 'Marked payroll period as paid',
                    'module' => 'Payroll',
                ],
                'payroll_detail_updated' => [
                    'type' => 'payroll_detail_updated',
                    'label' => 'Payroll detail updated',
                    'description' => 'Updated employee payroll detail',
                    'module' => 'Payroll',
                ],
                'employee_created' => [
                    'type' => 'employee_created',
                    'label' => 'Employee created',
                    'description' => 'Created new employee record',
                    'module' => 'Employees',
                ],
                'employee_updated' => [
                    'type' => 'employee_updated',
                    'label' => 'Employee updated',
                    'description' => 'Updated employee record',
                    'module' => 'Employees',
                ],
                'employee_deleted' => [
                    'type' => 'employee_deleted',
                    'label' => 'Employee deleted',
                    'description' => 'Deleted employee record',
                    'module' => 'Employees',
                ],
                'employees_imported' => [
                    'type' => 'employees_imported',
                    'label' => 'Employees imported',
                    'description' => 'Imported employee records in bulk',
                    'module' => 'Employees',
                ],
                'store_created' => [
                    'type' => 'store_created',
                    'label' => 'Location created',
                    'description' => 'Created new store/location',
                    'module' => 'Locations',
                ],
                'store_updated' => [
                    'type' => 'store_updated',
                    'label' => 'Location updated',
                    'description' => 'Updated store/location details',
                    'module' => 'Locations',
                ],
                'store_deleted' => [
                    'type' => 'store_deleted',
                    'label' => 'Location deleted',
                    'description' => 'Deleted store/location',
                    'module' => 'Locations',
                ],
                'project_created' => [
                    'type' => 'project_created',
                    'label' => 'Project created',
                    'description' => 'Created new project/event',
                    'module' => 'Projects',
                ],
                'project_updated' => [
                    'type' => 'project_updated',
                    'label' => 'Project updated',
                    'description' => 'Updated project/event details',
                    'module' => 'Projects',
                ],
                'project_deleted' => [
                    'type' => 'project_deleted',
                    'label' => 'Project deleted',
                    'description' => 'Deleted project/event',
                    'module' => 'Projects',
                ],
                'project_finished' => [
                    'type' => 'project_finished',
                    'label' => 'Project finished',
                    'description' => 'Marked project/event as finished',
                    'module' => 'Projects',
                ],
                'project_cancelled' => [
                    'type' => 'project_cancelled',
                    'label' => 'Project cancelled',
                    'description' => 'Cancelled project/event',
                    'module' => 'Projects',
                ],
                'bank_account_conflict' => [
                    'type' => 'bank_account_conflict',
                    'label' => 'Bank account conflict',
                    'description' => 'Self-service bank account change rejected due to duplicate account number',
                    'module' => 'Employee Profile',
                ],
                'login' => [
                    'type' => 'login',
                    'label' => 'Login',
                    'description' => 'Successfully logged in to TC HRIS',
                    'module' => 'Authentication',
                ],
                'failed_login' => [
                    'type' => 'failed_login',
                    'label' => 'Login failed',
                    'description' => "Failed login attempt (HTTP {$statusCode})",
                    'module' => 'Authentication',
                ],
                'logout' => [
                    'type' => 'logout',
                    'label' => 'Logout',
                    'description' => 'Logged out / ended user session',
                    'module' => 'Authentication',
                ],
                'sensitive_data_viewed' => [
                    'type' => 'sensitive_data_viewed',
                    'label' => 'Sensitive data viewed',
                    'description' => 'Viewed sensitive employee data',
                    'module' => 'Employees',
                ],
                'payroll_report_exported' => [
                    'type' => 'payroll_report_exported',
                    'label' => 'Payroll report exported',
                    'description' => 'Exported payroll report ('.strtoupper((string) ($meta['format'] ?? 'file')).')',
                    'module' => 'Reports',
                ],
                'report_exported' => [
                    'type' => 'report_exported',
                    'label' => 'Report exported',
                    'description' => 'Exported '.($meta['report_type'] ?? 'HRIS').' report ('.strtoupper((string) ($meta['format'] ?? 'file')).')',
                    'module' => 'Reports',
                ],
                'audit_log_exported' => [
                    'type' => 'audit_log_exported',
                    'label' => 'Audit log exported',
                    'description' => 'Exported audit log report ('.strtoupper((string) ($meta['format'] ?? 'file')).', '.($meta['total_rows'] ?? 0).' rows)',
                    'module' => 'Audit Log',
                ],
                'monitored_domain_created' => [
                    'type' => 'monitored_domain_created',
                    'label' => 'Monitored Domain Added',
                    'description' => 'Added monitored domain '.($meta['domain'] ?? ''),
                    'module' => 'Brand Protection',
                ],
                'monitored_domain_updated' => [
                    'type' => 'monitored_domain_updated',
                    'label' => 'Monitored Domain Updated',
                    'description' => 'Updated monitored domain '.($meta['domain'] ?? ''),
                    'module' => 'Brand Protection',
                ],
                'monitored_domain_activated' => [
                    'type' => 'monitored_domain_activated',
                    'label' => 'Monitored Domain Activated',
                    'description' => 'Activated monitored domain '.($meta['domain'] ?? ''),
                    'module' => 'Brand Protection',
                ],
                'monitored_domain_deactivated' => [
                    'type' => 'monitored_domain_deactivated',
                    'label' => 'Monitored Domain Deactivated',
                    'description' => 'Deactivated monitored domain '.($meta['domain'] ?? ''),
                    'module' => 'Brand Protection',
                ],
                'monitored_domain_deleted' => [
                    'type' => 'monitored_domain_deleted',
                    'label' => 'Monitored Domain Deleted',
                    'description' => 'Removed monitored domain '.($meta['domain'] ?? ''),
                    'module' => 'Brand Protection',
                ],
                'department_created' => [
                    'type' => 'department_created',
                    'label' => 'Department Created',
                    'description' => 'Created department '.($meta['department_name'] ?? ''),
                    'module' => 'Departments',
                ],
                'department_updated' => [
                    'type' => 'department_updated',
                    'label' => 'Department Updated',
                    'description' => 'Updated department '.($meta['department_name'] ?? ''),
                    'module' => 'Departments',
                ],
                'department_activated' => [
                    'type' => 'department_activated',
                    'label' => 'Department Activated',
                    'description' => 'Activated department '.($meta['department_name'] ?? ''),
                    'module' => 'Departments',
                ],
                'department_deactivated' => [
                    'type' => 'department_deactivated',
                    'label' => 'Department Deactivated',
                    'description' => 'Deactivated department '.($meta['department_name'] ?? ''),
                    'module' => 'Departments',
                ],
                'department_deleted' => [
                    'type' => 'department_deleted',
                    'label' => 'Department Deleted',
                    'description' => 'Deleted department '.($meta['department_name'] ?? ''),
                    'module' => 'Departments',
                ],
                'team_member_removed' => [
                    'type' => 'team_member_removed',
                    'label' => 'Team Member Removed',
                    'description' => 'Removed member from team',
                    'module' => 'Teams',
                ],
                'team_lead_unassigned' => [
                    'type' => 'team_lead_unassigned',
                    'label' => 'Team Lead Unassigned',
                    'description' => 'Unassigned team lead',
                    'module' => 'Teams',
                ],
                'project_member_removed' => [
                    'type' => 'project_member_removed',
                    'label' => 'Project Member Removed',
                    'description' => 'Removed member from project',
                    'module' => 'Projects',
                ],
                default => [
                    'type' => $event,
                    'label' => ucfirst(str_replace('_', ' ', $event)),
                    'description' => ucfirst(str_replace('_', ' ', $event)),
                    'module' => $module,
                ],
            };
        }

        // 1. Failed Login
        if (stripos($cleanPath, '/login') !== false && $statusCode >= 400) {
            return [
                'type' => 'failed_login',
                'label' => 'Login failed',
                'description' => "Failed login attempt (HTTP {$statusCode})",
                'module' => 'Authentication',
            ];
        }

        // 2. Successful Login
        if (stripos($cleanPath, '/login') !== false && $method === 'POST') {
            return [
                'type' => 'login',
                'label' => 'Login',
                'description' => 'Successfully logged in to TC HRIS',
                'module' => 'Authentication',
            ];
        }

        // 3. Logout
        if (stripos($cleanPath, '/logout') !== false && $method === 'POST') {
            return [
                'type' => 'logout',
                'label' => 'Logout',
                'description' => 'Logged out / ended user session',
                'module' => 'Authentication',
            ];
        }

        // 4. Delete actions
        if ($method === 'DELETE' || stripos($cleanPath, '/remove-member') !== false) {
            $desc = stripos($cleanPath, '/remove-member') !== false
                ? 'Removed member from team'
                : "Deleted data in {$module} module";

            return [
                'type' => 'delete',
                'label' => 'Delete',
                'description' => $desc,
                'module' => $module,
            ];
        }

        // 5. Update actions
        if (
            in_array($method, ['PUT', 'PATCH'], true) ||
            ($method === 'POST' && preg_match('#/(approve|reject|mark-as-paid|assign-permissions|check-out)#i', $cleanPath))
        ) {
            $desc = "Updated {$module} data";
            if (stripos($cleanPath, '/approve/') !== false) {
                $desc = 'Approved employee leave request';
            } elseif (stripos($cleanPath, '/reject/') !== false) {
                $desc = 'Rejected employee leave request';
            } elseif (stripos($cleanPath, '/mark-as-paid') !== false) {
                $desc = 'Marked payroll period as paid';
            } elseif (stripos($cleanPath, '/assign-permissions') !== false) {
                $desc = 'Updated role permissions';
            } elseif (stripos($cleanPath, '/check-out') !== false) {
                $desc = 'Clocked out';
            } elseif (preg_match('#/api/v1/me$#i', $cleanPath)) {
                $desc = 'Updated user account profile';
            }

            return [
                'type' => 'update',
                'label' => 'Update',
                'description' => $desc,
                'module' => $module,
            ];
        }

        // 6. Create actions
        if ($method === 'POST') {
            $desc = "Created new data in {$module} module";
            if (stripos($cleanPath, '/check-in') !== false) {
                $desc = 'Clocked in';
            } elseif (stripos($cleanPath, '/add-member') !== false) {
                $desc = 'Added member to team';
            } elseif (stripos($cleanPath, '/payrolls/generate') !== false) {
                $desc = 'Generated new payroll period';
            } elseif (stripos($cleanPath, '/breach-checks/check-all') !== false) {
                $desc = 'Triggered bulk email breach scan for all employees';
            } elseif (stripos($cleanPath, '/breach-checks') !== false) {
                $desc = 'Checked email data breach status';
            } elseif (stripos($cleanPath, '/brand-scans') !== false) {
                $desc = 'Triggered Brand Protection domain scan';
            } elseif (stripos($cleanPath, '/urlscan') !== false) {
                $desc = 'Triggered urlscan analysis on domain';
            }

            return [
                'type' => 'create',
                'label' => 'Create',
                'description' => $desc,
                'module' => $module,
            ];
        }

        // 7. Read / Access actions
        $desc = "Accessed {$module} data";
        if (stripos($cleanPath, '/export-excel') !== false) {
            $desc = 'Downloaded Payroll Excel report';
        } elseif (stripos($cleanPath, '/search') !== false) {
            $desc = 'Performed global dashboard search';
        } elseif (stripos($cleanPath, '/me') !== false) {
            $desc = 'Verified active user session';
        }

        return [
            'type' => 'access',
            'label' => 'Access',
            'description' => $desc,
            'module' => $module,
        ];
    }

    private static function detectModule(string $path): string
    {
        $map = [
            '/employees' => 'Employee',
            '/my-profile' => 'Employee Profile',
            '/teams' => 'Teams & Departments',
            '/my-team' => 'My Team',
            '/projects' => 'Project',
            '/project-tasks' => 'Project Tasks',
            '/attendances' => 'Attendance',
            '/my-attendance' => 'My Attendance',
            '/leave-requests' => 'Leave Requests',
            '/my-leave-requests' => 'My Leave Requests',
            '/payrolls' => 'Payroll',
            '/payroll-details' => 'Payroll Details',
            '/roles' => 'Roles & RBAC',
            '/permissions' => 'Permissions',
            '/cti/breach-checks' => 'Email Breach (CTI)',
            '/cti/brand-scan' => 'Brand Protection (CTI)',
            '/dashboard' => 'Dashboard',
            '/search' => 'Global Search',
            '/options' => 'System Options',
            '/me' => 'Session & Profile',
        ];

        foreach ($map as $prefix => $label) {
            if (stripos($path, $prefix) !== false) {
                return $label;
            }
        }

        return 'System';
    }
}

