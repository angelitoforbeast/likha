<?php

namespace App\Services\GoogleSignIn;

use RuntimeException;

/** Spec 391: a Google sign-in, link or Gmail change that is refused, with the text people see. */
final class GmailRefused extends RuntimeException
{
    public const NOT_LINKED = 'This Google account is not linked to an account here. Ask your CEO.';
    public const DEACTIVATED = 'This account is deactivated. Ask your CEO.';
    public const TAKEN = 'This Google account is already linked to another account.';
    public const GMAIL_TAKEN = 'This Gmail is already used by another account.';
    public const UNVERIFIED = 'Google did not confirm this Gmail address. Use another Google account.';
    public const FAILED = 'Google sign-in did not work. Try again.';
    public const CANCELLED = 'Google sign-in was cancelled.';
    public const BAD_GMAIL = 'Write a valid Gmail address.';
    public const WRONG_PERSON = 'This Gmail link was started by another account. Start it again from your profile.';

    public function __construct(string $message, public readonly string $reason = 'refused')
    {
        parent::__construct($message);
    }
}
