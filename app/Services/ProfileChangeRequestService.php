<?php

namespace App\Services;

use App\Enums\BankName;
use App\Enums\EducationLevel;
use App\Enums\Gender;
use App\Helpers\PhoneNumberHelper;
use App\Models\BankInformation;
use App\Models\EmergencyContact;
use App\Models\EmployeeCertification;
use App\Models\EmployeeEducation;
use App\Models\EmployeeFamilyMember;
use App\Models\EmployeeProfile;
use App\Models\EmployeeWorkExperience;
use App\Models\ProfileChangeRequest;
use App\Models\ProfileChangeRequestAttachment;
use App\Models\User;
use App\Notifications\ProfileChangeStatusNotification;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

class ProfileChangeRequestService
{
    public const DIRECT_EDIT_FIELDS = [
        'phone',
        'address',
        'city',
        'postal_code',
        'domicile_address',
        'emergency_contacts',
        'emergency_contact_name',
        'emergency_contact_relationship',
        'emergency_contact_phone',
        'emergency_contact_email',
    ];

    public const SECTION_FIELDS = [
        ProfileChangeRequest::SECTION_PERSONAL_IDENTITY => [
            'name',
            'identity_number',
            'place_of_birth',
            'date_of_birth',
            'gender',
            'marital_status',
            'number_of_dependents',
        ],
        ProfileChangeRequest::SECTION_TAX_BPJS => [
            'npwp',
            'use_nik_as_npwp',
            'bpjs_health_number',
            'bpjs_employment_number',
        ],
        ProfileChangeRequest::SECTION_BANK_INFORMATION => [
            'bank_name',
            'account_number',
            'account_holder_name',
        ],
        ProfileChangeRequest::SECTION_FAMILY_MEMBERS => [
            'family_members',
        ],
        ProfileChangeRequest::SECTION_EDUCATIONS => [
            'educations',
        ],
        ProfileChangeRequest::SECTION_WORK_EXPERIENCES => [
            'work_experiences',
        ],
        ProfileChangeRequest::SECTION_CERTIFICATIONS => [
            'certifications',
        ],
    ];

    public const SENSITIVE_FIELDS = [
        'identity_number',
        'npwp',
        'bpjs_health_number',
        'bpjs_employment_number',
        'account_number',
    ];

    public const FIELD_LABELS = [
        'name' => 'Full Name',
        'identity_number' => 'Identity Number (NIK)',
        'place_of_birth' => 'Place of Birth',
        'date_of_birth' => 'Date of Birth',
        'gender' => 'Gender',
        'marital_status' => 'Marital Status',
        'number_of_dependents' => 'Number of Dependents',
        'npwp' => 'NPWP',
        'use_nik_as_npwp' => 'Use NIK as NPWP',
        'bpjs_health_number' => 'BPJS Health Number',
        'bpjs_employment_number' => 'BPJS Employment Number',
        'bank_name' => 'Bank Name',
        'account_number' => 'Account Number',
        'account_holder_name' => 'Account Holder Name',
        'family_members' => 'Family Members',
        'educations' => 'Education History',
        'work_experiences' => 'Work Experiences',
        'certifications' => 'Certifications',
    ];

    public function __construct(
        private MfaAuditLogger $auditLogger
    ) {}

    /**
     * Mask a sensitive string (show last 4 digits only).
     */
    public static function maskValue(mixed $value): mixed
    {
        if ($value === null || $value === '') {
            return $value;
        }
        $str = (string) $value;
        $len = strlen($str);
        if ($len <= 4) {
            return str_repeat('*', $len);
        }

        return str_repeat('*', $len - 4).substr($str, -4);
    }

    /**
     * Mask sensitive values inside a changes list for audit logs or default UI responses.
     *
     * @param  array<int, array<string, mixed>>  $changes
     * @return array<int, array<string, mixed>>
     */
    public static function maskChanges(array $changes): array
    {
        return array_map(function (array $entry): array {
            $field = (string) ($entry['field'] ?? '');
            $isSensitive = in_array($field, self::SENSITIVE_FIELDS, true);
            $entry['is_sensitive'] = $isSensitive;

            if ($isSensitive) {
                $entry['old_value'] = self::maskValue($entry['old_value'] ?? null);
                $entry['new_value'] = self::maskValue($entry['new_value'] ?? null);
            }

            return $entry;
        }, $changes);
    }

