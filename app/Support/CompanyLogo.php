<?php

namespace App\Support;

use App\Services\CompanySignup\SignupLogo;
use App\Services\CompanySignup\SignupRefused;
use App\Services\CompanySignup\SignupRequests;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Amendment 462-2: the company logo set by its Owner or CEO on /company/settings (and the bot's identity API). The
 * sign-up logo's checks, decoding and place (SignupLogo: PNG, JPEG or WebP by their bytes, at most its MAX_BYTES, drawn
 * again as a PNG on the private `local` disk, served by a signed link). Amendment 462-3: the sign-up's limit (1 MB) is
 * the limit here too, and the bot sends the picture as base64 in its signed JSON body as the sign-up does.
 * Replacing or removing deletes the old file, unless a sign-up request still points at it (an approved company starts
 * with its request's file; the platform admins still show it).
 */
final class CompanyLogo
{
    public const MAX_BYTES = SignupLogo::MAX_BYTES;
    public const REFUSED = SignupLogo::REFUSED;

    /** Stores the upload; the stored path, or null when it is refused (REFUSED). */
    public static function fromUpload(?UploadedFile $file): ?string
    {
        if ($file === null) return null;

        return self::store(fn () => SignupLogo::fromUpload($file));
    }

    /** Stores a base64 picture sent by the bot; the stored path, or null when it is refused. */
    public static function fromBase64(mixed $b64): ?string
    {
        return self::store(fn () => SignupLogo::fromBase64($b64));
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

    private static function store(\Closure $store): ?string
    {
        try {
            return $store();
        } catch (SignupRefused) {
            return null;
        }
    }

    private static function delete(string $path): void
    {
        if (!preg_match('#^' . SignupLogo::DIR . '/([A-Za-z0-9]{40})\.png$#D', $path, $m)) return;
        try {
            $used = DB::table('app_settings')->where('key', 'like', SignupRequests::PREFIX . '%')->where('value', 'like', '%' . $m[1] . '%')->exists();
            if (!$used) Storage::disk('local')->delete($path);
        } catch (\Throwable) {
        }
    }
}
