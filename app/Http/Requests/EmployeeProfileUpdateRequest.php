<?php

namespace App\Http\Requests;

use App\Enums\AccountType;
use App\Enums\BankName;
use App\Enums\Department;
use App\Enums\EducationLevel;
use App\Enums\EmploymentType;
use App\Enums\Gender;
use App\Enums\JobStatus;
use App\Enums\SkillLevel;
use App\Enums\WorkLocation;
use App\Models\EmployeeProfile;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class EmployeeProfileUpdateRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        // Sensitive fields left blank/null on update mean "keep existing value" (never wipe to null).
        // Masked values containing '*' are NOT stripped here so validation rejects them with 422.
        $sensitiveFields = ['identity_number', 'npwp', 'bpjs_health_number', 'bpjs_employment_number', 'account_number'];
        $input = $this->all();
        $sensitiveModified = false;
        foreach ($sensitiveFields as $field) {
            if (array_key_exists($field, $input)) {
                $val = $input[$field];
                if ($val === null || (is_string($val) && trim($val) === '')) {
                    unset($input[$field]);
                    $sensitiveModified = true;
                }
            }
        }
        if ($sensitiveModified) {
            $this->replace($input);
        }

        // Convert empty strings on nullable/optional fields to null (FormData safety)
        $nullableFields = [
            'marital_status',
            'hobby', 'domicile_address', 'nationality', 'religion', 'blood_type',
            'preferred_language', 'additional_notes', 'team_id', 'department_id',
            'department', 'store_id', 'years_experience', 'vendor_name',
            'skill_level', 'bank_branch', 'account_type', 'end_date',
        ];
        $cleaned = [];
        foreach ($nullableFields as $field) {
            if ($this->has($field) && is_string($this->input($field)) && trim($this->input($field)) === '') {
                $cleaned[$field] = null;
            }
        }
        if ($cleaned !== []) {
            $this->merge($cleaned);
        }

        if (is_string($this->input('npwp')) && trim($this->input('npwp')) !== '') {
            $cleanNpwp = preg_replace('/[\.\-\s]/', '', $this->input('npwp'));
            $this->merge(['npwp' => $cleanNpwp]);
        }

        if (is_array($this->input('work_experiences'))) {
            $normalizedExp = array_map(function ($exp) {
                if (! is_array($exp)) {
                    return $exp;
                }
                foreach (['end_month_year', 'job_description', 'reason_for_leaving'] as $k) {
                    if (array_key_exists($k, $exp) && is_string($exp[$k]) && trim($exp[$k]) === '') {
                        $exp[$k] = null;
                    }
                }

                return $exp;
            }, $this->input('work_experiences'));
            $this->merge(['work_experiences' => $normalizedExp]);
        }

        if (is_array($this->input('family_members'))) {
            $normalizedFamily = array_map(function ($member) {
                if (! is_array($member)) {
                    return $member;
                }
                $member['is_dependent'] = array_key_exists('is_dependent', $member)
                    ? filter_var($member['is_dependent'], FILTER_VALIDATE_BOOLEAN)
                    : false;

                return $member;
            }, $this->input('family_members'));
            $this->merge(['family_members' => $normalizedFamily]);
        }

        if (is_array($this->input('educations'))) {
            $normalized = array_map(function ($edu) {
                if (! is_array($edu)) {
                    return $edu;
                }
                if (array_key_exists('end_year', $edu) && ($edu['end_year'] === '' || $edu['end_year'] === null)) {
                    $edu['end_year'] = null;
                }
                if (array_key_exists('gpa', $edu) && ($edu['gpa'] === '' || $edu['gpa'] === null)) {
                    $edu['gpa'] = null;
                }
                if (array_key_exists('is_highest', $edu)) {
                    $edu['is_highest'] = filter_var($edu['is_highest'], FILTER_VALIDATE_BOOLEAN);
                } else {
                    $edu['is_highest'] = false;
                }

                return $edu;
            }, $this->input('educations'));

            $this->merge(['educations' => $normalized]);
        }

        if ($this->has('phone') && is_string($this->input('phone')) && trim($this->input('phone')) !== '') {
            $this->merge(['phone' => \App\Helpers\PhoneNumberHelper::normalize($this->input('phone'))]);
        }

        if (is_array($this->input('emergency_contacts'))) {
            $this->merge([
                'emergency_contacts' => \App\Helpers\PhoneNumberHelper::normalizeNestedPhones($this->input('emergency_contacts')),
            ]);
        }

        if (is_array($this->input('family_members'))) {
            $this->merge([
                'family_members' => \App\Helpers\PhoneNumberHelper::normalizeNestedPhones($this->input('family_members')),
            ]);
        }

        if ($this->has('bank_name') && is_string($this->input('bank_name'))) {
            $trimmed = strtolower(trim($this->input('bank_name')));
            if ($trimmed !== '') {
                $this->merge(['bank_name' => $trimmed]);
            }
        }
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $employeeId = $this->route('employee');
        $employee = EmployeeProfile::with('bankInformation')->find($employeeId);
        $userId = $employee?->user_id;
        $bankId = $employee?->bankInformation?->id;
        $existingBankRaw = $employee?->bankInformation?->bank_name;
        $existingBankName = strtolower(trim((string) ($existingBankRaw instanceof \BackedEnum ? $existingBankRaw->value : ($existingBankRaw ?? ''))));
        $currentYear = (int) date('Y');
        $maxBirthDate = now()->subYears(15)->format('Y-m-d');

        return [
            // User fields
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'email' => ['sometimes', 'required', 'email', Rule::unique('users', 'email')->ignore($userId)],
            'password' => ['sometimes', 'required', 'string', 'min:8'],
            'profile_photo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048', new \App\Rules\SafeImageFile],
            'roles' => ['sometimes', 'required', 'array'],
            'roles.*' => [
                'required',
                'string',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if (in_array(strtolower(trim((string) $value)), ['super-admin', 'security'], true)) {
                        $fail('The selected role is hidden and cannot be assigned.');
                    }
                },
                Rule::exists('roles', 'name')->where('guard_name', 'sanctum'),
            ],

            // Employee Profile fields
            'code' => ['sometimes', 'required', 'string', 'max:50', Rule::unique('employee_profiles', 'code')->ignore($employeeId)],
            'identity_number' => ['sometimes', 'required', 'string', 'max:20', 'not_regex:/\*/', Rule::unique('employee_profiles', 'identity_number')->ignore($employeeId)],
            'npwp' => ['nullable', 'string', 'not_regex:/\*/', 'regex:/^\d{15,16}$/'],
            'bpjs_health_number' => ['nullable', 'string', 'max:30', 'not_regex:/\*/'],
            'bpjs_employment_number' => ['nullable', 'string', 'max:30', 'not_regex:/\*/'],
            'phone' => ['sometimes', 'required', 'string', 'max:20', 'regex:'.\App\Helpers\PhoneNumberHelper::INDONESIAN_MOBILE_REGEX],
            'date_of_birth' => ['sometimes', 'required', 'date', 'before:today', 'before_or_equal:'.$maxBirthDate],
            'gender' => ['sometimes', 'required', 'string', 'in:'.implode(',', array_column(Gender::cases(), 'value'))],
            'marital_status' => ['nullable', 'string', 'in:single,married,divorced,widowed'],
            'number_of_dependents' => ['nullable', 'integer', 'min:0', 'max:3'],
            'hobby' => ['nullable', 'string', 'max:255'],
            'place_of_birth' => ['sometimes', 'required', 'string', 'max:100'],
            'address' => ['sometimes', 'required', 'string'],
            'domicile_address' => ['nullable', 'string'],
            'city' => ['sometimes', 'required', 'string', 'max:100'],
            'postal_code' => ['sometimes', 'required', 'string', 'max:10'],
            'nationality' => ['nullable', 'string', 'max:100'],
            'religion' => ['nullable', 'string', 'max:50'],
            'blood_type' => ['nullable', 'string', 'in:A,B,AB,O'],
            'preferred_language' => ['nullable', 'string', 'max:50'],
            'additional_notes' => ['nullable', 'string'],

            // Family Members fields (optional array)
            'family_members' => ['nullable', 'array'],
            'family_members.*.id' => ['nullable', 'integer', 'exists:employee_family_members,id'],
            'family_members.*.name' => ['required', 'string', 'max:255'],
            'family_members.*.relationship' => ['required', 'string', 'in:spouse,child,parent,sibling'],
            'family_members.*.date_of_birth' => ['nullable', 'date'],
            'family_members.*.occupation' => ['nullable', 'string', 'max:255'],
            'family_members.*.phone' => ['nullable', 'string', 'max:20', 'regex:'.\App\Helpers\PhoneNumberHelper::INDONESIAN_MOBILE_REGEX],
            'family_members.*.is_dependent' => ['nullable', 'boolean'],

            // Certifications fields (optional array)
            'certifications' => ['nullable', 'array'],
            'certifications.*.id' => ['nullable', 'integer', 'exists:employee_certifications,id'],
            'certifications.*.name' => ['required', 'string', 'max:255'],
            'certifications.*.issuer' => ['required', 'string', 'max:255'],
            'certifications.*.issued_date' => ['required', 'date'],
            'certifications.*.expiry_date' => ['nullable', 'date', 'after_or_equal:certifications.*.issued_date'],
            'certifications.*.certificate_number' => ['nullable', 'string', 'max:100'],

            // Job Information fields
            'job_title' => ['sometimes', 'required', 'string', 'max:255'],
            'store_id' => ['nullable', 'exists:stores,id'],
            'years_experience' => ['nullable', 'integer', 'min:0'],
            'status' => ['sometimes', 'required', 'string', 'in:'.implode(',', array_column(JobStatus::cases(), 'value'))],
            'employment_type' => ['sometimes', 'required', 'string', 'in:'.implode(',', array_column(EmploymentType::cases(), 'value'))],
            'vendor_name' => ['required_if:employment_type,vendor', 'nullable', 'string', 'max:255'],
            'work_location' => ['sometimes', 'required', 'string', 'in:'.implode(',', array_column(WorkLocation::cases(), 'value'))],
            'start_date' => ['sometimes', 'required', 'date'],
            'end_date' => ['required_if:status,resigned', 'nullable', 'date'],
            'monthly_salary' => ['sometimes', 'required', 'numeric', 'min:0', 'max:1000000000'],
            'skill_level' => ['nullable', 'string', 'in:'.implode(',', array_column(SkillLevel::cases(), 'value'))],

            // Work Experience History fields (optional array)
            'work_experiences' => ['nullable', 'array'],
            'work_experiences.*.id' => ['nullable', 'integer', 'exists:employee_work_experiences,id'],
            'work_experiences.*.company_name' => ['required', 'string', 'max:255'],
            'work_experiences.*.position' => ['required', 'string', 'max:255'],
            'work_experiences.*.start_month_year' => ['required', 'string', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'work_experiences.*.end_month_year' => ['nullable', 'string', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'work_experiences.*.job_description' => ['nullable', 'string', 'max:2000'],
            'work_experiences.*.reason_for_leaving' => ['nullable', 'string', 'max:500'],

            // Bank Information fields (BCA only for new/changed bank; preserve legacy non-BCA if unchanged)
            'bank_name' => [
                'sometimes',
                'required',
                'string',
                function (string $attribute, mixed $value, \Closure $fail) use ($existingBankName): void {
                    $normalized = strtolower(trim((string) $value));
                    if ($normalized === BankName::BCA->value) {
                        return;
                    }
                    if ($existingBankName !== '' && $normalized === $existingBankName) {
                        return;
                    }
                    $fail('Only BCA bank accounts are supported.');
                },
            ],
            'account_number' => ['sometimes', 'required', 'string', 'not_regex:/\*/', 'regex:/^\d{10}$/', Rule::unique('bank_information', 'account_number')->ignore($bankId)],
            'account_holder_name' => ['sometimes', 'required', 'string', 'max:255'],
            'bank_branch' => ['nullable', 'string', 'max:255'],
            'account_type' => ['nullable', 'string', 'in:'.implode(',', array_column(AccountType::cases(), 'value'))],

            // Education History fields (array)
            'educations' => ['sometimes', 'required', 'array', 'min:1'],
            'educations.*.id' => ['nullable', 'integer', 'exists:employee_educations,id'],
            'educations.*.level' => ['required', 'string', 'in:'.implode(',', array_column(EducationLevel::cases(), 'value'))],
            'educations.*.institution' => ['required', 'string', 'max:255'],
            'educations.*.major' => ['nullable', 'string', 'max:255'],
            'educations.*.start_year' => ['required', 'integer', 'min:1950', "max:{$currentYear}"],
            'educations.*.end_year' => ['nullable', 'integer', 'min:1950', "max:{$currentYear}", 'gte:educations.*.start_year'],
            'educations.*.gpa' => ['nullable', 'numeric', 'min:0', 'max:4'],
            'educations.*.is_highest' => ['required', 'boolean'],

            // Emergency Contacts fields (array)
            'emergency_contacts' => ['sometimes', 'required', 'array', 'min:1'],
            'emergency_contacts.*.id' => ['nullable', 'integer', 'exists:emergency_contacts,id'],
            'emergency_contacts.*.full_name' => ['sometimes', 'string', 'max:255'],
            'emergency_contacts.*.relationship' => ['sometimes', 'string', 'max:100'],
            'emergency_contacts.*.phone' => ['sometimes', 'string', 'max:20', 'regex:'.\App\Helpers\PhoneNumberHelper::INDONESIAN_MOBILE_REGEX],
            'emergency_contacts.*.email' => ['nullable', 'email', 'max:255'],
        ];
    }

    public function attributes()
    {
        return [
            // User attributes
            'name' => 'Name',
            'email' => 'Email',
            'password' => 'Password',
            'user_profile_photo' => 'User Profile Photo',

            // Employee Profile attributes
            'code' => 'Employee Code',
            'identity_number' => 'Identity Number',
            'phone' => 'Phone Number',
            'date_of_birth' => 'Date of Birth',
            'gender' => 'Gender',
            'hobby' => 'Hobby',
            'place_of_birth' => 'Place of Birth',
            'address' => 'Address',
            'city' => 'City',
            'postal_code' => 'Postal Code',
            'profile_photo' => 'Profile Photo',
            'preferred_language' => 'Preferred Language',
            'additional_notes' => 'Additional Notes',

            // Job Information attributes
            'job_title' => 'Job Title',
            'team' => 'Team',
            'years_experience' => 'Years of Experience',
            'status' => 'Job Status',
            'employment_type' => 'Employment Type',
            'work_location' => 'Work Location',
            'start_date' => 'Start Date',
            'monthly_salary' => 'Monthly Salary',
            'skill_level' => 'Skill Level',

            // Bank Information attributes
            'bank_name' => 'Bank Name',
            'account_number' => 'Account Number',
            'account_holder_name' => 'Account Holder Name',
            'bank_branch' => 'Bank Branch',
            'account_type' => 'Account Type',

            // Emergency Contacts attributes
            'emergency_contacts' => 'Emergency Contacts',
            'emergency_contacts.*.full_name' => 'Full Name',
            'emergency_contacts.*.relationship' => 'Relationship',
            'emergency_contacts.*.phone' => 'Phone Number',
            'emergency_contacts.*.email' => 'Email',

            // Education attributes
            'educations' => 'Education History',
            'educations.*.level' => 'Education Level',
            'educations.*.institution' => 'Institution',
            'educations.*.major' => 'Major',
            'educations.*.start_year' => 'Start Year',
            'educations.*.end_year' => 'End Year',
            'educations.*.gpa' => 'GPA',
            'educations.*.is_highest' => 'Highest Education',

            // Work Experience attributes
            'work_experiences' => 'Work Experience',
            'work_experiences.*.company_name' => 'Company Name',
            'work_experiences.*.position' => 'Position',
            'work_experiences.*.start_month_year' => 'Start Month & Year',
            'work_experiences.*.end_month_year' => 'End Month & Year',
            'work_experiences.*.job_description' => 'Job Description',
            'work_experiences.*.reason_for_leaving' => 'Reason for Leaving',
        ];
    }

    public function messages(): array
    {
        return [
            'work_experiences.*.company_name.required' => 'Company name is required.',
            'work_experiences.*.position.required' => 'Position is required.',
            'work_experiences.*.start_month_year.required' => 'Start month & year is required.',
            'work_experiences.*.start_month_year.regex' => 'Start month & year format is invalid. Use YYYY-MM.',
            'work_experiences.*.end_month_year.regex' => 'End month & year format is invalid. Use YYYY-MM.',
            'monthly_salary.max' => 'Monthly salary cannot exceed Rp 1,000,000,000.',
            'monthly_salary.min' => 'Monthly salary must be at least 0.',
            'phone.regex' => \App\Helpers\PhoneNumberHelper::VALIDATION_MESSAGE,
            'emergency_contacts.*.phone.regex' => 'Emergency contact '.\App\Helpers\PhoneNumberHelper::VALIDATION_MESSAGE,
            'family_members.*.phone.regex' => 'Family member '.\App\Helpers\PhoneNumberHelper::VALIDATION_MESSAGE,
            'date_of_birth.before' => 'Date of birth cannot be in the future.',
            'date_of_birth.before_or_equal' => 'Employee must be at least 15 years old.',
            'identity_number.not_regex' => 'Identity Number cannot contain masking characters (*). Please enter the full value or leave unchanged.',
            'npwp.not_regex' => 'NPWP cannot contain masking characters (*). Please enter the full value or leave unchanged.',
            'bpjs_health_number.not_regex' => 'BPJS Health Number cannot contain masking characters (*). Please enter the full value or leave unchanged.',
            'bpjs_employment_number.not_regex' => 'BPJS Employment Number cannot contain masking characters (*). Please enter the full value or leave unchanged.',
            'account_number.not_regex' => 'Account Number cannot contain masking characters (*). Please enter the full value or leave unchanged.',
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            $educations = $this->input('educations');
            if ($this->has('educations') && is_array($educations) && count($educations) > 0) {
                $highestCount = count(array_filter($educations, fn ($e) => is_array($e) && ! empty($e['is_highest'])));
                if ($highestCount !== 1) {
                    $validator->errors()->add('educations', 'Exactly one education entry must be marked as the highest education.');
                }
            }

            $workExperiences = $this->input('work_experiences');
            if ($this->has('work_experiences') && is_array($workExperiences)) {
                $currentYm = date('Y-m');
                $ymRegex = '/^\d{4}-(0[1-9]|1[0-2])$/';

                foreach ($workExperiences as $idx => $exp) {
                    if (! is_array($exp)) {
                        continue;
                    }
                    $start = isset($exp['start_month_year']) ? trim((string) $exp['start_month_year']) : '';
                    $end = isset($exp['end_month_year']) ? trim((string) $exp['end_month_year']) : '';

                    if ($start !== '' && preg_match($ymRegex, $start) && $start > $currentYm) {
                        $validator->errors()->add(
                            "work_experiences.{$idx}.start_month_year",
                            'Start month & year cannot be in the future.'
                        );
                    }

                    if ($end !== '' && preg_match($ymRegex, $end)) {
                        if ($end > $currentYm) {
                            $validator->errors()->add(
                                "work_experiences.{$idx}.end_month_year",
                                'End month & year cannot be in the future.'
                            );
                        }
                        if ($start !== '' && preg_match($ymRegex, $start) && $end < $start) {
                            $validator->errors()->add(
                                "work_experiences.{$idx}.end_month_year",
                                'End month & year must be after or equal to the start date.'
                            );
                        }
                    }
                }
            }
            $employeeId = $this->route('employee');
            $employee = $employeeId ? EmployeeProfile::with(['user.roles', 'jobInformation'])->find($employeeId) : null;
            $effectiveRoles = $this->has('roles')
                ? array_map(fn ($r) => strtolower((string) $r), (array) $this->input('roles', []))
                : ($employee?->user?->roles?->pluck('name')->map(fn ($r) => strtolower((string) $r))->all() ?? []);
            $effectiveStoreId = $this->has('store_id')
                ? $this->input('store_id')
                : $employee?->jobInformation?->store_id;

            if (! empty(array_intersect($effectiveRoles, ['hr', 'finance'])) && $effectiveStoreId) {
                $store = \App\Models\Store::find($effectiveStoreId);
                if ($store && $store->type !== \App\Models\Store::TYPE_HEAD_OFFICE) {
                    $field = ($this->has('store_id') && ! $this->has('roles')) ? 'store_id' : 'roles';
                    $validator->errors()->add($field, 'HR and Finance roles can only be assigned to Head Office employees.');
                }
            }
        });
    }
}