    /**
     * Category A: Direct self-service edit for allowed contact/address/emergency fields only.
     * Rejects any Category B or Category C fields with 422.
     */
    public function updateDirectFields(User $user, array $input, ?Request $request = null): EmployeeProfile
    {
        $employee = $this->requireEmployeeProfile($user);

        // Reject any disallowed field (Category B or Category C)
        $disallowed = array_values(array_diff(array_keys($input), self::DIRECT_EDIT_FIELDS));
        if (! empty($disallowed)) {
            throw ValidationException::withMessages([
                'fields' => [
                    'These fields cannot be edited directly and require an HR change request or HR management: '.implode(', ', $disallowed).'.',
                ],
            ]);
        }

        // Normalize phone numbers
        if (array_key_exists('phone', $input) && is_string($input['phone']) && trim($input['phone']) !== '') {
            $input['phone'] = PhoneNumberHelper::normalize($input['phone']);
        }
        if (array_key_exists('emergency_contact_phone', $input) && is_string($input['emergency_contact_phone']) && trim($input['emergency_contact_phone']) !== '') {
            $input['emergency_contact_phone'] = PhoneNumberHelper::normalize($input['emergency_contact_phone']);
        }
        if (isset($input['emergency_contacts']) && is_array($input['emergency_contacts'])) {
            $input['emergency_contacts'] = PhoneNumberHelper::normalizeNestedPhones($input['emergency_contacts']);
        }

        $validator = Validator::make($input, [
            'phone' => ['sometimes', 'required', 'string', 'max:20', 'regex:'.PhoneNumberHelper::INDONESIAN_MOBILE_REGEX],
            'address' => ['sometimes', 'required', 'string', 'max:1000'],
            'domicile_address' => ['nullable', 'string', 'max:1000'],
            'city' => ['sometimes', 'required', 'string', 'max:100'],
            'postal_code' => ['sometimes', 'required', 'string', 'max:10'],
            'emergency_contact_name' => ['sometimes', 'required', 'string', 'max:255'],
            'emergency_contact_relationship' => ['sometimes', 'required', 'string', 'max:100'],
            'emergency_contact_phone' => ['sometimes', 'required', 'string', 'max:20', 'regex:'.PhoneNumberHelper::INDONESIAN_MOBILE_REGEX],
            'emergency_contact_email' => ['nullable', 'email', 'max:255'],
            'emergency_contacts' => ['sometimes', 'array', 'min:1'],
            'emergency_contacts.*.id' => ['nullable', 'integer'],
            'emergency_contacts.*.full_name' => ['required', 'string', 'max:255'],
            'emergency_contacts.*.relationship' => ['required', 'string', 'max:100'],
            'emergency_contacts.*.phone' => ['required', 'string', 'max:20', 'regex:'.PhoneNumberHelper::INDONESIAN_MOBILE_REGEX],
            'emergency_contacts.*.email' => ['nullable', 'email', 'max:255'],
        ], [
            'phone.regex' => PhoneNumberHelper::VALIDATION_MESSAGE,
            'emergency_contact_phone.regex' => 'Emergency contact '.PhoneNumberHelper::VALIDATION_MESSAGE,
            'emergency_contacts.*.phone.regex' => 'Emergency contact '.PhoneNumberHelper::VALIDATION_MESSAGE,
        ]);

        $validated = $validator->validate();

        $updatedFields = [];

        DB::transaction(function () use ($employee, $validated, &$updatedFields) {
            $profileUpdates = [];
            foreach (['phone', 'address', 'domicile_address', 'city', 'postal_code'] as $col) {
                if (array_key_exists($col, $validated)) {
                    $profileUpdates[$col] = $validated[$col];
                    $updatedFields[] = $col;
                }
            }
            if (! empty($profileUpdates)) {
                $employee->update($profileUpdates);
            }

            if (array_key_exists('emergency_contacts', $validated)) {
                $updatedFields[] = 'emergency_contacts';
                EmergencyContact::where('employee_id', $employee->id)->delete();
                foreach ($validated['emergency_contacts'] as $contact) {
                    EmergencyContact::create([
                        'employee_id' => $employee->id,
                        'full_name' => trim((string) $contact['full_name']),
                        'relationship' => trim((string) $contact['relationship']),
                        'phone' => (string) $contact['phone'],
                        'email' => ! empty($contact['email']) ? trim((string) $contact['email']) : null,
                    ]);
                }
            } elseif (
                array_key_exists('emergency_contact_name', $validated) ||
                array_key_exists('emergency_contact_relationship', $validated) ||
                array_key_exists('emergency_contact_phone', $validated) ||
                array_key_exists('emergency_contact_email', $validated)
            ) {
                $updatedFields[] = 'emergency_contacts';
                $primary = $employee->emergencyContacts()->first();
                $payload = [
                    'full_name' => $validated['emergency_contact_name'] ?? $primary?->full_name ?? '',
                    'relationship' => $validated['emergency_contact_relationship'] ?? $primary?->relationship ?? '',
                    'phone' => $validated['emergency_contact_phone'] ?? $primary?->phone ?? '',
                    'email' => array_key_exists('emergency_contact_email', $validated)
                        ? ($validated['emergency_contact_email'] ?: null)
                        : $primary?->email,
                ];
                if ($primary) {
                    $primary->update($payload);
                } else {
                    EmergencyContact::create(array_merge($payload, ['employee_id' => $employee->id]));
                }
            }
        });

        $this->auditLogger->log('profile_direct_updated', $user, $request, [
            'employee_profile_id' => $employee->id,
            'updated_fields' => array_values(array_unique($updatedFields)),
        ], 200);

        return $employee->fresh([
            'user.roles',
            'jobInformation.store',
            'jobInformation.team',
            'bankInformation',
            'emergencyContacts',
            'educations',
            'workExperiences',
            'familyMembers',
            'certifications',
        ]);
    }

