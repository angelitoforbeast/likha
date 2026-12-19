<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\AdsManagerReport;
use App\Models\MacroOutput;
use App\Services\Chatbot\AdGroups;
use App\Services\PageSettings;
use App\Support\Company;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Carbon\Carbon;

class CPPController extends Controller
{
    /**
     * The bucket view's labels. cpp_snapshots also holds the hourly rows (H00..H23, spec 288), which only the hourly
     * view reads, so every bucket reader filters on these.
     */
    public const BUCKETS = ['10AM', '3PM', '7PM', '11:59PM'];

    /** Hourly totals view (spec 291): the longest range, and how old today's hourly spend may be before it is flagged. */
    public const TOTALS_MAX_DAYS = 31;
    public const TOTALS_STALE_HOURS = 2;

    /** Spec 363: how far back "Days running" reads daily_page_primary_item, in days before End. */
    public const DAYS_RUNNING_WINDOW = 120;

    /**
     * Allow CEO, Marketing - OIC, and Marketing only. Other roles → 404.
     * Used by snapshot + timeline endpoints (sensitive financial data).
     */
    private function checkAccess(): void
    {
        if (!self::timelineRole(Auth::user()?->employeeProfile?->role ?? '')) abort(404);
    }

    /** Spec 396: checkAccess's rule, for the signed timeline reads too: CEO (or Owner), Marketing - OIC or Marketing. */
    public static function timelineRole(mixed $raw): bool
    {
        $norm = preg_replace('/\s+/u', ' ', trim((string) $raw));
        $isCEO       = \App\Support\AccountRoles::isCeoOrOwner($norm);
        // Spec 419-5: every marketing role (App\Support\Roles), as Marketing - OIC and Marketing before.
        return $isCEO || \App\Support\Roles::isMarketing($norm);
    }

    /**
     * Map a PH-local datetime to a snapshot bucket label.
     *   06:00 – 12:29  → '10AM'
     *   12:30 – 17:29  → '3PM'
     *   17:30 – 05:59  → '7PM'      (anything else falls here, incl. late-night)
     *   (future cron-only) → '11:59PM'  — schema supports it for forward-compat
     */
    private function bucketFor(Carbon $when): string
    {
        $h = (int) $when->format('H');
        $m = (int) $when->format('i');
        $mins = $h * 60 + $m;

        if ($mins >= 6 * 60 && $mins < 12 * 60 + 30)  return '10AM';
        if ($mins >= 12 * 60 + 30 && $mins < 17 * 60 + 30) return '3PM';
        return '7PM';
    }

    public function index(Request $request)
    {
        // Use query params if both provided; otherwise default to last 7 days
        $qStart = $request->query('start');
        $qEnd   = $request->query('end');

        if ($qStart && $qEnd) {
            $start = $qStart;
            $end   = $qEnd;
        } else {
            $end   = now()->toDateString();
            $start = now()->subDays(6)->toDateString();
        }

        // Swap if reversed
        if ($start > $end) {
            [$start, $end] = [$end, $start];
        }

        [$matrix, $dateRange, $adGroupRows, $freshness] = $this->buildData($start, $end, true, true);
        // Spec 411 amendment 1: a person in a team sees their team's pages only (the TOTAL row sums the rows shown).
        // Spec 419 amendment 2: narrowed to the teams picked in the Team filter.
        $team = \App\Support\OrgChart\TeamScope::picked(\App\Support\OrgChart\TeamScope::signedIn());
        if ($team !== null) {
            $matrix = \App\Support\OrgChart\TeamScope::byPage($team, $matrix);
            if (is_array($adGroupRows)) $adGroupRows = \App\Support\OrgChart\TeamScope::byPage($team, $adGroupRows);
            if (is_array($freshness)) $freshness = \App\Support\OrgChart\TeamScope::byPage($team, $freshness);
        }

        // Multi-page selection (?pages=A,B,C — comma-separated). Empty/missing
        // means "all". Backwards-compat: ?ui_page= still works as single-page
        // shortcut. Validation pre-fills the dropdown's selected state without
        // affecting backend filtering — the frontend handles row hiding.
        $rawPages = trim((string) $request->query('pages', ''));
        $selectedPages = [];
        if ($rawPages !== '' && strtolower($rawPages) !== 'all') {
            $selectedPages = array_values(array_filter(array_map('trim', explode(',', $rawPages)), fn($p) => $p !== ''));
        }

        return view('ads_manager.cpp', [
            'matrix'         => $matrix,
            'allDates'       => $dateRange, // full chosen range
            'start'          => $start,
            'end'            => $end,
            'selectedPages'  => $selectedPages, // pre-fill multi-select checkboxes
            'adGroupRows'    => $adGroupRows,   // Ad-based na page: ang mga row kada ad group sa ilalim ng row nito
            'freshness'      => $freshness,     // page => date => {ads, order}: when the spend and the orders were last updated
            'daysRunning'    => $this->daysRunning(array_map('strval', array_keys($matrix)), $end), // spec 363: page => its main item's streak
            'pageLinks'      => $this->pageLinks(array_map('strval', array_keys($matrix)), $end), // spec 375: page => its last 7 days
        ]);
    }

    /**
     * Spec 375: the address each page name of the CPP table opens: this screen, that page only (?pages=), for the 7 days
     * ending on End (start = End - 6 days). route() percent-encodes the name. No links when End isn't a Y-m-d date.
     * @param list<string> $pageNames the matrix's page names
     * @return array<string, string> page => URL
     */
    private function pageLinks(array $pageNames, string $end): array
    {
        try {
            $to = Carbon::createFromFormat('!Y-m-d', $end);
        } catch (\Throwable) {
            return [];
        }
        if (!$to || $to->toDateString() !== $end) return [];
        $from = $to->copy()->subDays(6)->toDateString();
        $links = [];
        foreach ($pageNames as $page) $links[$page] = route('ads_manager.cpp', ['pages' => $page, 'start' => $from, 'end' => $end]);

        return $links;
    }

