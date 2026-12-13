<?php

namespace App\Console\Commands;

use App\Services\MetaAds\AdPages;
use App\Services\MetaAds\Connections;
use App\Services\MetaAds\Graph;
use App\Support\Company;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 373 (P3): fills the page id of the company's ads_manager_reports rows that have none, in a day window, found as
 * the sync and a file upload find it (AdPages): the ad's stored page id (ad_catalog, ad_campaign_creatives), else Meta's
 * answer for the ad, archived ads included, through the connection that lists the ad's account. At most
 * AdPages::API_MAX ads are asked of Meta per run, 50 per call, each once.
 *
 * The window: --from..--to (Y-m-d, inclusive), else the --days days ending --to (default today, Manila). Days are read
 * newest first (review), one day at a time (the day-first key), in batches of BATCH rows by id, at most --limit rows per
 * run, so the limit and the Meta cap go to the recent rows first.
 *
 * Dry run by default: the lookups are made and the rows are counted per page; nothing is written. --apply writes the page
 * id on those report rows (only where it is still NULL; the page name, updated_at and host_scope are never changed) and on
 * the ads' ad_catalog and ad_campaign_creatives rows where theirs is NULL. An ad that was not asked (no connection, over
 * the cap) is counted apart and left NULL; so is an ad whose lookup failed, on its own line per Meta error code (spec
 * 373b), followed by the last Meta error the run saw. With two companies only the company's rows (host_scope)
 * are read and written; --company picks the company. Run on production only after a backup, on the owner's word.
 */
class AdsFillPageIds extends Command
{
    use \App\Console\Concerns\RunsForCompany;

    protected $signature = 'ads:fill-page-ids
        {--from= : First day, Y-m-d (inclusive)}
        {--to= : Last day, Y-m-d (inclusive; default today)}
        {--days=60 : Without --from: this many days ending --to}
        {--apply : Write the page ids (default: dry run, counts per page only)}
        {--limit=5000 : At most this many report rows this run}';

    protected $description = 'Fill the page id of ad report rows that have none, from the ad\'s stored page id or Meta (dry run unless --apply)';

    public const BATCH = 1000;

