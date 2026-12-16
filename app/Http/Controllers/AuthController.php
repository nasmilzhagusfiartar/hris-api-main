<?php

namespace App\Http\Controllers;

use App\Exceptions\MfaVerificationException;
use App\Helpers\ResponseHelper;
use App\Helpers\SafeUploadHelper;
use App\Helpers\StorageUrlHelper;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Requests\LoginStoreRequest;
use App\Http\Resources\UserResource;
use App\Interfaces\AuthRepositoryInterface;
use App\Models\User;
use App\Rules\SafeImageFile;
use App\Services\MfaAuditLogger;
use App\Services\MfaService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;

class AuthController extends Controller
{
    private AuthRepositoryInterface $authRepository;

    private MfaService $mfaService;

    private MfaAuditLogger $auditLogger;

    public function __construct(
        AuthRepositoryInterface $authRepository,
        MfaService $mfaService,
        MfaAuditLogger $auditLogger
    ) {
        $this->authRepository = $authRepository;
        $this->mfaService = $mfaService;
        $this->auditLogger = $auditLogger;
    }

    public function login(LoginStoreRequest $request)
    {
        $credentials = $request->validated();

        try {
            $normalizedEmail = strtolower(trim((string) $credentials['email']));
            $emailHash = sha1($normalizedEmail);
            $lockedKey = "login_lockout:locked:{$emailHash}";
            $attemptsKey = "login_lockout:attempts:{$emailHash}";
            $maxAttempts = max(1, (int) config('auth.login_lockout.max_attempts', 5));
            $decayMinutes = max(1, (int) config('auth.login_lockout.decay_minutes', 15));
            $lockoutMinutes = max(1, (int) config('auth.login_lockout.lockout_minutes', 15));

            $lockedUntil = Cache::get($lockedKey);
            if (is_numeric($lockedUntil) && (int) $lockedUntil > now()->timestamp) {
                $retryAfter = max(1, (int) $lockedUntil - now()->timestamp);
                $remainingMinutes = max(1, (int) ceil($retryAfter / 60));

                return ResponseHelper::jsonResponse(
                    false,
                    "Too many failed login attempts. Please try again in {$remainingMinutes} minutes.",
                    [
                        'locked' => true,
                        'lockout_minutes' => $remainingMinutes,
                        'retry_after' => $retryAfter,
                    ],
                    429
                )->header('Retry-After', (string) $retryAfter);
            }

            $user = User::with(['roles', 'permissions'])
                ->where('email', $credentials['email'])
                ->first();

            if (! $user || ! Hash::check($credentials['password'], $user->password)) {
                $cutoff = now()->subMinutes($decayMinutes)->timestamp;
                $timestamps = array_values(array_filter(
                    (array) Cache::get($attemptsKey, []),
                    static fn ($ts): bool => is_numeric($ts) && (int) $ts >= $cutoff
                ));
                $timestamps[] = now()->timestamp;

                if (count($timestamps) >= $maxAttempts) {
                    $lockExpiresAt = now()->addMinutes($lockoutMinutes);
                    $retryAfter = max(1, $lockExpiresAt->timestamp - now()->timestamp);
                    Cache::put($lockedKey, $lockExpiresAt->timestamp, $lockExpiresAt);
                    Cache::forget($attemptsKey);

                    $this->auditLogger->log('account_temporarily_locked', $user, $request, [
                        'email' => $normalizedEmail,
                        'attempts' => count($timestamps),
                        'lockout_minutes' => $lockoutMinutes,
                    ], 429);

                    return ResponseHelper::jsonResponse(
                        false,
                        "Too many failed login attempts. Please try again in {$lockoutMinutes} minutes.",
                        [
                            'locked' => true,
                            'lockout_minutes' => $lockoutMinutes,
                            'retry_after' => $retryAfter,
                        ],
                        429
                    )->header('Retry-After', (string) $retryAfter);
                }

                Cache::put($attemptsKey, $timestamps, now()->addMinutes($decayMinutes));

                return ResponseHelper::jsonResponse(false, 'Unauthorized', null, 401);
            }

            // Successful credential check: reset failed attempt counters
            Cache::forget($attemptsKey);
            Cache::forget($lockedKey);

            if ($user->is_active === false) {
                return ResponseHelper::jsonResponse(false, EnsureUserIsActive::DEACTIVATED_MESSAGE, null, 403);
            }

            if ($user->isLocked()) {
                $this->auditLogger->log('login_blocked_locked_account', $user, $request, [
                    'target_user_id' => $user->id,
                    'target_email' => $user->email,
                    'reason' => $user->lock_reason,
                ], 403);

                return ResponseHelper::jsonResponse(false, EnsureUserIsActive::LOCKED_MESSAGE, null, 403);
            }

            // If MFA is globally enabled, enforce lockout and TOTP challenge
            if ($this->mfaService->isGloballyEnabled()) {
                $lockoutRemaining = $this->mfaService->getLockoutRemainingMinutes($user->id);
                if ($lockoutRemaining > 0) {
                    return ResponseHelper::jsonResponse(
                        false,
                        "Account is temporarily locked due to too many failed MFA attempts. Try again in {$lockoutRemaining} minute(s).",
                        [
                            'locked' => true,
                            'lockout_minutes' => $lockoutRemaining,
                        ],
                        423
                    );
                }

                if ($user->hasMfaEnabled()) {
                    $mfaToken = $this->mfaService->createLoginChallenge($user);

                    return ResponseHelper::jsonResponse(
                        true,
                        'MFA verification required',
                        [
                            'mfa_required' => true,
                            'mfa_token' => $mfaToken,
                        ],
                        200
                    );
                }
            }

            $user->forceFill([
                'last_login_at' => now(),
                'last_login_ip' => $request->ip(),
            ])->save();

            $user->load(['roles', 'permissions', 'employeeProfile.jobInformation.store']);
            $user->token = $user->createToken('auth_token')->plainTextToken;

            return ResponseHelper::jsonResponse(true, 'Login Successful', new UserResource($user), 200);
        } catch (\Illuminate\Database\QueryException|\PDOException $e) {
            return ResponseHelper::serverError($e);
        } catch (\Exception $e) {
            $code = (int) $e->getCode();
            if ($code >= 400 && $code < 500) {
                return ResponseHelper::jsonResponse(false, $e->getMessage(), null, $code);
            }

            return ResponseHelper::serverError($e);
        }
    }

