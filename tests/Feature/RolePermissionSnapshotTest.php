<?php

namespace Tests\Feature;

use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class RolePermissionSnapshotTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        $this->seed(PermissionSeeder::class);
        $this->seed(RolePermissionSeeder::class);
    }

    /**
     * Independent snapshot of expected permissions for every non-super-admin role.
     * Any accidental addition or removal of a permission will fail this test.
     *
     * @return array<string, array<int, string>>
     */
    private function expectedRoleSnapshots(): array
    {
        return [
            'admin' => [
                'account-lock',
                'attendance-check-in',
                'attendance-check-out',
                'attendance-last-attendance',
                'attendance-list',
                'attendance-menu',
                'attendance-my-attendances',
                'attendance-my-statistics',
                'audit-log.view',
                'cti-brand-scan',
                'cti-breach-check',
                'cti-menu',
                'cti-urlscan',
                'cti.brand-protection.view',
                'cti.email-breach.check-any',
                'cti.email-breach.check-own',
                'dashboard-menu',
                'dashboard-view',
                'department-create',
                'department-delete',
                'department-edit',
                'department-list',
                'employee-create',
                'employee-delete',
                'employee-edit',
                'employee-export',
                'employee-list',
                'employee-menu',
                'leave-request-approve',
                'leave-request-create',
                'leave-request-list',
                'leave-request-menu',
                'leave-request-my-requests',
                'mfa.reset-user',
                'notification-list',
                'notification-read',
                'payroll-create',
                'payroll-delete',
                'payroll-edit',
                'payroll-list',
                'payroll-menu',
                'payroll-process',
                'payroll-report-export',
                'payroll-report-view',
                'payroll-statistics',
                'profile-change-review',
                'profile-menu',
                'profile-view',
                'project-create',
                'project-delete',
                'project-edit',
                'project-list',
                'project-menu',
                'project-statistic',
                'quick-action.admin.all',
                'report-export',
                'report-menu',
                'report-view',
                'setting-edit',
                'setting-menu',
                'setting-view',
                'store-create',
                'store-delete',
                'store-edit',
                'store-list',
                'store-menu',
                'task-create',
                'task-delete',
                'task-edit',
                'task-list',
                'task-menu',
                'team-create',
                'team-delete',
                'team-edit',
                'team-list',
                'team-menu',
                'team-view',
            ],
            'security' => [
                'account-lock',
                'audit-log.view',
                'cti-brand-scan',
                'cti-breach-check',
                'cti-menu',
                'cti-urlscan',
                'cti.brand-protection.view',
                'cti.domain.manage',
                'cti.email-breach.check-any',
                'dashboard-menu',
                'dashboard-view',
                'leave-request-create',
                'leave-request-menu',
                'leave-request-my-requests',
                'notification-list',
                'notification-read',
                'profile-menu',
                'profile-view',
                'quick-action.security.audit-user',
                'quick-action.security.brand-scan',
                'quick-action.security.breach-check-all',
                'quick-action.security.failed-logins',
                'quick-action.security.ssl-monitor',
                'quick-action.security.suspicious-domain',
                'setting-menu',
                'setting-view',
                'team-view',
            ],
            'manager' => [
                'attendance-check-in',
                'attendance-check-out',
                'attendance-last-attendance',
                'attendance-list',
                'attendance-menu',
                'attendance-my-attendances',
                'attendance-my-statistics',
                'cti-menu',
                'cti.email-breach.check-own',
                'dashboard-menu',
                'dashboard-view',
                'employee-list',
                'employee-menu',
                'leave-request-approve',
                'leave-request-create',
                'leave-request-list',
                'leave-request-menu',
                'leave-request-my-requests',
                'notification-list',
                'notification-read',
                'profile-menu',
                'profile-view',
                'project-create',
                'project-delete',
                'project-edit',
                'project-list',
                'project-menu',
                'project-statistic',
                'quick-action.manager.attendance-team',
                'quick-action.manager.leave-approval',
                'quick-action.manager.project-view',
                'quick-action.manager.report-team',
                'quick-action.manager.team-view',
                'quick-action.self.check-own-email',
                'report-export',
                'report-menu',
                'report-view',
                'setting-menu',
                'setting-view',
                'task-create',
                'task-delete',
                'task-edit',
                'task-list',
                'task-menu',
                'team-create',
                'team-delete',
                'team-edit',
                'team-list',
                'team-menu',
                'team-view',
            ],
            'hr' => [
                'attendance-check-in',
                'attendance-check-out',
                'attendance-last-attendance',
                'attendance-list',
                'attendance-menu',
                'attendance-my-attendances',
                'attendance-my-statistics',
                'cti-menu',
                'cti.email-breach.check-own',
                'dashboard-menu',
                'dashboard-view',
                'department-create',
                'department-delete',
                'department-edit',
                'department-list',
                'employee-create',
                'employee-delete',
                'employee-edit',
                'employee-export',
                'employee-list',
                'employee-menu',
                'leave-request-approve',
                'leave-request-create',
                'leave-request-list',
                'leave-request-menu',
                'leave-request-my-requests',
                'notification-list',
                'notification-read',
                'payroll-report-export',
                'payroll-report-view',
                'profile-change-review',
                'profile-menu',
                'profile-view',
                'project-create',
                'project-delete',
                'project-edit',
                'project-list',
                'project-menu',
                'project-statistic',
                'quick-action.hr.attendance-recap',
                'quick-action.hr.employee-create',
                'quick-action.hr.employee-list',
                'quick-action.hr.leave-approval',
                'quick-action.hr.report-view',
                'quick-action.self.check-own-email',
                'report-export',
                'report-menu',
                'report-view',
                'setting-edit',
                'setting-menu',
                'setting-view',
                'store-create',
                'store-delete',
                'store-edit',
                'store-list',
                'store-menu',
                'task-create',
                'task-delete',
                'task-edit',
                'task-list',
                'task-menu',
                'team-create',
                'team-delete',
                'team-edit',
                'team-list',
                'team-menu',
                'team-view',
            ],
            'finance' => [
                'attendance-check-in',
                'attendance-check-out',
                'attendance-last-attendance',
                'attendance-list',
                'attendance-menu',
                'attendance-my-attendances',
                'attendance-my-statistics',
                'cti-menu',
                'cti.email-breach.check-own',
                'dashboard-menu',
                'dashboard-view',
                'employee-list',
                'employee-menu',
                'leave-request-create',
                'leave-request-list',
                'leave-request-menu',
                'leave-request-my-requests',
                'notification-list',
                'notification-read',
                'payroll-create',
                'payroll-delete',
                'payroll-edit',
                'payroll-list',
                'payroll-menu',
                'payroll-process',
                'payroll-report-export',
                'payroll-report-view',
                'payroll-statistics',
                'profile-menu',
                'profile-view',
                'project-list',
                'project-menu',
                'project-statistic',
                'quick-action.finance.payroll-create',
                'quick-action.finance.payroll-export',
                'quick-action.finance.payroll-list',
                'quick-action.finance.payroll-report',
                'quick-action.self.check-own-email',
                'quick-action.self.clock-in-out',
                'report-export',
                'report-menu',
                'report-view',
                'setting-menu',
                'setting-view',
                'task-list',
                'team-view',
            ],
            'employee' => [
                'attendance-check-in',
                'attendance-check-out',
                'attendance-last-attendance',
                'attendance-my-attendances',
                'attendance-my-statistics',
                'cti-menu',
                'cti.email-breach.check-own',
                'dashboard-menu',
                'dashboard-view',
                'leave-request-create',
                'leave-request-menu',
                'leave-request-my-requests',
                'notification-list',
                'notification-read',
                'profile-menu',
                'profile-view',
                'project-list',
                'project-menu',
                'quick-action.self.attendance-history',
                'quick-action.self.check-own-email',
                'quick-action.self.clock-in-out',
                'quick-action.self.leave-create',
                'quick-action.self.payslips',
                'quick-action.self.profile',
                'setting-menu',
                'setting-view',
                'task-create',
                'task-edit',
                'task-list',
                'task-menu',
                'team-view',
            ],
        ];
    }

    public function test_all_roles_match_explicit_allow_list_snapshot(): void
    {
        foreach ($this->expectedRoleSnapshots() as $roleName => $expectedPermissions) {
            $role = Role::findByName($roleName, 'sanctum');
            $actual = $role->permissions->pluck('name')->sort()->values()->all();
            $expected = collect($expectedPermissions)->sort()->values()->all();

            $this->assertSame(
                $expected,
                $actual,
                "Permission snapshot mismatch for role '{$roleName}'."
            );
        }
    }

    public function test_new_future_permission_is_not_automatically_granted_to_non_super_admin_roles(): void
    {
        Permission::firstOrCreate([
            'name' => 'future.ultra-sensitive.action',
            'guard_name' => 'sanctum',
        ]);

        // Re-run seeder after a new permission exists in the database
        $this->seed(RolePermissionSeeder::class);

        foreach (['admin', 'security', 'manager', 'hr', 'finance', 'employee'] as $roleName) {
            $role = Role::findByName($roleName, 'sanctum');
            $this->assertFalse(
                $role->hasPermissionTo('future.ultra-sensitive.action'),
                "Role '{$roleName}' must NOT automatically receive newly added permissions."
            );
        }
    }

    public function test_hidden_roles_are_excluded_from_roles_repository_listing(): void
    {
        $roles = app(\App\Interfaces\RoleRepositoryInterface::class)->getAll(null, null, true);
        $names = $roles->pluck('name')->all();

        $this->assertNotContains('super-admin', $names);
        $this->assertNotContains('security', $names);
        $this->assertContains('admin', $names);
        $this->assertContains('hr', $names);
        $this->assertContains('finance', $names);
        $this->assertContains('manager', $names);
        $this->assertContains('employee', $names);
    }
}