    /**
     * Category B: Create a Profile Change Request for HR Head Office approval.
     *
     * @param  array<int, UploadedFile>  $attachments
     */
    public function createRequest(
        User $user,
        string $section,
        array $rawPayload,
        ?string $employeeNote,
        array $attachments = [],
        ?Request $request = null
    ): ProfileChangeRequest {
        $employee = $this->requireEmployeeProfile($user);

        if (! in_array($section, ProfileChangeRequest::SECTIONS, true)) {
            throw ValidationException::withMessages([
                'section' => ['Invalid profile section requested.'],
            ]);
        }

        // Vendor employees cannot request bank_information changes (not part of payroll)
        if ($section === ProfileChangeRequest::SECTION_BANK_INFORMATION && $user->isVendorEmployee()) {
            throw ValidationException::withMessages([
                'section' => ['Vendor employees cannot submit bank information change requests.'],
            ]);
        }

        // Max 1 pending request per section per employee
        $hasPending = ProfileChangeRequest::where('employee_profile_id', $employee->id)
            ->where('section', $section)
            ->where('status', ProfileChangeRequest::STATUS_PENDING)
            ->exists();

        if ($hasPending) {
            throw ValidationException::withMessages([
                'section' => ['You already have a pending change request for this section. Cancel it first before submitting a new one.'],
            ]);
        }

        // Ensure payload contains ONLY fields allowed in this section (rejects Category C like salary/job_title/role/status)
        $allowedFields = self::SECTION_FIELDS[$section];
        $unexpected = array_values(array_diff(array_keys($rawPayload), $allowedFields));
        if (! empty($unexpected)) {
            throw ValidationException::withMessages([
                'payload' => [
                    'These fields are not allowed in this change request section: '.implode(', ', $unexpected).'.',
                ],
            ]);
        }

        // Normalize & validate payload with the exact same rules as Employee Edit
        $validatedPayload = $this->validateSectionPayload($employee, $section, $rawPayload);

        // Compute field-by-field diff against current DB values (ignoring unchanged fields)
        $changes = $this->buildChangesDiff($employee, $section, $validatedPayload);
        if (empty($changes)) {
            throw ValidationException::withMessages([
                'payload' => ['No changes detected.'],
            ]);
        }

        // Persist ONLY the fields that actually changed inside payload
        $changedFieldKeys = array_column($changes, 'field');
        $changedOnlyPayload = array_intersect_key($validatedPayload, array_flip($changedFieldKeys));

        $changeRequest = DB::transaction(function () use ($employee, $user, $section, $changes, $changedOnlyPayload, $employeeNote, $attachments) {
            $pcr = ProfileChangeRequest::create([
                'employee_profile_id' => $employee->id,
                'requested_by' => $user->id,
                'section' => $section,
                'changes' => $changes,
                'payload' => $changedOnlyPayload,
                'employee_note' => $employeeNote ? trim($employeeNote) : null,
                'status' => ProfileChangeRequest::STATUS_PENDING,
            ]);

            foreach ($attachments as $file) {
                if (! $file instanceof UploadedFile) {
                    continue;
                }
                $finfo = new \finfo(FILEINFO_MIME_TYPE);
                $mime = strtolower((string) $finfo->file($file->getRealPath()));
                $ext = match ($mime) {
                    'image/jpeg' => 'jpg',
                    'image/png' => 'png',
                    'application/pdf' => 'pdf',
                    default => 'bin',
                };
                $filename = Str::uuid()->toString().'.'.$ext;
                $dir = 'profile-change-attachments/'.$pcr->id;
                $storedPath = $file->storeAs($dir, $filename, 'local');

                ProfileChangeRequestAttachment::create([
                    'profile_change_request_id' => $pcr->id,
                    'original_name' => Str::limit($file->getClientOriginalName(), 255, ''),
                    'stored_path' => $storedPath,
                    'disk' => 'local',
                    'mime_type' => $mime,
                    'size_bytes' => (int) $file->getSize(),
                ]);
            }

            return $pcr;
        });

        $changeRequest->load(['employeeProfile.user', 'employeeProfile.jobInformation.store', 'requester', 'reviewer', 'attachments']);

        $this->auditLogger->log('profile_change_requested', $user, $request, [
            'request_id' => $changeRequest->id,
            'employee_profile_id' => $employee->id,
            'section' => $section,
            'changes' => self::maskChanges($changes),
            'attachments_count' => $changeRequest->attachments->count(),
        ], 201);

        $this->notifyReviewersOfNewRequest($changeRequest);

        return $changeRequest;
    }

    /**
     * Cancel a pending change request owned by the authenticated employee.
     */
    public function cancelRequest(User $user, ProfileChangeRequest $changeRequest, ?Request $request = null): ProfileChangeRequest
    {
        $employee = $this->requireEmployeeProfile($user);

        if ((int) $changeRequest->employee_profile_id !== (int) $employee->id) {
            throw new HttpException(403, 'You do not have permission to cancel this change request.');
        }

        if ($changeRequest->status !== ProfileChangeRequest::STATUS_PENDING) {
            throw ValidationException::withMessages([
                'status' => ['Only pending change requests can be cancelled.'],
            ]);
        }

        $changeRequest->update([
            'status' => ProfileChangeRequest::STATUS_CANCELLED,
        ]);

        $this->auditLogger->log('profile_change_cancelled', $user, $request, [
            'request_id' => $changeRequest->id,
            'employee_profile_id' => $employee->id,
            'section' => $changeRequest->section,
        ], 200);

        return $changeRequest->fresh(['employeeProfile.user', 'employeeProfile.jobInformation.store', 'requester', 'reviewer', 'attachments']);
    }

    /**
     * Approve a pending request: re-validates, checks for conflicts against old_value,
     * applies all changes atomically in a single transaction, logs audit, and notifies employee.
     */
    public function approveRequest(
        User $reviewer,
        ProfileChangeRequest $changeRequest,
        ?string $reviewNote = null,
        ?Request $request = null
    ): ProfileChangeRequest {
        $this->assertNotSelfReview($reviewer, $changeRequest, $request);

        if ($changeRequest->status !== ProfileChangeRequest::STATUS_PENDING) {
            throw ValidationException::withMessages([
                'status' => ['This change request has already been finalized and cannot be modified.'],
            ]);
        }

        $employee = EmployeeProfile::with([
            'user',
            'bankInformation',
            'familyMembers',
            'educations',
            'workExperiences',
            'certifications',
        ])->findOrFail($changeRequest->employee_profile_id);

        // 1. Conflict detection: compare current DB values vs old_value recorded when request was created
        $conflicts = $this->detectConflicts($employee, $changeRequest);
        if (! empty($conflicts)) {
            throw new HttpException(
                409,
                'Conflict detected: the employee data has changed since this request was submitted ('.implode(', ', $conflicts).'). Please reject this request and ask the employee to re-submit.'
            );
        }

        // 2. Restrict payload strictly to fields recorded in changes & re-validate before applying
        $recordedFields = array_values(array_filter(array_column($changeRequest->changes ?? [], 'field')));
        $rawPayload = is_array($changeRequest->payload) ? $changeRequest->payload : [];
        $payload = array_intersect_key($rawPayload, array_flip($recordedFields));
        if (empty($payload)) {
            foreach (($changeRequest->changes ?? []) as $c) {
                if (! empty($c['field'])) {
                    $payload[$c['field']] = $c['new_value'] ?? null;
                }
            }
        }
        $validatedPayload = $this->validateSectionPayload($employee, $changeRequest->section, $payload);

        // 3. Apply changes atomically in a single DB transaction
        DB::transaction(function () use ($employee, $changeRequest, $validatedPayload, $reviewer, $reviewNote) {
            $this->applySectionPayload($employee, $changeRequest->section, $validatedPayload);

            $changeRequest->update([
                'status' => ProfileChangeRequest::STATUS_APPROVED,
                'reviewed_by' => $reviewer->id,
                'review_note' => $reviewNote ? trim($reviewNote) : null,
                'reviewed_at' => now(),
            ]);
        });

        $changeRequest->refresh()->load(['employeeProfile.user', 'employeeProfile.jobInformation.store', 'requester', 'reviewer', 'attachments']);

        $this->auditLogger->log('profile_change_approved', $reviewer, $request, [
            'request_id' => $changeRequest->id,
            'employee_profile_id' => $employee->id,
            'section' => $changeRequest->section,
            'changes' => self::maskChanges($changeRequest->changes ?? []),
            'review_note' => $changeRequest->review_note,
        ], 200);

        $this->notifyEmployeeOfReview($changeRequest, true);

        return $changeRequest;
    }

