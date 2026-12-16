<?php

namespace App\Services\OrderEncode;

use App\Models\BotcakeChat;
use App\Models\MacroOutput;
use App\Support\Company;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 368c, amendment 368c-5: the Facebook page id and the company of an order, in the side table macro_output_pages
 * (one row per order, written in the same transaction as the order; a missing table or a failing insert never stops the
 * order: record()). macro_output itself is not altered (its FULLTEXT
 * index allows no instant ALTER), as with macro_output_telesms (spec 314-1).
 *
 * host_scope follows 368a: NULL = the server's own company. An order with no row (every order made before this) is the
 * server's company too, and reads fall back to today's rule on the PAGE name for it. With one company on the server
 * every read here is exactly today's SQL: scope() is Company::scope() and companyOf() is Company::ofPage().
 */
final class OrderPages
{
    public const TABLE = 'macro_output_pages';

    /** @var \WeakMap<\PDO, bool>|null hasTable() per database connection. */
    private static ?\WeakMap $tables = null;

    /** The order's page name has no page id in the page settings (import screens and the owner's No company list). */
    public const NOT_LISTED = 'Page not in your page list';

    /**
     * MacroOutput::create($attributes) and its macro_output_pages row, in one transaction. $pageId: the page id of the
     * chat or ticket the order comes from (null: the page settings' botcake page_id of its PAGE).
     */
    public static function create(array $attributes, ?string $pageId = null): MacroOutput
    {
        return DB::transaction(function () use ($attributes, $pageId) {
            $row = MacroOutput::create($attributes);
            self::record($row, $pageId);

            return $row;
        });
    }

    /**
     * Writes the row of order $row (once: a second call for the same order changes nothing). The page id: $pageId when
     * it is a page id, else the botcake page_id of the page named PAGE (BotcakeChat::pageMap), else NULL. The company:
     * that page id's company now; with no page id (or one of no company), the current company: the importing user's,
     * or the job's. Returns the company.
     */
    public static function record(MacroOutput $row, ?string $pageId = null): string
    {
        $page = (string) $row->PAGE;
        $id = self::cleanId($pageId) ?? self::idOfName($page);
        $co = ($id !== null ? Company::ofPageId($id) : null) ?? Company::current();
        // Release review (blocker): the order never depends on its side row. With the table not there yet (the code is
        // live before `migrate` ran) nothing is written; a failing insert is logged and the order still commits. A
        // deadlock is the one exception: MySQL has rolled the whole transaction back, so the order is not saved either
        // and the caller must see the error.
        if (!self::hasTable()) return $co;
        try {
            DB::table(self::TABLE)->insertOrIgnore([
                'macro_output_id' => (int) $row->id,
                'page_id' => $id,
                'host_scope' => Company::hostValue($co),
                'created_at' => now(),
            ]);
        } catch (\Throwable $e) {
            if (self::rolledBack($e)) throw $e;
            Log::warning('ORDER_PAGE_ROW_FAILED', ['order_id' => (int) $row->id, 'class' => get_class($e), 'message' => $e->getMessage()]);
        }

        return $co;
    }

    /** Whether macro_output_pages exists, read once per database connection (as AdPages::has()). */
    public static function hasTable(): bool
    {
        $pdo = DB::connection()->getPdo();
        self::$tables ??= new \WeakMap();
        if (!isset(self::$tables[$pdo])) self::$tables[$pdo] = Schema::hasTable(self::TABLE);

        return self::$tables[$pdo];
    }

    /** Forgets hasTable()'s answer (tests; the next call reads it again). */
    public static function flush(): void
    {
        self::$tables = null;
    }

    /** A deadlock or serialization failure: the database rolled the whole transaction back (SQLSTATE 40001, MySQL 1213). */
    private static function rolledBack(\Throwable $e): bool
    {
        if (!$e instanceof \Illuminate\Database\QueryException) return false;

        return ($e->errorInfo[0] ?? null) === '40001' || (int) ($e->errorInfo[1] ?? 0) === 1213;
    }

