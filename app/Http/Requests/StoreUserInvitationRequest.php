<?php

namespace App\Http\Requests;

use App\Support\Identity\ClinicalInvitationRoles;
use App\Support\Identity\EmailNormalizer;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreUserInvitationRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $email = $this->input('email');

        if (is_string($email)) {
            $this->merge(['email' => EmailNormalizer::normalize($email)]);
        }
    }

    public function authorize(): bool
    {
        return auth()->check() && (bool) auth()->user()?->activeClinicId();
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:30'],
            'role' => ['required', Rule::in(ClinicalInvitationRoles::NAMES)],
            'clinic_ids' => ['nullable', 'array'],
            'clinic_ids.*' => ['integer', 'distinct', Rule::exists('clinics', 'id')],
            'specialty_id' => ['nullable', Rule::exists('specialties', 'id')],
            'license_number' => ['nullable', 'string', 'max:255', Rule::unique('doctors', 'license_number')],
            'doctor_phone' => ['nullable', 'string', 'max:30'],
            'consultation_fee' => ['required_if:role,medico', 'nullable', 'numeric', 'min:0', 'max:999999.99'],
            'doctor_status' => ['required_if:role,medico', 'nullable', Rule::in(['active', 'inactive'])],
            'clinic_id' => ['prohibited'],
            'role_id' => ['prohibited'],
            'existing_user_id' => ['prohibited'],
            'status' => ['prohibited'],
            'password' => ['prohibited'],
            'password_confirmation' => ['prohibited'],
            'token' => ['prohibited'],
            'token_hash' => ['prohibited'],
            'expires_at' => ['prohibited'],
            'accepted_at' => ['prohibited'],
            'revoked_at' => ['prohibited'],
            'metadata' => ['prohibited'],
        ];
    }
}
