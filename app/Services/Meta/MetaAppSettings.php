<?php

namespace App\Services\Meta;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Spec 454 part E: the server's Meta app values. One app_settings row per value (meta_app.<field>), for the whole server
 * (not per company); the app secret and the verify token are encrypted (Crypt::encryptString). A saved row wins; with no
 * row, the env (config services.meta_app.*), so a server set up in its .env keeps working. The rows are read only while
 * the marker file (services.meta_app.rows_marker) exists, written by save(): a server that never saved one makes no query. The rows are read in one query
 * and kept 60 seconds in the cache (still encrypted); a save clears it. The secrets never leave this class except into
 * MetaApp: the screen only learns whether one is set and where it comes from.
 */
final class MetaAppSettings
{
    public const FIELDS = ['app_id', 'app_secret', 'verify_token', 'graph_version', 'login_config_id'];
    public const SECRETS = ['app_secret', 'verify_token'];
    public const PREFIX = 'meta_app.';
    private const CACHE = 'meta-app:rows';

    /** @return array{app_id: string, app_secret: string, verify_token: string, graph_version: string, login_config_id: string} */
    public static function values(): array
    {
        $rows = self::rows();
        $out = [];
        foreach (self::FIELDS as $f) {
            $out[$f] = array_key_exists($f, $rows) ? self::plain($f, $rows[$f]) : trim((string) config('services.meta_app.' . $f, ''));
        }

        return $out;
    }

    /** 'saved' (a row here), 'env' (the server file) or null (not set). */
    public static function source(string $field): ?string
    {
        if (array_key_exists($field, self::rows())) return 'saved';

        return trim((string) config('services.meta_app.' . $field, '')) !== '' ? 'env' : null;
    }

    /**
     * Saves what changed. A secret given as null or '' keeps the one in use; $forget lists the fields whose saved row is
     * removed (the env is used again). A non-secret field saved empty is removed too. @return list<string> the fields changed
     * @param array<string, ?string> $input
     */
    public static function save(array $input, array $forget, int $by): array
    {
        $now = self::values();
        $rows = self::rows();
        $changed = [];
        foreach (self::FIELDS as $f) {
            if (in_array($f, $forget, true) || (! in_array($f, self::SECRETS, true) && array_key_exists($f, $input) && trim((string) $input[$f]) === '')) {
                if (array_key_exists($f, $rows)) {
                    DB::table('app_settings')->where('key', self::PREFIX . $f)->delete();
                    $changed[] = $f;
                }
                continue;
            }
            $v = trim((string) ($input[$f] ?? ''));
            if ($v === '' || (array_key_exists($f, $rows) && hash_equals($now[$f], $v))) continue;
            if (! array_key_exists($f, $rows) && hash_equals($now[$f], $v)) continue; // the same as the env: no row
            $stored = in_array($f, self::SECRETS, true) ? Crypt::encryptString($v) : $v;
            DB::table('app_settings')->updateOrInsert(['key' => self::PREFIX . $f], ['value' => $stored, 'updated_at' => now(), 'created_at' => now()]);
            $changed[] = $f;
        }
        self::mark(DB::table('app_settings')->whereIn('key', array_map(fn ($f) => self::PREFIX . $f, self::FIELDS))->exists());
        Cache::forget(self::CACHE);
        MetaApp::forget();
        \App\Models\BotcakeChat::forgetPageMap(); // meta page ids join the page map only while the app is on
        if ($changed !== []) Log::info('Meta app settings saved', ['fields' => $changed, 'by' => $by]);

        return $changed;
    }

    /** @return array<string, string> the saved rows by field, as stored */
    private static function rows(): array
    {
        if (! self::marked()) return []; // nothing saved on this server: no query
        try {
            return Cache::remember(self::CACHE, 60, function () {
                $out = [];
                foreach (DB::table('app_settings')->whereIn('key', array_map(fn ($f) => self::PREFIX . $f, self::FIELDS))->get(['key', 'value']) as $r) {
                    $out[substr((string) $r->key, strlen(self::PREFIX))] = (string) $r->value;
                }

                return $out;
            });
        } catch (Throwable) {
            return []; // no app_settings table (a bare test database): the env
        }
    }

    private static function plain(string $field, string $stored): string
    {
        if (! in_array($field, self::SECRETS, true)) return trim($stored);
        try {
            return trim(Crypt::decryptString($stored));
        } catch (Throwable) {
            return ''; // encrypted with another key: as if not set
        }
    }

    /** The marker file (config services.meta_app.rows_marker): there are saved rows to read. */
    private static function marked(): bool
    {
        $m = (string) config('services.meta_app.rows_marker', '');

        return $m !== '' && is_file($m);
    }

    private static function mark(bool $on): void
    {
        $m = (string) config('services.meta_app.rows_marker', '');
        if ($m === '') return;
        if ($on) @touch($m); elseif (is_file($m)) @unlink($m);
    }

    public static function forget(): void
    {
        Cache::forget(self::CACHE);
        MetaApp::forget();
    }
}
