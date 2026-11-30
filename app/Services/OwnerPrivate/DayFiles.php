<?php

namespace App\Services\OwnerPrivate;

use App\Services\ItemAliasResolver;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Spec 334: the copy of each saved day of SummaryDays that survives the cache: one file per part and day, on the
 * private local disk (storage/app/private/owner-private-days). Its name is only the version, the part and the day.
 *
 * A file is two lines of plain JSON: what it is (version, part, day, marks, ticket, time, checksum of the second
 * line), then the rows. It is written to a temporary file of its own and renamed, so a half-written file is never
 * read. A file that isn't exactly right (missing, cut, changed, another version, part, day or shape of rows) is as
 * good as none: its day is read again. Trouble with the files never breaks the page; it is logged once per object,
 * which is once per request or run.
 *
 * Which of two results is the newer one is decided by SummaryDays, under its save lock, not here.
 */
class DayFiles
{
    private const DIR = 'owner-private-days';
    /** A temporary file this old (seconds) was left by a writer that died. */
    private const DEAD_AFTER = 3600;
    /** Each count of a projection (RtsProjection's counts of one page, item and price). */
    private const COUNTS = [
        'orders', 'unmatched', 'matched', 'delivered', 'returned', 'for_return',
        'in_transit', 'transit_age_sum', 'resolved_old', 'returned_old', 'transit_rts', 'no_rate',
    ];

    /** How many files were looked for, for the speed test. */
    public static int $reads = 0;

    private bool $warned = false;

    /** Whether the day can have a file: no range reads one from before file_days. */
    public static function keeps(string $day): bool
    {
        return config('owner_private.files', true) && $day >= self::firstDay();
    }

    private static function firstDay(): string
    {
        return now('Asia/Manila')->subDays((int) config('owner_private.file_days', 400))->toDateString();
    }

    /** The saved entry of a day (as it was given to put()), or null. */
    public function get(string $version, string $part, string $day): ?array
    {
        if (!self::keeps($day)) return null;
        self::$reads++;
        try {
            $path = $this->path($version, $part, $day);
            if (!is_file($path)) return null;
            $text = @file_get_contents($path);
            if ($text === false) {
                $this->warn('can\'t be read: ' . basename($path));

                return null;
            }
            $entry = self::parse($text, $version, $part, $day);
            if ($entry === null) $this->warn('is not right and is ignored: ' . basename($path));

            return $entry;
        } catch (\Throwable $e) {
            $this->warn('failed: ' . $e->getMessage());

            return null;
        }
    }

