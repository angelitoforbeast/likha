<?php

namespace App\Support\CompanyMove;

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

        $theirs = [];
        foreach ($ctx->target()->table('page_settings')->where('provider', Company::PROVIDER)->where('key', Company::KEY)->where('active', true)
            ->get(['page_name', 'value']) as $r) {
            $theirs[Company::pageKey($r->page_name)] ??= (string) $r->value;
        }
        $targetPages = [];
        foreach (Specials::pageNames($ctx->target(), $ctx, true) as $p) $targetPages[Company::pageKey($p)] = true;
        $srcPrefixes = self::prefixes($ctx->source(), $ctx->co);
        $tgtPrefixes = self::prefixes($ctx->target(), Company::default());

        $both = $channels = [];
        foreach (Specials::pageNames($ctx->source(), $ctx) as $page) {
            $k = Company::pageKey($page);
            if ($k === '') continue;
            $owner = $theirs[$k] ?? null;
            $collides = ($owner !== null && $owner !== $ctx->co) || ($owner === null && isset($targetPages[$k]));
            if (!$collides) continue;
            $s = OrderChannels::matches($srcPrefixes, $page);
            $t = OrderChannels::matches($tgtPrefixes, $page);
            $both[$k] ??= ['name' => $page, 'theirs' => $owner !== null && $owner !== $ctx->co ? $owner : null, 'channel' => $s && $t,
                'source_channel' => $s, 'target_channel' => $t];
            if ($s && $t) $channels[$k] ??= $page;
        }
        $scan = ['channels' => $channels, 'both' => $both];
        self::$memo[$id] = ['ctx' => $ctx, 'scan' => $scan];

        return $scan;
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
