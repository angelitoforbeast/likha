<?php

namespace App\Support;

use Illuminate\Support\Facades\Log;

/**
 * Spec 416: the Google credential a company's sheets are read and written with. The only place that knows where it is.
 *
 * Order (the first one found wins):
 *   1. the company's own file, storage/app/google/credentials-<company>.json;
 *   2. the server's file, storage/app/credentials.json (every company's credential before spec 416).
 * A later "Connect Google" source goes first in sources(); every call site gets it through configure().
 *
 * The company is the one of the work in progress (Company::current(): a job's dispatcher, a command's --company, the
 * signed-in user's company), unless the caller names it. Nothing here prints or logs a key: only the source and the
 * domain part of the service account's client_email leave this class.
 */
final class GoogleSheetsAuth
{
    public const SERVER_FILE = 'app/credentials.json';
    public const COMPANY_DIR = 'app/google';

    public const SOURCE_COMPANY = 'company file';
    public const SOURCE_SERVER = 'server default';

    public const DENIED_LOG = 'GOOGLE_SHEET_DENIED';
    public const DENIED_HINT = "share the sheet with this company's Google account or connect Google";

    /** Sets the company's credential on $client (default: the current company) and returns the client. */
    public static function configure(\Google\Client $client, ?string $company = null): \Google\Client
    {
        $client->setAuthConfig(self::source($company)['path']);

        return $client;
    }

    /**
     * The credential $company uses: ['company' => slug, 'source' => SOURCE_*, 'path' => absolute file path].
     *
     * @return array{company: string, source: string, path: string}
     */
    public static function source(?string $company = null): array
    {
        $co = self::company($company);
        $own = self::companyFile($co);
        if ($own !== null && is_file($own)) return ['company' => $co, 'source' => self::SOURCE_COMPANY, 'path' => $own];

        return ['company' => $co, 'source' => self::SOURCE_SERVER, 'path' => self::serverFile()];
    }

    /** The server's file (storage/app/credentials.json). */
    public static function serverFile(): string
    {
        return storage_path(self::SERVER_FILE);
    }

    /** The company's own file, or null for a value that is not a company slug (never a path outside the folder). */
    public static function companyFile(string $company): ?string
    {
        return preg_match('/^[a-z0-9_-]+$/', $company) ? storage_path(self::COMPANY_DIR . '/credentials-' . $company . '.json') : null;
    }

    /**
     * The service account's client_email of the file at $path, or null when the file is missing, is not JSON or has no
     * valid client_email. Only that one field is read out of the decoded file.
     */
    public static function clientEmailOf(string $path): ?string
    {
        if (!is_file($path)) return null;
        $data = json_decode((string) @file_get_contents($path), true);
        $email = is_array($data) ? (string) ($data['client_email'] ?? '') : '';

        return filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null;
    }

    /** The client_email of the credential $company uses (default: the current company), or null. */
    public static function clientEmail(?string $company = null): ?string
    {
        return self::clientEmailOf(self::source($company)['path']);
    }

    /** The part after "@" of an email ('' for null). */
    public static function domain(?string $email): string
    {
        $at = $email === null ? false : strrpos($email, '@');

        return $at === false ? '' : substr($email, $at + 1);
    }

    /** True when Google refused the call with 403 (the sheet is not shared with the credential's account). */
    public static function denied(\Throwable $e): bool
    {
        return (int) $e->getCode() === 403;
    }

    /**
     * One log line when a sheet call of a setting failed with 403: company, setting id, kind, credential source and
     * account domain, and the hint. Nothing for any other error.
     */
    public static function logIfDenied(\Throwable $e, mixed $settingId, string $kind, ?string $company = null): void
    {
        if (!self::denied($e)) return;
        $src = self::source($company);
        try {
            Log::warning(self::DENIED_LOG, [
                'company'    => $src['company'],
                'setting_id' => $settingId,
                'kind'       => $kind,
                'source'     => $src['source'],
                'account'    => self::domain(self::clientEmailOf($src['path'])),
                'hint'       => self::DENIED_HINT,
            ]);
        } catch (\Throwable) {
        }
    }

    private static function company(?string $company): string
    {
        $co = mb_strtolower(trim((string) $company));

        return $co !== '' ? $co : Company::current();
    }
}
