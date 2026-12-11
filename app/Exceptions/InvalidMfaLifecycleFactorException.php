<?php

namespace App\Exceptions;

use RuntimeException;

final class InvalidMfaLifecycleFactorException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('No pudimos verificar el factor de seguridad.');
    }
}
