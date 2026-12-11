<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ReportFilterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return auth()->check();
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $clinicId = auth()->user()?->current_clinic_id;
        $routeName = (string) $this->route()?->getName();
        $rules = [
            'clinic_id' => ['prohibited'],
            'branch_id' => ['bail', 'nullable', 'integer', 'min:1'],
            'scope' => ['bail', 'nullable', 'string', Rule::in(['branch', 'all_authorized', 'historical', 'legacy'])],
            'start_date' => ['bail', 'nullable', 'string', 'date_format:Y-m-d'],
            'end_date' => ['bail', 'nullable', 'string', 'date_format:Y-m-d', Rule::when(is_string($this->input('start_date')), 'after_or_equal:start_date')],
            'doctor_id' => ['bail', 'nullable', 'integer', Rule::exists('doctors', 'id')->where('clinic_id', $clinicId)],
            'service_id' => ['bail', 'nullable', 'integer', Rule::exists('services', 'id')->where('clinic_id', $clinicId)],
            'patient_id' => ['bail', 'nullable', 'integer', Rule::exists('patients', 'id')->where('clinic_id', $clinicId)],
            'specialty_id' => ['bail', 'nullable', 'integer', 'exists:specialties,id'],
            'payment_status' => ['bail', 'nullable', 'string', Rule::in(['pending', 'paid', 'cancelled', 'refunded'])],
            'payment_method' => ['bail', 'nullable', 'string', Rule::in(['cash', 'card', 'transfer', 'other'])],
        ];

        $rules['status'] = match ($routeName) {
            'reports.appointments', 'reports.appointments.export.pdf', 'reports.appointments.export.csv', 'reports.appointments.export.xlsx', 'reports.appointments.print' => ['bail', 'nullable', 'string', Rule::in(['scheduled', 'confirmed', 'completed', 'cancelled', 'no_show'])],
            'reports.patients', 'reports.doctors', 'reports.services' => ['bail', 'nullable', 'string', Rule::in(['active', 'inactive'])],
            default => ['bail', 'nullable', 'string', Rule::in(['scheduled', 'confirmed', 'completed', 'cancelled', 'no_show', 'active', 'inactive'])],
        };

        return $rules;
    }
}
