<?php

namespace App\Support\CompanyMove;

use App\Services\MetaAds\HourlySpend;
use App\Services\OrderEncode\OrderChannels;
use App\Support\Company;

/**
 * Spec 372, owner's ruling on the shared channel names (2026-12-13, option 1): both companies keep the same channel
 * names (TELE, 4RO, FF, ...) and the company recorded on each order (macro_output_pages.host_scope) decides who sees it.
 *
 * A source page name is a shared channel when the target uses it too (its own rows, or a page company row of another
 * company) and it is a channel of both companies: it matches the moved company's channel prefixes (the source's
 * `company.<co>.orders.channel_prefixes`) and the target company's (the target's row of the same key; OrderChannels,
 * 368c-6). For those names the move:
 *  - writes no page company row (site/company) and does not refuse in --plan;
 *  - leaves out the source rows of the page-level tables with no company column (Catalog option `shared_pages`): the
 *    target's rows for the name stay as they are, so their meaning for the target's company does not change.
 * A name both use that is not a channel of both still refuses, as before.
 */
final class SharedChannels
{
    /** @var array<int, array{ctx: Context, scan: array}> per Context (one per command run) */
    private static array $memo = [];

    /** The shared channel names: page key => the name as first seen on the source. */
    public static function names(Context $ctx): array
    {
        return self::scan($ctx)['channels'];
    }

    /** Whether a page name is a shared channel. */
    public static function has(Context $ctx, ?string $page): bool
    {
        $k = Company::pageKey($page);

        return $k !== '' && isset(self::scan($ctx)['channels'][$k]);
    }

    /**
     * Every source page name the target uses too: page key => ['name', 'theirs' (the target's page company row of
     * another company, or null), 'channel' (a channel of both), 'source_channel', 'target_channel'].
     *
     * @return array{channels: array<string, string>, both: array<string, array{name: string, theirs: ?string, channel: bool, source_channel: bool, target_channel: bool}>}
     */
    public static function scan(Context $ctx): array
    {
        $id = spl_object_id($ctx);
        if (isset(self::$memo[$id]) && self::$memo[$id]['ctx'] === $ctx) return self::$memo[$id]['scan'];
        $scan = self::cached($ctx);
        if ($scan === null) {
            // spec 372 review 5: the target's reads capped like the source's (a 3024 makes Windows read smaller windows)
            $scan = $ctx->cappedTarget(fn () => self::compute($ctx));
            if ($ctx->writes) self::store($ctx, $scan); // never from --plan or --verify (they write nothing)
        }
        self::$memo[$id] = ['ctx' => $ctx, 'scan' => $scan];

        return $scan;
    }

    /** app_settings key of the saved scan (a resume does not scan again; see cached()). */
    public static function cacheKey(Context $ctx): string
    {
        return Context::PROGRESS_PREFIX . $ctx->co . '.scan.shared_channels';
    }

    /** How long a saved scan is used before the freeze (minutes; config company_move.scan_cache_minutes). */
    public const CACHE_MINUTES = 60;

    /**
     * The saved scan, when it still holds: after the freeze mark only one made after it (the source no longer changes;
     * the first run after the freeze scans again); before the freeze one at most CACHE_MINUTES old (the source is live,
     * and catchup after the freeze scans again anyway).
     */
    private static function cached(Context $ctx): ?array
    {
        $raw = $ctx->target()->table('app_settings')->where('key', self::cacheKey($ctx))->value('value');
        $c = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($c) || !isset($c['at'], $c['scan']) || !is_array($c['scan'])) return null;
        $frozen = $ctx->frozenAt();
        if ($frozen !== null) return $c['at'] >= $frozen ? $c['scan'] : null;
        $minutes = (int) config('company_move.scan_cache_minutes', self::CACHE_MINUTES);
        if ($minutes <= 0) return null;

