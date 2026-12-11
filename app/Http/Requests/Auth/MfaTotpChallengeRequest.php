<?php

namespace App\Http\Requests\Auth;

use App\Support\ControlledResponse;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

final class MfaTotpChallengeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'regex:/^\d{6}$/'],
        ];
    }

    protected function failedValidation(Validator $validator): never
    {
        if ($this->expectsJson()) {
            throw new HttpResponseException(
                ControlledResponse::jsonError(422, 'VALIDATION_ERROR'),
            );
        }

        throw new HttpResponseException(
            redirect()->route('mfa.challenge.show')->withErrors($validator),
        );
    }
}