    /**
     * Spec 363: for each page of the CPP table, how many consecutive days, ending at the anchor day, the page's main item
     * (daily_page_primary_item, filled by DailyPrimaryItemService on every order import) has been its main item. The
     * anchor is End when the page has a row that day, else its latest row on or before End. A day without a row ends the
     * streak; a tie day (is_tie) counts like any other. One query reads the window End − 120 days to End for all pages.
     * A streak that reaches the window's first day may go on before it: plus = true and the text is "120+" (or, from an
     * earlier anchor, the days counted, with "+").
     * page_key is LOWER(TRIM(page_label)); the CPP rows are keyed with all whitespace removed, so a page name is matched to
     * its exact page_key first, then to the page_key that is the same without whitespace.
     * @param list<string> $pageNames the matrix's page names
     * Spec 376b: the main item at the same rounded price (primary_mode_cod); a price change restarts the streak.
     * @return array<string, array{days: int, plus: bool, text: string, item: string, key: string, since: string, anchor: string, price: ?int}>
     *         only the pages with a row in the window
     */
    private function daysRunning(array $pageNames, string $end): array
    {
        if (!$pageNames || preg_match('/^\d{4}-\d{2}-\d{2}$/D', $end) !== 1) return [];
        try {
            $endDay = Carbon::createFromFormat('!Y-m-d', $end);
        } catch (\Throwable $e) {
            return [];
        }
        if (!$endDay || $endDay->format('Y-m-d') !== $end || !Schema::hasTable('daily_page_primary_item')) return [];

        // The window's days, End first: $days[0] = End ... $days[120] = End − 120.
        $days = [];
        for ($i = 0, $d = $endDay->copy(); $i <= self::DAYS_RUNNING_WINDOW; $i++, $d->subDay()) $days[] = $d->format('Y-m-d');
        $at = array_flip($days);

        // page_key => date => [primary_item, primary_item_key, rounded primary_mode_cod or null]
        $byPage = [];
        $bare = fn ($s) => mb_strtolower(preg_replace('/\s+/u', '', (string) $s));
        $roster = \App\Services\OwnerPrivate\OwnRoster::forViewer();
        $gap = null; // two companies: the first day (back from End) the open's budget left uncomputed
        if ($roster === null) {
            $rows = DB::table('daily_page_primary_item')
                ->whereBetween('ts_date', [end($days), $end])
                ->select(['ts_date', 'page_key', 'primary_item', 'primary_item_key', 'primary_mode_cod'])
                ->get();
            foreach ($rows as $r) $byPage[(string) $r->page_key][substr((string) $r->ts_date, 0, 10)] = self::dayEntry($r);
        } else {
            [$byPage, $gap] = $this->ownDaysRunningRows($roster, $days, $at, $pageNames, $bare);
            if ($gap !== null) {
                // The rest of the window goes to the warm at once (as owner private's streak walk, spec 368k).
                $rest = array_values(array_filter(array_slice($days, $at[$gap]), fn ($d) => !$roster->has($d)));
                \App\Services\OwnerPrivate\SummaryDays::want('cpp|' . $end, ['roster' => $rest], $roster->co);
            }
        }
        if (!$byPage && $gap === null) return [];

        $loose = []; // page_key without whitespace => [page_key, ...]
        foreach (array_keys($byPage) as $key) $loose[$bare($key)][] = (string) $key;

        $out = [];
        foreach ($pageNames as $name) {
            $exact = mb_strtolower(trim((string) $name));
            $key = isset($byPage[$exact]) ? $exact : null;
            if ($key === null) {
                // The same name but for its spaces; of two such page_keys, the one with the latest day.
                foreach ($loose[$bare($name)] ?? [] as $k) if ($key === null || max(array_keys($byPage[$k])) > max(array_keys($byPage[$key]))) $key = $k;
            }
            if ($key === null) {
                if ($gap !== null) $out[(string) $name] = self::computingCell(0, '', '', null, null);
                continue;
            }

            $mine = $byPage[$key];
            $i = $at[max(array_keys($mine))] ?? null;
            if ($i === null) continue;
            [$item, $itemKey, $price] = $mine[$days[$i]];
            $anchor = $days[$i];
            $n = 0;
            // Spec 376b: a price is its own offer, so the streak needs the same item AND the same rounded price.
            for ($j = $i; $j <= self::DAYS_RUNNING_WINDOW && isset($mine[$days[$j]]) && $mine[$days[$j]][1] === $itemKey && $mine[$days[$j]][2] === $price; $j++) $n++;
            $since = $days[$i + $n - 1];
            if ($gap !== null && $i + $n === $at[$gap]) {
                // The streak reaches the first day not computed: the days counted so far, still computing.
                $out[(string) $name] = self::computingCell($n, $item, $itemKey, $since, $anchor);
                continue;
            }
            $plus = $i + $n - 1 === self::DAYS_RUNNING_WINDOW;
            $out[(string) $name] = [
                'days' => $n, 'plus' => $plus, 'text' => $plus ? min($n, self::DAYS_RUNNING_WINDOW) . '+' : (string) $n,
                'item' => $item, 'key' => $itemKey, 'since' => $since, 'anchor' => $anchor, 'price' => $price,
            ];
        }

        return $out;
    }

    /** Review fix 3: a page whose days running the open's budget could not settle ($days counted so far). */
    private static function computingCell(int $days, string $item, string $key, ?string $since, ?string $anchor): array
    {
        return ['days' => $days, 'plus' => false, 'text' => 'computing', 'item' => $item, 'key' => $key, 'since' => $since, 'anchor' => $anchor, 'computing' => true];
    }

    /** Spec 376b: a day of daysRunning(): [primary_item, primary_item_key, rounded primary_mode_cod or null]. */
    private static function dayEntry(object $r): array
    {
        return [(string) $r->primary_item, (string) $r->primary_item_key,
            $r->primary_mode_cod !== null ? (int) round((float) $r->primary_mode_cod) : null];
    }

