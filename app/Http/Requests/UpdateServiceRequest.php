<?php

namespace App\Http\Requests;

use App\Models\Service;
use App\Models\User;
use App\Services\ServiceBranchManagementService;

class UpdateServiceRequest extends StoreServiceRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        $service = $this->route('service');
        if (! $user instanceof User || ! $service instanceof Service) {
            return false;
        }
        app(ServiceBranchManagementService::class)->authorizeService($user, $service, 'services.update');

        return true;
    }
}
