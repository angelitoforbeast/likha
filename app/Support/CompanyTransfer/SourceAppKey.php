<?php

namespace App\Support\CompanyTransfer;

use App\Support\ConfigTransfer;

/**
 * Amendment 371-1: the app key of the server a company came from, received sealed with `company:export-config
 * --with-app-key` and kept by `company:import-config` only as storage/app/company-transfer/source-app-key-<slug>
 * (0600). The data move (spec 372) reads it to decrypt values the source server encrypted and re-encrypts them with this
 * server's own key. Never in env, the database, output or logs, and never used as this server's app key.
 * `company:transfer-key --forget` deletes it with the rest of the transfer folder.
 */
final class SourceAppKey
{
    public const PREFIX = 'source-app-key-';

    /** The source app key of $slug as it was in that server's config (e.g. `base64:...`), or null when there is none. */
    public static function for(string $slug): ?string
    {
        $path = self::path($slug);
        if ($path === null || !is_file($path)) return null;
        $key = trim((string) file_get_contents($path));

        return $key === '' ? null : $key;
    }

    /** Deletes $slug's source app key file; true when there was one. */
    public static function forget(string $slug): bool
    {
        $path = self::path($slug);

        return $path !== null && is_file($path) && @unlink($path);
    }

    /** Writes $slug's source app key file (0600 in the 0700 transfer folder). Only company:import-config calls it. */
    public static function store(string $slug, string $key): void
    {
        $path = self::path($slug);
        if ($path === null) throw new \InvalidArgumentException('not a company slug');
        ConfigTransfer::writePrivate(basename($path), $key . "\n");
    }

    /** The file of $slug, or null when $slug is not a company slug (letters, digits, `_` and `-` only). */
    public static function path(string $slug): ?string
    {
        if (!preg_match('/^[a-z0-9_-]+$/', $slug)) return null;

        return ConfigTransfer::folder() . DIRECTORY_SEPARATOR . self::PREFIX . $slug;
    }
}
