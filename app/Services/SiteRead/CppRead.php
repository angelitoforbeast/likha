<?php

namespace App\Services\SiteRead;

use App\Http\Controllers\CPPController;
use App\Models\AdsManagerReport;
use App\Models\BotcakeChat;
use App\Models\MacroOutput;
use App\Services\OrderEncode\OrderPages;
use App\Support\Company;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Spec 388: the CPP table (/ads_manager/cpp) for the signed read, view only. The numbers are the page's: each (date, page)
 * cell is CPPController::cellOf, the page's own cell math, and the rows, the TOTAL row and "Performance by Date" are
 * summed here exactly as the page's script sums them (cpp.blade.php: rowSums, refreshAll, renderTables, dailyModeLines).
 * Only the order rows' page, item, price, status and date are read; nothing of a customer.
 *
 * Orders grouped in SQL: the page loads every order row of the range (about 13,000 a day live, 400,000 in 31 days) into
 * PHP; the read asks the database for the same rows already counted, grouped by the exact bytes of every column the cell
 * uses (ts_date, PAGE, ITEM_NAME, COD, STATUS), with each group's count and first row id. A group is many identical rows,
 * so the counts, the item names and the (item, price) pairs (in the order of their first row, as the page meets them)
 * come out the same. Ads, far fewer, are the page's own statement, streamed and summed as the page sums them.
 * The statements carry the page's own company scope (Company::scope; OrderPages::scopeParts for the orders, the parts
 * MySQL plans as joins) and range (`day`, the indexed `ts_date`). Each reads at most its cap + 1 rows, streamed; all
 * share one time budget, and each has the time left as its own statement limit: over a cap too_large, over the time
 * too_slow. Never a partial table.
 *
 * Page scope (360): the listed Page ids are mapped to their names (BotcakeChat::pickerPages: the company's pages, as
 * Replies and Results show them) and only those pages' rows are kept; the totals are summed from the kept rows only. An
 * id with no page is ignored. SiteReadGuard runs the read as the signing company.
 */
final class CppRead
{
    /** The longest range, in days (the CPP hourly totals' limit, CPPController::TOTALS_MAX_DAYS). */
    public const MAX_DAYS = 31;
    /** Ad rows and order groups read at most per statement; one more is too_large. */
    public const MAX_AD_ROWS = 200000;
    public const MAX_ORDER_GROUPS = 200000;
    /** Rows of the table at most; more is too_large. */
    public const MAX_PAGES = 500;
    /** The time for the three statements together, in ms (the bot waits 5 s for the whole answer). */
    public const LIMIT_MS = 4000;
    /**
     * @param array<int, string>|null $pages a Page list (PageList), or null for every page of the company
     * @param string|null $item the page's item filter: an exact item name
     * @return array{rows: list<array>, by_date: list<array>, total: array}
     * @throws CppReadRefused
     */
    public function read(string $from, string $to, ?array $pages, ?string $item, ?array $team = null): array
    {
        $started = hrtime(true);
        $left = fn (): int => self::LIMIT_MS - (int) ((hrtime(true) - $started) / 1e6);
        $matrix = self::matrix($from, $to, fn ($query, int $cap) => self::rows($query, $left(), $cap));
        if ($pages !== null) $matrix = self::scoped($matrix, $pages);
        // Spec 411 amendment 1: a team's page names (null: every page), pages without a Facebook page id included.
        $matrix = \App\Support\OrgChart\TeamScope::byPage($team, $matrix);
        if (count($matrix) > self::MAX_PAGES) throw new CppReadRefused('too_large');

        return self::table($matrix, $from, $to, $item);
    }

