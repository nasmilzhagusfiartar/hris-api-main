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
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class EmployeeProfileStoreRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        // Convert empty strings on nullable/optional fields to null (FormData safety)
        $nullableFields = [
            'npwp', 'bpjs_health_number', 'bpjs_employment_number', 'marital_status',
            'hobby', 'domicile_address', 'nationality', 'religion', 'blood_type',
            'preferred_language', 'additional_notes', 'team_id', 'department_id',
            'department', 'store_id', 'years_experience', 'vendor_name',
            'skill_level', 'bank_branch', 'account_type',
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

        // Default & normalize bank_name to BCA
        if (! $this->has('bank_name') || trim((string) $this->input('bank_name')) === '') {
            $this->merge(['bank_name' => BankName::BCA->value]);
        } elseif (is_string($this->input('bank_name'))) {
            $this->merge(['bank_name' => strtolower(trim($this->input('bank_name')))]);
        }
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $currentYear = (int) date('Y');
        $maxBirthDate = now()->subYears(15)->format('Y-m-d');

        return [
            // User fields
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8'],
            'profile_photo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048', new \App\Rules\SafeImageFile],
            'roles' => ['required', 'array'],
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
            'identity_number' => ['required', 'string', 'max:20', 'unique:employee_profiles,identity_number'],
            'npwp' => ['nullable', 'string', 'regex:/^\d{15,16}$/'],
            'bpjs_health_number' => ['nullable', 'string', 'max:30'],
            'bpjs_employment_number' => ['nullable', 'string', 'max:30'],
            'phone' => ['required', 'string', 'max:20', 'regex:'.\App\Helpers\PhoneNumberHelper::INDONESIAN_MOBILE_REGEX],
            'date_of_birth' => ['required', 'date', 'before:today', 'before_or_equal:'.$maxBirthDate],
            'gender' => ['required', 'string', 'in:'.implode(',', array_column(Gender::cases(), 'value'))],
            'marital_status' => ['nullable', 'string', 'in:single,married,divorced,widowed'],
            'number_of_dependents' => ['nullable', 'integer', 'min:0', 'max:3'],
            'hobby' => ['nullable', 'string', 'max:255'],
            'place_of_birth' => ['required', 'string', 'max:100'],
            'address' => ['required', 'string'],
            'domicile_address' => ['nullable', 'string'],
            'city' => ['required', 'string', 'max:100'],
            'postal_code' => ['required', 'string', 'max:10'],
            'nationality' => ['nullable', 'string', 'max:100'],
            'religion' => ['nullable', 'string', 'max:50'],
            'blood_type' => ['nullable', 'string', 'in:A,B,AB,O'],
            'preferred_language' => ['nullable', 'string', 'max:50'],
            'additional_notes' => ['nullable', 'string'],

            // Family Members fields (optional array)
            'family_members' => ['nullable', 'array'],
            'family_members.*.name' => ['required', 'string', 'max:255'],
            'family_members.*.relationship' => ['required', 'string', 'in:spouse,child,parent,sibling'],
            'family_members.*.date_of_birth' => ['nullable', 'date'],
            'family_members.*.occupation' => ['nullable', 'string', 'max:255'],
            'family_members.*.phone' => ['nullable', 'string', 'max:20', 'regex:'.\App\Helpers\PhoneNumberHelper::INDONESIAN_MOBILE_REGEX],
            'family_members.*.is_dependent' => ['nullable', 'boolean'],

            // Certifications fields (optional array)
            'certifications' => ['nullable', 'array'],
            'certifications.*.name' => ['required', 'string', 'max:255'],
            'certifications.*.issuer' => ['required', 'string', 'max:255'],
            'certifications.*.issued_date' => ['required', 'date'],
            'certifications.*.expiry_date' => ['nullable', 'date', 'after_or_equal:certifications.*.issued_date'],
            'certifications.*.certificate_number' => ['nullable', 'string', 'max:100'],

            // Job Information fields
            'job_title' => ['required', 'string', 'max:255'],
            'store_id' => ['nullable', 'exists:stores,id'],
            'years_experience' => ['nullable', 'integer', 'min:0'],
            'status' => ['required', 'string', 'in:'.implode(',', array_column(JobStatus::cases(), 'value'))],
            'employment_type' => ['required', 'string', 'in:'.implode(',', array_column(EmploymentType::cases(), 'value'))],
            'vendor_name' => ['required_if:employment_type,vendor', 'nullable', 'string', 'max:255'],
            'work_location' => ['required', 'string', 'in:'.implode(',', array_column(WorkLocation::cases(), 'value'))],
            'start_date' => ['required', 'date'],
            'monthly_salary' => ['required', 'numeric', 'min:0', 'max:1000000000'],
            'skill_level' => ['nullable', 'string', 'in:'.implode(',', array_column(SkillLevel::cases(), 'value'))],

            // Work Experience History fields (optional array)
            'work_experiences' => ['nullable', 'array'],
            'work_experiences.*.company_name' => ['required', 'string', 'max:255'],
            'work_experiences.*.position' => ['required', 'string', 'max:255'],
            'work_experiences.*.start_month_year' => ['required', 'string', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'work_experiences.*.end_month_year' => ['nullable', 'string', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'work_experiences.*.job_description' => ['nullable', 'string', 'max:2000'],
            'work_experiences.*.reason_for_leaving' => ['nullable', 'string', 'max:500'],

            // Bank Information fields (BCA only, 10 numeric digits)
            'bank_name' => ['required', 'string', 'in:'.BankName::BCA->value],
            'account_number' => ['required', 'string', 'regex:/^\d{10}$/', Rule::unique('bank_information', 'account_number')],
            'account_holder_name' => ['required', 'string', 'max:255'],
            'bank_branch' => ['nullable', 'string', 'max:255'],
            'account_type' => ['nullable', 'string', 'in:'.implode(',', array_column(AccountType::cases(), 'value'))],

            // Education History fields (array)
            'educations' => ['required', 'array', 'min:1'],
            'educations.*.level' => ['required', 'string', 'in:'.implode(',', array_column(EducationLevel::cases(), 'value'))],
            'educations.*.institution' => ['required', 'string', 'max:255'],
            'educations.*.major' => ['nullable', 'string', 'max:255'],
            'educations.*.start_year' => ['required', 'integer', 'min:1950', "max:{$currentYear}"],
            'educations.*.end_year' => ['nullable', 'integer', 'min:1950', "max:{$currentYear}", 'gte:educations.*.start_year'],
            'educations.*.gpa' => ['nullable', 'numeric', 'min:0', 'max:4'],
            'educations.*.is_highest' => ['required', 'boolean'],

            // Emergency Contacts fields (array)
            'emergency_contacts' => ['required', 'array', 'min:1'],
            'emergency_contacts.*.full_name' => ['required', 'string', 'max:255'],
            'emergency_contacts.*.relationship' => ['required', 'string', 'max:100'],
            'emergency_contacts.*.phone' => ['required', 'string', 'max:20', 'regex:'.\App\Helpers\PhoneNumberHelper::INDONESIAN_MOBILE_REGEX],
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
            'identity_number' => 'Identity Number (NIK)',
            'npwp' => 'NPWP',
            'bpjs_health_number' => 'BPJS Health Number',
            'bpjs_employment_number' => 'BPJS Employment Number',
            'marital_status' => 'Marital Status',
            'number_of_dependents' => 'Number of Dependents',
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
            'team_id' => 'Team',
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
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            $educations = $this->input('educations');
            if (is_array($educations) && count($educations) > 0) {
                $highestCount = count(array_filter($educations, fn ($e) => is_array($e) && ! empty($e['is_highest'])));
                if ($highestCount !== 1) {
                    $validator->errors()->add('educations', 'Exactly one education entry must be marked as the highest education.');
                }
            }

            $workExperiences = $this->input('work_experiences');
            if (is_array($workExperiences)) {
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
            $roles = array_map(fn ($r) => strtolower((string) $r), (array) $this->input('roles', []));
            $hasHoOnlyRole = ! empty(array_intersect($roles, ['hr', 'finance']));
            $storeId = $this->input('store_id');
            if ($hasHoOnlyRole && $storeId) {
                $store = \App\Models\Store::find($storeId);
                if ($store && $store->type !== \App\Models\Store::TYPE_HEAD_OFFICE) {
                    $validator->errors()->add('roles', 'HR and Finance roles can only be assigned to Head Office employees.');
                }
            }
        });
    }
}
