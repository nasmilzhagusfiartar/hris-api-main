<?php

namespace App\DTOs;

use App\Models\EmployeeProfile;

class EmployeeProfileDto
{
    public function __construct(
        public readonly string $user_id,
        public readonly string $code,
        public readonly string $identity_number,
        public readonly ?string $npwp,
        public readonly ?string $bpjs_health_number,
        public readonly ?string $bpjs_employment_number,
        public readonly string $phone,
        public readonly string $date_of_birth,
        public readonly string $gender,
        public readonly ?string $marital_status,
        public readonly int $number_of_dependents,
        public readonly ?string $tax_status,
        public readonly ?string $hobby,
        public readonly string $place_of_birth,
        public readonly string $address,
        public readonly ?string $domicile_address,
        public readonly string $city,
        public readonly string $postal_code,
        public readonly string $nationality,
        public readonly ?string $religion,
        public readonly ?string $blood_type,
        public readonly ?string $profile_photo,
        public readonly ?string $preferred_language,
        public readonly ?string $additional_notes,
        // Job Information
        public readonly string $job_title,
        public readonly ?int $team_id,
        public readonly int $years_experience,
        public readonly string $status,
        public readonly string $employment_type,
        public readonly string $work_location,
        public readonly string $start_date,
        public readonly float $monthly_salary,
        public readonly string $skill_level,
        // Bank Information
        public readonly string $bank_name,
        public readonly string $account_number,
        public readonly string $account_holder_name,
        public readonly ?string $bank_branch,
        public readonly ?string $account_type = null,
        // Emergency Contacts
        public readonly array $emergency_contacts = [],
    ) {}

    public function toArray(): array
    {
        return [
            'user_id' => $this->user_id,
            'code' => $this->code,
            'identity_number' => $this->identity_number,
            'npwp' => $this->npwp,
            'bpjs_health_number' => $this->bpjs_health_number,
            'bpjs_employment_number' => $this->bpjs_employment_number,
            'phone' => $this->phone,
            'date_of_birth' => $this->date_of_birth,
            'gender' => $this->gender,
            'marital_status' => $this->marital_status,
            'number_of_dependents' => $this->number_of_dependents,
            'tax_status' => $this->tax_status,
            'hobby' => $this->hobby,
            'place_of_birth' => $this->place_of_birth,
            'address' => $this->address,
            'domicile_address' => $this->domicile_address,
            'city' => $this->city,
            'postal_code' => $this->postal_code,
            'nationality' => $this->nationality,
            'religion' => $this->religion,
            'blood_type' => $this->blood_type,
            'profile_photo' => $this->profile_photo,
            'preferred_language' => $this->preferred_language,
            'additional_notes' => $this->additional_notes,
            // Job Information
            'job_title' => $this->job_title,
            'team_id' => $this->team_id,
            'years_experience' => $this->years_experience,
            'status' => $this->status,
            'employment_type' => $this->employment_type,
            'work_location' => $this->work_location,
            'start_date' => $this->start_date,
            'monthly_salary' => $this->monthly_salary,
            'skill_level' => $this->skill_level,
            // Bank Information
            'bank_name' => $this->bank_name,
            'account_number' => $this->account_number,
            'account_holder_name' => $this->account_holder_name,
            'bank_branch' => $this->bank_branch,
            'account_type' => $this->account_type,
            // Emergency Contacts
            'emergency_contacts' => $this->emergency_contacts,
        ];
    }

    public static function fromArray(array $data): self
    {
        $maritalStatus = isset($data['marital_status']) && $data['marital_status'] !== '' ? (string) $data['marital_status'] : null;
        $dependents = max(0, min(3, (int) ($data['number_of_dependents'] ?? 0)));
        $taxStatus = EmployeeProfile::computeTaxStatus($maritalStatus, $dependents);

        return new self(
            user_id: $data['user_id'],
            code: $data['code'],
            identity_number: $data['identity_number'],
            npwp: isset($data['npwp']) && $data['npwp'] !== '' ? (string) $data['npwp'] : null,
            bpjs_health_number: isset($data['bpjs_health_number']) && $data['bpjs_health_number'] !== '' ? (string) $data['bpjs_health_number'] : null,
            bpjs_employment_number: isset($data['bpjs_employment_number']) && $data['bpjs_employment_number'] !== '' ? (string) $data['bpjs_employment_number'] : null,
            phone: $data['phone'],
            date_of_birth: $data['date_of_birth'],
            gender: $data['gender'],
            marital_status: $maritalStatus,
            number_of_dependents: $dependents,
            tax_status: $taxStatus,
            hobby: $data['hobby'] ?? null,
            place_of_birth: $data['place_of_birth'],
            address: $data['address'],
            domicile_address: isset($data['domicile_address']) && $data['domicile_address'] !== '' ? (string) $data['domicile_address'] : null,
            city: $data['city'],
            postal_code: $data['postal_code'],
            nationality: isset($data['nationality']) && trim((string) $data['nationality']) !== '' ? trim((string) $data['nationality']) : 'Indonesia',
            religion: isset($data['religion']) && $data['religion'] !== '' ? (string) $data['religion'] : null,
            blood_type: isset($data['blood_type']) && $data['blood_type'] !== '' ? (string) $data['blood_type'] : null,
            profile_photo: $data['profile_photo'] ?? null,
            preferred_language: $data['preferred_language'] ?? null,
            additional_notes: $data['additional_notes'] ?? null,
            // Job Information
            job_title: $data['job_title'],
            team_id: $data['team_id'] ?? null,
            years_experience: (int) ($data['years_experience'] ?? 0),
            status: $data['status'],
            employment_type: $data['employment_type'],
            work_location: $data['work_location'],
            start_date: $data['start_date'],
            monthly_salary: (float) $data['monthly_salary'],
            skill_level: (string) ($data['skill_level'] ?? 'beginner'),
            // Bank Information
            bank_name: $data['bank_name'],
            account_number: $data['account_number'],
            account_holder_name: $data['account_holder_name'],
            bank_branch: $data['bank_branch'] ?? null,
            account_type: $data['account_type'] ?? null,
            // Emergency Contacts
            emergency_contacts: $data['emergency_contacts'] ?? [],
        );
    }

