<?php

namespace App\Repositories;

use App\Constants\CacheConstants;
use App\DTOs\EmergencyContactDto;
use App\DTOs\EmployeeProfileDto;
use App\Interfaces\BankInformationRepositoryInterface;
use App\Interfaces\EmergencyContactRepositoryInterface;
use App\Interfaces\EmployeeProfileRepositoryInterface;
use App\Interfaces\JobInformationRepositoryInterface;
use App\Interfaces\UserRepositoryInterface;
use App\Models\BankInformation;
use App\Models\EmergencyContact;
use App\Models\EmployeeCertification;
use App\Models\EmployeeEducation;
use App\Models\EmployeeFamilyMember;
use App\Models\EmployeeProfile;
use App\Models\EmployeeWorkExperience;
use App\Models\JobInformation;
use App\Models\Team;
use App\Models\TeamMember;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

class EmployeeProfileRepository implements EmployeeProfileRepositoryInterface
{
    public function __construct(
        private UserRepositoryInterface $userRepository,
        private JobInformationRepositoryInterface $jobInformationRepository,
        private BankInformationRepositoryInterface $bankInformationRepository,
        private EmergencyContactRepositoryInterface $emergencyContactRepository
    ) {}

    public function getAll(
        ?string $search,
        ?string $status,
        ?string $type,
        ?string $workLocation,
        ?string $projectId,
        ?int $limit,
        bool $execute,
        ?string $department = null,
        ?string $storeId = null,
        ?string $vendorName = null
    ): Builder|Collection {
        // If search is provided, use Scout for full-text search
        if ($search) {
            // Get IDs from Scout search first
            $scoutQuery = EmployeeProfile::search($search);

            // Get the IDs from search results
            $searchResults = $scoutQuery->keys();

            // Build query with IDs and eager loading
            $query = EmployeeProfile::with(['user.roles', 'jobInformation.store', 'bankInformation', 'emergencyContacts'])
                ->whereIn('id', $searchResults);
        } else {
            // For non-search queries, use regular Eloquent
            $query = EmployeeProfile::with(['user.roles', 'jobInformation.store', 'bankInformation', 'emergencyContacts']);
        }

        // Apply filters (extracted to avoid duplication)
        $this->applyFilters($query, $status, $type, $workLocation, $projectId, $department, $storeId, $vendorName);

        $query->orderByDesc('created_at');

        if ($limit) {
            $query->take($limit);
        }

        if ($execute) {
            return $query->get();
        }

        return $query;
    }

    /**
     * Apply common filters to employee query
     */
    private function applyFilters(
        $query,
        ?string $status,
        ?string $type,
        ?string $workLocation,
        ?string $projectId,
        ?string $department = null,
        ?string $storeId = null,
        ?string $vendorName = null
    ): void {
        $authUser = auth()->user();
        if ($authUser && $authUser->isStoreHead()) {
            $managedStoreIds = $authUser->managedStoreIds();
            $query->whereHas('jobInformation', function ($q) use ($managedStoreIds) {
                $q->whereIn('store_id', $managedStoreIds);
            });
        }

        if ($status) {
            $query->whereHas('jobInformation', function ($q) use ($status) {
                $q->where('status', $status);
            });
        }

        if ($type) {
            $query->whereHas('jobInformation', function ($q) use ($type) {
                $q->where('employment_type', $type);
            });
        }

        if ($workLocation) {
            $query->whereHas('jobInformation', function ($q) use ($workLocation) {
                $q->where('work_location', $workLocation);
            });
        }

        if ($department) {
            if (ctype_digit((string) $department)) {
                $deptId = (int) $department;
                $query->whereHas('jobInformation', fn ($jq) => $jq->where('department_id', $deptId));
            } else {
                $deptLower = strtolower(trim((string) $department));
                $query->where(function ($q) use ($deptLower) {
                    $q->whereHas('jobInformation', fn ($jq) => $jq->whereRaw('LOWER(department) = ?', [$deptLower]))
                        ->orWhereHas('jobInformation.departmentModel', fn ($dq) => $dq->whereRaw('LOWER(code) = ?', [$deptLower])->orWhereRaw('LOWER(name) = ?', [$deptLower]))
                        ->orWhereHas('jobInformation.team', fn ($tq) => $tq->whereRaw('LOWER(department) = ?', [$deptLower]));
                });
            }
        }

        if ($storeId) {
            $query->whereHas('jobInformation', function ($q) use ($storeId) {
                $q->where('store_id', $storeId);
            });
        }

        if ($vendorName) {
            $query->whereHas('jobInformation', function ($q) use ($vendorName) {
                $q->where('vendor_name', 'like', '%'.$vendorName.'%');
            });
        }

        if ($projectId) {
            $query->where(function ($q) use ($projectId) {
                $q->whereHas('ledProjects', function ($leaderQ) use ($projectId) {
                    $leaderQ->where('projects.id', $projectId);
                });

                $q->orWhereHas('teamMembers', function ($tmQ) use ($projectId) {
                    $tmQ->whereNull('left_at')
                        ->whereHas('team.projects', function ($projQ) use ($projectId) {
                            $projQ->where('projects.id', $projectId);
                        });
                });
            });
        }
    }

