<?php

namespace App\Http\Controllers;

use App\Helpers\ResponseHelper;
use App\Helpers\StorageUrlHelper;
use App\Models\User;
use App\Notifications\AccountUnlockedNotification;
use App\Services\MfaAuditLogger;
use App\Services\MfaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Middleware\PermissionMiddleware;

class AccountSecurityController extends Controller implements HasMiddleware
{
    public function __construct(
        private MfaAuditLogger $auditLogger,
        private MfaService $mfaService
    ) {}

    public static function middleware(): array
    {
        return [
            new Middleware(PermissionMiddleware::using(['account-lock'])),
        ];
    }

    /**
     * GET /api/v1/account-security/users
     * List all users with security-only metadata (NO sensitive HR/payroll/identity fields).
     */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:150'],
            'status' => ['nullable', 'string', 'in:active,locked,inactive'],
            'role' => ['nullable', 'string', 'max:50', 'not_in:super-admin,Super-Admin,security,Security'],
            'row_per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $actor = $request->user();
        $perPage = (int) ($validated['row_per_page'] ?? 15);
        $search = isset($validated['search']) ? trim((string) $validated['search']) : '';
        $status = $validated['status'] ?? null;
        $role = $validated['role'] ?? null;

        $query = User::query()
            ->whereDoesntHave('employeeProfile', fn ($q) => $q->onlyTrashed())
            ->whereDoesntHave('roles', fn ($rq) => $rq->whereIn('name', ['super-admin', 'security']))
            ->with([
                'roles:id,name',
                'lockedBy:id,name',
                'employeeProfile:id,user_id',
                'employeeProfile.jobInformation:id,employee_id,store_id',
                'employeeProfile.jobInformation.store:id,name,type',
                'headedStores:id,head_user_id,name,type',
            ])
            ->orderByDesc('locked_at')
            ->orderBy('name');

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%");
            });
        }

        if ($status === 'inactive') {
            $query->where('is_active', false);
        } elseif ($status === 'locked') {
            $query->where('is_active', true)->whereNotNull('locked_at');
        } elseif ($status === 'active') {
            $query->where('is_active', true)->whereNull('locked_at');
        } else {
            // Default: hide inactive accounts unless explicitly filtered
            $query->where('is_active', true);
        }

        if ($role) {
            $query->whereHas('roles', fn ($rq) => $rq->where('name', $role));
        }

        $paginated = $query->paginate($perPage);

        $items = collect($paginated->items())->map(function (User $u) use ($actor) {
            $roles = $u->roles->pluck('name')->values()->all();
            $locationName = $u->employeeProfile?->jobInformation?->store?->name
                ?? $u->headedStores->first()?->name
                ?? 'Head Office';

            $canManage = $this->canManageTarget($actor, $u);
            $isHiddenRole = $u->hasAnyRole(['super-admin', 'security']);

            return [
                'id' => $u->id,
                'name' => $u->name,
                'email' => $u->email,
                'profile_photo' => StorageUrlHelper::imageUrl($u->profile_photo),
                'roles' => $roles,
                'location' => $locationName,
                'is_active' => (bool) $u->is_active,
                'is_locked' => $u->isLocked(),
                'locked_at' => $u->locked_at?->toIso8601String(),
                'locked_by_name' => $u->lockedBy?->name,
                'lock_reason' => $u->lock_reason,
                'must_change_password' => (bool) $u->must_change_password,
                'mfa_enabled' => $u->hasMfaEnabled(),
                'mfa_required_by_role' => $u->requiresMfa(),
                'last_login_at' => $u->last_login_at?->toIso8601String(),
                'last_login_ip' => $u->last_login_ip,
                'can_lock' => $actor->id !== $u->id && $canManage && ! $u->isLocked(),
                'can_unlock' => $actor->id !== $u->id && $canManage && $u->isLocked(),
                'can_reset_mfa' => $actor->id !== $u->id && $canManage,
                'can_reset_password' => $actor->id !== $u->id && $canManage && ! $isHiddenRole,
            ];
        })->values();

        return ResponseHelper::jsonResponse(true, 'Account security users retrieved successfully.', [
            'data' => $items,
            'meta' => [
                'current_page' => $paginated->currentPage(),
                'last_page' => $paginated->lastPage(),
                'per_page' => $paginated->perPage(),
                'total' => $paginated->total(),
            ],
        ], 200);
    }

    /**
     * POST /api/v1/account-security/users/{user}/lock
     */
    public function lock(Request $request, User $user): JsonResponse
    {
        $actor = $request->user();

        if ($actor->id === $user->id) {
            return ResponseHelper::jsonResponse(false, 'You cannot lock your own account.', null, 422);
        }

        if (! $this->canManageTarget($actor, $user)) {
            return ResponseHelper::jsonResponse(
                false,
                'Only Super Admin can lock Super Admin accounts.',
                null,
                403
            );
        }

        if ($user->isLocked()) {
            return ResponseHelper::jsonResponse(false, 'This account is already locked.', null, 422);
        }

        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
        ], [
            'reason.required' => 'Lock reason is required.',
            'reason.min' => 'Lock reason must be at least 10 characters.',
        ]);

        $reason = trim((string) $validated['reason']);

        DB::transaction(function () use ($user, $actor, $reason): void {
            $user->forceFill([
                'locked_at' => now(),
                'locked_by' => $actor->id,
                'lock_reason' => $reason,
            ])->save();

            // Revoke ALL active tokens/sessions immediately
            $user->tokens()->delete();
        });

        $this->auditLogger->log('account_locked', $actor, $request, [
            'target_user_id' => $user->id,
            'target_email' => $user->email,
            'target_roles' => $user->getRoleNames()->values()->all(),
            'reason' => $reason,
        ], 200);

        return ResponseHelper::jsonResponse(true, 'Account has been locked and all active sessions were revoked.', [
            'id' => $user->id,
            'is_locked' => true,
            'locked_at' => $user->locked_at?->toIso8601String(),
            'lock_reason' => $user->lock_reason,
        ], 200);
    }

    /**
     * POST /api/v1/account-security/users/{user}/unlock
     */
    public function unlock(Request $request, User $user): JsonResponse
    {
        $actor = $request->user();

        if (! $this->canManageTarget($actor, $user)) {
            return ResponseHelper::jsonResponse(
                false,
                'Only Super Admin can unlock Super Admin accounts.',
                null,
                403
            );
        }

        if (! $user->isLocked()) {
            return ResponseHelper::jsonResponse(false, 'This account is not locked.', null, 422);
        }

        $validated = $request->validate([
            'require_password_change' => ['nullable', 'boolean'],
            'reset_mfa' => ['nullable', 'boolean'],
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        $requirePasswordChange = (bool) ($validated['require_password_change'] ?? false);
        $resetMfa = (bool) ($validated['reset_mfa'] ?? false);
        $reason = isset($validated['reason']) && trim((string) $validated['reason']) !== ''
            ? trim((string) $validated['reason'])
            : null;

        DB::transaction(function () use ($user, $requirePasswordChange, $resetMfa): void {
            $updates = [
                'locked_at' => null,
                'locked_by' => null,
                'lock_reason' => null,
                'must_change_password' => $requirePasswordChange,
            ];

            if ($resetMfa) {
                $updates['mfa_secret'] = null;
                $updates['mfa_enabled_at'] = null;
                $updates['mfa_recovery_codes'] = null;
            }

            $user->forceFill($updates)->save();
        });

        if ($resetMfa) {
            $this->mfaService->resetForUser($user, $actor, $request, 'account_security_unlock');
            $this->auditLogger->log('mfa_reset_by_admin', $actor, $request, [
                'target_user_id' => $user->id,
                'target_email' => $user->email,
                'target_roles' => $user->getRoleNames()->values()->all(),
                'reason' => $reason ?? 'MFA reset during account unlock',
            ], 200);
        }

        $this->auditLogger->log('account_unlocked', $actor, $request, [
            'target_user_id' => $user->id,
            'target_email' => $user->email,
            'target_roles' => $user->getRoleNames()->values()->all(),
            'require_password_change' => $requirePasswordChange,
            'reset_mfa' => $resetMfa,
            'reason' => $reason,
        ], 200);

        if ($requirePasswordChange) {
            try {
                $user->notify(new AccountUnlockedNotification(true));
            } catch (\Throwable) {
                // Non-blocking notification failure
            }
        }

        return ResponseHelper::jsonResponse(true, 'Account unlocked successfully.', [
            'id' => $user->id,
            'is_locked' => false,
            'must_change_password' => $requirePasswordChange,
            'mfa_enabled' => $user->fresh()->hasMfaEnabled(),
        ], 200);
    }

    /**
     * POST /api/v1/account-security/users/{user}/reset-mfa
     */
    public function resetMfa(Request $request, User $user): JsonResponse
    {
        $actor = $request->user();

        if ($actor->id === $user->id) {
            return ResponseHelper::jsonResponse(false, 'You cannot reset MFA for your own account here.', null, 422);
        }

        if (! $this->canManageTarget($actor, $user)) {
            return ResponseHelper::jsonResponse(
                false,
                'Only Super Admin can reset MFA for Super Admin accounts.',
                null,
                403
            );
        }

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        $reason = isset($validated['reason']) && trim((string) $validated['reason']) !== ''
            ? trim((string) $validated['reason'])
            : 'MFA reset by security/admin';

        $this->mfaService->resetForUser($user, $actor, $request, 'account_security_api');

        $this->auditLogger->log('mfa_reset_by_admin', $actor, $request, [
            'target_user_id' => $user->id,
            'target_email' => $user->email,
            'target_roles' => $user->getRoleNames()->values()->all(),
            'reason' => $reason,
        ], 200);

        return ResponseHelper::jsonResponse(true, "MFA has been reset for {$user->name}.", [
            'id' => $user->id,
            'mfa_enabled' => false,
        ], 200);
    }

    /**
     * POST /api/v1/account-security/users/{user}/reset-password
     * Generate a one-time strong temporary password for a user, force password change, and revoke tokens.
     */
    public function resetPassword(Request $request, User $user): JsonResponse
    {
        $actor = $request->user();

        if ($actor->id === $user->id) {
            return ResponseHelper::jsonResponse(false, 'You cannot reset your own password here. Please use Settings.', null, 422);
        }

        if ($user->hasAnyRole(['super-admin', 'security']) || ! $this->canManageTarget($actor, $user)) {
            return ResponseHelper::jsonResponse(
                false,
                'You do not have permission to reset the password for this account.',
                null,
                403
            );
        }

        $tempPassword = self::generateStrongTemporaryPassword();

        DB::transaction(function () use ($user, $tempPassword): void {
            $user->forceFill([
                'password' => Hash::make($tempPassword),
                'must_change_password' => true,
            ])->save();

            // Revoke all active tokens immediately
            $user->tokens()->delete();
        });

        // Audit log WITHOUT storing the password
        $this->auditLogger->log('password_reset_by_admin', $actor, $request, [
            'target_user_id' => $user->id,
            'target_email' => $user->email,
            'target_roles' => $user->getRoleNames()->values()->all(),
        ], 200);

        return ResponseHelper::jsonResponse(true, "Temporary password generated for {$user->name}.", [
            'id' => $user->id,
            'temporary_password' => $tempPassword,
            'must_change_password' => true,
        ], 200);
    }

    private static function generateStrongTemporaryPassword(int $length = 12): string
    {
        $upper = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
        $lower = 'abcdefghijkmnopqrstuvwxyz';
        $digits = '23456789';
        $symbols = '!@#$%&*';
        $all = $upper.$lower.$digits.$symbols;

        $chars = [
            $upper[random_int(0, strlen($upper) - 1)],
            $lower[random_int(0, strlen($lower) - 1)],
            $digits[random_int(0, strlen($digits) - 1)],
            $symbols[random_int(0, strlen($symbols) - 1)],
        ];

        for ($i = count($chars); $i < $length; $i++) {
            $chars[] = $all[random_int(0, strlen($all) - 1)];
        }

        // Fisher-Yates shuffle with CSPRNG
        for ($i = count($chars) - 1; $i > 0; $i--) {
            $j = random_int(0, $i);
            [$chars[$i], $chars[$j]] = [$chars[$j], $chars[$i]];
        }

        return implode('', $chars);
    }

    private function canManageTarget(User $actor, User $target): bool
    {
        if ($target->hasRole('super-admin')) {
            return $actor->hasRole('super-admin');
        }

        return true;
    }
}
