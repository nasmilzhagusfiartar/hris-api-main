<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class RoleMigrationService
{
    public function __construct(
        private MfaAuditLogger $auditLogger
    ) {}

    /**
     * Migrate all users currently holding the legacy 'admin' role to 'super-admin',
     * revoke their active Sanctum tokens, record an audit log entry for each user,
     * and reset the Spatie permission cache.
     *
     * @return array<int, array{id: int, name: string, email: string}>
     */
    public function migrateAdminToSuperAdmin(?User $actor = null, ?Request $request = null): array
    {
        Role::firstOrCreate(['name' => 'super-admin', 'guard_name' => 'sanctum']);

        $adminUsers = User::query()
            ->whereHas('roles', fn ($q) => $q->where('name', 'admin'))
            ->orderBy('id')
            ->get();

        $migrated = [];

        foreach ($adminUsers as $user) {
            DB::transaction(function () use ($user, $actor, $request, &$migrated): void {
                if (! $user->hasRole('super-admin')) {
                    $user->assignRole('super-admin');
                }

                $user->removeRole('admin');
                $user->tokens()->delete();

                $this->auditLogger->log('role_migrated_admin_to_super_admin', $actor ?? $user, $request, [
                    'target_user_id' => $user->id,
                    'target_name' => $user->name,
                    'target_email' => $user->email,
                    'from_role' => 'admin',
                    'to_role' => 'super-admin',
                    'tokens_revoked' => true,
                ], 200);

                $migrated[] = [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                ];
            });
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $migrated;
    }
}