    /**
     * Reject a pending request (requires review_note >= 10 chars).
     */
    public function rejectRequest(
        User $reviewer,
        ProfileChangeRequest $changeRequest,
        string $reviewNote,
        ?Request $request = null
    ): ProfileChangeRequest {
        $this->assertNotSelfReview($reviewer, $changeRequest, $request);

        if ($changeRequest->status !== ProfileChangeRequest::STATUS_PENDING) {
            throw ValidationException::withMessages([
                'status' => ['This change request has already been finalized and cannot be modified.'],
            ]);
        }

        $trimmedNote = trim($reviewNote);
        if (mb_strlen($trimmedNote) < 10) {
            throw ValidationException::withMessages([
                'review_note' => ['Rejection reason must be at least 10 characters.'],
            ]);
        }

        $changeRequest->update([
            'status' => ProfileChangeRequest::STATUS_REJECTED,
            'reviewed_by' => $reviewer->id,
            'review_note' => $trimmedNote,
            'reviewed_at' => now(),
        ]);

        $changeRequest->refresh()->load(['employeeProfile.user', 'employeeProfile.jobInformation.store', 'requester', 'reviewer', 'attachments']);

        $this->auditLogger->log('profile_change_rejected', $reviewer, $request, [
            'request_id' => $changeRequest->id,
            'employee_profile_id' => $changeRequest->employee_profile_id,
            'section' => $changeRequest->section,
            'review_note' => $trimmedNote,
        ], 200);

        $this->notifyEmployeeOfReview($changeRequest, false);

        return $changeRequest;
    }

    /**
     * Restore a single sensitive field on an employee profile whose current value
     * was contaminated with masking characters ('*'), using the verified original
     * old_value recorded on the given ProfileChangeRequest inside a DB transaction.
     */
    public function restoreContaminatedFieldFromRequest(int $requestId, string $field, ?User $actor = null): array
    {
        if (! in_array($field, self::SENSITIVE_FIELDS, true)) {
            throw ValidationException::withMessages([
                'field' => ['Field is not a supported sensitive field.'],
            ]);
        }

        return DB::transaction(function () use ($requestId, $field, $actor) {
            $changeRequest = ProfileChangeRequest::with(['employeeProfile.user', 'employeeProfile.bankInformation'])
                ->lockForUpdate()
                ->findOrFail($requestId);

            $employee = $changeRequest->employeeProfile;
            if (! $employee) {
                throw new HttpException(404, 'Employee profile not found for this change request.');
            }

            $entry = null;
            foreach (($changeRequest->changes ?? []) as $ch) {
                if (($ch['field'] ?? null) === $field) {
                    $entry = $ch;
                    break;
                }
            }

            $oldValue = $entry['old_value'] ?? null;
            if (! is_string($oldValue) || trim($oldValue) === '' || str_contains($oldValue, '*')) {
                throw ValidationException::withMessages([
                    $field => ['Source change request does not contain a valid unmasked original value.'],
                ]);
            }

            if ($field === 'identity_number' && ! preg_match('/^\d{16}$/', $oldValue)) {
                throw ValidationException::withMessages([
                    'identity_number' => ['Source original identity_number must be exactly 16 digits without masking characters.'],
                ]);
            }

            $currentValue = $field === 'account_number'
                ? $employee->bankInformation?->account_number
                : $employee->{$field};

            if (! is_string($currentValue) || ! str_contains($currentValue, '*')) {
                return [
                    'restored' => false,
                    'reason' => 'Current value is not contaminated with masking characters.',
                    'employee_profile_id' => $employee->id,
                    'employee_name' => $employee->user?->name,
                    'field' => $field,
                    'current_length' => is_string($currentValue) ? strlen($currentValue) : 0,
                    'current_has_star' => false,
                    'source_request_id' => $requestId,
                ];
            }

            if ($field === 'account_number') {
                $bank = $employee->bankInformation;
                if (! $bank) {
                    throw new HttpException(404, 'Bank information record not found.');
                }
                $bank->account_number = $oldValue;
                $bank->save();
            } else {
                $employee->{$field} = $oldValue;
                $employee->save();
            }

            $this->auditLogger->log('profile_data_restored', $actor, null, [
                'source_request_id' => $changeRequest->id,
                'employee_profile_id' => $employee->id,
                'field' => $field,
                'previous_value' => self::maskValue($currentValue),
                'restored_value' => self::maskValue($oldValue),
                'restored_length' => strlen($oldValue),
                'reason' => 'Restored contaminated masked value from original profile change request snapshot.',
            ], 200);

            return [
                'restored' => true,
                'employee_profile_id' => $employee->id,
                'employee_name' => $employee->user?->name,
                'field' => $field,
                'previous_length' => strlen($currentValue),
                'previous_has_star' => true,
                'restored_length' => strlen($oldValue),
                'restored_has_star' => false,
                'source_request_id' => $requestId,
            ];
        });
    }

