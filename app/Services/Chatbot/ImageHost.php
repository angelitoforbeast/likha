<?php

namespace App\Services\Chatbot;

use App\Models\AppSetting;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Spec 421: uploads a picture to the Image Host (botcake.pro) through its upload API (spec 162 contract part A) with
 * the company's key, into the folder named after the page's Meta page ID, and gives back the public link. The site does
 * not keep or list the images (note 421-3: people see only the images their pages already use and the ones Generate
 * makes; no library, no browsing of the Image Host's folders).
 *
 * The key: the app setting image_host.api_key (encrypted, per company) wins over config services.image_host.key.
 */
class ImageHost
{
    public const SETTING = 'image_host.api_key';
    public const MISSING = 'Image Host key missing';
    public const MAX_BYTES = 10 * 1024 * 1024;
    public const TYPES = ['jpg', 'jpeg', 'png', 'webp', 'gif'];

    public function hasKey(): bool
    {
        return $this->key() !== '';
    }

    /**
     * @return array{ok: bool, url?: string, error?: string}
     */
    public function upload(string $bytes, string $filename, string $folder): array
    {
        $key = $this->key();
        if ($key === '') return ['ok' => false, 'error' => self::MISSING];
        if ($bytes === '' || strlen($bytes) > self::MAX_BYTES) return ['ok' => false, 'error' => 'The picture is empty or over 10 MB.'];
        $folder = self::folder($folder);
        try {
            $r = Http::timeout((int) config('services.image_host.timeout', 20))->withToken($key)->acceptJson()
                ->attach('file', $bytes, $filename)
                ->post(config('services.image_host.url', 'https://botcake.pro') . '/api/v1/images', ['folder' => $folder]);
        } catch (Throwable $e) {
            report($e);
            return ['ok' => false, 'error' => 'The Image Host did not answer.'];
        }
        $url = (string) $r->json('url', '');
        if ($r->status() === 201 && preg_match('#^https://#i', $url)) return ['ok' => true, 'url' => $url];
        $msg = match ((string) $r->json('error', '')) {
            'unauthorized' => 'The Image Host refused the key.',
            'invalid_file' => 'The Image Host refused the file: use a JPG, PNG, WEBP or GIF picture.',
            'too_large' => 'The picture is too large for the Image Host.',
            'rate_limited' => 'Too many uploads: try again in a minute.',
            default => 'The Image Host could not take the picture (' . $r->status() . ').',
        };

        return ['ok' => false, 'error' => $msg];
    }

    /** @return array{ok: bool, url?: string, error?: string} */
    public function uploadFile(UploadedFile $file, string $folder): array
    {
        $ext = strtolower($file->getClientOriginalExtension() ?: (string) $file->extension());
        if (!in_array($ext, self::TYPES, true) || !str_starts_with((string) $file->getMimeType(), 'image/')) {
            return ['ok' => false, 'error' => 'Use a JPG, PNG, WEBP or GIF picture.'];
        }
        if ($file->getSize() > self::MAX_BYTES) return ['ok' => false, 'error' => 'The picture is over 10 MB.'];

        return $this->upload((string) file_get_contents($file->getRealPath()), 'picture.' . $ext, $folder);
    }

    /** The Image Host folder: the page's Meta page ID, else its name, in the allowed characters. */
    public static function folder(string $name): string
    {
        $f = trim((string) preg_replace('/[^A-Za-z0-9 _.-]+/', '-', $name), ' -.');

        return $f === '' ? 'pages' : substr($f, 0, 100);
    }

    private function key(): string
    {
        try {
            $stored = (string) AppSetting::get(self::SETTING, '');
            if ($stored !== '') return trim(Crypt::decryptString($stored));
        } catch (Throwable) {
            // A row that does not decrypt is no key: fall back to the config.
        }

        return trim((string) config('services.image_host.key', ''));
    }
}