    public static function fromArrayForUpdate(array $data, EmployeeProfile $existingProfile): self
    {
        $maritalStatus = array_key_exists('marital_status', $data)
            ? ($data['marital_status'] !== '' ? $data['marital_status'] : null)
            : $existingProfile->marital_status;

        $dependents = array_key_exists('number_of_dependents', $data)
            ? max(0, min(3, (int) ($data['number_of_dependents'] ?? 0)))
            : (int) ($existingProfile->number_of_dependents ?? 0);

        $taxStatus = EmployeeProfile::computeTaxStatus($maritalStatus, $dependents);

        return new self(
            user_id: $data['user_id'] ?? $existingProfile->user_id,
            code: $data['code'] ?? $existingProfile->code ?? '',
            identity_number: (isset($data['identity_number']) && trim((string) $data['identity_number']) !== '') ? trim((string) $data['identity_number']) : $existingProfile->identity_number,
            npwp: (isset($data['npwp']) && trim((string) $data['npwp']) !== '') ? trim((string) $data['npwp']) : $existingProfile->npwp,
            bpjs_health_number: (isset($data['bpjs_health_number']) && trim((string) $data['bpjs_health_number']) !== '') ? trim((string) $data['bpjs_health_number']) : $existingProfile->bpjs_health_number,
            bpjs_employment_number: (isset($data['bpjs_employment_number']) && trim((string) $data['bpjs_employment_number']) !== '') ? trim((string) $data['bpjs_employment_number']) : $existingProfile->bpjs_employment_number,
            phone: $data['phone'] ?? $existingProfile->phone,
            date_of_birth: $data['date_of_birth'] ?? ($existingProfile->date_of_birth ? $existingProfile->date_of_birth->format('Y-m-d') : ''),
            gender: $data['gender'] ?? $existingProfile->gender,
            marital_status: $maritalStatus,
            number_of_dependents: $dependents,
            tax_status: $taxStatus,
            hobby: $data['hobby'] ?? $existingProfile->hobby,
            place_of_birth: $data['place_of_birth'] ?? $existingProfile->place_of_birth,
            address: $data['address'] ?? $existingProfile->address,
            domicile_address: array_key_exists('domicile_address', $data) ? ($data['domicile_address'] !== '' ? $data['domicile_address'] : null) : $existingProfile->domicile_address,
            city: $data['city'] ?? $existingProfile->city,
            postal_code: $data['postal_code'] ?? $existingProfile->postal_code,
            nationality: array_key_exists('nationality', $data) && trim((string) $data['nationality']) !== '' ? trim((string) $data['nationality']) : ($existingProfile->nationality ?: 'Indonesia'),
            religion: array_key_exists('religion', $data) ? ($data['religion'] !== '' ? $data['religion'] : null) : $existingProfile->religion,
            blood_type: array_key_exists('blood_type', $data) ? ($data['blood_type'] !== '' ? $data['blood_type'] : null) : $existingProfile->blood_type,
            profile_photo: $data['profile_photo'] ?? $existingProfile->profile_photo,
            preferred_language: $data['preferred_language'] ?? $existingProfile->preferred_language,
            additional_notes: $data['additional_notes'] ?? $existingProfile->additional_notes,
            // Job Information
            job_title: $data['job_title'] ?? $existingProfile->jobInformation?->job_title ?? '',
            team_id: $data['team_id'] ?? $existingProfile->jobInformation?->team_id,
            years_experience: (int) ($data['years_experience'] ?? $existingProfile->jobInformation?->years_experience ?? 0),
            status: $data['status'] ?? $existingProfile->jobInformation?->status ?? 'active',
            employment_type: $data['employment_type'] ?? $existingProfile->jobInformation?->employment_type ?? 'full_time',
            work_location: $data['work_location'] ?? $existingProfile->jobInformation?->work_location ?? 'office',
            start_date: $data['start_date'] ?? ($existingProfile->jobInformation?->start_date ? $existingProfile->jobInformation->start_date->format('Y-m-d') : now()->format('Y-m-d')),
            monthly_salary: isset($data['monthly_salary']) ? (float) $data['monthly_salary'] : ($existingProfile->jobInformation?->monthly_salary ?? 0.0),
            skill_level: $data['skill_level'] ?? $existingProfile->jobInformation?->skill_level ?? 'beginner',
            // Bank Information
            bank_name: $data['bank_name'] ?? $existingProfile->bankInformation?->bank_name ?? '',
            account_number: (isset($data['account_number']) && trim((string) $data['account_number']) !== '') ? trim((string) $data['account_number']) : ($existingProfile->bankInformation?->account_number ?? ''),
            account_holder_name: $data['account_holder_name'] ?? $existingProfile->bankInformation?->account_holder_name ?? '',
            bank_branch: $data['bank_branch'] ?? $existingProfile->bankInformation?->bank_branch,
            account_type: array_key_exists('account_type', $data) ? $data['account_type'] : $existingProfile->bankInformation?->account_type,
            // Emergency Contacts
            emergency_contacts: $data['emergency_contacts'] ?? $existingProfile->emergency_contacts ?? [],
        );
    }
}