    /**
     * Spec 368l (ii): daysRunning()'s rows (page_key => date => [primary_item, primary_item_key, rounded price]) from the viewer's own
     * roster, with two or more companies. Read back from End in 31-day chunks, and further back (at most the window) only
     * while a page of the table has no row yet or a streak reaches the first day read, so the answer is the one the whole
     * window gives.
     *
     * Review fix 3: the days not kept yet are computed while owner_private.inline_seconds last (from the first chunk, as
     * owner private's open). When the budget runs out the reading stops at the first day (back from End) not computed:
     * only the days after it are returned, with that day as the gap (null: every day needed was read).
     *
     * @param list<string> $days the window's days, End first
     * @param array<string, int> $at day => its index in $days
     * @return array{0: array<string, array<string, array{0: string, 1: string, 2: ?int}>>, 1: ?string}
     */
    private function ownDaysRunningRows(\App\Services\OwnerPrivate\OwnRoster $roster, array $days, array $at, array $pageNames, \Closure $bare): array
    {
        $byPage = [];
        $first = end($days);
        $to = $days[0];
        $deadline = microtime(true) + (float) config('owner_private.inline_seconds', 5);
        while (true) {
            $from = max($first, date('Y-m-d', strtotime($to . ' -30 days')));
            $missing = $roster->load(\App\Services\OwnerPrivate\SummaryDays::span($from, $to), max(0.0, $deadline - microtime(true)));
            $gap = $missing ? max($missing) : null;
            for ($d = $to; $d >= $from && ($gap === null || $d > $gap); $d = date('Y-m-d', strtotime($d . ' -1 day'))) {
                foreach ($roster->days[$d] ?? [] as $r) $byPage[(string) $r->page_key][$d] = self::dayEntry($r);
            }
            if ($gap !== null) return [$byPage, $gap];
            if ($from <= $first) break;
            $known = [];
            foreach (array_keys($byPage) as $k) $known[(string) $k] = $known[$bare($k)] = true;
            $more = false;
            foreach ($pageNames as $name) {
                if (!isset($known[mb_strtolower(trim((string) $name))]) && !isset($known[$bare($name)])) {
                    $more = true;
                    break;
                }
            }
            if (!$more) {
                foreach ($byPage as $mine) {
                    $i = $at[max(array_keys($mine))] ?? null;
                    if ($i === null) continue;
                    [, $key, $price] = $mine[$days[$i]];
                    // Spec 376b: the same streak rule as daysRunning() (the item and the rounded price).
                    for ($j = $i; isset($days[$j], $mine[$days[$j]]) && $mine[$days[$j]][1] === $key && $mine[$days[$j]][2] === $price; $j++) {
                        if ($days[$j] === $from) {
                            $more = true;
                            break 2;
                        }
                    }
                }
            }
            if (!$more) break;
            $to = date('Y-m-d', strtotime($from . ' -1 day'));
        }

        return [$byPage, null];
    }

