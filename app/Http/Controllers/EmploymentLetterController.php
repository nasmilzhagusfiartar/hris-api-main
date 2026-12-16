<?php

namespace App\Http\Controllers;

use App\Helpers\ResponseHelper;
use App\Models\EmploymentLetter;
use App\Services\EmploymentLetterService;
use Illuminate\Http\Request;

class EmploymentLetterController extends Controller
{
    public function __construct(
        private EmploymentLetterService $letterService
    ) {}

    public function show(Request $request, string $id)
    {
        if (! $request->user()?->can('employee-letter-generate')) {
            return ResponseHelper::jsonResponse(false, 'You do not have permission to generate employment certificates.', null, 403);
        }

        $employee = $this->letterService->findEmployeeWithTrashed($id);
        $letter = EmploymentLetter::where('employee_profile_id', $employee->id)->first();
        $defaults = $this->letterService->getDefaultSigner();

        return ResponseHelper::jsonResponse(true, 'Employment letter status retrieved.', [
            'letter' => $letter ? [
                'id' => $letter->id,
                'letter_number' => $letter->letter_number,
                'issued_at' => $letter->issued_at?->toDateString(),
                'signer_name' => $letter->signer_name,
                'signer_title' => $letter->signer_title,
            ] : null,
            'defaults' => $defaults,
        ], 200);
    }

    public function store(Request $request, string $id)
    {
        if (! $request->user()?->can('employee-letter-generate')) {
            return ResponseHelper::jsonResponse(false, 'You do not have permission to generate employment certificates.', null, 403);
        }

        $validated = $request->validate([
            'signer_name' => ['nullable', 'string', 'max:100'],
            'signer_title' => ['nullable', 'string', 'max:100'],
        ]);

        $employee = $this->letterService->findEmployeeWithTrashed($id);
        $letter = $this->letterService->generateOrGet(
            $employee,
            $request->user(),
            $validated['signer_name'] ?? null,
            $validated['signer_title'] ?? null,
            $request
        );

        return ResponseHelper::jsonResponse(true, 'Employment certificate generated successfully.', [
            'id' => $letter->id,
            'employee_profile_id' => $letter->employee_profile_id,
            'letter_number' => $letter->letter_number,
            'issued_at' => $letter->issued_at?->toDateString(),
            'signer_name' => $letter->signer_name,
            'signer_title' => $letter->signer_title,
        ], 200);
    }

    public function updateSigner(Request $request, string $id)
    {
        if (! $request->user()?->can('employee-letter-generate')) {
            return ResponseHelper::jsonResponse(false, 'You do not have permission to update employment certificate signer.', null, 403);
        }

        $validated = $request->validate([
            'signer_name' => ['required', 'string', 'max:100'],
            'signer_title' => ['required', 'string', 'max:100'],
        ]);

        $employee = $this->letterService->findEmployeeWithTrashed($id);
        $letter = $this->letterService->updateSigner(
            $employee,
            $request->user(),
            $validated['signer_name'],
            $validated['signer_title'],
            $request
        );

        return ResponseHelper::jsonResponse(true, 'Employment certificate signer updated successfully.', [
            'id' => $letter->id,
            'employee_profile_id' => $letter->employee_profile_id,
            'letter_number' => $letter->letter_number,
            'issued_at' => $letter->issued_at?->toDateString(),
            'signer_name' => $letter->signer_name,
            'signer_title' => $letter->signer_title,
        ], 200);
    }

    public function download(Request $request, string $id)
    {
        if (! $request->user()?->can('employee-letter-generate')) {
            return ResponseHelper::jsonResponse(false, 'You do not have permission to download employment certificates.', null, 403);
        }

        $employee = $this->letterService->findEmployeeWithTrashed($id);
        $letter = EmploymentLetter::where('employee_profile_id', $employee->id)->first();

        if (! $letter) {
            $letter = $this->letterService->generateOrGet($employee, $request->user(), null, null, $request);
        }

        $pdf = $this->letterService->buildPdf($letter, $employee, $request->user(), $request);

        return response($pdf['content'], 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$pdf['filename'].'"',
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
        ]);
    }
}
