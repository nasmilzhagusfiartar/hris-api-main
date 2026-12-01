<?php

namespace App\Http\Resources;

use App\Services\EmployeeProfilePdfService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class BankInformationResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $isList = EmployeeProfileResource::isListRequest($request);

        $data = [
            'id' => $this->id,
            'bank_name' => $this->bank_name,
            'account_holder_name' => $this->account_holder_name,
            'bank_branch' => $this->bank_branch,
            'account_type' => $this->account_type,
        ];

        if (! $isList) {
            $data['account_number'] = $this->account_number
                ? EmployeeProfilePdfService::maskSensitive($this->account_number)
                : null;
        }

        return $data;
    }
}
