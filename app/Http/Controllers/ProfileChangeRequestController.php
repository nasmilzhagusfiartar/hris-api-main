<?php

namespace App\Http\Controllers;

use App\Helpers\ResponseHelper;
use App\Http\Resources\EmployeeProfileResource;
use App\Http\Resources\PaginateResource;
use App\Http\Resources\ProfileChangeRequestResource;
use App\Models\ProfileChangeRequest;
use App\Models\ProfileChangeRequestAttachment;
use App\Rules\SafeProfileAttachmentFile;
use App\Services\MfaAuditLogger;
use App\Services\ProfileChangeRequestService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Symfony\Component\HttpKernel\Exception\HttpException;

class ProfileChangeRequestController extends Controller implements HasMiddleware
{
    public function __construct(
        private ProfileChangeRequestService $service,
        private MfaAuditLogger $auditLogger
    ) {}

    public static function middleware(): array
    {
        return [
            new Middleware(PermissionMiddleware::using(['profile-change-review']), only: [
                'index',
                'pendingCount',
                'approve',
                'reject',
                'sensitiveData',
            ]),
        ];
    }

    /**
     * PUT /api/v1/my-profile
     * Category A: Direct self-service edit for contact/address/emergency fields only.
     */
    public function updateMyDirectProfile(Request $request): JsonResponse
    {
        try {
            $employee = $this->service->updateDirectFields($request->user(), $request->all(), $request);

            return ResponseHelper::jsonResponse(
                true,
                'Profile updated successfully.',
                new EmployeeProfileResource($employee),
                200
            );
        } catch (ValidationException $e) {
            return ResponseHelper::jsonResponse(false, $e->getMessage(), ['errors' => $e->errors()], 422);
        } catch (HttpException $e) {
            return ResponseHelper::jsonResponse(false, $e->getMessage(), null, $e->getStatusCode());
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    /**
     * GET /api/v1/my-profile/change-requests
     * List authenticated employee's own profile change requests.
     */
    public function myRequests(Request $request): JsonResponse
    {
        $employee = $request->user()?->employeeProfile;
        if (! $employee) {
            return ResponseHelper::jsonResponse(true, 'No profile change requests found.', [], 200);
        }

        $requests = ProfileChangeRequest::with([
            'employeeProfile.user',
            'employeeProfile.jobInformation.store',
            'reviewer',
            'attachments',
        ])
            ->where('employee_profile_id', $employee->id)
            ->orderByDesc('created_at')
            ->get();

        return ResponseHelper::jsonResponse(
            true,
            'My profile change requests retrieved successfully.',
            ProfileChangeRequestResource::collection($requests),
            200
        );
    }

    /**
     * POST /api/v1/my-profile/change-requests
     * Submit a Category B profile change request (multipart/form-data or JSON).
     */
    public function store(Request $request): JsonResponse
    {
        $rawPayload = $request->input('payload');
        if (is_string($rawPayload)) {
            $decoded = json_decode($rawPayload, true);
            $rawPayload = is_array($decoded) ? $decoded : [];
        }
        if (! is_array($rawPayload)) {
            $rawPayload = [];
        }

        $validated = $request->validate([
            'section' => ['required', 'string', 'in:'.implode(',', ProfileChangeRequest::APPROVAL_SECTIONS)],
            'employee_note' => ['nullable', 'string', 'max:1000'],
            'attachments' => ['nullable', 'array', 'max:3'],
            'attachments.*' => ['file', 'max:2048', new SafeProfileAttachmentFile],
        ], [
            'section.in' => 'This section can now be edited directly from My Profile. Approval is only required for Personal Identity, Tax & BPJS, and Bank Information.',
            'attachments.max' => 'You may upload at most 3 supporting documents.',
            'attachments.*.max' => 'Each attachment must not exceed 2MB.',
        ]);

        try {
            $files = $request->file('attachments', []);
            if (! is_array($files)) {
                $files = $files ? [$files] : [];
            }

            $changeRequest = $this->service->createRequest(
                $request->user(),
                $validated['section'],
                $rawPayload,
                $validated['employee_note'] ?? null,
                $files,
                $request
            );

            return ResponseHelper::jsonResponse(
                true,
                'Profile change request submitted successfully.',
                new ProfileChangeRequestResource($changeRequest),
                201
            );
        } catch (ValidationException $e) {
            return ResponseHelper::jsonResponse(false, $e->getMessage(), ['errors' => $e->errors()], 422);
        } catch (HttpException $e) {
            return ResponseHelper::jsonResponse(false, $e->getMessage(), null, $e->getStatusCode());
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    /**
     * POST /api/v1/my-profile/change-requests/{id}/cancel
     * Cancel own pending profile change request.
     */
    public function cancel(Request $request, int $id): JsonResponse
    {
        try {
            $changeRequest = ProfileChangeRequest::findOrFail($id);
            $updated = $this->service->cancelRequest($request->user(), $changeRequest, $request);

            return ResponseHelper::jsonResponse(
                true,
                'Profile change request cancelled.',
                new ProfileChangeRequestResource($updated),
                200
            );
        } catch (ValidationException $e) {
            return ResponseHelper::jsonResponse(false, $e->getMessage(), ['errors' => $e->errors()], 422);
        } catch (HttpException $e) {
            return ResponseHelper::jsonResponse(false, $e->getMessage(), null, $e->getStatusCode());
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    /**
     * GET /api/v1/profile-change-requests
     * HR Head Office / Admin / Super-Admin review queue.
     */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', 'string', 'in:all,'.implode(',', ProfileChangeRequest::STATUSES)],
            'store_id' => ['nullable', 'integer', 'min:1'],
            'section' => ['nullable', 'string', 'in:'.implode(',', ProfileChangeRequest::SECTIONS)],
            'search' => ['nullable', 'string', 'max:120'],
            'row_per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $perPage = (int) ($validated['row_per_page'] ?? 15);
        $statusFilter = $validated['status'] ?? ProfileChangeRequest::STATUS_PENDING;
        $authUser = $request->user();
        $authUserId = $authUser?->id;
        $ownProfileId = $authUser?->employeeProfile?->id;

        $query = ProfileChangeRequest::with([
            'employeeProfile.user',
            'employeeProfile.jobInformation.store',
            'reviewer',
            'attachments',
        ])
            ->when($authUserId, fn (Builder $q) => $q->where('requested_by', '!=', $authUserId))
            ->when($ownProfileId, fn (Builder $q) => $q->where('employee_profile_id', '!=', $ownProfileId))
            ->when($statusFilter !== 'all', fn (Builder $q) => $q->where('status', $statusFilter))
            ->when(! empty($validated['section']), fn (Builder $q) => $q->where('section', $validated['section']))
            ->when(! empty($validated['store_id']), function (Builder $q) use ($validated) {
                $q->whereHas('employeeProfile.jobInformation', fn ($jq) => $jq->where('store_id', (int) $validated['store_id']));
            })
            ->when(! empty($validated['search']), function (Builder $q) use ($validated) {
                $like = '%'.trim((string) $validated['search']).'%';
                $q->whereHas('employeeProfile.user', fn ($uq) => $uq->where('name', 'like', $like)->orWhere('email', 'like', $like));
            })
            // Default ordering: oldest pending first, then newest reviewed
            ->orderByRaw("CASE WHEN status = 'pending' THEN 0 ELSE 1 END ASC")
            ->orderByRaw("CASE WHEN status = 'pending' THEN created_at END ASC")
            ->orderByDesc('created_at');

        $paginated = $query->paginate($perPage);

        return ResponseHelper::jsonResponse(
            true,
            'Profile change requests retrieved successfully.',
            PaginateResource::make($paginated, ProfileChangeRequestResource::class),
            200
        );
    }

    /**
     * GET /api/v1/profile-change-requests/pending-count
     */
    public function pendingCount(Request $request): JsonResponse
    {
        $authUser = $request->user();
        $authUserId = $authUser?->id;
        $ownProfileId = $authUser?->employeeProfile?->id;

        $count = ProfileChangeRequest::where('status', ProfileChangeRequest::STATUS_PENDING)
            ->when($authUserId, fn (Builder $q) => $q->where('requested_by', '!=', $authUserId))
            ->when($ownProfileId, fn (Builder $q) => $q->where('employee_profile_id', '!=', $ownProfileId))
            ->count();

        return ResponseHelper::jsonResponse(true, 'Pending count retrieved.', [
            'pending_count' => $count,
            'reject_reasons' => ProfileChangeRequest::REJECT_REASONS,
        ], 200);
    }

    /**
     * GET /api/v1/profile-change-requests/{id}
     * Accessible by owner or reviewer (profile-change-review).
     */
    public function show(Request $request, int $id): JsonResponse
    {
        $changeRequest = ProfileChangeRequest::with([
            'employeeProfile.user',
            'employeeProfile.jobInformation.store',
            'reviewer',
            'attachments',
        ])->findOrFail($id);

        if (! $this->canAccessRequest($request->user(), $changeRequest)) {
            return ResponseHelper::jsonResponse(false, 'You do not have permission to view this change request.', null, 403);
        }

        return ResponseHelper::jsonResponse(
            true,
            'Profile change request retrieved successfully.',
            new ProfileChangeRequestResource($changeRequest),
            200
        );
    }

    /**
     * GET /api/v1/profile-change-requests/{id}/sensitive-data
     * Reveals unmasked sensitive values for HR reviewers and logs sensitive_data_viewed.
     */
    public function sensitiveData(Request $request, int $id): JsonResponse
    {
        $changeRequest = ProfileChangeRequest::findOrFail($id);

        $this->auditLogger->log('sensitive_data_viewed', $request->user(), $request, [
            'resource' => 'profile_change_request',
            'request_id' => $changeRequest->id,
            'employee_profile_id' => $changeRequest->employee_profile_id,
            'section' => $changeRequest->section,
        ], 200);

        return ResponseHelper::jsonResponse(true, 'Sensitive change values retrieved.', [
            'changes' => $changeRequest->changes ?? [],
        ], 200);
    }

    /**
     * POST /api/v1/profile-change-requests/{id}/approve
     */
    public function approve(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'review_note' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $changeRequest = ProfileChangeRequest::findOrFail($id);
            $updated = $this->service->approveRequest(
                $request->user(),
                $changeRequest,
                $validated['review_note'] ?? null,
                $request
            );

            return ResponseHelper::jsonResponse(
                true,
                'Profile change request approved and applied.',
                new ProfileChangeRequestResource($updated),
                200
            );
        } catch (ValidationException $e) {
            return ResponseHelper::jsonResponse(false, $e->getMessage(), ['errors' => $e->errors()], 422);
        } catch (HttpException $e) {
            return ResponseHelper::jsonResponse(false, $e->getMessage(), null, $e->getStatusCode());
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    /**
     * POST /api/v1/profile-change-requests/{id}/reject
     */
    public function reject(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'review_note' => ['required', 'string', 'min:10', 'max:1000'],
        ], [
            'review_note.required' => 'Rejection note is required.',
            'review_note.min' => 'Rejection note must be at least 10 characters.',
        ]);

        try {
            $changeRequest = ProfileChangeRequest::findOrFail($id);
            $updated = $this->service->rejectRequest(
                $request->user(),
                $changeRequest,
                $validated['review_note'],
                $request
            );

            return ResponseHelper::jsonResponse(
                true,
                'Profile change request rejected.',
                new ProfileChangeRequestResource($updated),
                200
            );
        } catch (ValidationException $e) {
            return ResponseHelper::jsonResponse(false, $e->getMessage(), ['errors' => $e->errors()], 422);
        } catch (HttpException $e) {
            return ResponseHelper::jsonResponse(false, $e->getMessage(), null, $e->getStatusCode());
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    /**
     * GET /api/v1/profile-change-requests/{id}/attachments/{attachmentId}
     * Authenticated, authorized download from PRIVATE disk only, logged to audit_logs.
     */
    public function downloadAttachment(Request $request, int $id, int $attachmentId)
    {
        $changeRequest = ProfileChangeRequest::findOrFail($id);

        if (! $this->canAccessRequest($request->user(), $changeRequest)) {
            return ResponseHelper::jsonResponse(false, 'You do not have permission to download this attachment.', null, 403);
        }

        $attachment = ProfileChangeRequestAttachment::where('profile_change_request_id', $changeRequest->id)
            ->findOrFail($attachmentId);

        if ($attachment->file_deleted_at !== null) {
            return ResponseHelper::jsonResponse(false, 'Attachment removed after retention period.', null, 410);
        }

        $disk = Storage::disk($attachment->disk ?: 'local');
        if (! $disk->exists($attachment->stored_path)) {
            return ResponseHelper::jsonResponse(false, 'Attachment file not found.', null, 404);
        }

        $this->auditLogger->log('profile_change_attachment_downloaded', $request->user(), $request, [
            'request_id' => $changeRequest->id,
            'attachment_id' => $attachment->id,
            'original_name' => $attachment->original_name,
        ], 200);

        $safeName = preg_replace('/[^A-Za-z0-9._-]/', '_', $attachment->original_name) ?: 'attachment';

        return $disk->download($attachment->stored_path, $safeName, [
            'Content-Type' => $attachment->mime_type,
            'Content-Security-Policy' => 'sandbox',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function canAccessRequest($user, ProfileChangeRequest $changeRequest): bool
    {
        if (! $user) {
            return false;
        }

        if ($user->can('profile-change-review')) {
            return true;
        }

        $myEmpId = $user->employeeProfile?->id;

        return $myEmpId !== null && (int) $changeRequest->employee_profile_id === (int) $myEmpId;
    }
}