    /**
     * Build matrix + full date list for the given range.
     * - Filters in DB
     * - Handles MySQL/Postgres timestamp parsing
     * - UNION of keys from Ads and Orders
     */
    private function buildData(string $start, string $end, bool $withGroups = false, bool $withFreshness = false): array
    {
        $normalize = fn ($s) => strtolower(preg_replace('/\s+/', '', (string) $s));

        // 0) Ang mga Ad-based na page (adgroup.mode = ad), normalized na pangalan => pangalan sa settings. Kapag wala, ang
        //    mga query ay gaya ng dati (walang dagdag na column).
        $adBased = $withGroups ? $this->adBasedPages($normalize) : [];
        $orderAdCol = $adBased && Schema::hasColumn('macro_output', 'botcake_ad_id');

        // 1) ADS (filtered). Spec 368b: the spend and the orders of the signed-in company's pages only (also the
        //    snapshot saved from this matrix).
        $adsRows = Company::scope(AdsManagerReport::query(), 'page_name')
            ->whereBetween('day', [$start, $end])
            ->select(array_merge(['day', 'page_name', 'amount_spent_php', 'messaging_conversations_started', 'impressions'], $adBased ? ['ad_id', 'ad_set_id', 'campaign_id'] : []))
            ->get();

        $adsByKey = $adsRows->groupBy(function ($row) use ($normalize) {
            $date = $row->day instanceof Carbon ? $row->day->format('Y-m-d') : (string) $row->day;
            return $date . '__' . $normalize($row->page_name);
        });

        // 2) ORDERS (filtered; engine-specific)
        $driver = DB::connection()->getDriverName(); // mysql | pgsql | etc.
        // macro_output.ts_date is the order's date (the same as the TIMESTAMP's, empty TIMESTAMP = null) and is indexed:
        // filtering on it reads only the range. Parsing TIMESTAMP in the WHERE read all ~2M orders (67 s for 7 days, a 504).
        $tsCol = $driver !== 'sqlite' && Schema::hasColumn('macro_output', 'ts_date');

        if ($tsCol) {
            $q = $driver === 'pgsql' ? '"' : '`';
            $orderRows = \App\Services\OrderEncode\OrderPages::scope(MacroOutput::query(), 'PAGE')
                ->selectRaw("{$q}ts_date{$q} AS ts_date, {$q}PAGE{$q}, {$q}ITEM_NAME{$q}, {$q}COD{$q}, {$q}STATUS{$q}" . ($orderAdCol ? ", {$q}botcake_ad_id{$q}" : '') . ($withFreshness ? ", {$q}TIMESTAMP{$q}" : ''))
                ->whereBetween('ts_date', [$start, $end])
                ->get()
                ->each(function ($row) { $row->ts_date = substr((string) $row->ts_date, 0, 10); });
        } elseif ($driver === 'mysql') {
            $orderRows = \App\Services\OrderEncode\OrderPages::scope(MacroOutput::query(), 'PAGE')
                ->selectRaw("DATE(STR_TO_DATE(`TIMESTAMP`, '%H:%i %d-%m-%Y')) AS ts_date, `PAGE`, `ITEM_NAME`, `COD`, `STATUS`" . ($orderAdCol ? ', `botcake_ad_id`' : '') . ($withFreshness ? ', `TIMESTAMP`' : ''))
                ->whereRaw("DATE(STR_TO_DATE(`TIMESTAMP`, '%H:%i %d-%m-%Y')) BETWEEN ? AND ?", [$start, $end])
                ->get();
        } elseif ($driver === 'pgsql') {
            $orderRows = \App\Services\OrderEncode\OrderPages::scope(MacroOutput::query(), 'PAGE')
                ->selectRaw("to_timestamp(\"TIMESTAMP\", 'HH24:MI DD-MM-YYYY')::date AS ts_date, \"PAGE\", \"ITEM_NAME\", \"COD\", \"STATUS\"" . ($orderAdCol ? ', "botcake_ad_id"' : '') . ($withFreshness ? ', "TIMESTAMP"' : ''))
                ->whereRaw("to_timestamp(\"TIMESTAMP\", 'HH24:MI DD-MM-YYYY')::date BETWEEN ? AND ?", [$start, $end])
                ->get();
        } else {
            // Fallback: parse in PHP then filter
            $orderRows = \App\Services\OrderEncode\OrderPages::scope(MacroOutput::query(), 'PAGE')
                ->select(array_merge(['TIMESTAMP', 'PAGE', 'ITEM_NAME', 'COD', 'STATUS'], $orderAdCol ? ['botcake_ad_id'] : []))
                ->get()
                ->transform(function ($row) {
                    try {
                        $row->ts_date = Carbon::createFromFormat('H:i d-m-Y', (string) $row->TIMESTAMP)->format('Y-m-d');
                    } catch (\Throwable $e) { $row->ts_date = null; }
                    return $row;
                })
                ->filter(fn ($r) => $r->ts_date && $r->ts_date >= $start && $r->ts_date <= $end)
                ->values();
        }

        $ordersByKey = $orderRows->groupBy(function ($row) use ($normalize) {
            if (!$row->ts_date) return null;
            return $row->ts_date . '__' . $normalize($row->PAGE);
        });

        // 2b) Freshness per (date, page): last write of the spend rows and the newest order, 'Y-m-d H:i'.
        [$adsAt, $orderAt, $syncAt] = $withFreshness ? $this->freshnessByKey($start, $end, $orderRows, $normalize) : [[], [], []];

        // 3) UNION of keys (so days with only orders or only ads still show)
        $allKeys = collect($adsByKey->keys())
            ->merge($ordersByKey->keys())
            ->filter()
            ->unique()
            ->values();

        // 4) Merge + compute per (date,page). Ang Ad-based na page: hinahati rin ang ads at orders kada ad group.
        $groupInfo = [];
        $orderAdsBy = [];
        if ($orderAdCol) {
            foreach ($ordersByKey as $key => $list) {
                $normPage = substr((string) $key, strpos((string) $key, '__') + 2);
                if (isset($adBased[$normPage])) foreach ($list as $o) if (($ad = trim((string) $o->botcake_ad_id)) !== '') $orderAdsBy[$normPage][$ad] = true;
            }
        }
        foreach ($adBased as $normPage => $settingsPage) {
            $orderAds = array_map('strval', array_keys($orderAdsBy[$normPage] ?? []));
            $groupInfo[$normPage] = [
                'groups' => app(AdGroups::class)->groups($settingsPage),
                'index'  => app(AdGroups::class)->index($settingsPage),
                'orders' => app(AdGroups::class)->groupsForAds($settingsPage, $orderAds),
            ];
        }
        $matrix = [];
        $freshness = []; // [page][date] => ['ads' => ?string, 'order' => ?string]
        $groupCells = []; // [page][bucket][date] => cell
        foreach ($allKeys as $key) {
            [$date, $normPage] = explode('__', $key);
            $ads    = $adsByKey->get($key, collect());
            $orders = $ordersByKey->get($key, collect());

            $pageName = optional($ads->first())->page_name
                ?? optional($orders->first())->PAGE
                ?? '[Unknown Page]';

            $matrix[$pageName] ??= [];
            $matrix[$pageName][$date] = $this->cell($ads, $orders);
            if ($withFreshness) {
                $f = ['ads' => $adsAt[$key] ?? null, 'order' => $orderAt[$key] ?? null];
                // Spec 323: a sync that changed no rows still means the spend was read then. sync / failed are only
                // there for a page whose ad account is synced, so the other pages keep the two keys of spec 250.
                if (isset($syncAt[$key])) {
                    $s = $syncAt[$key];
                    if ($s['sync'] !== null) {
                        if ($s['sync'] > $f['ads']) $f['ads'] = $s['sync'];
                        $f['sync'] = $s['sync'];
                    }
                    if ($s['failed'] !== null) $f['failed'] = $s['failed'];
                }
                $freshness[$pageName][$date] = $f;
            }

            if (!isset($groupInfo[$normPage])) continue;
            $info = $groupInfo[$normPage];
            $adsBy = $ads->groupBy(fn ($r) => $this->spendBucket($r, $info['index']));
            $ordersBy = $orders->groupBy(function ($o) use ($info) {
                $ad = trim((string) ($o->botcake_ad_id ?? ''));
                if ($ad === '') return 'unknown';

                return isset($info['orders'][$ad]) ? 'g' . $info['orders'][$ad] : 'nogroup';
            });
            foreach ($adsBy->keys()->merge($ordersBy->keys())->unique() as $bucket) {
                $groupCells[$pageName][$bucket][$date] = $this->cell($adsBy->get($bucket, collect()), $ordersBy->get($bucket, collect()));
            }
        }

        // 5) Full date list (start→end)
        $dateRange = [];
        for ($d = Carbon::parse($start); $d->lte(Carbon::parse($end)); $d->addDay()) {
            $dateRange[] = $d->format('Y-m-d');
        }

        ksort($matrix);

        // 6) Ang mga row ng ad group kada Ad-based na page: lahat ng group (kahit walang laman sa range), saka ang "Not in
        //    a group" (ad na walang group) at "Unknown ad" (walang ad) kapag may laman, kaya ang kabuuan ay ang row ng page.
        $adGroupRows = [];
        foreach ($groupCells as $pageName => $buckets) {
            $info = $groupInfo[$normalize($pageName)];
            $rows = [];
            foreach ($info['groups'] as $id => $g) {
                $rows[] = ['label' => 'Ad group: ' . $g['name'], 'kind' => 'group', 'cells' => $buckets['g' . $id] ?? []];
            }
            if (isset($buckets['nogroup'])) $rows[] = ['label' => 'Not in a group', 'kind' => 'nogroup', 'cells' => $buckets['nogroup']];
            if (isset($buckets['unknown'])) $rows[] = ['label' => 'Unknown ad', 'kind' => 'unknown', 'cells' => $buckets['unknown']];
            $adGroupRows[$pageName] = $rows;
        }

        return [$matrix, $dateRange, $adGroupRows, $freshness];
    }

