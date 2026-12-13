<?php

namespace App\Services\OrderEncode;

use App\Models\AppSetting;
use App\Support\Company;

/**
 * Spec 368c, amendment 368c-6: order channels. Some order "page" names are not Facebook pages but channels (telesales,
 * resellers, manual entry): they need no page id and are never listed as "Page not in your page list".
 *
 * Which names are channels is data: the per-company app_settings row `company.<slug>.orders.channel_prefixes`, a
 * comma-separated list of name prefixes (the seed migration writes `4ro,tele,tcp,rid` for the server's own company when
 * the row is missing). A page name is a channel when, after Company::pageKey() (lower case, one space), it is a prefix
 * or starts with a prefix and a space: "TELE Ana" and "rid" are, "Telemarketing" is not.
 */
final class OrderChannels
{
    public const KEY = 'orders.channel_prefixes';

    /** The value the seed migration writes for the server's own company. */
    public const SEED = '4ro,tele,tcp,rid';

    /** The screen label (for the owner's settings field). */
    public const LABEL = 'Order channels (not Facebook pages)';

    public static function settingKey(?string $co = null): string
    {
        return 'company.' . ($co ?? Company::current()) . '.' . self::KEY;
    }

    /**
     * The company's prefixes (normalised, no blanks), in the order written. A failed read gives none: the list only
     * keeps names off the missing-page line, so an import never fails over it.
     */
    public static function prefixes(?string $co = null): array
    {
        try {
            return self::parse((string) AppSetting::get(self::settingKey($co), ''));
        } catch (\Throwable) {
            return [];
        }
    }

    /** The container key of memoPrefixes(): co => [prefixes, when read]. */
    private const MEMO = 'order_channels.prefixes';

    /**
     * Spec 368m review fix 4: prefixes() read once per app (request, command, worker; at most a minute old) for
     * Company::sharedChannel, which runs per page and row. set() forgets it. The other callers read as before.
     */
    public static function memoPrefixes(string $co): array
    {
        $app = app();
        $memo = $app->bound(self::MEMO) ? $app->make(self::MEMO) : [];
        if (!isset($memo[$co]) || microtime(true) - $memo[$co][1] >= 60) {
            $memo[$co] = [self::prefixes($co), microtime(true)];
            $app->instance(self::MEMO, $memo);
        }

        return $memo[$co][0];
    }

    /** The company's list as the owner wrote it (for the settings field). */
    public static function text(?string $co = null): string
    {
        return implode(',', self::prefixes($co));
    }

    /** Saves the company's list (comma-separated; blanks and repeats dropped). */
    public static function set(string $text, ?string $co = null): void
    {
        $co ??= Company::current();
        AppSetting::set(self::settingKey($co), implode(',', self::parse($text)));
        app()->forgetInstance(self::MEMO);
    }

    /** Whether the order page name $page is one of the company's channels. */
    public static function is(?string $page, ?string $co = null): bool
    {
        return Company::pageKey($page) !== '' && self::matches(self::prefixes($co), $page);
    }

    /** Whether $page is a channel by the prefixes $prefixes (from prefixes()): the prefix alone, or with a space after it. */
    public static function matches(array $prefixes, ?string $page): bool
    {
        $key = Company::pageKey($page);
        if ($key === '') return false;
        foreach ($prefixes as $p) {
            if ($key === $p || str_starts_with($key, $p . ' ')) return true;
        }

        return false;
    }

    /** A list as written (comma-separated) to its prefixes: normalised, no blanks, no repeats. @return array<int, string> */
    public static function parse(string $text): array
    {
        $out = [];
        foreach (explode(',', $text) as $p) {
            $p = Company::pageKey($p);
            if ($p !== '' && !in_array($p, $out, true)) $out[] = $p;
        }

        return $out;
    }
}