    public function getAllPaginated(
        ?string $search,
        ?string $status,
        ?string $type,
        ?string $workLocation,
        ?string $projectId,
        int $rowPerPage,
        ?string $department = null,
        ?string $storeId = null,
        ?string $vendorName = null
    ): LengthAwarePaginator {
        $query = $this->getAll(
            $search,
            $status,
            $type,
            $workLocation,
            $projectId,
            null,
            false,
            $department,
            $storeId,
            $vendorName
        );

        // Use regular pagination for all cases to ensure consistency
        return $query->paginate($rowPerPage);
    }

    public function getById(
        string $id
    ): EmployeeProfile {
        $employee = EmployeeProfile::with([
            'user',
            'user.roles',
            'jobInformation.store',
            'jobInformation.team.leader',
            'jobInformation.team' => function ($query) {
                $query->withCount('members');
            },
            'bankInformation',
            'emergencyContacts',
            'educations',
            'workExperiences',
            'familyMembers',
            'certifications',
        ])
            ->findOrFail($id);

        $authUser = auth()->user();
        if ($authUser && $authUser->isStoreHead()) {
            $managedStoreIds = $authUser->managedStoreIds();
            $empStoreId = $employee->jobInformation?->store_id;
            if ($empStoreId === null || ! in_array((int) $empStoreId, $managedStoreIds, true)) {
                throw new HttpException(403, 'You do not have permission to view employees outside your store.');
            }
        }

        return $employee;
    }

    public function getMyProfile(): EmployeeProfile
    {
        $userId = auth()->user()->id;

        return EmployeeProfile::with([
            'user',
            'jobInformation.store',
            'jobInformation.departmentModel',
            'jobInformation.team.leader',
            'jobInformation.team' => function ($query) {
                $query->withCount('members');
            },
            'bankInformation',
            'emergencyContacts',
            'educations',
            'workExperiences',
            'familyMembers',
            'certifications',
        ])
            ->where('user_id', $userId)
            ->firstOrFail();
    }

    public function create(array $data): EmployeeProfile
    {
        $maxAttempts = 3;

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            try {
                return DB::transaction(function () use ($data) {
                    $user = $this->createUser($data);
                    $employee = $this->createEmployeeProfile($data, $user->id);

                    $this->createJobInformation($data, $employee->id);
                    $this->createBankInformation($data, $employee->id);
                    $this->createEmergencyContacts($data, $employee->id);
                    $this->createEducations($data, $employee->id);
                    $this->createWorkExperiences($data, $employee->id);
                    $this->createFamilyMembers($data, $employee->id);
                    $this->createCertifications($data, $employee->id);
                    $this->manageTeamMembership($employee->id, $data['team_id'] ?? null);

                    // Clear statistics cache
                    $this->clearEmployeeStatisticsCache();

                    return $employee->load(['user', 'jobInformation.store', 'bankInformation', 'emergencyContacts', 'educations', 'workExperiences', 'familyMembers', 'certifications']);
                });
            } catch (QueryException $e) {
                if ($attempt < $maxAttempts && $this->isEmployeeCodeUniqueViolation($e)) {
                    continue;
                }

                throw $e;
            }
        }