    /**
     * When the spend and the orders of each (date, page) key were last updated, as 'Y-m-d H:i' strings:
     *  - ads: MAX(ads_manager_reports.updated_at), the last write by the sync or an upload (one grouped query);
     *  - order: the newest macro_output.TIMESTAMP ('H:i d-m-Y') among the order rows buildData already loaded. There
     *    is no query on macro_output here: a grouped MAX over it takes many seconds on production.
     * Both are stored as Manila wall-clock time (the app writes now() in Asia/Manila; TIMESTAMP is a plain string), so
     * they are read as they are, with no time zone conversion.
     *  - sync (spec 323): the last sync run that read the key's page, see lastSyncByKey().
     * @return array{0: array<string, string>, 1: array<string, string>, 2: array<string, array{sync: ?string, failed: ?string}>}
     *         [adsAt, orderAt, syncAt] keyed "Y-m-d__normalizedpage"
     */
    private function freshnessByKey(string $start, string $end, $orderRows, callable $normalize): array
    {
        $later = function (array &$map, string $key, ?string $at): void {
            if ($at !== null && $at !== '' && (!isset($map[$key]) || $at > $map[$key])) $map[$key] = $at;
        };
        $minute = fn ($v) => $v === null || $v === '' ? null : Carbon::parse((string) $v)->format('Y-m-d H:i');

        $adsAt = [];
        if (Schema::hasColumn('ads_manager_reports', 'updated_at')) {
            $rows = Company::scope(AdsManagerReport::query(), 'page_name')
                ->whereBetween('day', [$start, $end])
                ->select(['day', 'page_name'])
                ->selectRaw('MAX(updated_at) AS ads_at')
                ->groupBy('day', 'page_name')
                ->get();
            foreach ($rows as $row) {
                $date = $row->day instanceof Carbon ? $row->day->format('Y-m-d') : substr((string) $row->day, 0, 10);
                $later($adsAt, $date . '__' . $normalize($row->page_name), $minute($row->ads_at));
            }
        }

        // The order rows the page already loaded (every driver branch selects TIMESTAMP when freshness is on).
        $orderAt = [];
        foreach ($orderRows as $row) {
            if (!$row->ts_date) continue;
            try {
                $at = Carbon::createFromFormat('H:i d-m-Y', trim((string) $row->TIMESTAMP))->format('Y-m-d H:i');
            } catch (\Throwable $e) { continue; }
            $later($orderAt, substr((string) $row->ts_date, 0, 10) . '__' . $normalize($row->PAGE), $at);
        }

        return [$adsAt, $orderAt, $this->lastSyncByKey(array_keys($adsAt), $start, $normalize)];
    }

    /** The most sync runs read for one page view: a month of hourly syncs; older dates keep MAX(updated_at). */
    private const SYNC_RUNS_READ = 1000;

    /**
     * Spec 323: the last Meta API sync of each (date, page) key with spend rows, for a page whose ad account is checked
     * for the sync (ad_campaign_creatives.page_name → account_id in Sync::accounts()). A run counts for a date inside its
     * "from to to" range. It read the page when it is done, or partial without an "act_<id>:" line for every one of the
     * page's accounts; a failed run, or a partial one that skipped the page's accounts, newer than that is "failed".
     * Times are finished_at, Manila wall clock 'Y-m-d H:i', read as stored like updated_at.
     * @param list<string> $keys "Y-m-d__normalizedpage"
     * @return array<string, array{sync: ?string, failed: ?string}> only the keys of synced pages with a run
     */
    private function lastSyncByKey(array $keys, string $start, callable $normalize): array
    {
        if (!$keys || !Schema::hasTable('upload_logs') || !Schema::hasTable('ad_campaign_creatives')
            || !Schema::hasColumn('ad_campaign_creatives', 'account_id')) return [];

        $bare = fn ($id) => preg_replace('/^act_/', '', trim((string) $id));
        try {
            $accounts = array_map($bare, \App\Services\MetaAds\Sync::accounts());
        } catch (\Throwable $e) {
            return []; // no connections table: nothing is synced
        }
        if (!$accounts) return [];

        // normalized page => [account id => true], only the accounts checked for the sync.
        $pageAccounts = [];
        $rows = DB::table('ad_campaign_creatives')
            ->whereIn('account_id', array_merge($accounts, array_map(fn ($a) => 'act_' . $a, $accounts)))
            ->whereNotNull('page_name')->distinct()->get(['page_name', 'account_id']);
        foreach ($rows as $r) $pageAccounts[$normalize($r->page_name)][$bare($r->account_id)] = true;
        if (!$pageAccounts) return [];

        // A run covering a date in the view started on or after that date, so the runs since the view's first day.
        $runs = [];
        $logs = \App\Support\Company::table('upload_logs')->where('type', \App\Services\MetaAds\Sync::LOG_TYPE) // spec 368c (#7): the company's runs
            ->whereIn('status', ['done', 'partial', 'failed'])->whereNotNull('finished_at')
            ->where('created_at', '>=', $start . ' 00:00:00')
            ->orderByDesc('created_at')->orderByDesc('id')->limit(self::SYNC_RUNS_READ)
            ->get(['status', 'original_name', 'error_message', 'finished_at']);
        foreach ($logs as $l) {
            if (!preg_match('/(\d{4}-\d{2}-\d{2}) to (\d{4}-\d{2}-\d{2})$/', (string) $l->original_name, $m)) continue;
            preg_match_all('/^act_(\d+):/m', (string) $l->error_message, $skipped);
            $runs[] = [
                'from' => $m[1], 'to' => $m[2], 'status' => (string) $l->status,
                'skipped' => array_flip($skipped[1]), 'at' => Carbon::parse((string) $l->finished_at)->format('Y-m-d H:i'),
            ];
        }
        if (!$runs) return [];

        $out = [];
        foreach ($keys as $key) {
            [$date, $normPage] = explode('__', $key, 2);
            $mine = $pageAccounts[$normPage] ?? null;
            if ($mine === null) continue;
            $sync = $failed = null;
            foreach ($runs as $run) { // newest first
                if ($date < $run['from'] || $date > $run['to']) continue;
                $read = $run['status'] === 'done' || ($run['status'] === 'partial' && array_diff_key($mine, $run['skipped']));
                if ($read) { $sync = $run['at']; break; }
                $failed ??= $run['at'];
            }
            if ($sync !== null || $failed !== null) $out[$key] = ['sync' => $sync, 'failed' => $failed];
        }

        return $out;
    }

