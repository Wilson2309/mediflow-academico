<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Hash;

final class NotCurrentPassword implements ValidationRule
{
    public function __construct(private readonly string $currentPasswordHash) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_string($value) && Hash::check($value, $this->currentPasswordHash)) {
            $fail('La nueva contraseña debe ser diferente de la actual.');
        }
    }
}
