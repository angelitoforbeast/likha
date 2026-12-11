<?php

namespace App\Support;

use App\Models\PageSetting;
use App\Services\OrderEncode\OrderPages;
use App\Services\PageSettings;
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
    /** How many names the refusal of company:activate prints per kind. */
    public const SHOW = 20;
    public const LOG = 'COMPANY_TAG_OWN';
    public const SOURCE = 'company:tag-own';
    private const CHUNK = 5000;
    /** The sheet import tables whose page names are tagged too (spec 368e item 1). */
    public const SHEET_TABLES = ['cancel_detectors', 'conversation_trackers'];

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
     * Walks the server company's orders with no macro_output_pages row, ORDER_BATCH order ids per read, after id $fromId.
     * $each gets each read's orders without a row (id => PAGE), possibly none. Nothing when either table is missing.
     */
    private static function walkOrders(int $fromId, callable $each): void
    {
        if (!Schema::hasTable('macro_output') || !OrderPages::hasTable()) return;
        $own = Company::default();
        $last = max(0, $fromId);
        do {
            $rows = DB::table('macro_output')->where('id', '>', $last)->orderBy('id')->limit(self::ORDER_BATCH)->get(['id', 'PAGE']);
            if ($rows->isEmpty()) return;
            $last = (int) $rows->last()->id;
            $ids = $rows->map(fn ($r) => (int) $r->id)->all();
            $have = array_flip(array_map('intval', DB::table(OrderPages::TABLE)->whereIn('macro_output_id', $ids)->pluck('macro_output_id')->all()));
            $missing = [];
            foreach ($rows as $r) {
                if (isset($have[(int) $r->id])) continue;
                $tag = Company::tagOf($r->PAGE);
                if ($tag !== null && $tag !== $own) continue; // another company's page (moved in with its rows): not ours
                $missing[(int) $r->id] = (string) $r->PAGE;
            }
            $each($missing);
        } while ($rows->count() === self::ORDER_BATCH);
    }

    /** How many of the server company's orders have no macro_output_pages row (bounded reads, see walkOrders()). */
    public static function orderCount(int $fromId = 0): int
    {
        $n = 0;
        self::walkOrders($fromId, function (array $missing) use (&$n) {
            $n += count($missing);
        });

        return $n;
    }

    /**
     * Why company:activate must wait, or null: the untagged pages and users, at most SHOW of each, with the counts, and
     * the count of the server company's orders with no macro_output_pages row (spec 368e item 1).
     *
     * @return array{pages: list<string>, users: array<int, string>, page_count: int, user_count: int, order_count: int}|null
     */
    public static function missing(): ?array
    {
        $pages = self::pages();
        $users = self::users();
        $orders = self::orderCount();
        if ($pages === [] && $users === [] && $orders === 0) return null;

        return ['pages' => array_slice($pages, 0, self::SHOW), 'users' => array_slice($users, 0, self::SHOW, true),
            'page_count' => count($pages), 'user_count' => count($users), 'order_count' => $orders];
    }

    /**
     * Writes the server's company row for every untagged page and user, BATCH at a time, then the macro_output_pages row
     * of every order of the server's company that has none, ORDER_BATCH at a time; each batch logged. With $dryRun
     * nothing is written (the orders are counted). $line gets one line per batch. Returns the counts.
     *
     * @return array{pages: int, users: int, orders: int}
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

        return ['pages' => count($pages), 'users' => count($users), 'orders' => self::tagOrders($dryRun, $line, $fromId)];
    }

    /** The order part of tag(): returns how many orders got (or, dry run, would get) their row. */
    private static function tagOrders(bool $dryRun, callable $line, int $fromId): int
    {
        $co = Company::default();
        if ($dryRun) {
            $n = self::orderCount($fromId);
            if ($n > 0) $line("Would tag {$n} order(s) as {$co} (orders with no macro_output_pages row).");

            return $n;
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
        self::walkOrders($fromId, function (array $missing) use (&$buffer, $ids, $flush) {
            foreach ($missing as $id => $page) {
                $buffer[] = ['macro_output_id' => $id, 'page_id' => $ids[Company::pageKey($page)] ?? null, 'host_scope' => null, 'created_at' => null];
                if (count($buffer) >= self::ORDER_BATCH) $flush();
            }
        });
        $flush();

        return $done;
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