    /**
     * Keeps the orders of $co (default: the current company). One company: Company::scope() on the page name, today's
     * SQL. More: the orders whose row says $co, and the orders with no row by today's page-name rule. $pageColumn is the
     * PAGE column as the query names it ("PAGE", "mo.PAGE"); the order id is "id" of the same table.
     */
    public static function scope($query, string $pageColumn = 'PAGE', ?string $co = null)
    {
        if (Company::single()) return Company::scope($query, $pageColumn, $co);
        // Spec 368d: before the side table exists (code live before `migrate`, or a database without it) every order is
        // an order with no row: today's page-name rule.
        if (!self::hasTable()) return Company::scope($query, $pageColumn, $co);
        $co ??= Company::current();
        $idColumn = self::idColumn($query, $pageColumn);
        $row = fn ($s) => $s->selectRaw('1')->from(self::TABLE . ' as mop')->whereColumn('mop.macro_output_id', $idColumn);

        return $query->where(fn ($w) => $w
            ->whereExists(fn ($s) => Company::scopeHost($row($s), 'mop.host_scope', $co))
            ->orWhere(fn ($n) => Company::scope($n->whereNotExists($row), $pageColumn, $co)));
    }

    /**
     * Spec 380: scope() as parts whose UNION gives the same orders, for a statement that reads every order. scope()
     * puts the macro_output_pages tests inside an OR, so MySQL runs them as subqueries once or twice per order; here
     * each part has its test at the top level, which MySQL plans as a join:
     * - the orders with a row of $co: macro_output_pages joined by its primary key (at most one row per order), so the
     *   plan can start from macro_output_pages;
     * - the orders with no row, by page name (Company::scope): an anti-join.
     * One company, or no side table: one part, scope() itself. The caller selects the same columns from every part and
     * joins them with union(). The parts use the alias `mop`.
     *
     * @return array<int, \Illuminate\Database\Query\Builder|EloquentBuilder>
     */
    public static function scopeParts($query, string $pageColumn = 'PAGE', ?string $co = null): array
    {
        if (Company::single() || !self::hasTable()) return [self::scope($query, $pageColumn, $co)];
        $co ??= Company::current();
        $idColumn = self::idColumn($query, $pageColumn);
        $withRow = (clone $query)->join(self::TABLE . ' as mop', 'mop.macro_output_id', '=', $idColumn);
        Company::scopeHost($withRow, 'mop.host_scope', $co);
        $noRow = (clone $query)->whereNotExists(fn ($s) => $s->selectRaw('1')->from(self::TABLE . ' as mop')
            ->whereColumn('mop.macro_output_id', $idColumn));

        return [$withRow, Company::scope($noRow, $pageColumn, $co)];
    }

    /**
     * Spec 409: scope() as one LEFT JOIN of macro_output_pages by its primary key (at most one row per order), with the
     * company test on the joined row at the top level of the statement:
     *   (mop.macro_output_id IS NOT NULL AND <mop.host_scope is $co's>) OR (mop.macro_output_id IS NULL AND <page-name rule>)
     * The same orders as scope() and as the union of scopeParts(), in one pass over the caller's range: no subquery per
     * order (scope()'s EXISTS inside an OR), and macro_output is read once, not once per part. A LEFT JOIN keeps
     * macro_output first in the join order, so MySQL reads the orders by the caller's index (the ts_date range) and looks
     * each one's row up by primary key; it cannot start from a full scan of macro_output_pages (production EXPLAIN, spec
     * 409: part 1 of rollup did, 3.46M rows). One company, or no side table: scope() itself (the SQL as before). The join
     * uses the alias `mop`; $query is changed and returned.
     */
    public static function scopeJoin($query, string $pageColumn = 'PAGE', ?string $co = null)
    {
        if (Company::single() || !self::hasTable()) return self::scope($query, $pageColumn, $co);
        $co ??= Company::current();
        $idColumn = self::idColumn($query, $pageColumn);
        $query->leftJoin(self::TABLE . ' as mop', 'mop.macro_output_id', '=', $idColumn);

        return $query->where(fn ($w) => $w
            ->where(fn ($r) => Company::scopeHost($r->whereNotNull('mop.macro_output_id'), 'mop.host_scope', $co))
            ->orWhere(fn ($n) => Company::scope($n->whereNull('mop.macro_output_id'), $pageColumn, $co)));
    }