    /**
     * The page's matrix (page => date => cell, CPPController::buildData without ad groups and freshness) from grouped
     * statements. $rows runs a statement with its cap and yields its rows.
     * @param \Closure(\Illuminate\Database\Query\Builder, int): iterable $rows
     */
    public static function matrix(string $from, string $to, \Closure $rows): array
    {
        $driver = DB::connection()->getDriverName();
        $q = $driver === 'pgsql' ? '"' : '`';
        // GROUP BY on the bytes: MySQL's default collation would put "Lamp" and "lamp " in one group; the page tells them apart.
        $mysql = $driver === 'mysql' || $driver === 'mariadb';
        $bin = fn (string $c) => ($mysql ? 'BINARY ' : '') . "{$q}{$c}{$q}";
        $mo = fn (string $c) => $bin("macro_output{$q}.{$q}{$c}");

        // The page's keys: date + the page name without spaces, lower case; the cell's name is its first row's.
        $cells = [];
        $first = function (array &$cell, string $side, $name, int $id) {
            if (!isset($cell[$side]) || $id < $cell[$side][1]) $cell[$side] = [$name, $id];
        };

        // Ads: the page's own statement (same columns, same scope and range, so the same plan and order), streamed and
        // summed row by row as the page's Collection::sum adds them (from 0, in row order): the spend is then the page's
        // float to the last bit, and a cost that is an exact half cent rounds as it does on the page. Ad rows are few
        // (one per ad and day); they are summed as they come and never held.
        foreach ($rows(Company::scope(AdsManagerReport::query(), 'page_name')
            ->whereBetween('day', [$from, $to])
            ->select(['day', 'page_name', 'amount_spent_php', 'messaging_conversations_started', 'impressions'])->toBase(), self::MAX_AD_ROWS) as $r) {
            $key = substr((string) $r->day, 0, 10) . '__' . self::key($r->page_name);
            $cell = &$cells[$key];
            if (!isset($cell['ad'])) $cell = ($cell ?? []) + ['ad' => [$r->page_name], 'spent' => 0, 'messages' => 0, 'impressions' => 0];
            $cell['spent'] = $cell['spent'] + $r->amount_spent_php;
            $cell['messages'] = $cell['messages'] + $r->messaging_conversations_started;
            $cell['impressions'] = $cell['impressions'] + $r->impressions;
            unset($cell);
        }

        // Orders: OrderPages::scopeParts, the page's company scope as parts MySQL plans as a join (one part with one
        // company or no 368d side table); every order is in exactly one part, so the parts' counts add up.
        foreach (OrderPages::scopeParts(MacroOutput::query(), 'PAGE') as $part) {
            $part = $part->toBase();
            // MySQL: the range by the ts_date index. With 31 of the table's days in range the optimizer may scan the whole
            // table instead, which grows with the table; the part that starts from the side table (a join) keeps its plan.
            if ($mysql && $part->joins === null && self::tsIndex()) $part->forceIndex(self::TS_INDEX);
            $part = $part->whereBetween('macro_output.ts_date', [$from, $to])
                ->selectRaw("{$q}macro_output{$q}.{$q}ts_date{$q} AS ts_date, {$mo('PAGE')} AS page, {$mo('ITEM_NAME')} AS item, "
                    . "{$mo('COD')} AS cod, {$mo('STATUS')} AS status, COUNT(*) AS n, MIN({$q}macro_output{$q}.{$q}id{$q}) AS first_id")
                ->groupByRaw("{$q}macro_output{$q}.{$q}ts_date{$q}, {$mo('PAGE')}, {$mo('ITEM_NAME')}, {$mo('COD')}, {$mo('STATUS')}");
            foreach ($rows($part, self::MAX_ORDER_GROUPS) as $r) {
                if ($r->ts_date === null) continue;
                $key = substr((string) $r->ts_date, 0, 10) . '__' . self::key($r->page);
                $cell = &$cells[$key];
                $n = (int) $r->n;
                $id = (int) $r->first_id;
                // One entry per (item, price) and per status, with its count and its first row.
                $ik = serialize([$r->item, $r->cod]);
                if (isset($cell['items'][$ik])) {
                    $cell['items'][$ik][2] += $n;
                    if ($id < $cell['items'][$ik][3]) $cell['items'][$ik][3] = $id;
                } else {
                    $cell['items'][$ik] = [$r->item, $r->cod, $n, $id];
                }
                $sk = serialize($r->status);
                $cell['statuses'][$sk] = [$r->status, ($cell['statuses'][$sk][1] ?? 0) + $n];
                $first($cell, 'order', $r->page, $id);
                unset($cell);
            }
        }

        $matrix = [];
        foreach ($cells as $key => $c) {
            $date = substr($key, 0, 10);
            $name = $c['ad'][0] ?? $c['order'][0] ?? '[Unknown Page]';
            // The item names and pairs in the order the page meets them: by each one's first row.
            $items = array_values($c['items'] ?? []);
            usort($items, fn ($x, $y) => $x[3] <=> $y[3]);
            $matrix[$name][$date] = CPPController::cellOf((float) ($c['spent'] ?? 0), (int) ($c['messages'] ?? 0),
                (int) ($c['impressions'] ?? 0), array_map(fn ($i) => [$i[0], $i[1], $i[2]], $items), array_values($c['statuses'] ?? []));
        }
        ksort($matrix);

        return $matrix;
    }

