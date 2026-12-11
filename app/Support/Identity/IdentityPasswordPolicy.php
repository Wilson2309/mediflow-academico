<?php

namespace App\Support\Identity;

use Illuminate\Validation\Rules\Password;

final class IdentityPasswordPolicy
{
    /** @return array<int, mixed> */
    public static function rules(bool $required = true): array
    {
        $rule = Password::min((int) config('identity.passwords.minimum', 12))
            ->max((int) config('identity.passwords.maximum', 128));

        if ((bool) config('identity.passwords.check_compromised', false)) {
            $rule->uncompromised();
        }

        return array_filter([
            $required ? 'required' : 'nullable',
            'string',
            $rule,
            'confirmed',
        ]);
    }
}
