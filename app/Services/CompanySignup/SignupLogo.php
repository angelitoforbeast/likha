<?php

namespace App\Services\CompanySignup;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Spec 414: a company logo upload, untrusted. Only PNG, JPEG or WebP by their bytes (not the name or the browser's type),
 * at most MAX_BYTES and MAX_SIDE pixels a side. The picture is decoded and drawn again as a PNG of at most OUT_SIDE
 * pixels a side (GD), so nothing but pixels is kept. Stored on the private `local` disk under DIR with a random name, and
 * served only by response(): image/png, nosniff, no caching by anyone in between, as an attachment-free inline image.
 */
final class SignupLogo
{
    public const DIR = 'signup-logos';
    public const MAX_BYTES = 1048576;
    public const MAX_SIDE = 4000;
    public const OUT_SIDE = 512;
    public const REFUSED = 'The logo must be a PNG, JPG or WebP picture of at most 1 MB.';

    /** Stores the upload; returns the stored path. @throws SignupRefused */
    public static function fromUpload(UploadedFile $file): string
    {
        if (!$file->isValid() || $file->getSize() === false || $file->getSize() > self::MAX_BYTES) self::refuse();

        return self::fromBytes((string) file_get_contents($file->getRealPath()));
    }

    /** Stores a base64 picture sent by the bot; returns the stored path. @throws SignupRefused */
    public static function fromBase64(mixed $b64): string
    {
        if (!is_string($b64) || strlen($b64) > (int) ceil(self::MAX_BYTES * 4 / 3) + 4) self::refuse();
        $bytes = base64_decode($b64, true);
        if (!is_string($bytes)) self::refuse();

        return self::fromBytes($bytes);
    }

    /** Spec 462-2: $maxBytes is the company settings' 2 MB there; the sign-up keeps MAX_BYTES. */
    public static function fromBytes(string $bytes, int $maxBytes = self::MAX_BYTES): string
    {
        if ($bytes === '' || strlen($bytes) > $maxBytes) self::refuse();
        $info = @getimagesizefromstring($bytes);
        if (!is_array($info) || !in_array($info[2] ?? null, [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_WEBP], true)) self::refuse();
        [$w, $h] = [(int) $info[0], (int) $info[1]];
        if ($w < 1 || $h < 1 || $w > self::MAX_SIDE || $h > self::MAX_SIDE) self::refuse();
        $src = @imagecreatefromstring($bytes);
        if ($src === false) self::refuse();
        $scale = min(1, self::OUT_SIDE / max($w, $h));
        [$nw, $nh] = [max(1, (int) round($w * $scale)), max(1, (int) round($h * $scale))];
        $out = imagecreatetruecolor($nw, $nh);
        imagealphablending($out, false);
        imagesavealpha($out, true);
        imagefill($out, 0, 0, imagecolorallocatealpha($out, 0, 0, 0, 127));
        imagecopyresampled($out, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
        ob_start();
        imagepng($out);
        $png = (string) ob_get_clean();
        $path = self::DIR . '/' . Str::random(40) . '.png';
        Storage::disk('local')->put($path, $png);

        return $path;
    }

    /** The stored logo as an image answer; 404 for anything that is not a stored logo. */
    public static function response(?string $path): Response
    {
        if (!is_string($path) || !preg_match('#^' . self::DIR . '/[A-Za-z0-9]{40}\.png$#D', $path) || !Storage::disk('local')->exists($path)) abort(404);

        return response(Storage::disk('local')->get($path), 200, [
            'Content-Type' => 'image/png',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Cache-Control' => 'private, no-store',
            'Content-Disposition' => 'inline; filename="logo.png"',
        ]);
    }

    /** @return never */
    private static function refuse(): void
    {
        throw new SignupRefused('invalid', self::REFUSED, ['logo' => self::REFUSED]);
    }
}