    /** macro_output's index on ts_date (2025_12_17 migration). */
    private const TS_INDEX = 'macro_output_ts_date_index';

    private static ?bool $tsIndex = null;

    private static function tsIndex(): bool
    {
        return self::$tsIndex ??= \Illuminate\Support\Facades\Schema::hasIndex('macro_output', self::TS_INDEX);
    }

    /** One grouped statement, capped and limited: its rows one by one, or an exception (before the table is made). */
    private static function rows($query, int $ms, int $cap): \Generator
    {
        if ($ms < 1) throw new CppReadRefused('too_slow');
        $query = (clone $query)->limit($cap + 1);
        $seen = 0;
        try {
            foreach ($query->getConnection()->cursor(ReplyRows::limited($query->toSql(), $ms), $query->getBindings()) as $row) {
                if (++$seen > $cap) throw new CppReadRefused('too_large');
                yield $row;
            }
        } catch (QueryException $e) {
            if (in_array((int) ($e->errorInfo[1] ?? 0), ReplyRows::TIMEOUT_CODES, true)) throw new CppReadRefused('too_slow');
            throw $e;
        }
    }
    /** The CPP page's page key: all whitespace removed, lower case (buildData's $normalize). */
    private static function key(mixed $page): string
    {
        return strtolower(preg_replace('/\s+/', '', (string) $page));
    }

    /** @param array<int, string> $pages */
    private static function scoped(array $matrix, array $pages): array
    {
        // The current company's pages only (name => page id), so a listed id never names another company's page.
        $listed = array_flip(array_map('strval', $pages));
        $want = [];
        foreach (BotcakeChat::pickerPages() as $name => $id) {
            if (isset($listed[(string) $id])) $want[self::key($name)] = true;
        }

        return array_filter($matrix, fn ($page) => isset($want[self::key($page)]), ARRAY_FILTER_USE_KEY);
    }

    /**
     * The page's tables, from the matrix as the page's script gets it (rawData). The order of the pages is the order
     * the script walks them (a JavaScript object: whole-number names first, by value, then the others as sent).
     */
    public static function table(array $matrix, string $from, string $to, ?string $item): array
    {
        $matrix = self::jsOrder($matrix);
        // refreshAll(): the days of the range on which the pages (all, or the scoped ones) spent anything.
        $dates = [];
        for ($d = strtotime($from . ' 12:00:00 UTC'), $end = strtotime($to . ' 12:00:00 UTC'); $d <= $end; $d += 86400) {
            $day = gmdate('Y-m-d', $d);
            $sum = 0;
            foreach ($matrix as $cells) {
                $spent = $cells[$day]['spent'] ?? null;
                if (is_int($spent) || is_float($spent)) $sum += $spent;
            }
            if ($sum > 0) $dates[] = $day;
        }
        $has = fn (array $cells, string $day) => $item !== null && in_array($item, $cells[$day]['item_names'] ?? [], true);

        // renderTables() 1) Summary by Page: a page with any spend in those days (and the item on one of them).
        $rows = [];
        $total = ['spent' => 0, 'orders' => 0, 'imps' => 0, 'cpi' => 0, 'fail' => 0];
        $shown = [];
        foreach ($matrix as $page => $cells) {
            if ($item !== null && !array_filter($dates, fn ($d) => $has($cells, $d))) continue;
            $s = self::sums($cells, $dates);
            if (!($s['spent'] > 0)) continue;
            $rows[] = ['page' => (string) $page] + self::figures($s)
                + ['main_items' => self::modeLines(array_map(fn ($d) => $cells[$d]['item_pairs'] ?? [], array_combine($dates, $dates) ?: []), $dates)];
            foreach ($total as $k => $v) $total[$k] = $v + $s[$k];
            $shown[] = $cells;
        }

        // 2) Performance by Date: every page (with the item that day, when filtered) summed per day with spend.
        $byDate = [];
        foreach ($dates as $day) {
            if ($item !== null && !array_filter($matrix, fn ($cells) => $has($cells, $day))) continue;
            $s = ['spent' => 0, 'orders' => 0, 'imps' => 0, 'cpi' => 0, 'fail' => 0];
            foreach ($matrix as $cells) {
                if ($item !== null && !$has($cells, $day)) continue;
                foreach (self::sums($cells, [$day]) as $k => $v) $s[$k] += $v;
            }
            if ($s['spent'] <= 0) continue;
            $byDate[] = ['date' => $day] + self::figures($s);
        }

        // The TOTAL row (mergePairsByDate of the rows shown, then dailyModeLines).
        $merged = [];
        foreach ($dates as $day) {
            $acc = [];
            foreach ($shown as $cells) {
                foreach ($cells[$day]['item_pairs'] ?? [] as $p) {
                    $k = $p['i'] . '|||' . $p['c'];
                    $acc[$k] ??= ['i' => $p['i'], 'c' => $p['c'], 'n' => 0];
                    $acc[$k]['n'] += $p['n'];
                }
            }
            $merged[$day] = array_values($acc);
        }

        return [
            'rows' => $rows,
            'by_date' => $byDate,
            'total' => ['pages' => count($rows)] + self::figures($total) + ['main_items' => self::modeLines($merged, $dates)],
        ];
    }

