<?php

namespace App\Http\Requests;

use App\Support\Identity\IdentityPasswordPolicy;
use Illuminate\Foundation\Http\FormRequest;

final class AcceptNewUserInvitationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $rules = [
            'password' => IdentityPasswordPolicy::rules(),
            'password_confirmation' => ['required', 'string'],
        ];

        foreach (array_keys($this->all()) as $field) {
            if (! in_array($field, ['_token', 'password', 'password_confirmation'], true)) {
                $rules[$field] = ['prohibited'];
            }
        }

        return $rules;
    }
}
