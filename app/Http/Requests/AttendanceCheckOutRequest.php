<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;

class AttendanceCheckOutRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'employee_id' => ['required', 'integer', 'exists:employee_profiles,id'],
            'check_out_lat' => ['required', 'numeric'],
            'check_out_long' => ['required', 'numeric'],
            'photo' => ['required', 'file', 'image', 'mimes:jpeg,jpg,png,webp', 'max:500', 'dimensions:min_width=50,min_height=50,max_width=4096,max_height=4096'],
            'notes' => ['nullable', 'string', 'max:500'],
        ];
    }

    public function messages(): array
    {
        return [
            'employee_id.required' => 'Your account is not linked to an employee profile.',
            'photo.required' => 'A live selfie photo is required to clock out.',
            'photo.image' => 'Selfie photo must be a valid image file.',
            'photo.mimes' => 'Selfie photo must be a JPEG, PNG, or WebP image.',
            'photo.max' => 'Selfie photo must not exceed 500 KB.',
            'photo.dimensions' => 'Selfie photo dimensions must be between 50x50 and 4096x4096 pixels.',
        ];
    }

    public function attributes()
    {
        return [
            'employee_id' => 'Employee',
            'check_out_lat' => 'Latitude',
            'check_out_long' => 'Longitude',
            'notes' => 'Notes',
        ];
    }

    /**
     * Prepare the data for validation.
     */
    protected function prepareForValidation(): void
    {
        $this->merge([
            'employee_id' => Auth::user()?->employeeProfile?->id,
        ]);
    }
}
