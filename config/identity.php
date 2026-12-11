<?php

return [
    'invitations' => [
        'expiration_hours' => (int) env('IDENTITY_INVITATION_EXPIRATION_HOURS', 48),
        'acceptance_session_minutes' => (int) env('IDENTITY_INVITATION_ACCEPTANCE_SESSION_MINUTES', 15),
    ],

    'passwords' => [
        'minimum' => 12,
        'maximum' => 128,
        'check_compromised' => env('IDENTITY_CHECK_COMPROMISED_PASSWORDS', false),
    ],

    'password_confirmation' => [
        'identity_management_timeout_seconds' => 1200,
        'prescription_sign_timeout_seconds' => 300,
    ],

    'mfa' => [
        'issuer' => 'MediFlow',
        'digits' => 6,
        'period' => 30,
        'window' => 1,
        'recovery_codes' => 8,
        'login_challenge_minutes' => 10,
    ],
];
