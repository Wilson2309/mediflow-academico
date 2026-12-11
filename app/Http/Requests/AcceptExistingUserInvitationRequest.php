<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class AcceptExistingUserInvitationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $rules = [];

        foreach (array_keys($this->all()) as $field) {
            if ($field !== '_token') {
                $rules[$field] = ['prohibited'];
            }
        }

        return $rules;
    }
}
