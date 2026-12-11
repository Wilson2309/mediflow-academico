<?php

namespace App\Http\Requests;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateUserRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if ($this->boolean('branch_assignments_present') && ! $this->has('branch_ids')) {
            $this->merge(['branch_ids' => []]);
        }
    }

    public function authorize(): bool
    {
        $target = $this->route('user');
        $clinicId = auth()->user()?->activeClinicId();

        return $target instanceof User
            && $clinicId
            && $target->memberships()
                ->where('clinic_id', $clinicId)
                ->whereIn('membership_status', ['active', 'inactive'])
                ->whereHas('clinic', fn ($query) => $query->where('status', 'active'))
                ->exists();
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $clinicId = $this->user()?->activeClinicId();
        $actorId = (int) ($this->user()?->getKey() ?? 0);

        return [
            'name' => ['prohibited'],
            'email' => ['prohibited'],
            'phone' => ['prohibited'],
            'password' => ['prohibited'],
            'password_confirmation' => ['prohibited'],
            'status' => ['prohibited'],
            'role' => ['required', Rule::in(['administrador', 'medico', 'recepcionista', 'caja_finanzas'])],
            'membership_status' => ['required', Rule::in(['active', 'inactive'])],
            'clinic_ids' => ['nullable', 'array'],
            'clinic_ids.*' => ['integer', Rule::exists('clinics', 'id')],
            'branch_assignments_present' => ['sometimes', 'accepted'],
            'branch_ids' => ['sometimes', 'array', 'max:100'],
            'branch_ids.*' => [
                'integer',
                'distinct:strict',
                Rule::exists('branches', 'id')->where(fn ($query) => $query
                    ->where('clinic_id', $clinicId)
                    ->where('status', 'active')
                    ->whereExists(fn ($branchAccess) => $branchAccess
                        ->selectRaw('1')
                        ->from('branch_user')
                        ->whereColumn('branch_user.branch_id', 'branches.id')
                        ->where('branch_user.clinic_id', $clinicId)
                        ->where('branch_user.user_id', $actorId))),
            ],
        ];
    }
}