    /**
     * Spec 404: a grouped statement over the company's orders. $inner($query) gives the statement (its filters, columns,
     * GROUP BY). Spec 409: one statement on scopeJoin() (each order once, its company by its joined row), where 404 read
     * the scopeParts() one by one and added them up in an outer statement ($outer, over UNION ALL): every order was read
     * once per part and part 1 could start from a full scan of macro_output_pages. The groups are those of one statement
     * over the company's orders, as before. $outer is no longer called (kept so the callers stay as they are). One company,
     * or no side table: $inner on scope(), the statement as before.
     *
     * @return \Illuminate\Database\Query\Builder
     */
    public static function rollup($query, string $pageColumn, callable $inner, callable $outer, ?string $co = null)
    {
        $q = Company::single() || !self::hasTable() ? self::scope($query, $pageColumn, $co) : self::scopeJoin(clone $query, $pageColumn, $co);

        return $inner($q instanceof EloquentBuilder ? $q->toBase() : $q);
    }

    /**
     * Spec 409: the key under which the database's GROUP BY puts a text value, for a report that adds finer groups up in
     * PHP (by item and day, added up by item): MySQL / MariaDB with the tables' case-insensitive, trailing-space-padded
     * collation: case and trailing spaces ignored (as distinctValues() and SupplyReport::itemDates() fold them); other
     * drivers (sqlite, the tests): the value as written. NULL is a group of its own. On MySQL with intl loaded, the key is
     * the Unicode collation's primary-strength sort key (case- and accent-blind, as utf8mb4_unicode_ci compares: "Café"
     * and "cafe" are one group), else the lower-cased value.
     */
    public static function groupKey(?string $value): string
    {
        if ($value === null) return "\0";
        if (!in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) return '=' . $value;
        $value = rtrim($value, ' ');
        if (class_exists(\Collator::class)) {
            static $collator = null;
            if ($collator === null) {
                $collator = new \Collator('root');
                $collator->setStrength(\Collator::PRIMARY);
            }
            $key = $collator->getSortKey($value);
            if (is_string($key)) return 'k' . $key;
        }

        return mb_strtolower($value, 'UTF-8');
    }

    /**
     * Spec 404: the rows of $each($part) over the company's orders, the parts (scopeParts()) joined by UNION (no
     * duplicate rows, as DISTINCT). One part: $each on it. Order the result with orderBy() on a selected column name.
     *
     * @return \Illuminate\Database\Query\Builder
     */
    public static function union($query, string $pageColumn, callable $each, ?string $co = null)
    {
        $parts = array_map(fn ($p) => $each($p instanceof EloquentBuilder ? $p->toBase() : $p), self::scopeParts($query, $pageColumn, $co));
        $union = array_shift($parts);
        foreach ($parts as $p) $union->union($p);

        return $union;
    }

