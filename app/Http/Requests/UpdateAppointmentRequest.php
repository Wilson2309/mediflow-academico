<?php

namespace App\Http\Requests;

use App\Services\AppointmentBookingService;

class UpdateAppointmentRequest extends StoreAppointmentRequest
{
    public function rules(): array
    {
        return AppointmentBookingService::rules(update: true);
    }
}
