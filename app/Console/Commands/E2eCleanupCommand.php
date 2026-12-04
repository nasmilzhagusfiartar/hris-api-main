<?php

namespace App\Console\Commands;

use App\Models\Attendance;
use App\Models\BankInformation;
use App\Models\BrandScan;
use App\Models\BrandScanResult;
use App\Models\Department;
use App\Models\EmergencyContact;
use App\Models\EmployeeCertification;
use App\Models\EmployeeEducation;
use App\Models\EmployeeFamilyMember;
use App\Models\EmployeeProfile;
use App\Models\EmployeeWorkExperience;
use App\Models\JobInformation;
use App\Models\LeaveRequest;
use App\Models\MonitoredDomain;
use App\Models\PayrollDetail;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\ProjectTask;
use App\Models\Store;
use App\Models\Team;
use App\Models\TeamMember;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

class E2eCleanupCommand extends Command
{
    protected $signature = 'e2e:cleanup';

    protected $description = 'Clean up all E2E test records prefixed with E2E- (including soft-deleted stores & orphan teams) without touching non-E2E data';

    public function handle(): int
    {
        $counts = [
            'stores' => 0,
            'teams' => 0,
            'team_members' => 0,
            'projects' => 0,
            'project_members' => 0,
            'project_tasks' => 0,
            'departments' => 0,
            'monitored_domains' => 0,
            'brand_scans' => 0,
            'leave_requests' => 0,
            'attendances' => 0,
            'payroll_details' => 0,
            'notifications' => 0,
            'employee_profiles' => 0,
            'users' => 0,
            'roles' => 0,
            'permissions' => 0,
            'tokens' => 0,
        ];

        // 1. Projects prefixed with E2E- (including trashed) + members & tasks
        $e2eProjectIds = Project::withTrashed()
            ->where('name', 'like', 'E2E-%')
            ->pluck('id')
            ->all();

        // 2. Stores prefixed with E2E- (including soft-deleted!) + default teams & store projects
        $e2eStores = Store::withTrashed()
            ->where(function ($q) {
                $q->where('name', 'like', 'E2E-%')
                    ->orWhere('code', 'like', 'E2E-%');
            })
            ->get();
        $e2eStoreIds = $e2eStores->pluck('id')->all();

        if (! empty($e2eStoreIds)) {
            $storeProjectIds = Project::withTrashed()
                ->whereIn('store_id', $e2eStoreIds)
                ->pluck('id')
                ->all();
            $e2eProjectIds = array_values(array_unique(array_merge($e2eProjectIds, $storeProjectIds)));
        }

        if (! empty($e2eProjectIds)) {
            $counts['project_tasks'] += ProjectTask::withTrashed()
                ->whereIn('project_id', $e2eProjectIds)
                ->forceDelete();
            $counts['project_members'] += ProjectMember::whereIn('project_id', $e2eProjectIds)->delete();
            $counts['projects'] += Project::withTrashed()
                ->whereIn('id', $e2eProjectIds)
                ->forceDelete();
        }

        // 3. Teams prefixed with E2E- OR belonging to E2E stores (including soft-deleted) + team_members
        $e2eTeamIds = Team::withTrashed()
            ->where(function ($q) use ($e2eStoreIds) {
                $q->where('name', 'like', 'E2E-%');
                if (! empty($e2eStoreIds)) {
                    $q->orWhereIn('store_id', $e2eStoreIds);
                }
            })
            ->pluck('id')
            ->all();

        if (! empty($e2eTeamIds)) {
            $counts['team_members'] += TeamMember::whereIn('team_id', $e2eTeamIds)->delete();
            $counts['teams'] += Team::withTrashed()->whereIn('id', $e2eTeamIds)->forceDelete();
        }

        if (! empty($e2eStoreIds)) {
            $counts['stores'] = Store::withTrashed()->whereIn('id', $e2eStoreIds)->forceDelete();
        }

        // 4. Departments prefixed with E2E- / E2E_
        $counts['departments'] = Department::where('name', 'like', 'E2E-%')
            ->orWhere('code', 'like', 'E2E_%')
            ->delete();

        // 5. Monitored Domains & Brand Scans prefixed with e2e- / E2E-
        $e2eScanIds = BrandScan::where('domain', 'like', 'e2e-%')->pluck('id')->all();
        if (! empty($e2eScanIds)) {
            BrandScanResult::whereIn('brand_scan_id', $e2eScanIds)->delete();
            $counts['brand_scans'] = BrandScan::whereIn('id', $e2eScanIds)->delete();
        }
        $counts['monitored_domains'] = MonitoredDomain::where('domain', 'like', 'e2e-%')
            ->orWhere('label', 'like', 'E2E-%')
            ->delete();

        // 6. Leave requests prefixed with E2E- (including trashed)
        $counts['leave_requests'] += LeaveRequest::withTrashed()
            ->where('reason', 'like', 'E2E-%')
            ->forceDelete();

        // 7. E2E Users (including trashed) + EmployeeProfile + all child tables + tokens + notifications
        $e2eUsers = User::withTrashed()
            ->where(function ($q) {
                $q->where('name', 'like', 'E2E-%')
                    ->orWhere('email', 'like', 'e2e.%@example.com');
            })
            ->get();

        foreach ($e2eUsers as $user) {
            $counts['tokens'] += $user->tokens()->delete();
            $counts['notifications'] += DB::table('notifications')
                ->where('notifiable_id', $user->id)
                ->delete();

            $profileIds = EmployeeProfile::withTrashed()
                ->where('user_id', $user->id)
                ->pluck('id')
                ->all();

            if (! empty($profileIds)) {
                EmployeeEducation::whereIn('employee_id', $profileIds)->delete();
                EmployeeWorkExperience::whereIn('employee_id', $profileIds)->delete();
                EmployeeFamilyMember::whereIn('employee_id', $profileIds)->delete();
                EmployeeCertification::whereIn('employee_id', $profileIds)->delete();
                BankInformation::whereIn('employee_id', $profileIds)->delete();
                EmergencyContact::whereIn('employee_id', $profileIds)->delete();
                JobInformation::whereIn('employee_id', $profileIds)->delete();
                $counts['team_members'] += TeamMember::whereIn('employee_id', $profileIds)->delete();
                $counts['project_members'] += ProjectMember::whereIn('employee_id', $profileIds)->delete();
                $counts['attendances'] += Attendance::whereIn('employee_id', $profileIds)->delete();
                $counts['leave_requests'] += LeaveRequest::withTrashed()
                    ->whereIn('employee_id', $profileIds)
                    ->forceDelete();
                $counts['payroll_details'] += PayrollDetail::whereIn('employee_id', $profileIds)->delete();
                $counts['employee_profiles'] += EmployeeProfile::withTrashed()
                    ->whereIn('id', $profileIds)
                    ->forceDelete();
            }

            $user->forceDelete();
            $counts['users']++;
        }

        // 8. E2E Roles & Permissions
        $counts['roles'] = Role::where('name', 'like', 'e2e-%')
            ->orWhere('name', 'like', 'E2E-%')
            ->delete();
        $counts['permissions'] = Permission::where('name', 'like', 'e2e-%')
            ->orWhere('name', 'like', 'E2E-%')
            ->delete();

        // 9. Temporary e2e-runner tokens
        $counts['tokens'] += PersonalAccessToken::where('name', 'e2e-runner')->delete();

        $this->info('E2E cleanup complete: '.json_encode($counts));

        return self::SUCCESS;
    }
}
