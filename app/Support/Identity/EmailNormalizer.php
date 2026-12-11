<?php

namespace App\Support\Identity;

use InvalidArgumentException;

final class EmailNormalizer
{
    public static function normalize(mixed $email): string
    {
        if (! is_string($email)) {
            throw new InvalidArgumentException('Email must be a string.');
        }

        return mb_strtolower(trim($email));
    }
}