        throw new \RuntimeException('Failed to generate unique employee code after multiple attempts.');
    }

    public function update(string $id, array $data): EmployeeProfile
    {
        $sensitiveFields = [
            'identity_number' => 'Identity Number',
            'npwp' => 'NPWP',
            'bpjs_health_number' => 'BPJS Health Number',
            'bpjs_employment_number' => 'BPJS Employment Number',
            'account_number' => 'Account Number',
        ];
        foreach ($sensitiveFields as $field => $label) {
            if (array_key_exists($field, $data)) {
                $val = $data[$field];
                if ($val === null || (is_string($val) && trim($val) === '')) {
                    unset($data[$field]);
                    continue;
                }
                if (is_string($val) && str_contains($val, '*')) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        $field => ["{$label} cannot contain masking characters (*)."],
                    ]);
                }
            }
        }

        return DB::transaction(function () use ($id, $data) {
            $employee = $this->getById($id);

            $this->updateUser($employee->user_id, $data);

            $employeeDto = EmployeeProfileDto::fromArrayForUpdate($data, $employee);
            $employee->update($employeeDto->toArray());

            $this->updateJobInformation($employee->id, $data);
            $this->updateBankInformation($employee->id, $data);
            $this->updateEmergencyContacts($employee->id, $data);
            $this->updateEducations($employee->id, $data);
            $this->updateWorkExperiences($employee->id, $data);
            $this->updateFamilyMembers($employee->id, $data);
            $this->updateCertifications($employee->id, $data);
            $this->manageTeamMembership($employee->id, $data['team_id'] ?? null);

            // Clear statistics cache
            $this->clearEmployeeStatisticsCache();

            return $employee->fresh(['user', 'user.roles', 'jobInformation.store', 'jobInformation.team', 'bankInformation', 'emergencyContacts', 'educations', 'workExperiences', 'familyMembers', 'certifications']);
        });
    }

    public function delete(string $id): EmployeeProfile
    {
        return DB::transaction(function () use ($id) {
            $employee = $this->getById($id);

            if ($employee->user && $employee->user->hasRole('super-admin')) {
                throw new HttpException(403, 'Super Admin user cannot be deleted.');
            }

            $employee->delete();

            // Clear statistics cache
            $this->clearEmployeeStatisticsCache();

            return $employee;
        });
    }

    private function createUser(array $data)
    {
        $userData = [
            'name' => $data['name'],
            'email' => $data['email'],
            'password' => $data['password'],
            'roles' => $data['roles'] ?? [],
        ];

        if (isset($data['profile_photo'])) {
            $userData['profile_photo'] = $data['profile_photo'];
        }

        return $this->userRepository->create($userData);
    }

    private function createEmployeeProfile(array $data, int $userId): EmployeeProfile
    {
        $employeeCode = $this->generateEmployeeCode();

        $employeeData = array_merge($data, [
            'user_id' => $userId,
            'code' => $employeeCode,
        ]);

        $employeeDto = EmployeeProfileDto::fromArray($employeeData);
        $employeeArray = $employeeDto->toArray();

        return EmployeeProfile::create($employeeArray);
    }

    private function createJobInformation(array $data, int $employeeId): void
    {
        $jobData = [
            'employee_id' => $employeeId,
            'job_title' => $data['job_title'] ?? null,
            'team_id' => $data['team_id'] ?? null,
            'department' => $data['department'] ?? null,
            'store_id' => $data['store_id'] ?? null,
            'years_experience' => $data['years_experience'] ?? 0,
            'status' => $data['status'] ?? null,
            'employment_type' => $data['employment_type'] ?? null,
            'vendor_name' => ($data['employment_type'] ?? null) === 'vendor' ? ($data['vendor_name'] ?? null) : null,
            'work_location' => $data['work_location'] ?? null,
            'start_date' => $data['start_date'] ?? null,
            'monthly_salary' => $data['monthly_salary'] ?? null,
            'skill_level' => $data['skill_level'] ?? 'beginner',
        ];

        $this->jobInformationRepository->create($jobData);
    }

    private function createBankInformation(array $data, int $employeeId): void
    {
        $bankData = [
            'employee_id' => $employeeId,
            'bank_name' => $data['bank_name'],
            'account_number' => $data['account_number'],
            'account_holder_name' => $data['account_holder_name'],
            'bank_branch' => $data['bank_branch'] ?? null,
            'account_type' => $data['account_type'] ?? null,
        ];

        $this->bankInformationRepository->create($bankData);
    }

    private function createEmergencyContacts(array $data, int $employeeId): void
    {
        foreach ($data['emergency_contacts'] as $contactData) {
            $contactData['employee_id'] = $employeeId;
            $emergencyContactDto = EmergencyContactDto::fromArray($contactData);

            $this->emergencyContactRepository->create($emergencyContactDto->toArray());
        }
    }

    private function createEducations(array $data, int $employeeId): void
    {
        $educations = $data['educations'] ?? [];
        if (! is_array($educations)) {
            return;
        }

        foreach ($educations as $edu) {
            EmployeeEducation::create([
                'employee_id' => $employeeId,
                'level' => $edu['level'],
                'institution' => $edu['institution'],
                'major' => $edu['major'] ?? null,
                'start_year' => (int) $edu['start_year'],
                'end_year' => isset($edu['end_year']) && $edu['end_year'] !== '' ? (int) $edu['end_year'] : null,
                'gpa' => isset($edu['gpa']) && $edu['gpa'] !== '' ? (float) $edu['gpa'] : null,
                'is_highest' => ! empty($edu['is_highest']),
            ]);
        }
    }

    private function updateEducations(int $employeeId, array $data): void
    {
        $educations = $data['educations'] ?? null;
        if (! is_array($educations) || empty($educations)) {
            return;
        }

        $existingIds = EmployeeEducation::where('employee_id', $employeeId)
            ->pluck('id')
            ->toArray();

        $keptIds = [];

        foreach ($educations as $edu) {
            $payload = [
                'employee_id' => $employeeId,
                'level' => $edu['level'],
                'institution' => $edu['institution'],
                'major' => $edu['major'] ?? null,
                'start_year' => (int) $edu['start_year'],
                'end_year' => isset($edu['end_year']) && $edu['end_year'] !== '' ? (int) $edu['end_year'] : null,
                'gpa' => isset($edu['gpa']) && $edu['gpa'] !== '' ? (float) $edu['gpa'] : null,
                'is_highest' => ! empty($edu['is_highest']),
            ];

            if (! empty($edu['id'])) {
                $existing = EmployeeEducation::where('employee_id', $employeeId)
                    ->where('id', $edu['id'])
                    ->first();

                if ($existing) {
                    $existing->update($payload);
                    $keptIds[] = $existing->id;
                    continue;
                }
            }

            $created = EmployeeEducation::create($payload);
            $keptIds[] = $created->id;
        }

        $toDelete = array_diff($existingIds, $keptIds);
        if (! empty($toDelete)) {
            EmployeeEducation::where('employee_id', $employeeId)
                ->whereIn('id', $toDelete)
                ->delete();
        }
    }

    private function createWorkExperiences(array $data, int $employeeId): void
    {
        $items = $data['work_experiences'] ?? [];
        if (! is_array($items)) {
            return;
        }

        foreach ($items as $item) {
            if (! is_array($item) || empty($item['company_name']) || empty($item['position'])) {
                continue;
            }

            EmployeeWorkExperience::create([
                'employee_id' => $employeeId,
                'company_name' => trim((string) $item['company_name']),
                'position' => trim((string) $item['position']),
                'start_month_year' => trim((string) $item['start_month_year']),
                'end_month_year' => ! empty($item['end_month_year']) ? trim((string) $item['end_month_year']) : null,
                'job_description' => isset($item['job_description']) && trim((string) $item['job_description']) !== '' ? trim((string) $item['job_description']) : null,
                'reason_for_leaving' => isset($item['reason_for_leaving']) && trim((string) $item['reason_for_leaving']) !== '' ? trim((string) $item['reason_for_leaving']) : null,
            ]);
        }
    }

    private function updateWorkExperiences(int $employeeId, array $data): void
    {
        if (! array_key_exists('work_experiences', $data)) {
            return;
        }

        $items = is_array($data['work_experiences']) ? $data['work_experiences'] : [];

        $existingIds = EmployeeWorkExperience::where('employee_id', $employeeId)
            ->pluck('id')
            ->toArray();

        $keptIds = [];

        foreach ($items as $item) {
            if (! is_array($item) || empty($item['company_name']) || empty($item['position'])) {
                continue;
            }

            $payload = [
                'employee_id' => $employeeId,
                'company_name' => trim((string) $item['company_name']),
                'position' => trim((string) $item['position']),
                'start_month_year' => trim((string) $item['start_month_year']),
                'end_month_year' => ! empty($item['end_month_year']) ? trim((string) $item['end_month_year']) : null,
                'job_description' => isset($item['job_description']) && trim((string) $item['job_description']) !== '' ? trim((string) $item['job_description']) : null,
                'reason_for_leaving' => isset($item['reason_for_leaving']) && trim((string) $item['reason_for_leaving']) !== '' ? trim((string) $item['reason_for_leaving']) : null,
            ];

            if (! empty($item['id'])) {
                $existing = EmployeeWorkExperience::where('employee_id', $employeeId)
                    ->where('id', $item['id'])
                    ->first();

                if ($existing) {
                    $existing->update($payload);
                    $keptIds[] = $existing->id;
                    continue;
                }
            }

            $created = EmployeeWorkExperience::create($payload);
            $keptIds[] = $created->id;
        }

        $toDelete = array_diff($existingIds, $keptIds);
        if (! empty($toDelete)) {
            EmployeeWorkExperience::where('employee_id', $employeeId)
                ->whereIn('id', $toDelete)
                ->delete();
        }
    }

    private function createFamilyMembers(array $data, int $employeeId): void
    {
        $items = $data['family_members'] ?? [];
        if (! is_array($items)) {
            return;
        }

        foreach ($items as $item) {
            if (! is_array($item) || empty($item['name']) || empty($item['relationship'])) {
                continue;
            }

            EmployeeFamilyMember::create([
                'employee_id' => $employeeId,
                'name' => trim((string) $item['name']),
                'relationship' => trim((string) $item['relationship']),
                'date_of_birth' => ! empty($item['date_of_birth']) ? $item['date_of_birth'] : null,
                'occupation' => isset($item['occupation']) && trim((string) $item['occupation']) !== '' ? trim((string) $item['occupation']) : null,
                'phone' => isset($item['phone']) && trim((string) $item['phone']) !== '' ? trim((string) $item['phone']) : null,
                'is_dependent' => ! empty($item['is_dependent']),
            ]);
        }
    }

    private function updateFamilyMembers(int $employeeId, array $data): void
    {
        if (! array_key_exists('family_members', $data)) {
            return;
        }

        $items = is_array($data['family_members']) ? $data['family_members'] : [];
        $existingIds = EmployeeFamilyMember::where('employee_id', $employeeId)->pluck('id')->toArray();
        $keptIds = [];

        foreach ($items as $item) {
            if (! is_array($item) || empty($item['name']) || empty($item['relationship'])) {
                continue;
            }

            $payload = [
                'employee_id' => $employeeId,
                'name' => trim((string) $item['name']),
                'relationship' => trim((string) $item['relationship']),
                'date_of_birth' => ! empty($item['date_of_birth']) ? $item['date_of_birth'] : null,
                'occupation' => isset($item['occupation']) && trim((string) $item['occupation']) !== '' ? trim((string) $item['occupation']) : null,
                'phone' => isset($item['phone']) && trim((string) $item['phone']) !== '' ? trim((string) $item['phone']) : null,
                'is_dependent' => ! empty($item['is_dependent']),
            ];

            if (! empty($item['id'])) {
                $existing = EmployeeFamilyMember::where('employee_id', $employeeId)->where('id', $item['id'])->first();
                if ($existing) {
                    $existing->update($payload);
                    $keptIds[] = $existing->id;
                    continue;
                }
            }

            $created = EmployeeFamilyMember::create($payload);
            $keptIds[] = $created->id;
        }

        $toDelete = array_diff($existingIds, $keptIds);
        if (! empty($toDelete)) {
            EmployeeFamilyMember::where('employee_id', $employeeId)->whereIn('id', $toDelete)->delete();
        }
    }

    private function createCertifications(array $data, int $employeeId): void
    {
        $items = $data['certifications'] ?? [];
        if (! is_array($items)) {
            return;
        }

        foreach ($items as $item) {
            if (! is_array($item) || empty($item['name']) || empty($item['issuer']) || empty($item['issued_date'])) {
                continue;
            }

            EmployeeCertification::create([
                'employee_id' => $employeeId,
                'name' => trim((string) $item['name']),
                'issuer' => trim((string) $item['issuer']),
                'issued_date' => $item['issued_date'],
                'expiry_date' => ! empty($item['expiry_date']) ? $item['expiry_date'] : null,
                'certificate_number' => isset($item['certificate_number']) && trim((string) $item['certificate_number']) !== '' ? trim((string) $item['certificate_number']) : null,
            ]);
        }
    }

    private function updateCertifications(int $employeeId, array $data): void
    {
        if (! array_key_exists('certifications', $data)) {
            return;
        }

        $items = is_array($data['certifications']) ? $data['certifications'] : [];
        $existingIds = EmployeeCertification::where('employee_id', $employeeId)->pluck('id')->toArray();
        $keptIds = [];

        foreach ($items as $item) {
            if (! is_array($item) || empty($item['name']) || empty($item['issuer']) || empty($item['issued_date'])) {
                continue;
            }

            $payload = [
                'employee_id' => $employeeId,
                'name' => trim((string) $item['name']),
                'issuer' => trim((string) $item['issuer']),
                'issued_date' => $item['issued_date'],
                'expiry_date' => ! empty($item['expiry_date']) ? $item['expiry_date'] : null,
                'certificate_number' => isset($item['certificate_number']) && trim((string) $item['certificate_number']) !== '' ? trim((string) $item['certificate_number']) : null,
            ];

            if (! empty($item['id'])) {
                $existing = EmployeeCertification::where('employee_id', $employeeId)->where('id', $item['id'])->first();
                if ($existing) {
                    $existing->update($payload);
                    $keptIds[] = $existing->id;
                    continue;
                }
            }

            $created = EmployeeCertification::create($payload);
            $keptIds[] = $created->id;
        }

        $toDelete = array_diff($existingIds, $keptIds);
        if (! empty($toDelete)) {
            EmployeeCertification::where('employee_id', $employeeId)->whereIn('id', $toDelete)->delete();
        }
    }

    private function generateEmployeeCode(): string
    {
        $year = now()->format('Y');
        $month = now()->format('m');
        $prefix = "EMP{$year}{$month}";

        $lastEmployee = EmployeeProfile::withTrashed()
            ->where('code', 'like', "{$prefix}%")
            ->orderByDesc('code')
            ->lockForUpdate()
            ->first();

        $lastSequence = $lastEmployee ? (int) substr($lastEmployee->code, -4) : 0;

        return sprintf('%s%04d', $prefix, $lastSequence + 1);
    }

    private function isEmployeeCodeUniqueViolation(QueryException $e): bool
    {
        $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());
        if ($sqlState !== '23000') {
            return false;
        }

        $message = $e->getMessage();

        return str_contains($message, 'employee_profiles_code_unique')
            || str_contains($message, 'employee_profiles.code');
    }

    private function updateUser(int $userId, array $data): void
    {
        $fields = ['name', 'email', 'password', 'roles', 'profile_photo'];
        $userData = array_intersect_key($data, array_flip($fields));

        if ($userData) {
            $this->userRepository->update($userId, $userData);
        }
    }

    private function updateJobInformation(int $employeeId, array $data): void
    {
        $fields = [
            'job_title',
            'team_id',
            'department',
            'store_id',
            'years_experience',
            'status',
            'employment_type',
            'vendor_name',
            'work_location',
            'start_date',
            'end_date',
            'monthly_salary',
            'skill_level',
        ];

        $jobData = array_intersect_key($data, array_flip($fields));

        if (empty($jobData)) {
            return;
        }

        $jobInfo = JobInformation::where('employee_id', $employeeId)->first();

        if ($jobInfo) {
            $this->jobInformationRepository->update($jobInfo->id, $jobData);
        } else {
            $this->createJobInformation($data, $employeeId);
        }
    }

    private function updateBankInformation(int $employeeId, array $data): void
    {
        $fields = [
            'bank_name',
            'account_number',
            'account_holder_name',
            'bank_branch',
            'account_type',
        ];

        $bankData = array_intersect_key($data, array_flip($fields));

        if (empty($bankData)) {
            return;
        }

        $bankInfo = BankInformation::where('employee_id', $employeeId)->first();

        if ($bankInfo) {
            $this->bankInformationRepository->update($bankInfo->id, $bankData);
        } else {
            $this->createBankInformation($data, $employeeId);
        }
    }

    private function updateEmergencyContacts(int $employeeId, array $data): void
    {
        $contacts = $data['emergency_contacts'] ?? null;
        if (! is_array($contacts) || empty($contacts)) {
            return;
        }

        $existingContactIds = EmergencyContact::where('employee_id', $employeeId)
            ->pluck('id')
            ->toArray();

        $submittedContactIds = [];

        foreach ($contacts as $contact) {
            $contact['employee_id'] = $employeeId;

            if (isset($contact['id']) && $contact['id']) {
                $existingContact = EmergencyContact::find($contact['id']);
                if ($existingContact) {
                    $emergencyContactDto = EmergencyContactDto::fromArrayForUpdate($contact, $existingContact);
                    $this->emergencyContactRepository->update($contact['id'], $emergencyContactDto->toArray());
                    $submittedContactIds[] = $contact['id'];
                }
            } else {
                $emergencyContactDto = EmergencyContactDto::fromArray($contact);
                $newContact = $this->emergencyContactRepository->create($emergencyContactDto->toArray());
                $submittedContactIds[] = $newContact->id;
            }
        }

        $contactsToDelete = array_diff($existingContactIds, $submittedContactIds);
        if (! empty($contactsToDelete)) {
            EmergencyContact::whereIn('id', $contactsToDelete)->delete();
        }
    }

    private function manageTeamMembership(int $employeeId, ?int $teamId): void
    {
        $currentMembership = TeamMember::where('employee_id', $employeeId)
            ->whereNull('left_at')
            ->first();

        $currentTeamId = $currentMembership?->team_id;

        if ($teamId === null) {
            if ($currentMembership) {
                $currentMembership->update(['left_at' => now()]);
            }

            return;
        }

        if ($currentTeamId === $teamId) {
            return;
        }

        if ($currentMembership) {
            $currentMembership->update(['left_at' => now()]);
        }

        TeamMember::updateOrCreate(
            [
                'team_id' => $teamId,
                'employee_id' => $employeeId,
            ],
            [
                'joined_at' => now(),
                'left_at' => null,
            ]
        );
    }

    public function getStatistics(?int $storeId = null): array
    {
        $authUser = auth()->user();
        $managedStoreIds = ($authUser && $authUser->isStoreHead()) ? $authUser->managedStoreIds() : null;

        $currentMonth = now()->month;
        $currentYear = now()->year;
        $lastWeekEnd = now()->subWeek()->endOfWeek();

        $query = DB::table('employee_profiles')
            ->join('users', 'users.id', '=', 'employee_profiles.user_id')
            ->join('job_information', 'job_information.employee_id', '=', 'employee_profiles.id')
            ->whereNull('employee_profiles.deleted_at')
            ->whereNull('users.deleted_at')
            ->whereNull('job_information.deleted_at')
            ->where('users.is_active', true)
            ->whereIn('job_information.status', ['active', 'on_leave'])
            ->whereNotExists(function ($q) {
                $q->select(DB::raw(1))
                    ->from('model_has_roles')
                    ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
                    ->whereColumn('model_has_roles.model_id', 'users.id')
                    ->where('model_has_roles.model_type', \App\Models\User::class)
                    ->where('roles.name', 'super-admin');
            });

        if ($managedStoreIds !== null) {
            $query->whereIn('job_information.store_id', $managedStoreIds);
        } elseif ($storeId !== null) {
            $query->where('job_information.store_id', $storeId);
        }

        $rows = $query->get([
            'employee_profiles.id',
            'employee_profiles.created_at',
            'job_information.status',
            'job_information.employment_type',
            'job_information.monthly_salary',
            'job_information.start_date',
        ]);

        $total = $rows->count();
        $vendorCount = 0;
        $internalCount = 0;
        $activeCount = 0;
        $activeLastWeek = 0;
        $onLeaveCount = 0;
        $onLeaveLastWeek = 0;
        $newHiresCount = 0;
        $salarySum = 0.0;
        $salaryCount = 0;

        foreach ($rows as $row) {
            $empType = strtolower((string) ($row->employment_type ?? ''));
            $isVendor = $empType === 'vendor';
            $status = strtolower((string) ($row->status ?? ''));
            if ($isVendor) {
                $vendorCount++;
            } else {
                $internalCount++;
                $salary = (float) ($row->monthly_salary ?? 0);
                if ($status === 'active' && $salary > 0) {
                    $salarySum += $salary;
                    $salaryCount++;
                }
            }

            $createdAt = $row->created_at ? \Carbon\Carbon::parse($row->created_at) : null;
            if ($status === 'active') {
                $activeCount++;
                if ($createdAt && $createdAt->lte($lastWeekEnd)) {
                    $activeLastWeek++;
                }
            } elseif ($status === 'on_leave') {
                $onLeaveCount++;
                if ($createdAt && $createdAt->lte($lastWeekEnd)) {
                    $onLeaveLastWeek++;
                }
            }

            if ($row->start_date) {
                $startDate = \Carbon\Carbon::parse($row->start_date);
                if ($startDate->month === $currentMonth && $startDate->year === $currentYear) {
                    $newHiresCount++;
                }
            }
        }

        $averageSalary = $salaryCount > 0 ? round($salarySum / $salaryCount, 2) : 0.0;

        return [
            'total' => $total,
            'internal_count' => $internalCount,
            'vendor_count' => $vendorCount,
            'added_this_month' => $newHiresCount,
            'new_employees' => $newHiresCount,
            'period_label' => 'This month: '.now()->format('M Y'),
            'active' => $activeCount,
            'active_change' => $activeCount - $activeLastWeek,
            'on_leave' => $onLeaveCount,
            'on_leave_change' => $onLeaveCount - $onLeaveLastWeek,
            'average_salary' => $averageSalary,
        ];
    }

    /**
     * Clear employee statistics cache
     */
    private function clearEmployeeStatisticsCache(): void
    {
        cache()->forget(CacheConstants::CACHE_KEY_EMPLOYEE_STATISTICS.now()->format('Y-m-d-H'));
        cache()->forget(CacheConstants::CACHE_KEY_EMPLOYEE_TOTAL_COUNT);
    }

    public function getPerformanceStatistics(string $employeeId): array
    {
        $employee = EmployeeProfile::findOrFail($employeeId);

        // Tasks Completed this month (from project_tasks)
        $tasksCompletedThisMonth = DB::table('project_tasks')
            ->where('assignee_id', $employeeId)
            ->where('status', 'done')
            ->whereMonth('updated_at', now()->month)
            ->whereYear('updated_at', now()->year)
            ->count();

        // Attendance Rate (percentage of days attended this month)
        $workingDaysThisMonth = now()->diffInDaysFiltered(function ($date) {
            return ! $date->isWeekend();
        }, now()->startOfMonth());

        $attendanceCount = DB::table('attendances')
            ->where('employee_id', $employeeId)
            ->whereMonth('date', now()->month)
            ->whereYear('date', now()->year)
            ->count();

        $attendanceRate = $workingDaysThisMonth > 0
            ? round(($attendanceCount / $workingDaysThisMonth) * 100, 1)
            : 0;

        // Projects count (active projects assigned to this employee via project_members)
        $projectsCount = DB::table('project_members')
            ->join('projects', 'project_members.project_id', '=', 'projects.id')
            ->where('project_members.employee_id', $employeeId)
            ->whereNull('project_members.left_at')
            ->whereNull('projects.deleted_at')
            ->whereIn('projects.status', ['planned', 'ongoing'])
            ->distinct()
            ->count('projects.id');

        // Performance Score (average based on tasks completion rate and attendance)
        // Simple calculation: (task completion rate + attendance rate) / 2
        $totalTasksThisMonth = DB::table('project_tasks')
            ->where('assignee_id', $employeeId)
            ->whereMonth('created_at', now()->month)
            ->whereYear('created_at', now()->year)
            ->count();

        $taskCompletionRate = $totalTasksThisMonth > 0
            ? round(($tasksCompletedThisMonth / $totalTasksThisMonth) * 100, 1)
            : 0;

        $performanceScore = round(($taskCompletionRate + $attendanceRate) / 2, 1);

        return [
            'tasks_completed' => $tasksCompletedThisMonth,
            'attendance_rate' => $attendanceRate,
            'projects_count' => $projectsCount,
            'performance_score' => $performanceScore,
        ];
    }

    public function getMyTeam(): ?Team
    {
        $userId = auth()->user()?->id;
        if (! $userId) {
            return null;
        }

        $employee = EmployeeProfile::with([
            'jobInformation.team.leader',
            'jobInformation.team.store',
        ])
            ->where('user_id', $userId)
            ->first();

        if (! $employee || ! $employee->jobInformation || ! $employee->jobInformation->team) {
            return null;
        }

        $team = $employee->jobInformation->team;
        $team->loadCount(['members' => function ($query) {
            $query->whereNull('left_at');
        }]);

        return $team;
    }

    public function getMyTeamMembers(): Collection
    {
        $userId = auth()->user()?->id;
        if (! $userId) {
            return new Collection;
        }

        $employee = EmployeeProfile::with('jobInformation.team')
            ->where('user_id', $userId)
            ->first();

        if (! $employee || ! $employee->jobInformation || ! $employee->jobInformation->team) {
            return new Collection;
        }

        return $employee->jobInformation->team
            ->members()
            ->whereNull('left_at')
            ->with([
                'employee.user',
                'employee.jobInformation.store',
            ])
            ->orderBy('joined_at', 'desc')
            ->get();
    }

    public function getMyTeamProjects(): Collection
    {
        $userId = auth()->user()?->id;
        if (! $userId) {
            return new Collection;
        }

        $employee = EmployeeProfile::where('user_id', $userId)->first();
        if (! $employee) {
            return new Collection;
        }

        return \App\Models\Project::query()
            ->whereIn('status', ['planned', 'ongoing'])
            ->where(function ($q) use ($employee) {
                $q->where('project_leader_id', $employee->id)
                    ->orWhereHas('activeMembers', function ($mq) use ($employee) {
                        $mq->where('employee_id', $employee->id);
                    });
            })
            ->with(['store', 'projectLeader.user', 'projectLeader.jobInformation', 'activeMembers.employee.user', 'tasks'])
            ->orderBy('start_date')
            ->get();
    }
}
