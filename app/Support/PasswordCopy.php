<?php

namespace App\Support;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;

/**
 * The copy of a password kept in `users.password_plain` for the CEO's list on /owner/users (spec 369).
 *
 * Stored encrypted with the app key, so a database dump or backup alone does not show it. Every write goes through
 * seal() and the one read through open(). open() never throws and never logs: a value it cannot decrypt (another
 * server's key, a damaged value) comes back as null, and the page shows "—". Laravel also tries the keys in
 * APP_PREVIOUS_KEYS before giving up.
 */
final class PasswordCopy
{
    public static function seal(string $plain): string
    {
        return Crypt::encryptString($plain);
    }

    /** The readable password, or null when the stored value is empty or cannot be decrypted. */
    public static function open(?string $stored): ?string
    {
        if ($stored === null || $stored === '') {
            return null;
        }

        try {
            return Crypt::decryptString($stored);
        } catch (DecryptException) {
            return null;
        }
    }
}