    /**
     * Ang mga numero ng isang (araw, page) o ng isang ad group nito: ang parehong formula para sa dalawa.
     * @param \Illuminate\Support\Collection $ads mga row ng ads_manager_reports
     * @param \Illuminate\Support\Collection $orders mga row ng macro_output
     */
    private function cell($ads, $orders): array
    {
        $statuses = [];
        foreach ($orders as $o) $statuses[] = [$o->STATUS ?? null, 1];

        return self::cellOf(
            (float) $ads->sum('amount_spent_php'),
            (int)   $ads->sum('messaging_conversations_started'),
            (int)   $ads->sum('impressions'),
            $orders->map(fn ($o) => [$o->ITEM_NAME ?? null, $o->COD ?? null, 1])->all(),
            $statuses,
        );
    }

    /**
     * One (date, page) cell from its sums: the spend, messages and impressions, and its orders as [ITEM_NAME, COD, count]
     * and [STATUS, count] in the order of their first row (an order row is a count of 1). Spec 388: the signed CPP read
     * builds its cells here from grouped counts, so its numbers are this page's.
     * @param list<array{0: mixed, 1: mixed, 2: int}> $items
     * @param list<array{0: mixed, 1: int}> $statuses
     */
    public static function cellOf(float $spent, int $messages, int $impressions, array $items, array $statuses): array
    {
        // Your definitions
        $cpm = $messages    > 0 ? round($spent / $messages, 2) : null;               // "cost per message"
        $cpi = $impressions > 0 ? round(($spent * 1000) / $impressions, 2) : null;   // per 1k impressions
        $ordersCount = 0;
        $cannotProceed = 0;
        $proceedCount  = 0;
        foreach ($statuses as [$status, $n]) {
            $ordersCount += $n;
            $status = strtoupper(trim((string) ($status ?? '')));
            if ($status === 'CANNOT PROCEED') $cannotProceed += $n;
            if ($status === 'PROCEED') $proceedCount += $n;
        }
        $cpp         = $ordersCount > 0 ? round($spent / $ordersCount, 2) : null;

        // (item + COD) pair counts → mode pair per day sa view (dala na ang presyo).
        $pairCounts = [];
        foreach ($items as [$name, $codRaw, $n]) {
            $itemName = trim((string) ($name ?? ''));
            if ($itemName === '') continue;
            $cod = preg_replace('/[^\d.]/', '', (string) ($codRaw ?? '')); // normalize: digits + dot lang
            $key = $itemName . '|||' . $cod;
            if (!isset($pairCounts[$key])) {
                $pairCounts[$key] = ['i' => $itemName, 'c' => $cod, 'n' => 0];
            }
            $pairCounts[$key]['n'] += $n;
        }

        return [
            'cpp'        => $cpp,
            'orders'     => $ordersCount,
            'cpm'        => $cpm,
            'cpi'        => $cpi,
            'spent'      => $spent,
            'item_names' => collect(array_column($items, 0))->filter()->unique()->values()->all(),
            'item_pairs' => array_values($pairCounts), // [{i:item, c:cod, n:count}] → mode pair (item + presyo)
            'cods'       => collect(array_column($items, 1))->filter()->unique()->values()->all(),
            'tcpr_fail'  => $cannotProceed,
            'proceed'    => $proceedCount,
        ];
    }

    /**
     * Ang ad group ng isang report row: ang group ng ad_id, saka ng ad_set_id, saka ng campaign_id (ang pinakatiyak ang
     * nananaig, gaya ng sa sagot ng chatbot). Walang group: "nogroup"; walang ad ID man lang: "unknown".
     */
    private function spendBucket($row, array $index): string
    {
        $ids = array_map(fn ($c) => trim((string) ($row->{$c} ?? '')), ['ad_id', 'ad_set_id', 'campaign_id']);
        foreach ($ids as $id) {
            if ($id !== '' && isset($index[$id])) return 'g' . $index[$id];
        }

        return $ids[0] === '' ? 'unknown' : 'nogroup';
    }

    /**
     * Ang mga Ad-based na page (adgroup.mode = ad): normalized na pangalan (gaya ng $normalize ng CPP) => pangalan sa
     * page settings. Isang query sa page_settings; ang mode mismo ay mula sa naka-cache na settings ng page.
     * @return array<string, string>
     */
    private function adBasedPages(callable $normalize): array
    {
        $out = [];
        foreach (app(PageSettings::class)->pagesWith(AdGroups::PROVIDER, [AdGroups::MODE_KEY]) as $page) {
            if (app(AdGroups::class)->adBased($page)) $out[$normalize($page)] ??= $page;
        }

        return $out;
    }

    // ─────────────────────────────────────────────────────────────────────
    //  SNAPSHOT FEATURE — save the /cpp matrix for "today" sa cpp_snapshots
    //  table whenever the user clicks the Copy Table button.
    //
    //  Bucket auto-derived from PH-local current time (see bucketFor()).
    //  Re-clicks sa same bucket overwrite cleanly via the unique key
    //  (snapshot_date, snapshot_bucket, page_name). This matches the team's
    //  "re-copy when something updates" workflow.
    // ─────────────────────────────────────────────────────────────────────

