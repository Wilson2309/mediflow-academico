<?php

namespace App\Http\Requests\Auth;

use App\Support\ControlledResponse;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

final class MfaRecoveryChallengeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('code'))) {
            $this->merge(['code' => strtoupper(trim($this->input('code')))]);
        }
    }

    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'regex:/^[A-F0-9]{5}(?:-[A-F0-9]{5}){3}$/'],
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
