<?php

namespace App\Support\CompanyMove;

use Illuminate\Encryption\Encrypter;
use RuntimeException;

/**
 * Spec 372: the source server's APP_KEY, delivered by spec 371 as a file (config company_move.source_app_key_file,
 * default storage/app/company-transfer/source-app-key). Format: one line holding the key as APP_KEY is written in an env
 * file (`base64:<44 chars>` or a raw 32-byte key for AES-256), an optional trailing newline. The file must be readable by
 * its owner only (mode 600) on a system with Unix permissions. The key is never printed or logged.
 */
class SourceAppKey
{
    private static ?Encrypter $memo = null;

    private static ?string $memoPath = null;

    public static function path(): string
    {
        return (string) config('company_move.source_app_key_file');
    }

    public static function exists(): bool
    {
        return is_file(self::path());
    }

    /** Why the key cannot be used, or null when it can. */
    public static function problem(): ?string
    {
        $path = self::path();
        if (!is_file($path)) return 'the source app key file is missing (' . $path . ')';
        if (DIRECTORY_SEPARATOR === '/' && (fileperms($path) & 0077) !== 0) return 'the source app key file must be readable by its owner only (chmod 600)';
        try {
            self::encrypter();
        } catch (\Throwable $e) {
            return 'the source app key file does not hold a usable key';
        }

        return null;
    }

    public static function encrypter(): Encrypter
    {
        $path = self::path();
        if (self::$memo !== null && self::$memoPath === $path) return self::$memo;
        if (!is_file($path)) throw new RuntimeException('The source app key file is missing.');
        $raw = trim((string) file_get_contents($path));
        $key = str_starts_with($raw, 'base64:') ? base64_decode(substr($raw, 7), true) : $raw;
        $cipher = (string) config('app.cipher', 'AES-256-CBC');
        if (!is_string($key) || !Encrypter::supported($key, $cipher)) throw new RuntimeException('The source app key file does not hold a usable key.');
        self::$memoPath = $path;

        return self::$memo = new Encrypter($key, $cipher);
    }

    public static function flush(): void
    {
        self::$memo = null;
        self::$memoPath = null;
    }
}