    /**
     * POST /ads_manager/cpp/snapshot
     *
     * Re-queries /cpp data for today (PH timezone) and persists every page's
     * row into cpp_snapshots, tagged with the current bucket.
     */
    public function saveSnapshot(Request $request)
    {
        $this->checkAccess();

        $nowPh = Carbon::now('Asia/Manila');
        $today = $nowPh->toDateString();
        $bucket = $this->bucketFor($nowPh);

        // Reuse the existing matrix builder — single-day range covers "today".
        [$matrix, $_dateRange] = $this->buildData($today, $today);
        // Spec 411 amendment 1: a person in a team saves their team's pages only (the pages they see).
        $matrix = \App\Support\OrgChart\TeamScope::byPage(\App\Support\OrgChart\TeamScope::signedIn(), $matrix);

        $userId    = Auth::id();
        $userEmail = Auth::user()?->email;

        $normalize = fn ($s) => strtolower(preg_replace('/\s+/', '', (string) $s));
        // Spec 432: the CODs are saved once their column is there, so the save works before the migration has run.
        $withCods = Schema::hasColumn('cpp_snapshots', 'cods');

        $saved = 0;
        foreach ($matrix as $pageName => $byDate) {
            $cell = $byDate[$today] ?? null;
            if (!$cell) continue;

            $spent       = (float) ($cell['spent']   ?? 0);
            $orders      = (int)   ($cell['orders']  ?? 0);
            $proceed     = (int)   ($cell['proceed'] ?? 0);
            $cancelled   = (int)   ($cell['tcpr_fail'] ?? 0);
            $items       = (array) ($cell['item_names'] ?? []);

            // tcpr_pct = cannot_proceed ÷ orders × 100 — matches /cpp's TCPR column.
            $tcprPct = $orders > 0 ? round($cancelled / $orders * 100, 2) : null;

            // Upsert by (date, bucket, page). On re-Copy sa same bucket,
            // UPDATE happens — created_at stays as first-save timestamp,
            // updated_at + snapshot_at refresh to latest save.
            $whereKeys = [
                'snapshot_date'   => $today,
                'snapshot_bucket' => $bucket,
                'page_name'       => $pageName,
            ];
            $values = [
                'snapshot_at'         => $nowPh->toDateTimeString(),
                'page_key'            => $normalize($pageName),
                'item_names'          => implode(', ', $items),
                'amount_spent'        => $spent,
                'orders'              => $orders,
                'proceed_orders'      => $proceed,
                'cpp'                 => $cell['cpp'] ?? null,
                'cpi'                 => $cell['cpi'] ?? null,
                'cpm'                 => $cell['cpm'] ?? null,
                'tcpr_pct'            => $tcprPct,
                'saved_by_user_id'    => $userId,
                'saved_by_user_email' => $userEmail,
                'updated_at'          => now(),
            ];
            // Spec 432: the day's CODs, unique values as /cpp's data has them, the way item_names is stored.
            if ($withCods) $values['cods'] = implode(', ', (array) ($cell['cods'] ?? []));
            // Spec 368m: the company's own snapshot row (a shared channel name has one per company).
            $existing = \App\Support\PageRows::table('cpp_snapshots')->where($whereKeys)->first();
            if ($existing) {
                \App\Support\PageRows::table('cpp_snapshots')->where($whereKeys)->update($values);
            } else {
                DB::table('cpp_snapshots')->insert(array_merge(
                    $whereKeys,
                    $values,
                    ['created_at' => now()],
                    \App\Support\PageRows::hostColumns('cpp_snapshots')
                ));
            }
            $saved++;
        }

        return response()->json([
            'ok'              => true,
            'snapshot_date'   => $today,
            'snapshot_bucket' => $bucket,
            'snapshot_at'     => $nowPh->toDateTimeString(),
            'pages_saved'     => $saved,
        ]);
    }

    /**
     * GET /ads_manager/cpp/timeline — render the grid view (buckets × dates).
     */
    public function timeline(Request $request)
    {
        $this->checkAccess();

        // Default: last 7 days ending today (PH).
        $end   = $request->query('end')   ?: Carbon::now('Asia/Manila')->toDateString();
        $start = $request->query('start') ?: Carbon::parse($end)->subDays(6)->toDateString();
        if ($start > $end) [$start, $end] = [$end, $start];

        return view('ads_manager.cpp_timeline', [
            'start' => $start,
            'end'   => $end,
        ]);
    }

    /**
     * GET /ads_manager/cpp/timeline/data?start=...&end=...
     *
     * Returns the grid payload — rows by bucket, cols by date. Aggregates across
     * all pages para sa per-cell total (Adspent / Orders / CPP). Detail per page
     * is loaded separately via timelineDetail().
     */
    public function timelineData(Request $request)
    {
        $this->checkAccess();

        $start = $request->query('start') ?: Carbon::now('Asia/Manila')->subDays(6)->toDateString();
        $end   = $request->query('end')   ?: Carbon::now('Asia/Manila')->toDateString();
        if ($start > $end) [$start, $end] = [$end, $start];

        // 'upload' = use latest ads_manager_reports upload time per (date, bucket)
        //            as the cutoff for inferred orders count.
        // 'clock'  = use strict bucket clock cutoffs (10:00 / 15:00 / 19:00).
        // 11:59PM bucket ALWAYS counts all orders (EOD) regardless of mode.
        $cutoffMode = $request->query('cutoff_mode') === 'clock' ? 'clock' : 'upload';

        return response()->json(app(\App\Services\MetaAds\CppTimelineData::class)->grid($start, $end, $cutoffMode, \App\Support\OrgChart\TeamScope::picked(\App\Support\OrgChart\TeamScope::signedIn())));
    }

