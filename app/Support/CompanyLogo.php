<?php

namespace App\Support;

use App\Services\CompanySignup\SignupLogo;
use App\Services\CompanySignup\SignupRefused;
use App\Services\CompanySignup\SignupRequests;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * Amendment 462-2: the company logo set by its Owner or CEO on /company/settings (and the bot's identity API). The same
 * checks and place as the sign-up logo (SignupLogo: PNG, JPEG or WebP by their bytes, drawn again as a PNG on the private
 * `local` disk, served by a signed link), up to MAX_BYTES. Replacing or removing deletes the old file, unless a sign-up
 * request still points at it (an approved company starts with its request's file; the platform admins still show it).
 */
final class CompanyLogo
{
    public const MAX_BYTES = 2097152;
    public const REFUSED = 'The logo must be a PNG, JPG or WebP picture of at most 2 MB.';

    /** Stores the upload; the stored path, or null when it is refused (REFUSED). */
    public static function fromUpload(?UploadedFile $file): ?string
    {
        if ($file === null || !$file->isValid() || $file->getSize() === false || $file->getSize() > self::MAX_BYTES) return null;

        return self::fromBytes((string) file_get_contents($file->getRealPath()));
    }

    /** Stores a base64 picture sent by the bot; the stored path, or null when it is refused. */
    public static function fromBase64(mixed $b64): ?string
    {
        if (!is_string($b64) || $b64 === '' || strlen($b64) > (int) ceil(self::MAX_BYTES * 4 / 3) + 4) return null;
        $bytes = base64_decode($b64, true);

        return is_string($bytes) ? self::fromBytes($bytes) : null;
    }

    /** $path (just stored) becomes $co's logo; the old file is deleted. */
    public static function replace(string $co, string $path): void
    {
        $old = CompanyProfile::logo($co);
        CompanyProfile::saveLogo($co, $path);
        if ($old !== null && $old !== $path) self::delete($old);
    }

    /** $co has no logo any more (the page shows the initials); the old file is deleted. */
    public static function remove(string $co): void
    {
        $old = CompanyProfile::logo($co);
        if ($old === null) return;
        CompanyProfile::saveLogo($co, '');
        self::delete($old);
    }

    /** Deletes a stored file just made (a save that failed after it). */
    public static function discard(?string $path): void
    {
        if ($path !== null) self::delete($path);
    }

    private static function fromBytes(string $bytes): ?string
    {
        try {
            return SignupLogo::fromBytes($bytes, self::MAX_BYTES);
        } catch (SignupRefused) {
            return null;
        }
    }

    private static function delete(string $path): void
    {
        if (!preg_match('#^' . SignupLogo::DIR . '/([A-Za-z0-9]{40})\.png$#D', $path, $m)) return;
        try {
            $used = \Illuminate\Support\Facades\DB::table('app_settings')->where('key', 'like', SignupRequests::PREFIX . '%')
                ->where('value', 'like', '%' . $m[1] . '%')->exists();
            if (!$used) Storage::disk('local')->delete($path);
        } catch (\Throwable) {
        }
    }
}