    /** The ticket of the day's file from its first line alone, or 0. Only get() says whether the file is right. */
    public function ticket(string $version, string $part, string $day): int
    {
        if (!self::keeps($day)) return 0;
        self::$reads++;
        try {
            $path = $this->path($version, $part, $day);
            $f = is_file($path) ? @fopen($path, 'r') : false;
            if ($f === false) return 0;
            $head = json_decode((string) fgets($f, 4096), true);
            fclose($f);

            return is_array($head) && is_int($head['n'] ?? null) ? $head['n'] : 0;
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * Writes the day's file. When it can't be written, the older file is removed, so that it never comes back after
     * the newer numbers were shown. Returns whether the file is there.
     */
    public function put(string $version, string $part, string $day, array $entry): bool
    {
        if (!self::keeps($day)) return false;
        $path = null;
        $tmp = null;
        try {
            $path = $this->path($version, $part, $day);
            $body = json_encode($entry['rows'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
            $head = ['v' => $version, 'part' => $part, 'day' => $day, 't' => $entry['t'], 'n' => $entry['n'], 'at' => $entry['at'], 'sum' => md5($body)]
                + array_intersect_key($entry, ['mp' => 1]);   // J&T: the fingerprint of its sender mappings
            $dir = dirname($path);
            if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) throw new \RuntimeException('the folder can\'t be made');
            $tmp = $path . '.tmp-' . Str::random(16);
            if (!$this->write($tmp, json_encode($head, JSON_THROW_ON_ERROR) . "\n" . $body)) throw new \RuntimeException('it can\'t be written');
            if (!@rename($tmp, $path)) throw new \RuntimeException('it can\'t be renamed');

            return true;
        } catch (\Throwable $e) {
            if ($tmp !== null && is_file($tmp)) @unlink($tmp);
            if ($path !== null && is_file($path)) @unlink($path);
            $this->warn("$part $day: " . $e->getMessage());

            return false;
        }
    }

    /** Writes the whole text to $path, or says no (a full disk writes only a part of it). */
    protected function write(string $path, string $text): bool
    {
        return @file_put_contents($path, $text) === strlen($text);
    }

    /**
     * Removes the files that no range can use: those of another version (never read again), of a day before
     * file_days (get() and put() leave those days to the cache), with a name that isn't of a day file, and the
     * temporary files a dead writer left. Returns how many.
     */
    public function prune(string $version, array $parts): int
    {
        if (!config('owner_private.files', true)) return 0;
        $n = 0;
        try {
            $dir = Storage::disk('local')->path(self::DIR);
            $first = self::firstDay();
            foreach (is_dir($dir) ? scandir($dir) : [] as $name) {
                $path = $dir . DIRECTORY_SEPARATOR . $name;
                if (!is_file($path)) continue;
                if (str_contains($name, '.tmp-')) {
                    $keep = time() - (int) @filemtime($path) < self::DEAD_AFTER;
                } else {
                    $keep = preg_match('/^(v\d+)-([a-z]+)-(\d{4}-\d{2}-\d{2})\.json$/', $name, $m)
                        && $m[1] === $version && in_array($m[2], $parts, true) && $m[3] >= $first;
                }
                if (!$keep && @unlink($path)) $n++;
            }
        } catch (\Throwable $e) {
            $this->warn('couldn\'t be cleaned up: ' . $e->getMessage());
        }

        return $n;
    }

    private function path(string $version, string $part, string $day): string
    {
        return Storage::disk('local')->path(self::DIR . "/$version-$part-$day.json");
    }

    private function warn(string $what): void
    {
        if ($this->warned) return;
        $this->warned = true;
        Log::warning('owner_private day file ' . $what);
    }

    private static function parse(string $text, string $version, string $part, string $day): ?array
    {
        $lines = explode("\n", $text);
        if (count($lines) !== 2) return null;
        $h = json_decode($lines[0], true);
        if (!is_array($h) || ($h['v'] ?? null) !== $version || ($h['part'] ?? null) !== $part || ($h['day'] ?? null) !== $day) return null;
        if (!is_int($h['n'] ?? null) || $h['n'] < 1 || !is_int($h['at'] ?? null) || $h['at'] < 1 || $h['at'] > now()->timestamp + 300) return null;
        if (!array_key_exists('t', $h) || !($h['t'] === null || is_string($h['t']))) return null;
        if (!is_string($h['sum'] ?? null) || !hash_equals($h['sum'], md5($lines[1]))) return null;
        $rows = json_decode($lines[1], true);
        if (!is_array($rows) || !self::shapeOk($part, $rows)) return null;
        if ($part === 'jnt' && !is_string($h['mp'] ?? null)) return null;

        return ['v' => $version, 't' => $h['t'], 'n' => $h['n'], 'at' => $h['at'], 'rows' => $rows] + ($part === 'jnt' ? ['mp' => $h['mp']] : []);
    }

    /** Whether the rows have the shape that SummaryDays gives this part. */
    private static function shapeOk(string $part, array $rows): bool
    {
        $plain = fn ($v) => $v === null || is_scalar($v);
        $lists = fn (int $size) => array_is_list($rows) && self::all($rows, fn ($r) => is_array($r) && array_is_list($r) && count($r) === $size && self::all($r, $plain));

        return match ($part) {
            'orders'     => self::ordersOk($rows),
            'ads'        => self::all($rows, $plain),
            'jnt'        => $lists(7),
            'projection' => self::projectionOk($rows),
            'before'     => self::beforeOk($rows),
            default      => false,
        };
    }

    private static function all(array $values, callable $ok): bool
    {
        foreach ($values as $v) if (!$ok($v)) return false;

        return true;
    }

    private static function list(mixed $v, int $size): bool
    {
        return is_array($v) && array_is_list($v) && count($v) === $size && self::all($v, fn ($x) => $x === null || is_scalar($x));
    }

    /** The aliases the rows were grouped by: the fingerprint of all, and the group of each name. */
    private static function aliasesOk(array $rows): bool
    {
        return is_string($rows['a'] ?? null) && is_array($rows['m'] ?? null) && self::all($rows['m'], fn ($k) => is_string($k));
    }

    private static function ordersOk(array $rows): bool
    {
        if (!self::aliasesOk($rows) || !is_array($rows['o'] ?? null) || !is_array($rows['p'] ?? null) || !is_array($rows['f'] ?? null)) return false;
        $grouped = fn ($item) => isset($rows['m'][ItemAliasResolver::normalize((string) $item)]);

        return array_is_list($rows['o']) && self::all($rows['o'], fn ($r) => self::list($r, 6) && $grouped($r[1]))
            && array_is_list($rows['p']) && self::all($rows['p'], fn ($r) => self::list($r, 7) && is_string($r[0]) && is_string($r[2]) && is_string($r[3]) && $grouped($r[2]))
            && self::all($rows['f'], fn ($f) => self::list($f, 2) && is_string($f[0]) && is_string($f[1]));
    }

    private static function beforeOk(array $rows): bool
    {
        $day = fn ($d) => is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d);
        $run = fn ($r) => self::list($r, 3) && ($r[0] === null || is_int($r[0])) && $day($r[1]) && $day($r[2]) && $r[1] <= $r[2];

        return self::aliasesOk($rows) && is_array($rows['h'] ?? null)
            && self::all($rows['h'], fn ($h) => is_array($h) && array_is_list($h) && count($h) === 2 && is_string($h[0]) && is_array($h[1]) && array_is_list($h[1]) && self::all($h[1], $run));
    }

    private static function projectionOk(array $rows): bool
    {
        if (!self::aliasesOk($rows)) return false;
        if (!is_array($rows['b'] ?? null) || !is_array($rows['x'] ?? null) || !is_array($rows['l'] ?? null)) return false;
        $count = fn ($c) => is_array($c) && array_keys($c) === self::COUNTS && self::all($c, fn ($v) => is_int($v) || is_float($v) || is_bool($v));
        $label = fn ($l) => is_array($l) && is_string($l['page'] ?? null) && is_string($l['item'] ?? null);

        return self::all($rows['b'], fn ($byPrice) => is_array($byPrice) && self::all($byPrice, $count))
            && self::all($rows['l'], $label)
            && self::all($rows['x'], fn ($x) => is_array($x) && is_string($x['k'] ?? null) && is_int($x['c'] ?? null) && $count($x['r'] ?? null) && $label($x['l'] ?? null));
    }
}
