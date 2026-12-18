<?php

namespace App\Helpers;

class AuditCategoryHelper
{
    public const AUTH = 'auth';

    public const CREATE = 'create';

    public const UPDATE = 'update';

    public const DELETE = 'delete';

    public const EXPORT = 'export';

    /**
     * Resolve simplified audit category (auth, export, delete, update, create)
     * from event name, HTTP method, and request URI.
     */
    public static function resolve(?string $event, ?string $method = null, ?string $uri = null): string
    {
        $ev = strtolower(trim((string) $event));
        $m = strtoupper(trim((string) $method));
        $u = strtolower(trim((string) $uri));

        if ($ev !== '') {
            if (
                in_array($ev, [
                    'login',
                    'logout',
                    'failed_login',
                    'access_denied',
                    'account_temporarily_locked',
                    'login_blocked_locked_account',
                    'password_changed',
                    'password_reset_by_admin',
                    'account_locked',
                    'account_unlocked',
                    'account_deactivated',
                    'account_reactivated',
                    'recovery_codes_regenerated',
                ], true)
                || str_starts_with($ev, 'mfa_')
                || str_starts_with($ev, 'role_migrated')
            ) {
                return self::AUTH;
            }

            if (
                $ev === 'sensitive_data_viewed'
                || str_ends_with($ev, '_exported')
                || in_array($ev, ['employment_letter_generated', 'employment_letter_reused', 'employment_letter_downloaded'], true)
            ) {
                return self::EXPORT;
            }

            if (
                str_ends_with($ev, '_deleted')
                || str_ends_with($ev, '_removed')
                || str_ends_with($ev, '_cancelled')
            ) {
                return self::DELETE;
            }

            if (
                str_ends_with($ev, '_updated')
                || str_ends_with($ev, '_approved')
                || str_ends_with($ev, '_rejected')
                || str_ends_with($ev, '_activated')
                || str_ends_with($ev, '_deactivated')
                || str_ends_with($ev, '_finished')
                || str_ends_with($ev, '_restored')
                || str_ends_with($ev, '_unassigned')
                || str_ends_with($ev, '_marked_paid')
            ) {
                return self::UPDATE;
            }

            if (
                str_ends_with($ev, '_created')
                || str_ends_with($ev, '_requested')
                || str_ends_with($ev, '_started')
                || str_ends_with($ev, '_completed')
                || str_ends_with($ev, '_generated')
                || str_ends_with($ev, '_imported')
                || str_ends_with($ev, '_checked')
                || $ev === 'breach_check_all'
            ) {
                return self::CREATE;
            }
        }

        if (
            str_contains($u, '/login')
            || str_contains($u, '/logout')
            || str_contains($u, '/mfa')
            || str_contains($u, '/change-password')
            || str_contains($u, '/account-security/')
        ) {
            return self::AUTH;
        }

        if (str_contains($u, '/export') || str_contains($u, '/sensitive-data')) {
            return self::EXPORT;
        }

        if (str_contains($u, '/remove-member')) {
            return self::DELETE;
        }

        if (
            str_contains($u, '/approve')
            || str_contains($u, '/reject')
            || str_contains($u, '/mark-as-paid')
            || str_contains($u, '/assign-permissions')
            || str_contains($u, '/finish')
            || str_contains($u, '/cancel')
            || str_contains($u, '/toggle-active')
            || str_contains($u, '/check-out')
        ) {
            return self::UPDATE;
        }

        return match ($m) {
            'DELETE' => self::DELETE,
            'PUT', 'PATCH' => self::UPDATE,
            default => self::CREATE,
        };
    }
}
