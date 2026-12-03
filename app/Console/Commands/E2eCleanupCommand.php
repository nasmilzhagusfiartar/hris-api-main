<?php

namespace App\Console\Commands;

use App\Models\Department;
use App\Models\EmployeeProfile;
use App\Models\LeaveRequest;
use App\Models\MonitoredDomain;
use App\Models\Project;
use App\Models\Store;
use App\Models\Team;
use App\Models\User;
use Illuminate\Console\Command;
use Spatie\Permission\Models\Role;

class E2eCleanupCommand extends Command
{
    protected $signature = 'e2e:cleanup';

    protected $description = 'Clean up E2E test records prefixed with E2E- without touching other development data';

    public function handle(): int
    {
        $counts = [];

        $counts['projects'] = Project::where('name', 'like', 'E2E-%')->forceDelete();
        $counts['teams'] = Team::where('name', 'like', 'E2E-%')->forceDelete();

        $e2eStores = Store::where('name', 'like', 'E2E-%')->orWhere('code', 'like', 'E2E-%')->get();
        foreach ($e2eStores as $store) {
            Team::where('store_id', $store->id)->forceDelete();
            $store->forceDelete();
        }
        $counts['stores'] = $e2eStores->count();

        $counts['departments'] = Department::where('name', 'like', 'E2E-%')->orWhere('code', 'like', 'E2E_%')->delete();
        $counts['monitored_domains'] = MonitoredDomain::where('domain', 'like', 'e2e-%')->orWhere('label', 'like', 'E2E-%')->delete();
        $counts['leave_requests'] = LeaveRequest::where('reason', 'like', 'E2E-%')->forceDelete();

        $e2eUsers = User::where('name', 'like', 'E2E-%')->orWhere('email', 'like', 'e2e.%@example.com')->get();
        foreach ($e2eUsers as $user) {
            $user->tokens()->delete();
            EmployeeProfile::withTrashed()->where('user_id', $user->id)->forceDelete();
            $user->forceDelete();
        }
        $counts['users'] = $e2eUsers->count();

        $counts['roles'] = Role::where('name', 'like', 'e2e-%')->delete();

        $this->info('E2E cleanup complete: '.json_encode($counts));

        return self::SUCCESS;
    }
}
