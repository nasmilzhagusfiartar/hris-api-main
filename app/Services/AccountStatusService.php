<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;

class AccountStatusService
{
    public function __construct(
        private MfaAuditLogger $auditLogger
    ) {}

    /**
     * Deactivate user accounts by email (is_active = false), revoke all active tokens,
     * and record account_deactivated in audit_logs without deleting user records.
     *
     * @param  array<int, string>  $emails
     * @return array<int, array{id: int, name: string, email: string}>
     */
    public function deactivateByEmails(array $emails, string $reason = 'Redundant admin account deactivated'): array
    {
        $normalized = array_values(array_filter(array_map(
            static fn (string $e): string => strtolower(trim($e)),
            $emails
        )));

        if (empty($normalized)) {
            return [];
        }

        $users = User::query()
            ->whereIn(DB::raw('LOWER(email)'), $normalized)
            ->orderBy('id')
            ->get();

        $affected = [];

        foreach ($users as $user) {
            DB::transaction(function () use ($user, $reason, &$affected): void {
                $user->forceFill(['is_active' => false])->save();
                $user->tokens()->delete();

                $this->auditLogger->log('account_deactivated', $user, null, [
                    'target_user_id' => $user->id,
                    'target_name' => $user->name,
                    'target_email' => $user->email,
                    'reason' => $reason,
                    'tokens_revoked' => true,
                    'via' => 'artisan_cli',
                ], 200);

                $affected[] = [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                ];
            });
        }

        return $affected;
    }

    /**
     * Toggle break-glass super-admin account(s) active status via CLI.
     * Revokes all active tokens when disabling and logs every action to audit_logs.
     *
     * @return array<int, array{id: int, name: string, email: string, is_active: bool}>
     */
    public function setSuperAdminActive(bool $enable): array
    {
        $superAdmins = User::query()
            ->whereHas('roles', fn ($q) => $q->where('name', 'super-admin'))
            ->orderBy('id')
            ->get();

        $affected = [];
        $event = $enable ? 'account_reactivated' : 'account_deactivated';

        foreach ($superAdmins as $user) {
            DB::transaction(function () use ($user, $enable, $event, &$affected): void {
                $user->forceFill(['is_active' => $enable])->save();

                if (! $enable) {
                    $user->tokens()->delete();
                }

                $this->auditLogger->log($event, $user, null, [
                    'target_user_id' => $user->id,
                    'target_name' => $user->name,
                    'target_email' => $user->email,
                    'is_active' => $enable,
                    'tokens_revoked' => ! $enable,
                    'via' => 'break_glass_command',
                ], 200);

                $affected[] = [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'is_active' => $enable,
                ];
            });
        }

        return $affected;
    }
}
