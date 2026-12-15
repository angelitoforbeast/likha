<?php

namespace App\Services\SiteRead;

use App\Http\Controllers\CPPController;
use App\Models\BotcakeChat;
use Illuminate\Database\QueryException;

/**
 * Spec 388: the CPP table (/ads_manager/cpp) for the signed read, view only. The numbers are the page's: the matrix comes
 * from CPPController's own calculation (matrixForRead), and the rows, the TOTAL row and "Performance by Date" are summed
 * here exactly as the page's script sums them (cpp.blade.php: rowSums, refreshAll, renderTables, dailyModeLines). Only
 * the order rows' page, item, price, status and date are read; nothing of a customer.
 *
 * Bounded (357 section 4): the two statements of the matrix (ads by `day`, orders by the indexed `ts_date`) read at most
 * their cap + 1 rows, and both share one 3 s limit, set on each statement alone. Over a cap: too_large; over the time:
 * too_slow. Never a partial table.
 *
 * Page scope (360): the listed Page ids are mapped to their names (BotcakeChat::pickerPages: the company's pages, as Replies and Results show
 * them) and only those pages' rows are kept; the totals are summed from the kept rows only. An id with no page is
 * ignored. The matrix is already the current company's (Company::scope in buildData), and SiteReadGuard runs the read
 * as the signing company.
 */
final class CppRead
{
    /** The longest range, in days (the CPP hourly totals' limit, CPPController::TOTALS_MAX_DAYS). */
    public const MAX_DAYS = 31;
    /** Rows read at most per statement; one more is too_large. */
    public const MAX_ADS_ROWS = 20000;
    public const MAX_ORDER_ROWS = 60000;
    /** Rows of the table at most; more is too_large. */
    public const MAX_PAGES = 500;
    public const LIMIT_MS = ReplyRows::LIMIT_MS;

    /**
     * @param array<int, string>|null $pages a Page list (PageList), or null for every page of the company
     * @param string|null $item the page's item filter: an exact item name
     * @return array{rows: list<array>, by_date: list<array>, total: array}
     * @throws CppReadRefused
     */
    public function read(string $from, string $to, ?array $pages, ?string $item): array
    {
        $started = hrtime(true);
        $left = fn (): int => self::LIMIT_MS - (int) ((hrtime(true) - $started) / 1e6);
        $matrix = app(CPPController::class)->matrixForRead($from, $to, fn ($query) => self::rows($query, $left()));
        if ($pages !== null) $matrix = self::scoped($matrix, $pages);
        if (count($matrix) > self::MAX_PAGES) throw new CppReadRefused('too_large');

        return self::table($matrix, $from, $to, $item);
    }

    /** One statement of the matrix, capped and limited. Same rows as ->get(), as models, or an exception. */
    private static function rows($query, int $ms)
    {
        if ($ms < 1) throw new CppReadRefused('too_slow');
        $eloquent = $query instanceof \Illuminate\Database\Eloquent\Builder;
        $table = $eloquent ? $query->getModel()->getTable() : (string) $query->from;
        $cap = $table === 'macro_output' ? self::MAX_ORDER_ROWS : self::MAX_ADS_ROWS;
        $base = ($eloquent ? $query->toBase() : clone $query)->limit($cap + 1);
        try {
            $found = $base->getConnection()->select(ReplyRows::limited($base->toSql(), $ms), $base->getBindings());
        } catch (QueryException $e) {
            if (in_array((int) ($e->errorInfo[1] ?? 0), ReplyRows::TIMEOUT_CODES, true)) throw new CppReadRefused('too_slow');
            throw $e;
        }
        if (count($found) > $cap) throw new CppReadRefused('too_large');

        return $eloquent ? $query->hydrate($found) : collect($found);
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
