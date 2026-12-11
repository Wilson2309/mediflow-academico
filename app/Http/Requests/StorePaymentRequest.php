<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StorePaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'branch_id' => ['prohibited'],
            'patient_id' => ['bail', 'required', 'integer', 'min:1', 'exists:patients,id'],
            'appointment_id' => ['bail', 'nullable', 'integer', 'min:1', 'exists:appointments,id'],
            'service_id' => ['bail', 'nullable', 'integer', 'min:1', 'exists:services,id'],
            'amount' => ['required', 'numeric', 'min:0.01', 'max:999999.99'],
            'payment_method' => ['required', 'in:cash,card,transfer,other'],
            'payment_status' => ['required', 'in:pending,paid,cancelled,refunded'],
            'payment_date' => ['nullable', 'date'],
            'notes' => ['nullable', 'string'],
        ];
    }
}