    /**
     * Spec 380: the distinct values of $valueColumn over the company's orders in $query (macro_output, with the caller's
     * filters), for the lists that read every order (the unmapped item names and pages). Any per-order lookup of
     * macro_output_pages costs more than the whole old statement, so:
     * 1. one pass, no lookup: `$query GROUP BY page, value` (the old scan and filters; pages × values, small);
     * 2. each page's company in PHP (clearOwner()): a page named by one company's row and no channel, shared or assigned
     *    name: its values are that company's;
     * 3. the other pages (no company row, empty, order channels, shared channels, names a company move assigned): those
     *    pages only, through scopeParts(), where macro_output_pages decides per order.
     * Values are distinct and sorted ignoring case and trailing spaces, as MySQL's DISTINCT and ORDER BY do with the
     * tables' case-insensitive collation.
     *
     * Known difference to scope(): an order with a macro_output_pages row of another company on a page step 2 calls
     * clear (a page whose company row changed after the order was saved) counts for the page's company.
     *
     * @return array<int, string>
     */
    public static function distinctValues($query, string $valueColumn, string $pageColumn, ?string $co = null): array
    {
        $co ??= Company::current();
        $prop = fn (string $col) => substr($col, (int) strrpos('.' . $col, '.'));
        [$pageProp, $valueProp] = [$prop($pageColumn), $prop($valueColumn)];
        $cols = array_values(array_unique([$pageColumn, $valueColumn]));
        $groups = (clone $query)->select($cols)->groupBy($cols)->get();

        $values = [];
        $tiePages = [];
        $tieEmpty = false;
        foreach ($groups as $g) {
            $page = $g->{$pageProp};
            $owner = self::clearOwner($page);
            if ($owner === $co) {
                $values[] = $g->{$valueProp};
            } elseif ($owner === null) {
                if (Company::pageKey($page) === '') $tieEmpty = true;
                else $tiePages[(string) $page] = true;
            }
        }
        if ($tiePages !== [] || $tieEmpty) {
            // As strings: PHP makes a digit-only name an integer key, and an integer binding makes MySQL compare PAGE
            // as a number (no index, every row).
            foreach (array_chunk(array_map('strval', array_keys($tiePages)), 500) ?: [[]] as $i => $pages) {
                $onPages = (clone $query)->where(function ($w) use ($pages, $pageColumn, $tieEmpty, $i) {
                    if ($pages !== []) $w->orWhereIn($pageColumn, $pages);
                    if ($tieEmpty && $i === 0) $w->orWhereNull($pageColumn)->orWhere($pageColumn, '');
                });
                $parts = array_map(fn ($p) => $p->select($valueColumn), self::scopeParts($onPages, $pageColumn, $co));
                $union = array_shift($parts);
                foreach ($parts as $p) $union->union($p);
                array_push($values, ...$union->pluck($valueProp)->all());
            }
        }

        $out = [];
        foreach ($values as $v) {
            $k = mb_strtolower(rtrim((string) $v, ' '), 'UTF-8');
            $out[$k] ??= (string) $v;
        }
        $out = array_values($out);
        sort($out, SORT_STRING | SORT_FLAG_CASE);

        return $out;
    }

    /**
     * Spec 380: the company a page's orders belong to by its name alone, or null when macro_output_pages must decide per
     * order: no company row, an empty name, an order channel of any company (orders saved under it carry the importing
     * company's row), a shared channel, or a name a company move assigned (its orders are pinned per company).
     */
    public static function clearOwner(?string $page): ?string
    {
        if (Company::pageKey($page) === '') return null;
        $tag = Company::tagOf($page);
        if ($tag === null || Company::sharedChannel($page)) return null;
        foreach (Company::active() as $c) {
            if (OrderChannels::matches(OrderChannels::memoPrefixes((string) $c), $page)) return null;
        }
        if (\App\Support\CompanyMove\AssignedPages::owner($page) !== null) return null;

        return $tag;
    }

    /**
     * Spec 368g: scope() as raw SQL, for the reports that build their statement by hand on `macro_output as $alias`:
     * [the condition (no leading AND), its bindings]. ['', []] when scope() adds no clause (one company on the server:
     * the statement stays as it was). The order id is "$alias.id".
     *
     * @return array{0: string, 1: array<int, mixed>}
     */
    public static function whereSql(string $alias = 'mo', string $pageColumn = 'PAGE', ?string $co = null): array
    {
        $q = self::scope(DB::table('macro_output as ' . $alias), $alias . '.' . $pageColumn, $co);
        $sql = $q->toSql();
        $at = stripos($sql, ' where ');
        if ($at === false) return ['', []];

        return ['(' . substr($sql, $at + 7) . ')', $q->getBindings()];
    }

