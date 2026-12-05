<?php

namespace App\Http\Controllers;

use App\Helpers\ResponseHelper;
use App\Http\Resources\SettingResource;
use App\Interfaces\SettingRepositoryInterface;
use App\Services\MfaAuditLogger;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;
use Spatie\Permission\Middleware\PermissionMiddleware;

class SettingController extends Controller implements HasMiddleware
{
    public function __construct(
        private SettingRepositoryInterface $settingRepository,
        private MfaAuditLogger $auditLogger
    ) {}

    public static function middleware(): array
    {
        return [
            new Middleware(PermissionMiddleware::using(['setting-view']), only: ['index', 'updateNotifications', 'changePassword']),
            new Middleware(PermissionMiddleware::using(['setting-edit']), only: ['updateCompany']),
        ];
    }

    public function index()
    {
        try {
            $data = $this->settingRepository->getSettings(Auth::user());

            return ResponseHelper::jsonResponse(
                true,
                'Settings Retrieved Successfully',
                new SettingResource($data),
                200
            );
        } catch (\Throwable $e) {
            return ResponseHelper::jsonResponse(false, 'Failed to load system settings.', null, 500);
        }
    }

    public function updateCompany(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email|max:255',
            'phone' => 'nullable|string|max:50',
            'address' => 'nullable|string|max:500',
            'timezone' => 'required|string|in:Asia/Jakarta,Asia/Makassar,Asia/Jayapura',
            'work_days_per_week' => 'required|integer|min:1|max:7',
            'payroll_cutoff_day' => 'nullable|integer|min:1|max:28',
            'payroll_pay_day' => 'nullable|integer|min:1|max:31',
            'work_days_by_location' => 'nullable|array',
            'work_days_by_location.*' => 'array|min:1',
            'work_days_by_location.*.*' => 'integer|min:1|max:7',
        ]);

        try {
            $company = $this->settingRepository->updateCompanySettings($validated);

            return ResponseHelper::jsonResponse(
                true,
                'Company settings saved successfully.',
                new SettingResource($company),
                200
            );
        } catch (\Throwable $e) {
            return ResponseHelper::jsonResponse(false, 'Failed to save company settings.', null, 500);
        }
    }

    public function updateNotifications(Request $request)
    {
        $validated = $request->validate([
            'email_leave_request' => 'nullable|boolean',
            'email_payroll_processed' => 'nullable|boolean',
            'email_attendance_alert' => 'nullable|boolean',
            'push_task_assigned' => 'nullable|boolean',
            'push_task_due_soon' => 'nullable|boolean',
        ]);

        try {
            $notifications = $this->settingRepository->updateNotificationSettings(Auth::user(), $validated);

            return ResponseHelper::jsonResponse(
                true,
                'Notification preferences updated successfully.',
                new SettingResource($notifications),
                200
            );
        } catch (\Throwable $e) {
            return ResponseHelper::jsonResponse(false, 'Failed to update notification preferences.', null, 500);
        }
    }

    public function changePassword(Request $request)
    {
        $validated = $request->validate([
            'current_password' => ['required', 'string'],
            'new_password' => [
                'required',
                'string',
                'confirmed',
                Password::min(8)->mixedCase()->numbers(),
            ],
        ], [
            'current_password.required' => 'Current password is required.',
            'new_password.required' => 'New password is required.',
            'new_password.confirmed' => 'Passwords do not match.',
            'new_password.min' => 'New password must be at least 8 characters.',
        ]);

        try {
            $user = $request->user();

            $this->settingRepository->changePassword(
                $user,
                $validated['current_password'],
                $validated['new_password']
            );

            // Revoke all other Sanctum tokens except the current session token
            $currentToken = $user->currentAccessToken();
            if ($currentToken instanceof PersonalAccessToken) {
                $user->tokens()->where('id', '!=', $currentToken->id)->delete();
            } else {
                $user->tokens()->delete();
            }

            $this->auditLogger->log('password_changed', $user, $request, [
                'revoked_other_sessions' => true,
            ], 200);

            return ResponseHelper::jsonResponse(true, 'Password updated successfully.', null, 200);
        } catch (ValidationException $e) {
            throw $e;
        } catch (\InvalidArgumentException $e) {
            return ResponseHelper::jsonResponse(false, $e->getMessage(), null, 422);
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }
}