    /**
     * GET /ads_manager/cpp/timeline/detail?date=...&bucket=...
     *
     * Returns the per-page snapshot rows for a specific cell (date + bucket).
     * Powers the click-cell modal.
     */
    public function timelineDetail(Request $request)
    {
        $this->checkAccess();

        $date   = $request->query('date');
        $bucket = $request->query('bucket');

        if (!$date || !$bucket) {
            return response()->json(['ok' => false, 'message' => 'Missing date or bucket'], 422);
        }
        // The hourly rows are read by the hourly view only.
        if (!in_array($bucket, self::BUCKETS, true)) {
            return response()->json(['ok' => false, 'message' => 'Unknown bucket'], 422);
        }

        $withCods = Schema::hasColumn('cpp_snapshots', 'cods'); // spec 432: there once its migration has run
        $rows = \App\Support\PageRows::table('cpp_snapshots') // spec 368m: the company's own snapshot rows
            ->where('snapshot_date',   $date)
            ->where('snapshot_bucket', $bucket)
            ->orderBy('page_name')
            ->get(array_merge([
                'page_name', 'item_names',
                'amount_spent', 'orders', 'proceed_orders',
                'cpp', 'cpi', 'cpm', 'tcpr_pct',
                'snapshot_at', 'saved_by_user_email',
            ], $withCods ? ['cods'] : []));
        // Spec 411 amendment 1: a person in a team sees their team's pages only; the totals are theirs (spec 419: and the Team filter's).
        $team = \App\Support\OrgChart\TeamScope::picked(\App\Support\OrgChart\TeamScope::signedIn());
        if ($team !== null) $rows = collect(\App\Support\OrgChart\TeamScope::rows($team, $rows, 'page_name'));
        $rows = $this->withDayCods($rows, (string) $date, $withCods);

        // Totals — exclude 0-adspent rows so CPP isn't diluted by organic /
        // non-ad page orders. Frontend keeps the full row list available so
        // user can toggle them on for reference, but totals always derive from
        // the ad-spending subset.
        $adsRows         = $rows->filter(fn ($r) => (float) $r->amount_spent > 0);
        $zeroSpentCount  = $rows->count() - $adsRows->count();

        $totSpent  = (float) $adsRows->sum('amount_spent');
        $totOrders = (int)   $adsRows->sum('orders');
        $totProc   = (int)   $adsRows->sum('proceed_orders');
        $totCpp    = $totOrders > 0 ? round($totSpent / $totOrders, 2) : null;

        return response()->json([
            'ok'      => true,
            'date'    => $date,
            'bucket'  => $bucket,
            'rows'    => $rows,
            // Count of 0-adspent rows na hidden by default sa frontend — used
            // for the "X hidden" badge + toggle label.
            'zero_spent_count' => $zeroSpentCount,
            'totals'  => [
                'amount_spent'   => $totSpent,
                'orders'         => $totOrders,
                'proceed_orders' => $totProc,
                'cpp'            => $totCpp,
            ],
            'saved_by' => $rows->pluck('saved_by_user_email')->filter()->unique()->values(),
            'saved_at' => optional($rows->first())->snapshot_at,
        ]);
    }

    /**
     * Spec 432: every detail row's COD. A row saved with its CODs keeps them (cods_from_orders false). A row saved before
     * the column (cods NULL) gets the CODs of that day's orders for its page from one buildData of that date (the cell's
     * 'cods', the data /cpp shows) and cods_from_orders true; a page with no orders that day gets ''. buildData runs only
     * when a row lacks its CODs, and only the rows already kept to the company and the Team scope are filled.
     * @param \Illuminate\Support\Collection $rows the detail rows
     */
    private function withDayCods($rows, string $date, bool $withCods)
    {
        $normalize = fn ($s) => strtolower(preg_replace('/\s+/', '', (string) $s));
        $day = [];
        $missing = $rows->contains(fn ($r) => !$withCods || $r->cods === null);
        if ($missing && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) === 1) {
            [$matrix] = $this->buildData($date, $date);
            foreach ($matrix as $pageName => $byDate) {
                $day[$normalize($pageName)] = implode(', ', (array) ($byDate[$date]['cods'] ?? []));
            }
        }

        return $rows->map(function ($r) use ($withCods, $day, $normalize) {
            $saved = $withCods ? $r->cods : null;
            $r->cods = $saved ?? ($day[$normalize($r->page_name)] ?? '');
            $r->cods_from_orders = $saved === null;

            return $r;
        })->values();
    }

    /**
     * GET /ads_manager/cpp/timeline/hourly?date=Y-m-d (spec 288)
     *
     * CPP per page per hour (00–23 Manila) of one day. Every figure is cumulative from 00:00 to the end of that hour:
     * a single hour usually has 0–1 orders, so its own CPP is mostly blank or extreme, while the cumulative CPP at
     * 15:00 means the same as the 3PM bucket. Each cell also carries what that hour added.
     * Spend, CPI and CPM: cpp_snapshots H00..H23 (meta-ads:hourly, from Meta's hourly breakdown). Orders: macro_output
     * by order time, live, for pages with ad spend that day (as the bucket view counts them).
     * The figures come from HourlyTimeline, shared with the Hourly totals view (spec 291).
     */
    public function timelineHourly(Request $request)
    {
        $this->checkAccess();

        $now   = Carbon::now('Asia/Manila');
        $date  = (string) $request->query('date', '');
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) !== 1) $date = $now->toDateString();

        return response()->json(app(\App\Services\MetaAds\CppTimelineData::class)->hourly($date, $now, \App\Support\OrgChart\TeamScope::picked(\App\Support\OrgChart\TeamScope::signedIn())));
    }

    /**
     * GET /ads_manager/cpp/timeline/hourly-totals?start=Y-m-d&end=Y-m-d (spec 291)
     *
     * The Hourly totals view: one row per date (newest first, as the bucket grid orders them), 24 cells per row, each
     * the day's Total cell of the Hourly view for that hour (cumulative from 00:00, all pages with ad spend that day),
     * from the same code. Same default range as the bucket grid (the 7 days ending today); at most 31 days, a longer
     * range is clamped to the 31 days ending at `end`. Spend is stored hourly by meta-ads:hourly --scheduled; orders
     * are live, so the view refreshes itself.
     * Spec 297: the view labels the columns "as of" 1AM … 12AM (total[k − 1] is the day as of k:00); `asof_hours` says
     * how many are filled, so today's column waits for the run that stored its full hour (HourlyTimeline::asOfHours).
     */
    public function timelineHourlyTotals(Request $request)
    {
        $this->checkAccess();

        $now   = Carbon::now('Asia/Manila');
        $parsed = [];
        foreach (['start', 'end'] as $k) {
            $v = $request->query($k);
            if ($v === null || $v === '') { $parsed[$k] = null; continue; }
            $d = is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $v) === 1 ? Carbon::createFromFormat('!Y-m-d', $v, 'Asia/Manila') : false;
            if (!$d || $d->format('Y-m-d') !== $v) {
                return response()->json(['ok' => false, 'message' => "Invalid $k date: use YYYY-MM-DD."], 422);
            }
            $parsed[$k] = $v;
        }

        return response()->json(app(\App\Services\MetaAds\CppTimelineData::class)->hourlyTotals($parsed['start'], $parsed['end'], $now, \App\Support\OrgChart\TeamScope::picked(\App\Support\OrgChart\TeamScope::signedIn())));
    }
}