    /**
     * The company of order $id: its row when it has one, else the company of its page name (Company::ofPage, null for a
     * page with no company under D9). One company: Company::ofPage($page) with no read, as today.
     */
    public static function companyOf(int $id, ?string $page): ?string
    {
        if (Company::single() || $id <= 0 || !self::hasTable()) return Company::ofPage($page);
        $row = DB::table(self::TABLE)->where('macro_output_id', $id)->first(['host_scope']);
        if ($row === null) return Company::ofPage($page);

        return $row->host_scope !== null && Company::valid($row->host_scope) ? $row->host_scope : Company::default();
    }

    /**
     * Spec 368d (slice C): 404 unless order $id (page name $page) is the current company's (companyOf). One company: as
     * Company::ensurePage($page), with no SQL.
     */
    public static function ensure(int $id, ?string $page): void
    {
        if (self::companyOf($id, $page) !== Company::current()) abort(404);
    }

    /**
     * Spec 368d (slice C): 404 unless the current company may set an order's page name to $page: one of its pages, or,
     * for a name of no company (D9), one of its order channels (368c-6, D11). One company: as Company::ensurePage($page).
     */
    public static function ensurePageName(?string $page): void
    {
        if (!self::isOwnPageName($page)) abort(404);
    }

    /**
     * Spec 368d amendment C1: ensurePageName() as a yes/no, for lists that skip a row instead of answering 404 (the
     * sender-name paste). A page of the current company, or a name of no company that is one of its order channels.
     */
    public static function isOwnPageName(?string $page): bool
    {
        $co = Company::ofPage($page);
        if ($co === Company::current()) return true;

        return $co === null && OrderChannels::is($page);
    }

    /**
     * Spec 368d (slice C): "Delete all" of macro_output for the current company only (scope()). One company: as
     * Company::deleteAll('macro_output', 'PAGE') (TRUNCATE, returns null), then TRUNCATE of the side table. Else the company's orders in batches of 2,000
     * ids, with their macro_output_pages rows; returns the orders deleted.
     */
    public static function deleteAll(?string $co = null): ?int
    {
        if (Company::single()) {
            $out = Company::deleteAll('macro_output', 'PAGE', 'name', $co);
            // Spec 368d amendment C1 (Q3): every order is gone, so are their company rows: after a TRUNCATE the ids are
            // used again, and a stale row would give a new order the old order's company (insertOrIgnore keeps it).
            if (self::hasTable()) DB::table(self::TABLE)->truncate();

            return $out;
        }
        $co ??= Company::current();
        $side = self::hasTable();
        $deleted = 0;
        do {
            $ids = self::scope(DB::table('macro_output'), 'PAGE', $co)->orderBy('id')->limit(2000)->pluck('id')->all();
            if ($ids) {
                $deleted += DB::table('macro_output')->whereIn('id', $ids)->delete();
                if ($side) DB::table(self::TABLE)->whereIn('macro_output_id', $ids)->delete();
            }
        } while (count($ids) === 2000);

        return $deleted;
    }

    /**
     * The import screens' line for the orders saved without a page id: "2 orders saved with no page id (Page not in your
     * page list): Page A 1, Page B 1. Add the page to the page settings." $pages: page name => count. '' when none.
     * @param array<string, int> $pages
     */
    public static function unlistedText(array $pages): string
    {
        $total = array_sum($pages);
        if ($total === 0) return '';
        $parts = [];
        foreach ($pages as $page => $n) $parts[] = (trim((string) $page) === '' ? '(blank page)' : $page) . ' ' . $n;

        return $total . ' ' . ($total === 1 ? 'order' : 'orders') . ' saved with no page id (' . self::NOT_LISTED . '): '
            . implode(', ', $parts) . '. Add the page to the page settings.';
    }

