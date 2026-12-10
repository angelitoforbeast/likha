<?php

namespace App\Support\CompanyMove;

use App\Support\CompanyTransfer\SourceAppKey as TransferKey;
use Illuminate\Encryption\Encrypter;
use RuntimeException;

/**
 * Spec 372: the source server's APP_KEY as an encrypter, for one company. The key comes only from spec 371's reader,
 * App\Support\CompanyTransfer\SourceAppKey::for($slug) (file storage/app/company-transfer/source-app-key-<slug>,
 * mode 600, the value as the source had it: `base64:...`). The key is never printed or logged.
 */
class SourceAppKey
{
    /** @var array<string, Encrypter> */
    private static array $memo = [];

    /** The file 371 writes (only for the mode check here; the key itself is read through 371's reader). */
    public static function path(string $co): string
    {
        return storage_path('app/company-transfer/source-app-key-' . $co);
    }

    /** Why the key cannot be used, or null when it can. */
    public static function problem(string $co): ?string
    {
        $path = self::path($co);
        if (TransferKey::for($co) === null) return 'the source app key of ' . $co . ' is missing (spec 371 delivers it to ' . $path . ')';
        if (DIRECTORY_SEPARATOR === '/' && is_file($path) && (fileperms($path) & 0077) !== 0) return 'the source app key file must be readable by its owner only (chmod 600)';
        try {
            self::encrypter($co);
        } catch (\Throwable) {
            return 'the source app key of ' . $co . ' is not a usable key';
        }

        return null;
    }

    public static function encrypter(string $co): Encrypter
    {
        if (isset(self::$memo[$co])) return self::$memo[$co];
        $raw = TransferKey::for($co);
        if ($raw === null) throw new RuntimeException('The source app key is missing.');
        $key = str_starts_with($raw, 'base64:') ? base64_decode(substr($raw, 7), true) : $raw;
        $cipher = (string) config('app.cipher', 'AES-256-CBC');
        if (!is_string($key) || !Encrypter::supported($key, $cipher)) throw new RuntimeException('The source app key is not a usable key.');

        return self::$memo[$co] = new Encrypter($key, $cipher);
    }

    public static function flush(?string $co = null): void
    {
        if ($co === null) {
            foreach (array_keys(self::$memo) as $c) TransferKey::forget($c);
            self::$memo = [];

            return;
        }
        unset(self::$memo[$co]);
        TransferKey::forget($co);
    }
}
