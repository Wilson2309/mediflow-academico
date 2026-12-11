<?php

namespace App\Support\Identity;

use Spatie\Permission\Models\Role;

final class ClinicalInvitationRoles
{
    public const NAMES = [
        'administrador',
        'medico',
        'recepcionista',
        'caja_finanzas',
    ];

    public static function allows(?Role $role): bool
    {
        return $role !== null
            && $role->guard_name === 'web'
            && in_array($role->name, self::NAMES, true);
    }

    public static function label(string $role): string
    {
        return match ($role) {
            'administrador' => 'Administrador',
            'medico' => 'Médico',
            'recepcionista' => 'Recepcionista',
            'caja_finanzas' => 'Caja / Finanzas',
            default => 'Personal de la clínica',
        };
    }
}