    /**
     * For the owner's No company list: the page names of orders saved with no page id, with the count and the last time.
     * Every company's orders (the list is the owner's); a name that is a channel of the order's company (368c-6,
     * OrderChannels) is not listed. Newest first, at most $limit pages.
     * Spec 368c merge (Pages without a page ID screen): $co keeps one company's orders (host_scope; NULL = the server's
     * own; no clause with one company) and $days the orders saved in the last $days days.
     * @return array<int, array{page: string, orders: int, last_seen: ?string, reason: string}>
     */
    public static function unlisted(int $limit = 200, ?string $co = null, ?int $days = null): array
    {
        $q = DB::table(self::TABLE . ' as mop')->join('macro_output as mo', 'mo.id', '=', 'mop.macro_output_id')
            ->whereNull('mop.page_id')->groupBy('mo.PAGE', 'mop.host_scope')
            ->selectRaw('mo.PAGE as page, mop.host_scope as host, COUNT(*) as orders, MAX(mop.created_at) as last_seen');
        if ($co !== null && !Company::single()) Company::scopeHost($q, 'mop.host_scope', $co);
        if ($days !== null) $q->where('mop.created_at', '>=', now()->subDays($days));
        $groups = $q->get();
        $channels = [];
        $out = [];
        foreach ($groups as $g) {
            $rowCo = $g->host !== null && Company::valid($g->host) ? (string) $g->host : Company::default();
            $channels[$rowCo] ??= OrderChannels::prefixes($rowCo);
            if (OrderChannels::matches($channels[$rowCo], $g->page)) continue;
            $page = (string) $g->page;
            $out[$page] ??= ['page' => $page, 'orders' => 0, 'last_seen' => null, 'reason' => self::NOT_LISTED];
            $out[$page]['orders'] += (int) $g->orders;
            if ($g->last_seen !== null && ($out[$page]['last_seen'] === null || $g->last_seen > $out[$page]['last_seen'])) $out[$page]['last_seen'] = $g->last_seen;
        }
        usort($out, fn ($a, $b) => strcmp((string) $b['last_seen'], (string) $a['last_seen']));

        return array_slice($out, 0, $limit);
    }

    /** Whether the page named $page has a page id in the page settings (the sheet imports' check). */
    public static function listed(?string $page): bool
    {
        return self::idOfName($page) !== null;
    }

    /**
     * Spec 368c-6: whether an imported order of page $page goes on the import screen's missing-page line: no page id in
     * the page settings, and not a channel of company $co (default: the current one, the importer's).
     */
    public static function missing(?string $page, ?string $co = null): bool
    {
        return !self::listed($page) && !OrderChannels::is($page, $co);
    }

    /** "id" of the table whose PAGE column is $pageColumn ("mo.PAGE" → "mo.id"; "PAGE" → the query's table). */
    private static function idColumn($query, string $pageColumn): string
    {
        $dot = strrpos($pageColumn, '.');
        if ($dot !== false) return substr($pageColumn, 0, $dot + 1) . 'id';
        $base = $query instanceof EloquentBuilder ? $query->getQuery() : $query;
        $from = $base->from ?? null;
        if (!is_string($from) || $from === '') return 'id';

        return (preg_match('/\s+as\s+(\w+)$/i', $from, $m) ? $m[1] : $from) . '.id';
    }

    /** A page id (digits, not 0), or null. */
    private static function cleanId(?string $value): ?string
    {
        $value = trim((string) $value);

        return preg_match('/^\d{1,30}$/', $value) && ltrim($value, '0') !== '' ? $value : null;
    }

    /** The botcake page_id of the page named $page (the active page_id rows, BotcakeChat::pageMap), or null. */
    private static function idOfName(?string $page): ?string
    {
        $key = Company::pageKey($page);
        if ($key === '') return null;
        foreach (BotcakeChat::pageMap() as $id => $name) {
            if (Company::pageKey($name) === $key) return (string) $id;
        }

        return null;
    }
}
