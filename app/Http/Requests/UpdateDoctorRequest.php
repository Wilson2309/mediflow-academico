<?php

namespace App\Http\Requests;

use App\Services\DoctorManagementService;
use Illuminate\Foundation\Http\FormRequest;

class UpdateDoctorRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $branchSelection = $this->input('branch_selection');

        if (is_scalar($branchSelection) && (string) $branchSelection === '1' && ! $this->exists('branch_ids')) {
            $this->merge(['branch_ids' => []]);
        }
    }

    public function authorize(): bool
    {
        if (! $this->user()) {
            return false;
        }
        app(DoctorManagementService::class)->authorizeDoctor(
            $this->user(), $this->route('doctor'), 'doctors.update'
        );

        return true;
    }

    public function rules(): array
    {
        $service = app(DoctorManagementService::class);

        $rules = $service->rules($this->user(), $service->clinic($this->user(), 'doctors.update'), $this->route('doctor'));
        $rules['branch_selection'] = ['sometimes', 'in:1'];

        return $rules;
    }
}
