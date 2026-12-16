<?php

namespace App\Services\SiteReads\Pages\Reports;

use App\Http\Controllers\Encoder\EncoderTimetableController;
use App\Services\SiteReads\Pages\TeamFilter;
use App\Support\Company;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * /encoder/timetable's rows and summary (spec 265, EncoderTimetableController), moved here in spec 393 so the page and the
 * bot's page read (EncodingTimetableRead) use one set of queries. Basa lang, sa live tables: puro SELECT, naka-group sa
 * SQL. Ang staff_events ay sinasala sa created_at range (may index) at isinasama sa macro_output sa primary key.
 *
 * Spec 393 team scope (page read only; null = the page's own answer): encoding counts only the team's pages' orders, and
 * the J&T runs and the excel line only theirs; of the waybill print runs, those for another page are dropped (runs by item
 * or for all pages have no page and stay).
 */
final class EncodingTimetableReport
{
    private const CHECKER_KINDS = ['checker.validate', 'checker.edit', 'checker.status'];

    private const JNT_DONE = ['finished', 'done'];

    private const JNT_FAILED = ['failed', 'stopped'];

    /**
     * The order date range: default the last DEFAULT_DAYS order dates up to yesterday; reversed dates swapped; over
     * MAX_DAYS the last MAX_DAYS ending at `to` (clamped).
     *
     * @return array{0: Carbon, 1: Carbon, 2: bool} from, to, clamped
     */
    public static function range(mixed $dateFrom, mixed $dateTo): array
    {
        $parse = function ($v) {
            if (! is_string($v) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
                return null;
            }
            try {
                return Carbon::createFromFormat('!Y-m-d', $v);
            } catch (\Throwable) {
                return null;
            }
        };

        $to = $parse($dateTo) ?: now()->startOfDay()->subDay();
        $from = $parse($dateFrom) ?: $to->copy()->subDays(EncoderTimetableController::DEFAULT_DAYS - 1);
        if ($from->gt($to)) {
            [$from, $to] = [$to, $from];
        }

        $clamped = false;
        if ($from->diffInDays($to) + 1 > EncoderTimetableController::MAX_DAYS) {
            $from = $to->copy()->subDays(EncoderTimetableController::MAX_DAYS - 1);
            $clamped = true;
        }

        return [$from, $to, $clamped];
    }

    /**
     * @param  list<string>|null  $teamPages
     * @return array{rows: list<array>, summary: array<string, array>, oldestDay: ?string}
     */
    public static function build(Carbon $from, Carbon $to, ?array $teamPages = null): array
    {
        $encoding = self::encoding($from, $to, $teamPages);
        $jnt = self::jnt($from, $to, $teamPages);
        $waybill = self::waybills($from, $to);
        if ($teamPages !== null) $waybill = self::teamWaybills($waybill, $teamPages);
        $excel = self::excel($from, $to, $teamPages);
        // Spec 381 L23: the oldest event of the viewer's company's staff (index user_id, created_at). One company: as before.
        $oldest = Schema::hasTable('staff_events') ? self::oldestEvent() : null;
        $oldestDay = $oldest ? Carbon::parse($oldest)->toDateString() : null;

        $rows = [];
        for ($d = $to->copy(); $d->gte($from); $d->subDay()) {
            $date = $d->toDateString();
            $enc = $encoding[$date] ?? null;
            $j = $jnt[$date] ?? null;
            $w = $waybill[$date] ?? null;

            $rows[] = [
                'date' => $date,
                'encoding' => $enc,
                'no_record' => $enc === null && $oldestDay !== null && $date < $oldestDay,
                'jnt' => $j,
                'waybill' => $w,
                'excel' => $excel[$date] ?? null,
                'gap_enc_jnt' => self::gap($enc['finish'] ?? null, $j['finish'] ?? null),
                'gap_jnt_waybill' => self::gap($j['finish'] ?? null, $w['finish'] ?? null),
                'pages' => self::pageBreakdown($enc['pages'] ?? [], $j['pages'] ?? []),
            ];
        }

        $summary = self::summary($rows);

        return ['rows' => $rows, 'summary' => $summary, 'oldestDay' => $oldestDay];
    }

    /**
     * The oldest created_at of the current company's staff events. One company: MIN(created_at) of the table (MySQL reads
     * it from the end of the created_at index). More: spec 408, each user's oldest, `GROUP BY user_id`, which MySQL reads
     * with a loose scan of the (user_id, created_at) index (one dive per person), and the least of them in PHP; a plain
     * MIN with the company's user filter read every entry of that index (every event of every person).
     */
    private static function oldestEvent(): ?string
    {
        if (Company::single()) return DB::table('staff_events')->min('created_at');
        $mins = \App\Support\UserCompanies::scope(DB::table('staff_events'), 'user_id')
            ->groupBy('user_id')->selectRaw('MIN(created_at) AS m')->pluck('m')->filter(fn ($m) => $m !== null)->map(fn ($m) => (string) $m)->all();

        return $mins === [] ? null : min($mins);
    }

    /**
     * Encoding = Checker 1 actions (validate, edit, status) sa staff_events, isinama sa order (macro_output) para sa
     * order date at page. Isang query na naka-group per order date at page, at isang maliit na query para sa nakatapos.
     *
     * @return array<string, array{start: string, finish: string, orders: int, finisher: ?string, pages: array<string, array>}>
     */
    private static function encoding(Carbon $from, Carbon $to, ?array $teamPages): array
    {
        if (! Schema::hasTable('staff_events') || ! Schema::hasTable('macro_output')) {
            return [];
        }

        // Spec 368b: the orders of the user's company's pages. Spec 368c-5: an order with a macro_output_pages row by its company.
        // Spec 408: the company through OrderPages::scopeParts (rollup / parts below), not scope(): scope() puts the
        // macro_output_pages tests in an OR, two subqueries per event's order. With one company: one part, the SQL as before.
        // Spec 409: the events grouped by order first (ref: its first and last time), read from the Checker 1 events index
        // (source, kind, created_at, ref) alone, and each ORDER joined to macro_output once (408 joined every event: an order
        // has several), with the company test of both parts in that one join (OrderPages::scopeJoin). Each group's counts
        // are those of before: an order (ref) of a (date, page) is one row here, so COUNT(*) is 408's COUNT(DISTINCT se.ref),
        // and its first and last times are the least and greatest of its events'.
        $checker = fn () => DB::table('staff_events')
            ->whereIn('kind', self::CHECKER_KINDS)
            ->where('source', 'checker_1');
        $orders = fn ($events) => TeamFilter::sql(\App\Services\OrderEncode\OrderPages::scopeJoin(DB::query()->fromSub($events, 'se')
            ->join('macro_output as mo', 'mo.id', '=', DB::raw('CAST(se.ref AS '.self::intType().')'))
            ->whereBetween('mo.ts_date', [$from->toDateString(), $to->toDateString()]), 'mo.PAGE'), 'mo.PAGE', $teamPages);

        // Ang trabaho para sa order date D ay nasa D+1 (minsan mas huli): created_at mula D-1 hanggang D+3 ng range.
        $eventsFrom = $from->copy()->subDay()->toDateTimeString();
        $eventsTo = $to->copy()->addDays(4)->toDateTimeString();

        $byRef = $checker()
            ->where('created_at', '>=', $eventsFrom)
            ->where('created_at', '<', $eventsTo)
            ->groupBy('ref')
            ->selectRaw('ref, MIN(created_at) AS started, MAX(created_at) AS finished');
        $groups = $orders($byRef)
            ->groupBy('mo.ts_date', 'mo.PAGE')
            // The pages of a day in the order 408's outer GROUP BY gave them (by date and page), so each day's map of pages
            // keeps its order (MySQL returns a GROUP BY's groups in no set order).
            ->orderBy('mo.ts_date')->orderBy('mo.PAGE')
            // MySQL 8 hint (comment lang sa ibang DB): ang mga order mula sa staff_events muna, saka macro_output sa PRIMARY.
            ->selectRaw('/*+ JOIN_ORDER(se, mo) */ mo.ts_date AS d, mo.PAGE AS page, MIN(se.started) AS started, MAX(se.finished) AS finished, COUNT(*) AS orders')
            ->get();

        $out = [];
        foreach ($groups as $g) {
            $date = substr((string) $g->d, 0, 10);
            $page = trim((string) $g->page) !== '' ? (string) $g->page : '(walang page)';
            $out[$date] ??= ['start' => $g->started, 'finish' => $g->finished, 'orders' => 0, 'finisher' => null, 'pages' => []];
            $out[$date]['start'] = min($out[$date]['start'], $g->started);
            $out[$date]['finish'] = max($out[$date]['finish'], $g->finished);
            $out[$date]['orders'] += (int) $g->orders;
            $out[$date]['pages'][$page] = ['start' => $g->started, 'finish' => $g->finished, 'orders' => (int) $g->orders];
        }

        if ($out) {
            // Sino ang huling nag-encode: ang event sa mismong finish time ng bawat araw (created_at IN, gamit ang index).
            // Spec 409: the events at those times (from the index), each joined to its order with both company parts in
            // one join (408: a statement per part in a UNION ALL); newest event id first, as before.
            $finishes = array_values(array_unique(array_column($out, 'finish')));
            $atFinish = $checker()->whereIn('created_at', $finishes)->select('id', 'ref', 'created_at', 'user_id');
            $last = $orders($atFinish)->leftJoin('users as u', 'u.id', '=', 'se.user_id')
                ->orderByDesc('se.id')
                ->selectRaw('/*+ JOIN_ORDER(se, mo) */ mo.ts_date AS d, se.created_at, u.name')
                ->get();
            foreach ($last as $l) {
                $date = substr((string) $l->d, 0, 10);
                if (isset($out[$date]) && $out[$date]['finisher'] === null && $l->created_at === $out[$date]['finish']) {
                    $out[$date]['finisher'] = $l->name ?? '?';
                }
            }
        }

        return $out;
    }

    /**
     * J&T upload = in-app J&T booking runs (jnt_batch_runs), isang run kada page kada araw; date at page nasa filters JSON.
     *
     * @return array<string, array{finish: ?string, runs: int, done: int, failed: int, pages: array<string, array>}>
     */
    private static function jnt(Carbon $from, Carbon $to, ?array $teamPages): array
    {
        if (! Schema::hasTable('jnt_batch_runs')) {
            return [];
        }

        $date = self::json('filters', 'date');
        $page = self::json('filters', 'page');
        $done = self::inList(self::JNT_DONE);
        $failed = self::inList(self::JNT_FAILED);

        // Spec 368b: a run belongs to the company of the user who started it (no clause with one company on the server).
        $groups = self::byCreator(DB::table('jnt_batch_runs'), Company::single())
            // Walang run para sa order date na ginawa bago ang araw bago nito; binabawasan lang ang JSON na binabasa.
            ->where('created_at', '>=', $from->copy()->subDay()->toDateTimeString())
            ->whereRaw("$date BETWEEN ? AND ?", [$from->toDateString(), $to->toDateString()])
            ->groupByRaw('d, page')
            ->selectRaw("$date AS d, $page AS page, COUNT(*) AS runs,
                SUM(CASE WHEN status IN ($done) THEN 1 ELSE 0 END) AS done_runs,
                SUM(CASE WHEN status IN ($failed) THEN 1 ELSE 0 END) AS failed_runs,
                MAX(CASE WHEN status IN ($done) THEN finished_at END) AS finished")
            ->get();

        $out = [];
        foreach ($groups as $g) {
            // Spec 393: a person in a team (389) sees their pages' runs only (a run for every page is none of theirs).
            if ($teamPages !== null && (trim((string) $g->page) === '' || !TeamFilter::keeps($teamPages, $g->page))) continue;
            $d = substr((string) $g->d, 0, 10);
            $p = trim((string) $g->page) !== '' ? (string) $g->page : '(lahat ng page)';
            $out[$d] ??= ['finish' => null, 'runs' => 0, 'done' => 0, 'failed' => 0, 'pages' => []];
            $out[$d]['finish'] = $g->finished !== null ? max((string) $out[$d]['finish'], $g->finished) : $out[$d]['finish'];
            $out[$d]['runs'] += (int) $g->runs;
            $out[$d]['done'] += (int) $g->done_runs;
            $out[$d]['failed'] += (int) $g->failed_runs;
            $out[$d]['pages'][$p] = ['finish' => $g->finished, 'runs' => (int) $g->runs, 'done' => (int) $g->done_runs, 'failed' => (int) $g->failed_runs];
        }

        return $out;
    }

    /**
     * Waybill = bulk waybill print runs (jnt_waybill_print_runs). Ang finished_at ng run ay ang oras na handa ang file;
     * ang mismong pag-download ng PDF ay hindi naitatala.
     *
     * @return array<string, array{finish: ?string, runs: int, done: int, failed: int, items: array<int, array>}>
     */
    private static function waybills(Carbon $from, Carbon $to): array
    {
        if (! Schema::hasTable('jnt_waybill_print_runs')) {
            return [];
        }

        // Spec 368b: a run belongs to the company of the user who started it (no clause with one company on the server).
        $groups = self::byCreator(DB::table('jnt_waybill_print_runs'), Company::single())
            ->where('date', '>=', $from->toDateString())
            ->where('date', '<', $to->copy()->addDay()->toDateString())
            ->groupByRaw('DATE(date), filter_by, filter_value')
            ->selectRaw("DATE(date) AS d, filter_by, filter_value, COUNT(*) AS runs,
                SUM(CASE WHEN status = 'finished' THEN 1 ELSE 0 END) AS done_runs,
                SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) AS failed_runs,
                MAX(CASE WHEN status = 'finished' THEN finished_at END) AS finished")
            ->get();

        $out = [];
        foreach ($groups as $g) {
            $d = substr((string) $g->d, 0, 10);
            $out[$d] ??= ['finish' => null, 'runs' => 0, 'done' => 0, 'failed' => 0, 'items' => []];
            $out[$d]['finish'] = $g->finished !== null ? max((string) $out[$d]['finish'], $g->finished) : $out[$d]['finish'];
            $out[$d]['runs'] += (int) $g->runs;
            $out[$d]['done'] += (int) $g->done_runs;
            $out[$d]['failed'] += (int) $g->failed_runs;
            $out[$d]['items'][] = [
                'label' => trim((string) $g->filter_value) !== '' ? (string) $g->filter_value : '(lahat)',
                'by' => (string) $g->filter_by,
                'finish' => $g->finished,
                'runs' => (int) $g->runs,
                'done' => (int) $g->done_runs,
                'failed' => (int) $g->failed_runs,
            ];
        }
        foreach ($out as &$day) {
            usort($day['items'], fn ($a, $b) => strcmp((string) $b['finish'], (string) $a['finish']));
        }
        unset($day);

        return $out;
    }

    /**
     * Spec 393 review: for a team, the print runs of another team's page are dropped (their label is that page's name) and
     * the day's finish and counts are taken again from the runs kept. Runs by item or for all pages have no page and stay.
     *
     * @param  array<string, array>  $waybill
     * @param  list<string>  $teamPages
     * @return array<string, array>
     */
    private static function teamWaybills(array $waybill, array $teamPages): array
    {
        $out = [];
        foreach ($waybill as $date => $day) {
            $items = array_values(array_filter($day['items'], fn ($it) => $it['by'] !== 'page' || $it['label'] === '(lahat)'
                || \App\Services\SiteReads\Pages\TeamFilter::keeps($teamPages, $it['label'])));
            if ($items === []) continue;
            $finish = null;
            foreach ($items as $it) {
                if ($it['finish'] !== null) $finish = max((string) $finish, (string) $it['finish']);
            }
            $out[$date] = ['finish' => $finish, 'runs' => array_sum(array_column($items, 'runs')), 'done' => array_sum(array_column($items, 'done')),
                'failed' => array_sum(array_column($items, 'failed')), 'items' => $items];
        }

        return $out;
    }

    /** Excel download ng orders (bihira): ang pinakahuling download kada order date. */
    private static function excel(Carbon $from, Carbon $to, ?array $teamPages): array
    {
        if (! Schema::hasTable('downloaded_macro_output_logs')) {
            return [];
        }

        $dates = [];
        for ($d = $from->copy(); $d->lte($to); $d->addDay()) {
            $dates[] = $d->toDateString();
        }

        $out = [];
        // Spec 368c (#28): the downloads of the user's company (the log stores it; one company on the server: the SQL of before).
        $logs = \App\Support\Company::table('downloaded_macro_output_logs')->whereIn('timestamp', $dates)
            ->orderBy('downloaded_at')->get(['timestamp', 'page', 'downloaded_by', 'downloaded_at']);
        foreach ($logs as $l) {
            if ($teamPages !== null && !TeamFilter::keeps($teamPages, $l->page)) continue;
            $out[(string) $l->timestamp] = ['at' => $l->downloaded_at, 'by' => $l->downloaded_by, 'page' => $l->page];
        }

        return $out;
    }

    /** Bawat page: encoding finish at J&T finish, ang pinakahuling natapos ang nasa itaas. */
    private static function pageBreakdown(array $encPages, array $jntPages): array
    {
        $pages = [];
        foreach (array_unique(array_merge(array_keys($encPages), array_keys($jntPages))) as $p) {
            $e = $encPages[$p] ?? null;
            $j = $jntPages[$p] ?? null;
            $pages[] = [
                'page' => (string) $p,
                'encoding' => $e,
                'jnt' => $j,
                'latest' => max((string) ($e['finish'] ?? ''), (string) ($j['finish'] ?? '')),
            ];
        }
        usort($pages, fn ($a, $b) => strcmp($b['latest'], $a['latest']) ?: strcmp($a['page'], $b['page']));

        return $pages;
    }

    /**
     * Average finish at ang pinakahuling araw kada step. Ang finish ay sinusukat sa minuto mula hatinggabi ng
     * kinabukasan ng order date, kaya ang tapos sa ikalawang araw ay mas huli, hindi mas maaga.
     */
    private static function summary(array &$rows): array
    {
        $steps = ['encoding' => 'Encoding', 'jnt' => 'J&T upload', 'waybill' => 'Waybill'];
        $summary = [];
        foreach ($steps as $key => $label) {
            $offsets = [];
            foreach ($rows as $i => $r) {
                $finish = $r[$key]['finish'] ?? null;
                if ($finish) {
                    $offsets[$i] = EncoderTimetableController::offsetMinutes($r['date'], $finish);
                }
            }
            $avg = $offsets ? array_sum($offsets) / count($offsets) : null;
            $worstIdx = $offsets ? array_search(max($offsets), $offsets, true) : null;
            foreach ($offsets as $i => $m) {
                $rows[$i]['late'][$key] = $m > $avg + EncoderTimetableController::LATE_MINUTES;
            }
            $summary[$key] = [
                'label' => $label,
                'days' => count($offsets),
                'avg' => $avg === null ? null : (int) round($avg),
                'worst' => $worstIdx === null ? null : $offsets[$worstIdx],
                'worst_date' => $worstIdx === null ? null : $rows[$worstIdx]['date'],
                'worst_at' => $worstIdx === null ? null : $rows[$worstIdx][$key]['finish'],
            ];
        }

        return $summary;
    }

    private static function gap(?string $a, ?string $b): ?int
    {
        if (! $a || ! $b) {
            return null;
        }

        return (int) round(Carbon::parse($a)->diffInSeconds(Carbon::parse($b), false) / 60);
    }

    /**
     * Spec 368b: keeps the runs started by users of the current company. The server's default company also keeps the runs
     * without a user (created_by NULL, as Company::scope keeps rows of pages without a company row).
     */
    private static function byCreator($query, bool $single)
    {
        // Spec 381 L23: the same rule through UserCompanies, without reading every user id.
        return $single ? $query : \App\Support\UserCompanies::scope($query, 'created_by', Company::current());
    }

    private static function json(string $column, string $key): string
    {
        return match (DB::getDriverName()) {
            'mysql', 'mariadb' => "JSON_UNQUOTE(JSON_EXTRACT($column, '$.$key'))",
            'pgsql' => "($column::json->>'$key')",
            default => "json_extract($column, '$.$key')",
        };
    }

    private static function intType(): string
    {
        return DB::getDriverName() === 'pgsql' ? 'BIGINT' : 'SIGNED INTEGER';
    }

    /** @param string[] $values fixed na listahan (constants), hindi galing sa request */
    private static function inList(array $values): string
    {
        return implode(', ', array_map(fn ($v) => "'".$v."'", $values));
    }
}
