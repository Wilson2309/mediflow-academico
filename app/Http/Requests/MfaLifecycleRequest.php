<?php

namespace App\Http\Requests;

use App\Models\User;
use App\Support\ControlledResponse;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\Rule;

final class MfaLifecycleRequest extends FormRequest
{
    public function authorize(): bool
    {
        $verifiedAt = $this->session()->get('identity.mfa_verified_at');
        $user = $this->user();

        return $user instanceof User
            && $user->status === 'active'
            && $user->hasMfaEnabled()
            && $this->session()->get('identity.mfa_verified_user_id') === (int) $user->getKey()
            && is_int($verifiedAt)
            && $verifiedAt > 0
            && $verifiedAt <= now()->timestamp;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('method'))) {
            $this->merge(['method' => strtolower(trim($this->input('method')))]);
        }

        if (is_string($this->input('code'))) {
            $this->merge(['code' => strtoupper(trim($this->input('code')))]);
        }
    }

    public function rules(): array
    {
        return [
            'method' => ['required', 'string', Rule::in(['totp', 'recovery'])],
            'code' => ['required', 'string', 'max:23'],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $method = $this->input('method');
                $code = $this->input('code');

                if (! is_string($method) || ! is_string($code)) {
                    return;
                }

                $validFormat = $method === 'totp'
                    ? preg_match('/^\d{6}$/', $code) === 1
                    : preg_match('/^[A-F0-9]{5}(?:-[A-F0-9]{5}){3}$/', $code) === 1;

                if (! $validFormat) {
                    $validator->errors()->add('code', 'No pudimos verificar el factor de seguridad.');
                }
            },
        ];
    }

    protected function failedAuthorization(): never
    {
        if ($this->expectsJson()) {
            throw new HttpResponseException(
                ControlledResponse::jsonError(403, 'MFA_REQUIRED'),
            );
        }

        throw new HttpResponseException(response('', 403));
    }

    protected function failedValidation(Validator $validator): never
    {
        if ($this->expectsJson()) {
            throw new HttpResponseException(
                ControlledResponse::jsonError(422, 'VALIDATION_ERROR'),
            );
        }

        throw new HttpResponseException(
            redirect()->back()->withErrors($validator),
        );
    }
}
