<?php

namespace App\Http\Requests;

use App\Services\AppointmentBookingService;
use Illuminate\Foundation\Http\FormRequest;

class StoreAppointmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return auth()->check();
    }

    public function rules(): array
    {
        return AppointmentBookingService::rules();
    }
}
