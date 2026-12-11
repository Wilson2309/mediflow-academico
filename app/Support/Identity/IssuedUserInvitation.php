<?php

namespace App\Support\Identity;

use App\Models\UserInvitation;

final readonly class IssuedUserInvitation
{
    public function __construct(
        public UserInvitation $invitation,
        private string $rawToken,
    ) {}

    public function rawToken(): string
    {
        return $this->rawToken;
    }
}
