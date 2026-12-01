<?php

namespace App\Http\Resources;

use App\Services\EmployeeProfilePdfService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class EmployeeProfileResource extends JsonResource
{
    public static function isListRequest(Request $request): bool
    {
        $path = trim($request->path(), '/');

        return $request->routeIs('employees.index')
            || $path === 'api/v1/employees'
            || str_contains($path, 'employees/all/paginated')
            || str_contains($path, 'teams/')
            || str_contains($path, 'my-team')
            || str_contains($path, 'stores/');
    }

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $isList = self::isListRequest($request);
        $actor = $request->user();
        $isHrOrSuperAdmin = $actor && method_exists($actor, 'hasAnyRole') && $actor->hasAnyRole(['super-admin', 'hr']);
        $isOwner = $actor && (int) $actor->id === (int) $this->user_id;
        $canViewReligionBlood = $isHrOrSuperAdmin || $isOwner;

        $data = [
            'id' => $this->id,
            'user' => new UserResource($this->whenLoaded('user')),
            'code' => $this->code,
            'phone' => $this->phone,
            'date_of_birth' => $this->date_of_birth?->format('Y-m-d'),
            'gender' => $this->gender,
            'marital_status' => $this->marital_status,
            'number_of_dependents' => (int) ($this->number_of_dependents ?? 0),
            'tax_status' => $this->tax_status,
            'hobby' => $this->hobby,
            'place_of_birth' => $this->place_of_birth,
            'address' => $this->address,
            'domicile_address' => $this->domicile_address,
            'city' => $this->city,
            'postal_code' => $this->postal_code,
            'nationality' => $this->nationality ?: 'Indonesia',
            'preferred_language' => $this->preferred_language,
            'additional_notes' => $this->additional_notes,

            'job_information' => new JobInformationResource($this->whenLoaded('jobInformation')),
            'bank_information' => new BankInformationResource($this->whenLoaded('bankInformation')),
            'emergency_contacts' => EmergencyContactResource::collection($this->whenLoaded('emergencyContacts')),
            'educations' => EmployeeEducationResource::collection($this->whenLoaded('educations')),
            'work_experiences' => EmployeeWorkExperienceResource::collection($this->whenLoaded('workExperiences')),
            'family_members' => EmployeeFamilyMemberResource::collection($this->whenLoaded('familyMembers')),
            'certifications' => EmployeeCertificationResource::collection($this->whenLoaded('certifications')),
            'team' => new TeamResource($this->whenLoaded('team')),

            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];

        // Sensitive identity/tax/BPJS & religion/blood_type are NEVER returned on list endpoints
        if (! $isList) {
            $data['identity_number'] = $this->identity_number
                ? EmployeeProfilePdfService::maskSensitive($this->identity_number)
                : null;
            $data['npwp'] = $this->npwp
                ? EmployeeProfilePdfService::maskSensitive($this->npwp)
                : null;
            $data['bpjs_health_number'] = $this->bpjs_health_number
                ? EmployeeProfilePdfService::maskSensitive($this->bpjs_health_number)
                : null;
            $data['bpjs_employment_number'] = $this->bpjs_employment_number
                ? EmployeeProfilePdfService::maskSensitive($this->bpjs_employment_number)
                : null;
            $data['can_reveal_sensitive'] = (bool) $isHrOrSuperAdmin;

            if ($canViewReligionBlood) {
                $data['religion'] = $this->religion;
                $data['blood_type'] = $this->blood_type;
            }
        }

        return $data;
    }
}
