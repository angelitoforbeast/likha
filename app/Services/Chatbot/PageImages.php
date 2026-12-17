<?php

namespace App\Services\Chatbot;

use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Spec 421 Generate: the page's pictures made on the server from fixed templates (no paid image AI): a product photo
 * (cropped square) under a dark band with the step's words, or a colour ground when there is no photo. 1080 × 1080 PNG.
 *
 * Product photos are read only from the Image Host (or a host in services.image_host.photo_hosts), never from any other
 * address a person typed (the server never fetches an arbitrary link). The font is the first one found of
 * services.image_host.font and the usual system fonts; with none, GD's own font, enlarged.
 */
class PageImages
{
    public const SIZE = 1080;
    private const FONTS = [
        '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf',
        '/usr/share/fonts/truetype/liberation/LiberationSans-Bold.ttf',
        '/usr/share/fonts/dejavu/DejaVuSans-Bold.ttf',
        'C:/Windows/Fonts/arialbd.ttf',
    ];
    private const MAX_PHOTO = 10 * 1024 * 1024;

    /** Amendment 421-4: the most pixels a product photo may have to be decoded (about 96 MB of memory in GD). */
    public const MAX_PIXELS = 24_000_000;

    /** @var array<string, \GdImage|null> */
    private array $photos = [];

    public static function available(): bool
    {
        return extension_loaded('gd') && function_exists('imagecreatetruecolor');
    }

    /**
     * Amendment 421-4: whether a downloaded photo may be decoded: at most 10 MB and 24 million pixels, read from its header
     * before anything is decoded (a larger one is left out, so a picture never takes the server's memory).
     */
    public static function decodable(string $body): bool
    {
        if ($body === '' || strlen($body) > self::MAX_PHOTO) return false;
        $size = @getimagesizefromstring($body);

        return is_array($size) && (int) $size[0] > 0 && (int) $size[1] > 0 && (int) $size[0] * (int) $size[1] <= self::MAX_PIXELS;
    }

    /** Whether the server reads this photo link (https, on the Image Host or an allowed host). */
    public static function readable(string $url): bool
    {
        if (!preg_match('#^https://#i', $url)) return false;
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $hosts = array_filter(array_map('strtolower', array_merge(
            [(string) parse_url((string) config('services.image_host.url', 'https://botcake.pro'), PHP_URL_HOST)],
            (array) config('services.image_host.photo_hosts', []),
        )));

        return $host !== '' && in_array($host, $hosts, true);
    }

    /**
     * One picture: $photo a product photo link (or null), $title the big words, $sub the small line under them, $badge a
     * short label at the top (e.g. "Step 2"), $seed the colour of the ground when there is no photo.
     */
    public function make(?string $photo, string $title, string $sub = '', string $badge = '', string $seed = ''): string
    {
        $s = self::SIZE;
        $im = imagecreatetruecolor($s, $s);
        imagealphablending($im, true);
        $src = $photo !== null ? $this->photo($photo) : null;
        if ($src !== null) {
            $w = imagesx($src);
            $h = imagesy($src);
            $side = min($w, $h);
            imagecopyresampled($im, $src, 0, 0, (int) (($w - $side) / 2), (int) (($h - $side) / 2), $s, $s, $side, $side);
        } else {
            $hue = hexdec(substr(md5($seed ?: $title), 0, 2)) / 255 * 360;
            for ($y = 0; $y < $s; $y += 4) {
                [$r, $g, $b] = self::hsl($hue, 0.55, 0.30 + 0.18 * $y / $s);
                imagefilledrectangle($im, 0, $y, $s, $y + 3, imagecolorallocate($im, $r, $g, $b));
            }
        }
        // The dark band at the bottom, darker downwards, under the words.
        for ($y = (int) ($s * 0.52); $y < $s; $y += 2) {
            $a = (int) max(0, 127 - (($y - $s * 0.52) / ($s * 0.48)) * 105);
            imagefilledrectangle($im, 0, $y, $s, $y + 1, imagecolorallocatealpha($im, 10, 12, 20, $a));
        }
        $white = imagecolorallocate($im, 255, 255, 255);
        $soft = imagecolorallocate($im, 225, 230, 240);
        if ($badge !== '') {
            $this->text($im, mb_strtoupper($badge), 64, 64, 34, $white, 20, imagecolorallocatealpha($im, 37, 99, 235, 10));
        }
        $lines = $this->wrap($title, 62, $s - 128, 3);
        $subLines = $sub === '' ? [] : $this->wrap($sub, 34, $s - 128, 2);
        $y = $s - 80 - count($subLines) * 48 - ($subLines ? 18 : 0) - count($lines) * 78;
        foreach ($lines as $l) { $this->text($im, $l, 64, $y, 62, $white); $y += 78; }
        $y += $subLines ? 18 : 0;
        foreach ($subLines as $l) { $this->text($im, $l, 64, $y, 34, $soft); $y += 48; }

        ob_start();
        imagepng($im, null, 6);
        $png = (string) ob_get_clean();
        imagedestroy($im);

        return $png;
    }