    /** rowSums(cells, dates, null): the orders and TCPR count only on a day with spend. */
    private static function sums(array $cells, array $dates): array
    {
        $s = ['spent' => 0, 'orders' => 0, 'imps' => 0, 'cpi' => 0, 'fail' => 0];
        foreach ($dates as $day) {
            $r = $cells[$day] ?? [];
            $spent = $r['spent'] ?? null;
            if (is_int($spent) || is_float($spent)) $s['spent'] += $spent;
            if (!$spent) continue;
            if (!empty($r['orders'])) $s['orders'] += $r['orders'];
            if (!empty($r['cpm'])) $s['imps'] += $spent / $r['cpm'];
            if (!empty($r['cpi'])) $s['cpi'] += $spent / $r['cpi'];
            if (!empty($r['tcpr_fail'])) $s['fail'] += $r['tcpr_fail'];
        }

        return $s;
    }

    /** A row's numbers as the page computes them; the page prints money with 2 decimals and TCPR as a percent. */
    private static function figures(array $s): array
    {
        $spent = (float) $s['spent'];
        $orders = (int) $s['orders'];

        return [
            'spent' => $spent,
            'orders' => $orders,
            'cpp' => $orders > 0 ? $spent / $orders : null,
            'cpi' => $s['cpi'] > 0 ? $spent / $s['cpi'] : null,
            'cpm' => $s['imps'] > 0 ? $spent / $s['imps'] : null,
            'tcpr_pct' => $orders > 0 ? ($s['fail'] / $orders) * 100 : null,
        ];
    }

    /**
     * dailyModeLines(): the main (item, price) pairs of each day, latest day first, each pair once, ties together.
     * @param array<string, array<int, array{i: string, c: string, n: int}>> $pairsByDate
     * @return list<array{date: string, items: list<string>, prices: list<string>, tie: bool}>
     */
    private static function modeLines(array $pairsByDate, array $dates): array
    {
        $desc = $dates;
        rsort($desc, SORT_STRING);
        $seen = [];
        $out = [];
        foreach ($desc as $day) {
            $pairs = $pairsByDate[$day] ?? [];
            $max = 0;
            foreach ($pairs as $p) if ($p['n'] > $max) $max = $p['n'];
            if ($max <= 0) continue;
            $fresh = [];
            foreach ($pairs as $p) {
                if ($p['n'] === $max && !isset($seen[$p['i'] . '|||' . $p['c']])) $fresh[] = $p;
            }
            if (!$fresh) continue;
            foreach ($fresh as $p) $seen[$p['i'] . '|||' . $p['c']] = true;
            $out[] = ['date' => $day, 'items' => array_map(fn ($p) => (string) $p['i'], $fresh), 'prices' => array_map(fn ($p) => (string) $p['c'], $fresh), 'tie' => count($fresh) > 1];
        }

        return $out;
    }

    /** The order a JavaScript object keeps: array-index names (0 to 2^32 - 2, no leading zero) first by value, then the rest. */
    private static function jsOrder(array $matrix): array
    {
        $index = $rest = [];
        foreach ($matrix as $page => $cells) {
            $name = (string) $page;
            if (preg_match('/^(0|[1-9][0-9]{0,9})$/D', $name) && (int) $name <= 4294967294) $index[$name] = $cells;
            else $rest[$name] = $cells;
        }
        uksort($index, fn ($a, $b) => (int) $a <=> (int) $b);

        return $index + $rest;
    }
}