        return $c['at'] >= now()->subMinutes($minutes)->toDateTimeString() ? $c['scan'] : null;
    }

    private static function store(Context $ctx, array $scan): void
    {
        // through the Writer, like every write of the move (a key of the move's own)
        (new Writer($ctx))->setting(self::cacheKey($ctx), json_encode(['at' => now()->toDateTimeString(), 'scan' => $scan]));
    }

    /** Forget the saved scan too (a run that changed the target's page rows: setup's page company rows). */
    public static function forget(Context $ctx): void
    {
        $ctx->target()->table('app_settings')->where('key', self::cacheKey($ctx))->delete();
        self::$memo = [];
    }

    /** @return array{channels: array<string, string>, both: array, assigned: array} */
    private static function compute(Context $ctx): array
    {
        $theirs = [];
        foreach ($ctx->target()->table('page_settings')->where('provider', Company::PROVIDER)->where('key', Company::KEY)->where('active', true)
            ->get(['page_name', 'value']) as $r) {
            $theirs[Company::pageKey($r->page_name)] ??= (string) $r->value;
        }
        $targetPages = [];
        $targetTables = Specials::pageNameTables($ctx->target(), $ctx, true);
        foreach ($targetTables as $k => $_) $targetPages[Company::pageKey($k)] = true;
        $srcPrefixes = self::prefixes($ctx->source(), $ctx->co);
        $tgtPrefixes = self::prefixes($ctx->target(), Company::default());
        $assignedTo = AssignedPages::of($ctx->co);
        $reserved = Company::pageKey(HourlySpend::UNKNOWN_PAGE);

        $both = $channels = $assigned = [];
        foreach (Specials::pageNames($ctx->source(), $ctx) as $page) {
            $k = Company::pageKey($page);
            if ($k === '') continue;
            // owner's ruling (2026-12-13): "Unknown ad" is the ad spend with no page, a row only the server's own company
            // writes (368b). The moved company's rows under it are left out like a shared channel's; no page company row.
            if ($k === $reserved) {
                $channels[$k] = $page;
                continue;
            }
            $owner = $theirs[$k] ?? null;
            // owner's ruling (2026-12-13): a name assigned to the moving company (AssignedPages) does not refuse; --plan
            // lists it with the target's orders that stay the target's, and what else of the target uses it
            if (isset($assignedTo[$k])) {
                $assigned[$k] = ['name' => $page, 'theirs' => $owner, 'tables' => self::otherUses($ctx, $k, $targetTables[$k]['tables'] ?? [])];
                continue;
            }
            $collides = ($owner !== null && $owner !== $ctx->co) || ($owner === null && isset($targetPages[$k]));
            if (!$collides) continue;
            $s = OrderChannels::matches($srcPrefixes, $page);
            $t = OrderChannels::matches($tgtPrefixes, $page);
            $both[$k] ??= ['name' => $page, 'theirs' => $owner !== null && $owner !== $ctx->co ? $owner : null, 'channel' => $s && $t,
                'source_channel' => $s, 'target_channel' => $t];
            if ($s && $t) $channels[$k] ??= $page;
        }
        // an assigned name the source does not use (yet) is still the moving company's
        foreach ($assignedTo as $k => $page) {
            $assigned[$k] ??= ['name' => $page, 'theirs' => $theirs[$k] ?? null, 'tables' => self::otherUses($ctx, $k, $targetTables[$k]['tables'] ?? [])];
        }
        return ['channels' => $channels, 'both' => $both, 'assigned' => $assigned];
    }

    /**
     * What else of the target's own data uses an assigned page name than its orders and its company row: the tables
     * (table.column), and `page_settings` when a page setting other than site/company names it.
     *
     * @param array<int, string> $tables where the target's own rows use the name (Specials::pageNameTables)
     * @return array<int, string>
     */
    private static function otherUses(Context $ctx, string $key, array $tables): array
    {
        $out = array_values(array_diff($tables, ['macro_output.PAGE', 'page_settings.page_name']));
        $settings = $ctx->own('page_settings')->where(fn ($q) => $q->where('provider', '<>', Company::PROVIDER)->orWhere('key', '<>', Company::KEY))
            ->distinct()->pluck('page_name')->contains(fn ($p) => Company::pageKey((string) $p) === $key);
        if ($settings) $out[] = 'page_settings (settings other than its company row)';

        return $out;
    }

    /** Forget the scans (tests; a run that changed the target's page rows). */
    public static function flush(): void
    {
        self::$memo = [];
    }

    /** A company's channel prefixes as one database holds them (the key OrderChannels writes). */
    private static function prefixes(\Illuminate\Database\Connection $db, string $co): array
    {
        return OrderChannels::parse((string) $db->table('app_settings')->where('key', OrderChannels::settingKey($co))->value('value'));
    }
}
