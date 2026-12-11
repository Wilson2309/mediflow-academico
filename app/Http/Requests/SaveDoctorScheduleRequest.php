<?php

namespace App\Http\Requests;

use App\Services\DoctorScheduleService;
use Illuminate\Foundation\Http\FormRequest;

class SaveDoctorScheduleRequest extends FormRequest
{
    public function authorize(): bool
    {
        app(DoctorScheduleService::class)->authorizeDoctor($this->user(), $this->route('doctor'), 'doctors.update');

        return true;
    }

    public function rules(): array
    {
        return DoctorScheduleService::rules($this->all());
    }
}
