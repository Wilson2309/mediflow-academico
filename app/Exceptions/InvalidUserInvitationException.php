<?php

namespace App\Exceptions;

use RuntimeException;

final class InvalidUserInvitationException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('La invitación ya no es válida o ha expirado.');
    }
}
