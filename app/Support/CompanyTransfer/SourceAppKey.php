<?php

namespace App\Support\CompanyTransfer;

/**
 * STUB for spec 372 until spec 371 (branch feat/371-company-config-transfer) is merged; 371 brings the real class with
 * this signature, and merging it replaces this file. The source server's APP_KEY for a company, delivered sealed by
 * 371 and stored as storage/app/company-transfer/source-app-key-<slug> (mode 600), the value as the source had it
 * (`base64:...`). Never printed or logged.
 */
class SourceAppKey
{
    /** @var array<string, ?string> */
    private static array $memo = [];

    public static function for(string $slug): ?string
    {
        if (array_key_exists($slug, self::$memo)) return self::$memo[$slug];
        $path = storage_path('app/company-transfer/source-app-key-' . $slug);
        $raw = is_file($path) ? trim((string) file_get_contents($path)) : '';

        return self::$memo[$slug] = $raw !== '' ? $raw : null;
    }

    public static function forget(string $slug): void
    {
        unset(self::$memo[$slug]);
    }
}