    /**
     * Validate a section payload using the exact same rules as EmployeeProfileUpdateRequest.
     *
     * @return array<string, mixed>
     */
    public function validateSectionPayload(EmployeeProfile $employee, string $section, array $payload): array
    {
        $employee->loadMissing(['user', 'bankInformation']);
        $currentYear = (int) date('Y');

        // Reject masking characters (*) on any sensitive field
        foreach (self::SENSITIVE_FIELDS as $sensitiveField) {
            if (array_key_exists($sensitiveField, $payload) && is_string($payload[$sensitiveField]) && str_contains($payload[$sensitiveField], '*')) {
                $label = self::FIELD_LABELS[$sensitiveField] ?? $sensitiveField;
                throw ValidationException::withMessages([
                    $sensitiveField => ["{$label} cannot contain masking characters (*). Please enter the full value or leave blank to keep current."],
                ]);
            }
        }

        if ($section === ProfileChangeRequest::SECTION_PERSONAL_IDENTITY) {
            $maxBirthDate = now()->subYears(15)->format('Y-m-d');
            $validator = Validator::make($payload, [
                'name' => ['sometimes', 'required', 'string', 'max:255'],
                'identity_number' => ['sometimes', 'required', 'string', 'max:20', Rule::unique('employee_profiles', 'identity_number')->ignore($employee->id)],
                'place_of_birth' => ['sometimes', 'required', 'string', 'max:100'],
                'date_of_birth' => ['sometimes', 'required', 'date', 'before:today', 'before_or_equal:'.$maxBirthDate],
                'gender' => ['sometimes', 'required', 'string', 'in:'.implode(',', array_column(Gender::cases(), 'value'))],
                'marital_status' => ['sometimes', 'nullable', 'string', 'in:single,married,divorced,widowed'],
                'number_of_dependents' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:3'],
            ], [
                'date_of_birth.before' => 'Date of birth cannot be in the future.',
                'date_of_birth.before_or_equal' => 'Employee must be at least 15 years old.',
            ]);

            return $validator->validate();
        }

        if ($section === ProfileChangeRequest::SECTION_TAX_BPJS) {
            $useNik = array_key_exists('use_nik_as_npwp', $payload)
                ? filter_var($payload['use_nik_as_npwp'], FILTER_VALIDATE_BOOLEAN)
                : false;

            if ($useNik) {
                $nik = (string) ($employee->identity_number ?? '');
                $payload['npwp'] = preg_replace('/\D+/', '', $nik);
                $payload['use_nik_as_npwp'] = true;
            } elseif (array_key_exists('npwp', $payload) && is_string($payload['npwp'])) {
                $cleanedNpwp = preg_replace('/\D+/', '', $payload['npwp']);
                $payload['npwp'] = $cleanedNpwp === '' ? null : $cleanedNpwp;
            }

            $validator = Validator::make($payload, [
                'use_nik_as_npwp' => ['sometimes', 'boolean'],
                'npwp' => ['sometimes', 'nullable', 'string', 'regex:/^\d{15,16}$/'],
                'bpjs_health_number' => ['sometimes', 'nullable', 'string', 'max:30'],
                'bpjs_employment_number' => ['sometimes', 'nullable', 'string', 'max:30'],
            ], [
                'npwp.regex' => 'NPWP must be 15 or 16 digits.',
            ]);

            return $validator->validate();
        }

        if ($section === ProfileChangeRequest::SECTION_BANK_INFORMATION) {
            $bankId = $employee->bankInformation?->id;

            $validator = Validator::make($payload, [
                'bank_name' => ['sometimes', 'required', 'string', 'in:'.implode(',', array_column(BankName::cases(), 'value'))],
                'account_number' => ['sometimes', 'required', 'string', 'max:50', Rule::unique('bank_information', 'account_number')->ignore($bankId)],
                'account_holder_name' => ['sometimes', 'required', 'string', 'max:255'],
            ]);

            return $validator->validate();
        }

        if ($section === ProfileChangeRequest::SECTION_FAMILY_MEMBERS) {
            if (isset($payload['family_members']) && is_array($payload['family_members'])) {
                $payload['family_members'] = PhoneNumberHelper::normalizeNestedPhones($payload['family_members']);
                $payload['family_members'] = array_map(function ($m) {
                    if (! is_array($m)) {
                        return $m;
                    }
                    $m['is_dependent'] = array_key_exists('is_dependent', $m)
                        ? filter_var($m['is_dependent'], FILTER_VALIDATE_BOOLEAN)
                        : false;
                    if (array_key_exists('phone', $m) && is_string($m['phone']) && trim($m['phone']) === '') {
                        $m['phone'] = null;
                    }

                    return $m;
                }, $payload['family_members']);
            }

            $validator = Validator::make($payload, [
                'family_members' => ['required', 'array'],
                'family_members.*.name' => ['required', 'string', 'max:255'],
                'family_members.*.relationship' => ['required', 'string', 'in:spouse,child,parent,sibling'],
                'family_members.*.date_of_birth' => ['nullable', 'date'],
                'family_members.*.occupation' => ['nullable', 'string', 'max:255'],
                'family_members.*.phone' => ['nullable', 'string', 'max:20', 'regex:'.PhoneNumberHelper::INDONESIAN_MOBILE_REGEX],
                'family_members.*.is_dependent' => ['nullable', 'boolean'],
            ], [
                'family_members.*.phone.regex' => 'Family member '.PhoneNumberHelper::VALIDATION_MESSAGE,
            ]);

            return $validator->validate();
        }

        if ($section === ProfileChangeRequest::SECTION_EDUCATIONS) {
            if (isset($payload['educations']) && is_array($payload['educations'])) {
                $payload['educations'] = array_map(function ($e) {
                    if (! is_array($e)) {
                        return $e;
                    }
                    $e['is_highest'] = array_key_exists('is_highest', $e)
                        ? filter_var($e['is_highest'], FILTER_VALIDATE_BOOLEAN)
                        : false;
                    if (array_key_exists('end_year', $e) && ($e['end_year'] === '' || $e['end_year'] === null)) {
                        $e['end_year'] = null;
                    }
                    if (array_key_exists('gpa', $e) && ($e['gpa'] === '' || $e['gpa'] === null)) {
                        $e['gpa'] = null;
                    }

                    return $e;
                }, $payload['educations']);
            }

            $validator = Validator::make($payload, [
                'educations' => ['required', 'array', 'min:1'],
                'educations.*.level' => ['required', 'string', 'in:'.implode(',', array_column(EducationLevel::cases(), 'value'))],
                'educations.*.institution' => ['required', 'string', 'max:255'],
                'educations.*.major' => ['nullable', 'string', 'max:255'],
                'educations.*.start_year' => ['required', 'integer', 'min:1950', "max:{$currentYear}"],
                'educations.*.end_year' => ['nullable', 'integer', 'min:1950', "max:{$currentYear}", 'gte:educations.*.start_year'],
                'educations.*.gpa' => ['nullable', 'numeric', 'min:0', 'max:4'],
                'educations.*.is_highest' => ['required', 'boolean'],
            ]);

            $validator->after(function ($v) use ($payload) {
                $items = $payload['educations'] ?? [];
                if (is_array($items) && count($items) > 0) {
                    $highestCount = count(array_filter($items, fn ($e) => is_array($e) && ! empty($e['is_highest'])));
                    if ($highestCount !== 1) {
                        $v->errors()->add('educations', 'Exactly one education entry must be marked as the highest education.');
                    }
                }
            });

            return $validator->validate();
        }

        if ($section === ProfileChangeRequest::SECTION_WORK_EXPERIENCES) {
            $validator = Validator::make($payload, [
                'work_experiences' => ['required', 'array'],
                'work_experiences.*.company_name' => ['required', 'string', 'max:255'],
                'work_experiences.*.position' => ['required', 'string', 'max:255'],
                'work_experiences.*.start_month_year' => ['required', 'string', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
                'work_experiences.*.end_month_year' => ['nullable', 'string', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
                'work_experiences.*.job_description' => ['nullable', 'string', 'max:2000'],
                'work_experiences.*.reason_for_leaving' => ['nullable', 'string', 'max:500'],
            ]);

            $validator->after(function ($v) use ($payload) {
                $currentYm = date('Y-m');
                $items = $payload['work_experiences'] ?? [];
                if (is_array($items)) {
                    foreach ($items as $idx => $exp) {
                        if (! is_array($exp)) {
                            continue;
                        }
                        $start = $exp['start_month_year'] ?? null;
                        $end = $exp['end_month_year'] ?? null;
                        if ($start && $start > $currentYm) {
                            $v->errors()->add("work_experiences.{$idx}.start_month_year", 'Start month & year cannot be in the future.');
                        }
                        if ($end && $end > $currentYm) {
                            $v->errors()->add("work_experiences.{$idx}.end_month_year", 'End month & year cannot be in the future.');
                        }
                        if ($start && $end && $end < $start) {
                            $v->errors()->add("work_experiences.{$idx}.end_month_year", 'End month & year cannot be earlier than start month & year.');
                        }
                    }
                }
            });

            return $validator->validate();
        }

        if ($section === ProfileChangeRequest::SECTION_CERTIFICATIONS) {
            $validator = Validator::make($payload, [
                'certifications' => ['required', 'array'],
                'certifications.*.name' => ['required', 'string', 'max:255'],
                'certifications.*.issuer' => ['required', 'string', 'max:255'],
                'certifications.*.issued_date' => ['required', 'date'],
                'certifications.*.expiry_date' => ['nullable', 'date', 'after_or_equal:certifications.*.issued_date'],
                'certifications.*.certificate_number' => ['nullable', 'string', 'max:100'],
            ]);

            return $validator->validate();
        }

        throw ValidationException::withMessages(['section' => ['Unsupported section.']]);
    }

    /**
     * Build diff array [{field, label, old_value, new_value, is_sensitive}].
     *
     * @return array<int, array<string, mixed>>
     */
    private function buildChangesDiff(EmployeeProfile $employee, string $section, array $validatedPayload): array
    {
        $current = $this->extractCurrentSectionValues($employee, $section);
        $changes = [];

        foreach ($validatedPayload as $field => $newValue) {
            if ($field === 'use_nik_as_npwp') {
                continue;
            }
            $oldValue = $current[$field] ?? null;

            if ($this->normalizeForComparison($field, $oldValue) === $this->normalizeForComparison($field, $newValue)) {
                continue;
            }

            $changes[] = [
                'field' => $field,
                'label' => self::FIELD_LABELS[$field] ?? Str::title(str_replace('_', ' ', $field)),
                'old_value' => $oldValue,
                'new_value' => $newValue,
                'is_sensitive' => in_array($field, self::SENSITIVE_FIELDS, true),
            ];
        }

        return $changes;
    }

    /**
     * Normalize values (trim, scalar types, dates, phone numbers, nested arrays) for accurate diffing.
     */
    private function normalizeForComparison(string $field, mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        if (is_array($value)) {
            $normalizedItems = array_map(function ($item) {
                if (! is_array($item)) {
                    return is_string($item) ? trim($item) : $item;
                }
                ksort($item);
                foreach ($item as $k => $v) {
                    if ($v instanceof \BackedEnum) {
                        $item[$k] = $v->value;
                    } elseif (is_bool($v)) {
                        $item[$k] = $v;
                    } elseif ($v === null || $v === '') {
                        $item[$k] = null;
                    } elseif ($k === 'phone' && is_string($v)) {
                        $item[$k] = PhoneNumberHelper::normalize($v);
                    } elseif (is_string($v)) {
                        $item[$k] = trim($v);
                    }
                }

                return $item;
            }, array_values($value));

            return (string) json_encode($normalizedItems);
        }

        if ($value instanceof \BackedEnum) {
            return strtolower(trim((string) $value->value));
        }

        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        $str = trim((string) $value);
        if ($field === 'date_of_birth' && strlen($str) >= 10) {
            return substr($str, 0, 10);
        }
        if (in_array($field, ['gender', 'marital_status', 'bank_name'], true)) {
            return strtolower($str);
        }

        return $str;
    }

    /**
     * @return array<string, mixed>
     */
    private function extractCurrentSectionValues(EmployeeProfile $employee, string $section): array
    {
        $employee->loadMissing([
            'user',
            'bankInformation',
            'familyMembers',
            'educations',
            'workExperiences',
            'certifications',
        ]);

        if ($section === ProfileChangeRequest::SECTION_PERSONAL_IDENTITY) {
            return [
                'name' => $employee->user?->name,
                'identity_number' => $employee->identity_number,
                'place_of_birth' => $employee->place_of_birth,
                'date_of_birth' => $employee->date_of_birth?->format('Y-m-d'),
                'gender' => $employee->gender instanceof \BackedEnum ? $employee->gender->value : $employee->gender,
                'marital_status' => $employee->marital_status,
                'number_of_dependents' => $employee->number_of_dependents !== null ? (int) $employee->number_of_dependents : null,
            ];
        }

        if ($section === ProfileChangeRequest::SECTION_TAX_BPJS) {
            return [
                'npwp' => $employee->npwp,
                'bpjs_health_number' => $employee->bpjs_health_number,
                'bpjs_employment_number' => $employee->bpjs_employment_number,
            ];
        }

        if ($section === ProfileChangeRequest::SECTION_BANK_INFORMATION) {
            $bank = $employee->bankInformation;

            return [
                'bank_name' => $bank?->bank_name instanceof \BackedEnum ? $bank->bank_name->value : $bank?->bank_name,
                'account_number' => $bank?->account_number,
                'account_holder_name' => $bank?->account_holder_name,
            ];
        }

        if ($section === ProfileChangeRequest::SECTION_FAMILY_MEMBERS) {
            return [
                'family_members' => $employee->familyMembers->map(fn ($f) => [
                    'name' => $f->name,
                    'relationship' => $f->relationship,
                    'date_of_birth' => $f->date_of_birth?->format('Y-m-d'),
                    'occupation' => $f->occupation,
                    'phone' => $f->phone,
                    'is_dependent' => (bool) $f->is_dependent,
                ])->values()->all(),
            ];
        }

        if ($section === ProfileChangeRequest::SECTION_EDUCATIONS) {
            return [
                'educations' => $employee->educations->map(fn ($e) => [
                    'level' => $e->level instanceof \BackedEnum ? $e->level->value : $e->level,
                    'institution' => $e->institution,
                    'major' => $e->major,
                    'start_year' => (int) $e->start_year,
                    'end_year' => $e->end_year !== null ? (int) $e->end_year : null,
                    'gpa' => $e->gpa !== null ? (float) $e->gpa : null,
                    'is_highest' => (bool) $e->is_highest,
                ])->values()->all(),
            ];
        }

        if ($section === ProfileChangeRequest::SECTION_WORK_EXPERIENCES) {
            return [
                'work_experiences' => $employee->workExperiences->map(fn ($w) => [
                    'company_name' => $w->company_name,
                    'position' => $w->position,
                    'start_month_year' => $w->start_month_year,
                    'end_month_year' => $w->end_month_year,
                    'job_description' => $w->job_description,
                    'reason_for_leaving' => $w->reason_for_leaving,
                ])->values()->all(),
            ];
        }

        if ($section === ProfileChangeRequest::SECTION_CERTIFICATIONS) {
            return [
                'certifications' => $employee->certifications->map(fn ($c) => [
                    'name' => $c->name,
                    'issuer' => $c->issuer,
                    'issued_date' => $c->issued_date?->format('Y-m-d'),
                    'expiry_date' => $c->expiry_date?->format('Y-m-d'),
                    'certificate_number' => $c->certificate_number,
                ])->values()->all(),
            ];
        }

        return [];
    }

    /**
     * Detect if any field's current DB value has drifted from the old_value snapshot.
     *
     * @return array<int, string>
     */
    private function detectConflicts(EmployeeProfile $employee, ProfileChangeRequest $changeRequest): array
    {
        $current = $this->extractCurrentSectionValues($employee, $changeRequest->section);
        $conflicts = [];

        foreach (($changeRequest->changes ?? []) as $change) {
            $field = (string) ($change['field'] ?? '');
            if ($field === '') {
                continue;
            }
            $recordedOld = $change['old_value'] ?? null;
            $actualNow = $current[$field] ?? null;

            $oldNorm = is_array($recordedOld) ? json_encode($recordedOld) : (string) ($recordedOld ?? '');
            $nowNorm = is_array($actualNow) ? json_encode($actualNow) : (string) ($actualNow ?? '');

            if ($oldNorm !== $nowNorm) {
                $conflicts[] = self::FIELD_LABELS[$field] ?? $field;
            }
        }

        return $conflicts;
    }

    /**
     * Apply validated section payload to the employee's records inside an active DB transaction.
     */
    private function applySectionPayload(EmployeeProfile $employee, string $section, array $payload): void
    {
        if ($section === ProfileChangeRequest::SECTION_PERSONAL_IDENTITY) {
            if (array_key_exists('name', $payload) && $employee->user) {
                $employee->user->update(['name' => trim((string) $payload['name'])]);
            }
            $profileFields = array_intersect_key($payload, array_flip([
                'identity_number',
                'place_of_birth',
                'date_of_birth',
                'gender',
                'marital_status',
                'number_of_dependents',
            ]));
            if (! empty($profileFields)) {
                $employee->update($profileFields);
            }

            return;
        }

        if ($section === ProfileChangeRequest::SECTION_TAX_BPJS) {
            $taxFields = array_intersect_key($payload, array_flip([
                'npwp',
                'bpjs_health_number',
                'bpjs_employment_number',
            ]));
            if (! empty($taxFields)) {
                $employee->update($taxFields);
            }

            return;
        }

        if ($section === ProfileChangeRequest::SECTION_BANK_INFORMATION) {
            // Only updates current bank_information; paid payroll records are never touched.
            $bank = $employee->bankInformation;
            $bankData = array_intersect_key($payload, array_flip([
                'bank_name',
                'account_number',
                'account_holder_name',
            ]));
            if ($bank) {
                $bank->update($bankData);
            } else {
                BankInformation::create(array_merge([
                    'employee_id' => $employee->id,
                    'bank_name' => $bankData['bank_name'] ?? 'bca',
                    'account_number' => $bankData['account_number'] ?? '',
                    'account_holder_name' => $bankData['account_holder_name'] ?? ($employee->user?->name ?? ''),
                ], $bankData));
            }

            return;
        }

        if ($section === ProfileChangeRequest::SECTION_FAMILY_MEMBERS) {
            EmployeeFamilyMember::where('employee_id', $employee->id)->delete();
            foreach (($payload['family_members'] ?? []) as $item) {
                EmployeeFamilyMember::create([
                    'employee_id' => $employee->id,
                    'name' => trim((string) $item['name']),
                    'relationship' => trim((string) $item['relationship']),
                    'date_of_birth' => ! empty($item['date_of_birth']) ? $item['date_of_birth'] : null,
                    'occupation' => ! empty($item['occupation']) ? trim((string) $item['occupation']) : null,
                    'phone' => ! empty($item['phone']) ? trim((string) $item['phone']) : null,
                    'is_dependent' => ! empty($item['is_dependent']),
                ]);
            }

            return;
        }

        if ($section === ProfileChangeRequest::SECTION_EDUCATIONS) {
            EmployeeEducation::where('employee_id', $employee->id)->delete();
            foreach (($payload['educations'] ?? []) as $item) {
                EmployeeEducation::create([
                    'employee_id' => $employee->id,
                    'level' => $item['level'],
                    'institution' => trim((string) $item['institution']),
                    'major' => ! empty($item['major']) ? trim((string) $item['major']) : null,
                    'start_year' => (int) $item['start_year'],
                    'end_year' => isset($item['end_year']) && $item['end_year'] !== null ? (int) $item['end_year'] : null,
                    'gpa' => isset($item['gpa']) && $item['gpa'] !== null ? (float) $item['gpa'] : null,
                    'is_highest' => ! empty($item['is_highest']),
                ]);
            }

            return;
        }

        if ($section === ProfileChangeRequest::SECTION_WORK_EXPERIENCES) {
            EmployeeWorkExperience::where('employee_id', $employee->id)->delete();
            foreach (($payload['work_experiences'] ?? []) as $item) {
                EmployeeWorkExperience::create([
                    'employee_id' => $employee->id,
                    'company_name' => trim((string) $item['company_name']),
                    'position' => trim((string) $item['position']),
                    'start_month_year' => $item['start_month_year'],
                    'end_month_year' => ! empty($item['end_month_year']) ? $item['end_month_year'] : null,
                    'job_description' => ! empty($item['job_description']) ? trim((string) $item['job_description']) : null,
                    'reason_for_leaving' => ! empty($item['reason_for_leaving']) ? trim((string) $item['reason_for_leaving']) : null,
                ]);
            }

            return;
        }

        if ($section === ProfileChangeRequest::SECTION_CERTIFICATIONS) {
            EmployeeCertification::where('employee_id', $employee->id)->delete();
            foreach (($payload['certifications'] ?? []) as $item) {
                EmployeeCertification::create([
                    'employee_id' => $employee->id,
                    'name' => trim((string) $item['name']),
                    'issuer' => trim((string) $item['issuer']),
                    'issued_date' => $item['issued_date'],
                    'expiry_date' => ! empty($item['expiry_date']) ? $item['expiry_date'] : null,
                    'certificate_number' => ! empty($item['certificate_number']) ? trim((string) $item['certificate_number']) : null,
                ]);
            }
        }
    }

    /**
     * Maker-checker enforcement: no user (including admin and super-admin)
     * may approve or reject their own profile change request.
     */
    private function assertNotSelfReview(User $reviewer, ProfileChangeRequest $changeRequest, ?Request $request = null): void
    {
        $changeRequest->loadMissing('employeeProfile');
        $ownerUserId = $changeRequest->employeeProfile?->user_id;

        if ((int) $reviewer->id === (int) $changeRequest->requested_by
            || ($ownerUserId !== null && (int) $reviewer->id === (int) $ownerUserId)
        ) {
            $this->auditLogger->log('profile_change_self_review_blocked', $reviewer, $request, [
                'request_id' => $changeRequest->id,
                'employee_profile_id' => $changeRequest->employee_profile_id,
                'section' => $changeRequest->section,
            ], 403);

            throw new HttpException(403, 'You cannot review your own change request.');
        }
    }

    private function requireEmployeeProfile(User $user): EmployeeProfile
    {
        $employee = $user->employeeProfile;
        if (! $employee) {
            throw new HttpException(404, 'Employee profile not found for your account.');
        }

        return $employee;
    }

    private function notifyReviewersOfNewRequest(ProfileChangeRequest $changeRequest): void
    {
        try {
            $reviewers = User::where('is_active', true)
                ->whereHas('roles', fn ($q) => $q->whereIn('name', ['super-admin', 'admin', 'hr']))
                ->where('id', '!=', $changeRequest->requested_by)
                ->get();

            $empName = $changeRequest->employeeProfile?->user?->name ?? 'An employee';
            $sectionLabel = Str::title(str_replace('_', ' ', $changeRequest->section));

            foreach ($reviewers as $reviewer) {
                $reviewer->notify(new ProfileChangeStatusNotification([
                    'type' => 'profile_change_requested',
                    'title' => 'New Profile Change Request',
                    'message' => "{$empName} submitted a profile change request ({$sectionLabel}).",
                    'route_name' => 'admin.profile-change-requests',
                    'route_params' => ['id' => $changeRequest->id],
                    'request_id' => $changeRequest->id,
                ]));
            }
        } catch (\Throwable) {
            // Never fail request creation if notification delivery throws
        }
    }

    private function notifyEmployeeOfReview(ProfileChangeRequest $changeRequest, bool $approved): void
    {
        try {
            $targetUser = $changeRequest->requester;
            if (! $targetUser) {
                return;
            }
            $sectionLabel = Str::title(str_replace('_', ' ', $changeRequest->section));
            $message = $approved
                ? "Your profile change request ({$sectionLabel}) has been approved."
                : "Your profile change request ({$sectionLabel}) was rejected: {$changeRequest->review_note}";

            $targetUser->notify(new ProfileChangeStatusNotification([
                'type' => $approved ? 'profile_change_approved' : 'profile_change_rejected',
                'title' => $approved ? 'Profile Change Approved' : 'Profile Change Rejected',
                'message' => $message,
                'route_name' => 'employee.profile',
                'route_params' => null,
                'request_id' => $changeRequest->id,
                'review_note' => $changeRequest->review_note,
            ]));
        } catch (\Throwable) {
            // Never fail review flow if notification delivery throws
        }
    }
}