    private function photo(string $url): ?\GdImage
    {
        if (array_key_exists($url, $this->photos)) return $this->photos[$url];
        $img = null;
        if (self::readable($url)) {
            try {
                // Amendment 421-4: the download stops past 10 MB (by its length, or while it comes).
                $res = Http::timeout(15)->withoutRedirecting()->withOptions(['progress' => function ($total, $got) {
                    if ($total > self::MAX_PHOTO || $got > self::MAX_PHOTO) throw new \RuntimeException('photo over 10 MB');
                }])->get($url);
                $body = (string) $res->body();
                if ($res->successful() && self::decodable($body)) {
                    $img = @imagecreatefromstring($body) ?: null;
                }
            } catch (Throwable) {
                $img = null;
            }
        }

        return $this->photos[$url] = $img;
    }

    private static function font(): ?string
    {
        foreach (array_merge([(string) config('services.image_host.font', '')], self::FONTS) as $f) {
            if ($f !== '' && is_file($f) && function_exists('imagettftext')) return $f;
        }

        return null;
    }

    /** @return array<int, string> the words in lines that fit $width, at most $max lines (the last ends with … when cut) */
    private function wrap(string $text, int $size, int $width, int $max): array
    {
        $words = preg_split('/\s+/u', trim($text)) ?: [];
        $lines = [];
        $line = '';
        foreach ($words as $w) {
            $try = $line === '' ? $w : $line . ' ' . $w;
            if ($line !== '' && $this->width($try, $size) > $width) { $lines[] = $line; $line = $w; } else $line = $try;
        }
        if ($line !== '') $lines[] = $line;
        if (count($lines) > $max) { $lines = array_slice($lines, 0, $max); $lines[$max - 1] = rtrim($lines[$max - 1], '.,; ') . '…'; }

        return $lines;
    }

    private function width(string $text, int $size): int
    {
        $font = self::font();
        if ($font === null) return (int) (mb_strlen($text) * $size * 0.6);
        $box = imagettfbbox($size, 0, $font, $text);

        return $box === false ? 0 : abs($box[2] - $box[0]);
    }

    /** Words at x and y (the top of the line), with a filled pill behind them when $pill is given. */
    private function text(\GdImage $im, string $text, int $x, int $y, int $size, int $color, int $pad = 0, ?int $pill = null): void
    {
        $font = self::font();
        if ($pill !== null) imagefilledrectangle($im, $x - $pad, $y - $pad, $x + $this->width($text, $size) + $pad, $y + $size + $pad, $pill);
        if ($font !== null) {
            imagettftext($im, $size, 0, $x, $y + $size, $color, $font, $text);
            return;
        }
        // No font file: GD's own font, drawn small and enlarged.
        $ascii = (string) preg_replace('/[^\x20-\x7E]/', '?', $text);
        $w = max(1, imagefontwidth(5) * strlen($ascii));
        $small = imagecreatetruecolor($w, imagefontheight(5));
        imagesavealpha($small, true);
        imagefill($small, 0, 0, imagecolorallocatealpha($small, 0, 0, 0, 127));
        $rgb = imagecolorsforindex($im, $color);
        imagestring($small, 5, 0, 0, $ascii, imagecolorallocate($small, $rgb['red'], $rgb['green'], $rgb['blue']));
        $scale = $size / imagefontheight(5) * 1.2;
        imagecopyresampled($im, $small, $x, $y, 0, 0, (int) ($w * $scale), (int) (imagefontheight(5) * $scale), $w, imagefontheight(5));
        imagedestroy($small);
    }

    /** @return array{0: int, 1: int, 2: int} */
    private static function hsl(float $h, float $s, float $l): array
    {
        $c = (1 - abs(2 * $l - 1)) * $s;
        $x = $c * (1 - abs(fmod($h / 60, 2) - 1));
        $m = $l - $c / 2;
        [$r, $g, $b] = match (true) { $h < 60 => [$c, $x, 0], $h < 120 => [$x, $c, 0], $h < 180 => [0, $c, $x], $h < 240 => [0, $x, $c], $h < 300 => [$x, 0, $c], default => [$c, 0, $x] };

        return [(int) (($r + $m) * 255), (int) (($g + $m) * 255), (int) (($b + $m) * 255)];
    }
}
