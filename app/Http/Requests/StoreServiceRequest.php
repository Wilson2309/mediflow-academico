<?php

namespace App\Http\Requests;

use App\Models\Service;
use App\Services\ServiceBranchManagementService;
use Illuminate\Foundation\Http\FormRequest;

class StoreServiceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return auth()->check();
    }

    protected function prepareForValidation(): void
    {
        $this->merge(ServiceBranchManagementService::normalizeSelection($this->all()));
    }

    public function rules(): array
    {
        $service = $this->route('service');

        return app(ServiceBranchManagementService::class)->rules($this->user(), $service instanceof Service ? $service : null);
    }
}
