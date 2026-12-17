<?php

namespace App\Services\CompanySignup;

use RuntimeException;

/** Spec 414: a refused sign-up step. The code is the identity API's error code; the message is for people. */
final class SignupRefused extends RuntimeException
{
    public const MESSAGES = [
        'account_exists' => 'This Gmail is already used by an account.',
        'request_pending' => 'This Gmail already has a request waiting for approval.',
        'not_found' => 'Not found.',
        'not_pending' => 'This request is no longer waiting for approval.',
        'cannot_approve' => 'This company can not be approved on this server.',
        'invalid' => 'Check the form.',
    ];

    public const STATUS = ['account_exists' => 409, 'request_pending' => 409, 'not_found' => 404, 'not_pending' => 409,
        'cannot_approve' => 409, 'invalid' => 422];

    /** @param array<string, string> $errors field => message (invalid) */
    public function __construct(public readonly string $errorCode, ?string $message = null, public readonly array $errors = [])
    {
        parent::__construct($message ?? (self::MESSAGES[$errorCode] ?? 'Not allowed.'));
    }
}