    public function handle(Graph $graph, Connections $connections): int
    {
        if (!AdPages::has('ads_manager_reports', 'page_id')) {
            $this->error('ads_manager_reports.page_id is missing: run the migration first.');

            return self::FAILURE;
        }
        $window = $this->window();
        if ($window === null) return self::FAILURE;
        [$from, $to] = $window;
        $co = Company::current();
        $limit = max(1, (int) $this->option('limit'));
        $apply = (bool) $this->option('apply');
        $host = !Company::single() && AdPages::has('ads_manager_reports', 'host_scope');
        $lookup = new AdPages($graph, $connections);
        $list = AdPages::pageList($co);

        $byPage = [];                                   // page id => rows
        $noPage = ['ads' => [], 'rows' => 0];           // Meta answered: no page id
        $unknown = ['ads' => [], 'rows' => 0];          // not asked (no connection, over the cap)
        $metaError = [];                                // Graph error code => ads, rows (spec 373b)
        $seen = $written = $catalog = $creatives = 0;
        for ($d = $to->copy(); $d->gte($from) && $seen < $limit; $d->subDay()) {
            $last = 0;
            do {
                $take = min(self::BATCH, $limit - $seen);
                $q = DB::table('ads_manager_reports')->where('day', $d->toDateString())->whereNull('page_id')
                    ->where('id', '>', $last)->orderBy('id')->limit($take);
                if ($host) Company::scopeHost($q, 'host_scope', $co);
                $rows = $q->get(['id', 'ad_id']);
                if ($rows->isEmpty()) break;
                $seen += $rows->count();
                $last = (int) $rows->last()->id;

                $found = $lookup->pageIds($rows->pluck('ad_id')->all(), $co);
                $failures = $lookup->failures();
                $fill = [];                             // page id => [row ids, ad ids]
                foreach ($rows as $r) {
                    $ad = trim((string) $r->ad_id);
                    $page = $ad === '' ? false : ($found[$ad] ?? null);
                    if ($page === null && isset($failures[$ad])) { // spec 373b: asked, and Meta answered an error
                        $metaError[$failures[$ad]]['rows'] = ($metaError[$failures[$ad]]['rows'] ?? 0) + 1;
                        $metaError[$failures[$ad]]['ads'][$ad] = true;
                        continue;
                    }
                    if ($page === null || $page === false) {
                        $bucket = $page === null ? 'unknown' : 'noPage';
                        $$bucket['rows']++;
                        if ($ad !== '') $$bucket['ads'][$ad] = true;
                        continue;
                    }
                    $byPage[$page] = ($byPage[$page] ?? 0) + 1;
                    $fill[$page]['ids'][] = (int) $r->id;
                    $fill[$page]['ads'][$ad] = true;
                }
                if ($apply) {
                    foreach ($fill as $page => $f) {
                        foreach (array_chunk($f['ids'], 1000) as $chunk) {
                            $written += DB::table('ads_manager_reports')->whereIn('id', $chunk)->whereNull('page_id')->update(['page_id' => (string) $page]);
                        }
                        $ads = array_map('strval', array_keys($f['ads']));
                        $catalog += $this->fillAds('ad_catalog', $ads, (string) $page, $host, $co);
                        $creatives += $this->fillAds('ad_campaign_creatives', $ads, (string) $page, $host, $co);
                    }
                }
            } while ($rows->count() === $take && $seen < $limit);
        }

        $this->line('Report rows without a page id, ' . $from->toDateString() . ' to ' . $to->toDateString() . " (newest first): {$seen}"
            . ($seen >= $limit ? " (stopped at --limit={$limit})" : ''));
        ksort($byPage, SORT_NATURAL);
        foreach ($byPage as $page => $n) {
            $this->line('page ' . $page . ' (' . ($list[(string) $page] ?? 'not in your page list') . '): ' . self::count($n, 'row'));
        }
        if ($noPage['rows'] > 0) $this->line(AdPages::NO_PAGE_ID . ': ' . self::count(count($noPage['ads']), 'ad') . ', ' . self::count($noPage['rows'], 'row'));
        ksort($metaError);
        foreach ($metaError as $code => $e) {
            $this->line('Meta error ' . ($code ?: '(no code)') . ': ' . self::count(count($e['ads']), 'ad') . ', ' . self::count($e['rows'], 'row')
                . ' (the Meta lookup failed; left without a page id)');
        }
        $lastError = $lookup->lastError();
        if ($lastError !== null) $this->line('Last Meta error: ' . $lastError['code'] . ' (' . $lastError['class'] . ')');
        if ($unknown['rows'] > 0) {
            $this->line(AdPages::NOT_ASKED . ': ' . self::count(count($unknown['ads']), 'ad') . ', ' . self::count($unknown['rows'], 'row')
                . ' (no connection, over ' . AdPages::API_MAX . ' ads this run, or not an ad id; left without a page id)');
        }
        if ($apply) {
            $this->info("Written: {$written} report rows, {$catalog} ad_catalog rows, {$creatives} ad_campaign_creatives rows.");
        } else {
            $this->info('Dry run: nothing written. Run with --apply to write.');
        }

        return self::SUCCESS;
    }

    /** @return array{0: Carbon, 1: Carbon}|null the first and last day (Manila), or null after an error message */
    private function window(): ?array
    {
        $day = function (string $opt): Carbon|false|null {
            $v = trim((string) $this->option($opt));
            if ($v === '') return null;
            $d = preg_match('/^\d{4}-\d{2}-\d{2}$/D', $v) ? Carbon::createFromFormat('!Y-m-d', $v, 'Asia/Manila') : false;
            if (!$d || $d->format('Y-m-d') !== $v) {
                $this->error("--{$opt} must be a date as YYYY-MM-DD: {$v}");

                return false;
            }

            return $d;
        };
        $from = $day('from');
        $to = $day('to');
        if ($from === false || $to === false) return null;
        $to ??= now('Asia/Manila')->startOfDay();
        $from ??= $to->copy()->subDays(max(1, (int) $this->option('days')) - 1); // --days=N: N days ending --to
        if ($from->gt($to)) {
            $this->error('--from is after --to.');

            return null;
        }

        return [$from, $to];
    }

    private static function count(int $n, string $what): string
    {
        return $n . ' ' . $what . ($n === 1 ? '' : 's');
    }

    /** The page id on the ads' rows of $table where it is still NULL (the company's rows when the table has host_scope). */
    private function fillAds(string $table, array $ads, string $page, bool $host, string $co): int
    {
        if (!Schema::hasTable($table) || !AdPages::has($table, 'page_id')) return 0;
        $n = 0;
        foreach (array_chunk($ads, 1000) as $chunk) {
            $q = DB::table($table)->whereIn('ad_id', $chunk)->whereNull('page_id');
            if ($host && AdPages::has($table, 'host_scope')) Company::scopeHost($q, 'host_scope', $co);
            $n += $q->update(['page_id' => $page]);
        }

        return $n;
    }
}
