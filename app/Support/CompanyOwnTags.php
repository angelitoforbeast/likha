<?php

namespace App\Support;

use App\Models\PageSetting;
use App\Services\OrderEncode\OrderPages;
use App\Services\OrderEncode\OrderChannels;
use App\Services\PageSettings;
use App\Support\CompanyMove\AssignedPages;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 368d slice A item 3: the server's own pages and users that have no company row yet. While one company is active
 * they are the server's company by default; once a second company is active a page with no row belongs to no company
 * (D9). So `company:activate` refuses while any is left, and `company:tag-own` writes the server's company row for them.
 *
 * - A page: a page name with a page_settings row in any state (spec 368e item 1: inactive rows too), or with a cancel
 *   detector or conversation tracker row, and no active company row (page, provider `site`, key `company`) for any
 *   spelling of it (Company::pageKey). The reserved "all pages" names (`_all`, `_all@<co>`) are not pages.
 * - A user: every user (a user has no active flag; any user can sign in) with no `company.user.<id>` row.
 * - An order (spec 368e item 1, E1): a macro_output row with no macro_output_pages row whose page name has no company row
 *   of another company. Every such order is the server's company's (E1); its row gets host_scope NULL (the server's
 *   company), the page id of its page name when page settings know one (active rows first, else inactive ones), else
 *   NULL, and created_at NULL (written by tag-own, not when the order was saved; the "Pages without a page ID" screen,
 *   which reads recent rows by created_at, does not list them).
 * - A row naming any company counts as a row (an inactive company's page moved in before activation stays its own).
 *
 * Bounded: page_settings, users and macro_output are read by id in chunks (macro_output: `id > last ORDER BY id LIMIT
 * ORDER_BATCH` on its primary key, then the side table by primary key for those ids); the sheet tables by their
 * page_name index (DISTINCT). Writes go in batches (BATCH pages or users, ORDER_BATCH orders with INSERT IGNORE and a
 * PAUSE_MS pause between order batches), each batch logged (COMPANY_TAG_OWN). A stopped run is resumed by running it
 * again (orders with a row are skipped) or from an id (--from-id).
 */
final class CompanyOwnTags
{
    public const BATCH = 200;
    public const ORDER_BATCH = 2000;

    /** 372p: the most ids in one IN list (MySQL drops its range optimizer on long lists: warning 3170). */
    public const IN_CHUNK = 1000;
    /** How many names the refusal of company:activate prints per kind. */
    public const SHOW = 20;
    public const LOG = 'COMPANY_TAG_OWN';
    public const SOURCE = 'company:tag-own';
    private const CHUNK = 5000;
    /** The sheet import tables whose page names are tagged too (spec 368e item 1). */
    public const SHEET_TABLES = ['cancel_detectors', 'conversation_trackers'];
    /** At most this many distinct order page names are collected in one walk (review 2; a warning is logged past it; tests: less). */
    public static int $nameCap = 50000;

    /** The pause between two order batches, in milliseconds (tests: 0). */
    public static int $pauseMs = 200;

    /** @return list<string> the untagged pages, one spelling per page (the first row's), in the order of their first row */
    public static function pages(): array
    {
        $tagged = self::taggedKeys();
        $out = [];
        $add = function (?string $name) use (&$out, $tagged): void {
            $k = Company::pageKey($name);
            if ($k === '' || isset($tagged[$k]) || isset($out[$k]) || self::reserved($k)) return;
            if (AssignedPages::elsewhere($name)) return; // spec 372: the moving company's name; company:move tags it
            $out[$k] = (string) $name;
        };
        if (Schema::hasTable('page_settings')) {
            // Spec 368e item 1: every state (an old page with only inactive rows is the server's too).
            PageSetting::query()->select(['id', 'page_name'])->chunkById(self::CHUNK, function ($rows) use ($add) {
                foreach ($rows as $r) $add($r->page_name);
            });
        }
        foreach (self::SHEET_TABLES as $table) {
            if (!Schema::hasTable($table)) continue;
            foreach (DB::table($table)->whereNotNull('page_name')->distinct()->orderBy('page_name')->pluck('page_name') as $name) $add($name);
        }

        return array_values($out);
    }

    /** @return array<string, true> the page keys with an active company row of any company */
    private static function taggedKeys(): array
    {
        if (!Schema::hasTable('page_settings')) return [];
        $tagged = [];
        foreach (PageSetting::where('provider', Company::PROVIDER)->where('key', Company::KEY)->where('active', true)->get() as $s) {
            if (trim((string) $s->plainValue()) !== '') $tagged[Company::pageKey($s->page_name)] = true;
        }

        return $tagged;
    }

    /** @return array<int, string> user id => email of the users with no company row, by id */
    public static function users(): array
    {
        if (!Schema::hasTable('users') || !Schema::hasTable('app_settings')) return [];
        $tagged = [];
        foreach (DB::table('app_settings')->where('key', 'like', Company::USER_PREFIX . '%')->get(['key', 'value']) as $r) {
            $id = (int) substr((string) $r->key, strlen(Company::USER_PREFIX));
            if ($id > 0 && trim((string) $r->value) !== '') $tagged[$id] = true;
        }
        $out = [];
        DB::table('users')->select(['id', 'email'])->orderBy('id')->chunkById(self::CHUNK, function ($rows) use (&$out, $tagged) {
            foreach ($rows as $r) if (!isset($tagged[(int) $r->id])) $out[(int) $r->id] = (string) $r->email;
        });

        return $out;
    }

    /**
     * Walks every order, ORDER_BATCH order ids per read, after id $fromId (the order id primary key, then the side table by
     * primary key for those ids). $each gets each read's server-company orders without a macro_output_pages row
     * (id => PAGE), possibly none. Nothing when either table is missing.
     *
     * Review 2 (blocker 2): on the same reads it also returns the distinct order page names with no company row (channel
     * names such as FF, TELE or RID, and retired pages with no page settings left): page key => the first spelling seen.
     * A name that another company's order row (macro_output_pages.host_scope) uses is left out: it is not only ours. At
     * most $nameCap names are kept in memory; past that a warning is logged and the rest are not collected (a later run
     * collects them, and company:activate still refuses while any is left).
     *
     * Spec 368g G4: $skipped gets the names with no company row that another company's orders use (page key => spelling),
     * which are left out. A run from an id ($fromId > 0) does not see the orders before it, so each name it would tag is
     * checked against every order first (usedByOther(): one bounded EXISTS per name, by the PAGE index), whenever another
     * company's orders may exist (spec 368h: see the condition at the end).
     *
     * @return array<string, string>
     */
    private static function walkOrders(int $fromId, callable $each, ?array &$skipped = null): array
    {
        $skipped = [];
        if (!Schema::hasTable('macro_output') || !OrderPages::hasTable()) return [];
        $own = Company::default();
        $last = max(0, $fromId);
        $names = $foreign = $tagged = [];
        $capped = false;
        do {
            $rows = DB::table('macro_output')->where('id', '>', $last)->orderBy('id')->limit(self::ORDER_BATCH)->get(['id', 'PAGE']);
            if ($rows->isEmpty()) break;
            $last = (int) $rows->last()->id;
            $ids = $rows->map(fn ($r) => (int) $r->id)->all();
            $have = []; // order id => its row's company ('' = the server's, NULL host_scope)
            foreach (array_chunk($ids, self::IN_CHUNK) as $chunk) { // 372p: IN lists of at most 1,000 ids
                foreach (DB::table(OrderPages::TABLE)->whereIn('macro_output_id', $chunk)->get(['macro_output_id', 'host_scope']) as $s) {
                    $have[(int) $s->macro_output_id] = mb_strtolower(trim((string) ($s->host_scope ?? '')));
                }
            }
            $missing = [];
            foreach ($rows as $r) {
                $id = (int) $r->id;
                $k = Company::pageKey($r->PAGE);
                if ($k !== '' && !isset($tagged[$k]) && !self::reserved($k)) {
                    $rowCo = $have[$id] ?? '';
                    if ($rowCo !== '' && $rowCo !== $own) {
                        // another company's order uses the name (listed as skipped when it has no company row)
                        if (!isset($foreign[$k]) && Company::tagOf($r->PAGE) === null) $skipped[$k] = (string) $r->PAGE;
                        $foreign[$k] = true;
                    } elseif (!isset($names[$k]) && !isset($foreign[$k]) && !AssignedPages::elsewhere($r->PAGE)) {
                        if (Company::tagOf($r->PAGE) !== null) {
                            $tagged[$k] = true;
                        } elseif (count($names) < self::$nameCap) {
                            $names[$k] = (string) $r->PAGE;
                        } elseif (!$capped) {
                            $capped = true;
                            self::warnCap($id);
                        }
                    }
                }
                if (array_key_exists($id, $have)) continue;
                $tag = Company::tagOf($r->PAGE);
                // another company's page (moved in with its rows): not ours. Spec 372: except a name assigned to the moving
                // company (AssignedPages): an order of it with no row is this server's own older order, kept as ours.
                if ($tag !== null && $tag !== $own && !AssignedPages::elsewhere($r->PAGE)) continue;
                $missing[$id] = (string) $r->PAGE;
            }
            $each($missing);
        } while ($rows->count() === self::ORDER_BATCH);

        $names = array_diff_key($names, $foreign);
        // Spec 368h (review): the check runs whenever another company's orders may exist: a page or user row names another
        // company (the map the walk already loaded), the walk itself met another company's order row, or (read last, only
        // when neither did) an order up to $fromId has another company's macro_output_pages row (foreignRowUpTo: one EXISTS,
        // bounded by the primary key range). Order rows can arrive before any page or user row (data moved in first).
        if ($fromId > 0 && $names !== [] && ($foreign !== [] || Company::foreignPages($own) !== [] || Company::otherUsers($own) !== []
            || self::foreignRowUpTo($fromId, $own))) {
            foreach ($names as $k => $name) {
                if (!self::usedByOther($name, $own)) continue;
                $skipped[$k] ??= $name;
                unset($names[$k]);
            }
        }

        return $names;
    }

    /**
     * Spec 368h: whether an order with id up to $id has a macro_output_pages row of another company than $own (host_scope
     * not NULL, not blank, not $own). One EXISTS on the side table's primary key range (macro_output_id <= $id).
     *
     * Spec 368i (I4): host_scope has no index, so on a large table this walks the side table's rows up to $id until it
     * finds one (all of them when there is none). Run `company:tag-own --from-id` off-peak on large tables.
     */
    private static function foreignRowUpTo(int $id, string $own): bool
    {
        return DB::table(OrderPages::TABLE)->where('macro_output_id', '<=', $id)
            ->whereNotNull('host_scope')->where('host_scope', '<>', '')->where('host_scope', '<>', $own)
            ->exists();
    }

    /**
     * Spec 368g G4: whether an order of another company than $own (its macro_output_pages row names that company) has page
     * name $name, any case or outer spaces. One EXISTS on the (PAGE, fb_name) index (Company::pageOrdersQuery), the side
     * table by its primary key.
     */
    private static function usedByOther(string $name, string $own): bool
    {
        return Company::pageOrdersQuery($name, in_array(DB::getDriverName(), ['mysql', 'mariadb'], true))
            ->whereExists(fn ($s) => $s->selectRaw('1')->from(OrderPages::TABLE . ' as mop')->whereColumn('mop.macro_output_id', 'mo.id')
                ->whereNotNull('mop.host_scope')->where('mop.host_scope', '<>', '')->where('mop.host_scope', '<>', $own))
            ->exists();
    }

    /**
     * How many of the server company's orders have no macro_output_pages row, the order page names with no company row,
     * and (spec 368g G4) the names skipped because another company's orders use them (bounded reads, see walkOrders()).
     *
     * @return array{orders: int, names: array<string, string>, skipped: array<string, string>}
     */
    private static function scanOrders(int $fromId = 0): array
    {
        $n = 0;
        $names = self::walkOrders($fromId, function (array $missing) use (&$n) {
            $n += count($missing);
        }, $skipped);

        return ['orders' => $n, 'names' => $names, 'skipped' => $skipped];
    }

    /**
     * Spec 368g G3: the page names (PAGE) used by orders of company $co and by orders of another company, with the order
     * count per company: page key => ['name' => the first spelling seen, 'counts' => company => orders], the server's
     * company first, then $co, then the others. An order's company is its macro_output_pages row (NULL = the server's
     * company); an order with no row is the company of its page name's row, else the server's (E1). Reserved and blank
     * names are left out.
     *
     * Bounded: every order is read ORDER_BATCH ids at a time on the primary key (`id > last ORDER BY id LIMIT`), then the
     * side table by primary key for those ids; nothing is written. One entry per distinct page name is kept in memory.
     *
     * Spec 372, owner's ruling (2026-12-13): a channel name of every company that uses it (OrderChannels, each company's
     * `company.<slug>.orders.channel_prefixes`) is accepted when every order of that name has its own macro_output_pages
     * row: the row decides the order's company, so both companies keep the name. Those names are returned in $channels
     * (page key => name), not in the list.
     *
     * Spec 372 (2026-12-13): a name assigned to $co by the move (AssignedPages, database/company_move/pages.php) is accepted the
     * same way, in $assigned.
     *
     * @param array<string, string> $channels set to the accepted shared channel names
     * @param array<string, string> $assigned set to the accepted names assigned to $co
     * @return array<string, array{name: string, counts: array<string, int>}>
     */
    public static function sharedOrderPages(string $co, ?array &$channels = null, ?array &$assigned = null): array
    {
        $channels = $assigned = [];
        if (!Schema::hasTable('macro_output') || !OrderPages::hasTable()) return [];
        $own = Company::default();
        $byName = [];
        $last = 0;
        do {
            $rows = DB::table('macro_output')->where('id', '>', $last)->orderBy('id')->limit(self::ORDER_BATCH)->get(['id', 'PAGE']);
            if ($rows->isEmpty()) break;
            $last = (int) $rows->last()->id;
            $have = [];
            foreach (array_chunk($rows->map(fn ($r) => (int) $r->id)->all(), self::IN_CHUNK) as $chunk) { // 372p: IN lists of at most 1,000 ids
                foreach (DB::table(OrderPages::TABLE)->whereIn('macro_output_id', $chunk)->get(['macro_output_id', 'host_scope']) as $s) {
                    $have[(int) $s->macro_output_id] = mb_strtolower(trim((string) ($s->host_scope ?? '')));
                }
            }
            foreach ($rows as $r) {
                $k = Company::pageKey($r->PAGE);
                if ($k === '' || self::reserved($k)) continue;
                $id = (int) $r->id;
                $orderCo = array_key_exists($id, $have) ? ($have[$id] !== '' ? $have[$id] : $own) : (Company::tagOf($r->PAGE) ?? $own);
                $byName[$k] ??= ['name' => (string) $r->PAGE, 'counts' => [], 'bare' => 0];
                if (!array_key_exists($id, $have)) $byName[$k]['bare']++;
                $byName[$k]['counts'][$orderCo] = ($byName[$k]['counts'][$orderCo] ?? 0) + 1;
            }
        } while ($rows->count() === self::ORDER_BATCH);

        $out = [];
        foreach ($byName as $k => $entry) {
            $counts = $entry['counts'];
            // spec 372 review 17: an order with no company row under a name the move assigned to $co (e.g. one the server's
            // company made after setup) would silently be $co's: refused until it has its row
            if ($entry['bare'] > 0 && AssignedPages::owner($entry['name']) === $co) {
                $out[$k] = ['name' => $entry['name'], 'counts' => $counts, 'bare' => $entry['bare']];
                continue;
            }
            if (!isset($counts[$co]) || count($counts) < 2) continue;
            if ($entry['bare'] === 0 && self::channelOfAll($entry['name'], array_keys($counts))) {
                $channels[$k] = $entry['name'];
                continue;
            }
            // spec 372, owner's ruling (2026-12-13): a name assigned to $co by the move, every order with its row
            if ($entry['bare'] === 0 && AssignedPages::owner($entry['name']) === $co) {
                $assigned[$k] = $entry['name'];
                continue;
            }
            uksort($counts, fn ($a, $b) => [$a !== $own, $a !== $co, $a] <=> [$b !== $own, $b !== $co, $b]);
            $out[$k] = ['name' => $entry['name'], 'counts' => $counts];
        }

        return $out;
    }

    /** Whether $page is an order channel of every company in $companies (OrderChannels, 368c-6). */
    private static function channelOfAll(string $page, array $companies): bool
    {
        foreach ($companies as $c) {
            if (!OrderChannels::is($page, (string) $c)) return false;
        }

        return true;
    }

    /** How many of the server company's orders have no macro_output_pages row (bounded reads, see walkOrders()). */
    public static function orderCount(int $fromId = 0): int
    {
        return self::scanOrders($fromId)['orders'];
    }

    /**
     * Why company:activate must wait, or null: the untagged pages and users, at most SHOW of each, with the counts, the
     * count of the server company's orders with no macro_output_pages row (spec 368e item 1), and the order page names
     * with no company row (review 2), at most SHOW, with their count.
     *
     * @return array{pages: list<string>, users: array<int, string>, page_count: int, user_count: int, order_count: int, order_pages: list<string>, order_page_count: int}|null
     */
    public static function missing(): ?array
    {
        $pages = self::pages();
        $users = self::users();
        $scan = self::scanOrders();
        $names = array_values(self::withoutPages($scan['names'], $pages));
        if ($pages === [] && $users === [] && $scan['orders'] === 0 && $names === []) return null;

        return ['pages' => array_slice($pages, 0, self::SHOW), 'users' => array_slice($users, 0, self::SHOW, true),
            'page_count' => count($pages), 'user_count' => count($users), 'order_count' => $scan['orders'],
            'order_pages' => array_slice($names, 0, self::SHOW), 'order_page_count' => count($names)];
    }

    /** $names (page key => name) without the ones in $pages (they are tagged as pages). */
    private static function withoutPages(array $names, array $pages): array
    {
        foreach ($pages as $p) unset($names[Company::pageKey($p)]);

        return $names;
    }

    private static function warnCap(int $atId): void
    {
        try {
            Log::warning(self::LOG . '_NAME_CAP', ['cap' => self::$nameCap, 'at_order_id' => $atId,
                'note' => 'more order page names with no company row than the cap; run company:tag-own again for the rest']);
        } catch (\Throwable) {
        }
    }

    /**
     * Writes the server's company row for every untagged page and user, BATCH at a time, then the macro_output_pages row
     * of every order of the server's company that has none, ORDER_BATCH at a time; each batch logged. With $dryRun
     * nothing is written (the orders are counted). $line gets one line per batch. Returns the counts.
     *
     * Review 2 (blocker 2): then the order page names with no company row that the order walk collected (no second scan),
     * BATCH at a time, each batch logged (kind=order_pages), so the reports that read orders by page name keep them.
     *
     * @return array{pages: int, users: int, orders: int, order_pages: int, skipped_order_pages: int}
     */
    public static function tag(bool $dryRun, ?callable $line = null, int $fromId = 0): array
    {
        $co = Company::default();
        $line ??= fn (string $s) => null;
        $pages = self::pages();
        $users = self::users();
        $verb = $dryRun ? 'Would tag' : 'Tagged';

        foreach (array_chunk($pages, self::BATCH) as $batch) {
            if (!$dryRun) {
                $settings = app(PageSettings::class);
                foreach ($batch as $page) $settings->set($page, Company::PROVIDER, Company::KEY, $co, false, null, true, self::SOURCE);
                self::log('pages', $co, count($batch), $batch[0], $batch[count($batch) - 1]);
            }
            $line("{$verb} " . count($batch) . " page(s) as {$co}: " . implode(', ', $batch));
        }
        foreach (array_chunk($users, self::BATCH, true) as $batch) {
            $ids = array_keys($batch);
            if (!$dryRun) {
                $now = now();
                DB::transaction(function () use ($ids, $co, $now) {
                    // Only users still without a row (another process may have tagged one meanwhile).
                    $keys = array_map(fn (int $id) => Company::USER_PREFIX . $id, $ids);
                    $have = DB::table('app_settings')->whereIn('key', $keys)->pluck('key')->all();
                    $rows = [];
                    foreach (array_diff($keys, $have) as $key) $rows[] = ['key' => $key, 'value' => $co, 'created_at' => $now, 'updated_at' => $now];
                    if ($rows) DB::table('app_settings')->insert($rows);
                });
                self::log('users', $co, count($ids), $ids[0], $ids[count($ids) - 1]);
            }
            $line("{$verb} " . count($ids) . " user(s) as {$co}: " . implode(', ', array_map(fn ($id) => "#{$id} {$batch[$id]}", $ids)));
        }
        if (!$dryRun && ($pages !== [] || $users !== [])) Company::flush(); // the orders below read the new page rows

        [$orders, $names, $skipped] = self::tagOrders($dryRun, $line, $fromId);
        // Spec 368g G4: a name another company's orders use is never tagged; it is listed.
        $skipped = array_values(self::withoutPages($skipped, $pages));
        if ($skipped !== []) {
            $line('Skipped ' . count($skipped) . " order page name(s) that another company's orders use: " . implode(', ', $skipped)
                . '. They keep no company row; sort them out before company:activate.');
        }
        $names = array_values(self::withoutPages($names, $pages)); // dry run: a page listed above is not counted twice
        foreach (array_chunk($names, self::BATCH) as $batch) {
            if (!$dryRun) {
                $settings = app(PageSettings::class);
                foreach ($batch as $page) $settings->set($page, Company::PROVIDER, Company::KEY, $co, false, null, true, self::SOURCE);
                self::log('order_pages', $co, count($batch), $batch[0], $batch[count($batch) - 1]);
            }
            $line("{$verb} " . count($batch) . " order page name(s) as {$co}: " . implode(', ', $batch));
        }
        if (!$dryRun && $names !== []) Company::flush();

        return ['pages' => count($pages), 'users' => count($users), 'orders' => $orders, 'order_pages' => count($names), 'skipped_order_pages' => count($skipped)];
    }

    /**
     * The order part of tag(): how many orders got (or, dry run, would get) their row, and the order page names with no
     * company row found on the same walk, and (spec 368g G4) the names skipped because another company's orders use them.
     *
     * @return array{0: int, 1: array<string, string>, 2: array<string, string>}
     */
    private static function tagOrders(bool $dryRun, callable $line, int $fromId): array
    {
        $co = Company::default();
        if ($dryRun) {
            $scan = self::scanOrders($fromId);
            $n = $scan['orders'];
            if ($n > 0) $line("Would tag {$n} order(s) as {$co} (orders with no macro_output_pages row).");

            return [$n, $scan['names'], $scan['skipped']];
        }
        $ids = self::pageIds();
        $buffer = [];
        $done = 0;
        $flush = function () use (&$buffer, &$done, $co, $line) {
            if ($buffer === []) return;
            if ($done > 0 && self::$pauseMs > 0) usleep(self::$pauseMs * 1000); // a short pause between two batches
            $first = $buffer[0]['macro_output_id'];
            $last = $buffer[count($buffer) - 1]['macro_output_id'];
            DB::table(OrderPages::TABLE)->insertOrIgnore($buffer);
            $done += count($buffer);
            self::log('orders', $co, count($buffer), $first, $last);
            $line('Tagged ' . count($buffer) . " order(s) as {$co}: ids {$first} to {$last}.");
            $buffer = [];
        };
        $names = self::walkOrders($fromId, function (array $missing) use (&$buffer, $ids, $flush) {
            foreach ($missing as $id => $page) {
                // spec 372: under a name assigned to the moving company the row names this company, so it never follows the name
                $buffer[] = ['macro_output_id' => $id, 'page_id' => $ids[Company::pageKey($page)] ?? null,
                    'host_scope' => AssignedPages::elsewhere($page) ? Company::default() : null, 'created_at' => null];
                if (count($buffer) >= self::ORDER_BATCH) $flush();
            }
        }, $skipped);
        $flush();

        return [$done, $names, $skipped];
    }

    /** @return array<string, string> page key => botcake page id from page settings: active rows, else the newest inactive one */
    private static function pageIds(): array
    {
        if (!Schema::hasTable('page_settings')) return [];
        $active = $inactive = [];
        PageSetting::query()->where('provider', 'botcake')->where('key', 'page_id')->chunkById(self::CHUNK, function ($rows) use (&$active, &$inactive) {
            foreach ($rows as $s) {
                $id = trim((string) $s->plainValue());
                if (!preg_match('/^\d{1,30}$/', $id)) continue;
                $k = Company::pageKey($s->page_name);
                if ($s->active) $active[$k] ??= $id; // the first active row, as BotcakeChat::pageMap()
                else $inactive[$k] = $id;          // the newest inactive row
            }
        });

        return $active + $inactive;
    }

    private static function reserved(string $key): bool
    {
        $all = mb_strtolower(Company::ALL_PAGE);

        return $key === $all || str_starts_with($key, $all . '@');
    }

    private static function log(string $kind, string $co, int $count, mixed $first, mixed $last): void
    {
        try {
            Log::notice(self::LOG, ['company' => $co, 'kind' => $kind, 'count' => $count, 'first' => $first, 'last' => $last,
                'by' => get_current_user(), 'at' => now()->toDateTimeString()]);
        } catch (\Throwable) {
        }
    }
}