    /**
     * POST /api/v1/login/mfa-verify
     */
    public function mfaVerify(Request $request)
    {
        $validated = $request->validate([
            'mfa_token' => ['required', 'string'],
            'code' => ['nullable', 'string', 'required_without:recovery_code'],
            'recovery_code' => ['nullable', 'string', 'required_without:code'],
        ]);

        try {
            $result = $this->mfaService->verifyLoginChallenge(
                $validated['mfa_token'],
                $validated['code'] ?? null,
                $validated['recovery_code'] ?? null,
                $request
            );

            $user = $result['user'];
            if (! $user->is_active || $user->trashed()) {
                $user->tokens()->delete();

                return ResponseHelper::jsonResponse(false, EnsureUserIsActive::DEACTIVATED_MESSAGE, null, 403);
            }

            if ($user->isLocked()) {
                $user->tokens()->delete();
                $this->auditLogger->log('login_blocked_locked_account', $user, $request, [
                    'target_user_id' => $user->id,
                    'target_email' => $user->email,
                    'reason' => $user->lock_reason,
                ], 403);

                return ResponseHelper::jsonResponse(false, EnsureUserIsActive::LOCKED_MESSAGE, null, 403);
            }
            $user->forceFill([
                'last_login_at' => now(),
                'last_login_ip' => $request->ip(),
            ])->save();

            $user->load(['roles', 'permissions', 'employeeProfile.jobInformation.store']);
            $user->token = $user->createToken('auth_token')->plainTextToken;

            return ResponseHelper::jsonResponse(true, 'Login Successful', new UserResource($user), 200);
        } catch (MfaVerificationException $e) {
            return ResponseHelper::jsonResponse(false, $e->getMessage(), $e->mfaData ?: null, $e->getCode() ?: 422);
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    public function me()
    {
        try {
            $user = $this->authRepository->me();

            return ResponseHelper::jsonResponse(true, 'Profile Retrieved Successfully', new UserResource($user), 200);
        } catch (\Exception $e) {
            return ResponseHelper::serverError($e);
        }
    }

    public function logout()
    {
        try {
            $user = $this->authRepository->logout();

            return ResponseHelper::jsonResponse(true, 'Logout Successful', new UserResource($user), 200);
        } catch (\Exception $e) {
            return ResponseHelper::serverError($e);
        }
    }

    public function updateProfile(Request $request)
    {
        $request->validate([
            'name' => 'required|string|max:255',
            'password' => 'nullable|string|min:8|confirmed',
            'profile_photo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048', new \App\Rules\SafeImageFile],
        ]);

        try {
            $user = $this->authRepository->updateProfile([
                'name' => $request->input('name'),
                'password' => $request->input('password'),
                'profile_photo' => $request->file('profile_photo'),
            ]);

            return ResponseHelper::jsonResponse(true, 'Profile Updated Successfully', new UserResource($user), 200);
        } catch (\Illuminate\Database\QueryException|\PDOException $e) {
            return ResponseHelper::serverError($e);
        } catch (\Exception $e) {
            $code = (int) $e->getCode();
            if ($code >= 400 && $code < 500) {
                return ResponseHelper::jsonResponse(false, $e->getMessage(), null, $code);
            }

            return ResponseHelper::serverError($e);
        }
    }

    /**
     * POST /api/v1/my-profile/photo
     * Self-service profile photo upload for the currently authenticated user only.
     */
    public function uploadProfilePhoto(Request $request)
    {
        $request->validate([
            'photo' => ['required', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048', new SafeImageFile],
        ], [
            'photo.required' => 'Please select an image file to upload.',
            'photo.image' => 'The uploaded file must be a valid image.',
            'photo.mimes' => 'Profile photo must be a JPG, JPEG, PNG, or WebP image.',
            'photo.max' => 'Profile photo must not exceed 2 MB.',
        ]);

        try {
            $user = $request->user();
            $oldPath = $user->profile_photo;

            $newPath = SafeUploadHelper::storeImage($request->file('photo'), 'users', 'public');

            $user->forceFill(['profile_photo' => $newPath])->save();

            if ($oldPath && ! str_starts_with($oldPath, 'profile-pictures/') && Storage::disk('public')->exists($oldPath)) {
                Storage::disk('public')->delete($oldPath);
            }

            $this->auditLogger->log('profile_photo_updated', $user, $request, [
                'user_id' => $user->id,
                'email' => $user->email,
            ], 200);

            return ResponseHelper::jsonResponse(true, 'Profile photo updated successfully.', [
                'profile_photo' => StorageUrlHelper::imageUrl($user->profile_photo),
            ], 200);
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    /**
     * DELETE /api/v1/my-profile/photo
     * Self-service profile photo removal for the currently authenticated user only.
     */
    public function deleteProfilePhoto(Request $request)
    {
        try {
            $user = $request->user();
            $oldPath = $user->profile_photo;

            if ($oldPath && ! str_starts_with($oldPath, 'profile-pictures/') && Storage::disk('public')->exists($oldPath)) {
                Storage::disk('public')->delete($oldPath);
            }

            $user->forceFill(['profile_photo' => null])->save();

            $this->auditLogger->log('profile_photo_removed', $user, $request, [
                'user_id' => $user->id,
                'email' => $user->email,
            ], 200);

            return ResponseHelper::jsonResponse(true, 'Profile photo removed successfully.', [
                'profile_photo' => null,
            ], 200);
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }
}
