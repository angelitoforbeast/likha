<?php

namespace App\Services\MetaAds;

use App\Models\BotcakeChat;
use App\Support\Company;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Spec 368c amendments 2 and 4: the Facebook page of an ad row.
 *
 * An upload row's page id is the file's "Page ID" when it has one, else the page id stored for its ad (ad_catalog, then
 * ad_campaign_creatives), else Meta's answer for that ad when the company has a Meta connection; the sync reads it from
 * Meta (Insights::pageId). Every ad row is saved (amendment 4: spend never disappears), with its page id and the run's
 * company (Company::current(): the uploader's, or the company the sync runs for), never the page's. Its page_name is
 * the page list's name when the page is in the company's page list (the active botcake.page_id rows of /page-settings
 * whose page is the company's); otherwise the name of an earlier row of the same ad, otherwise "Page <page id>"
 * (page_name is NOT NULL). Those pages are listed on the run's log as missing ("Page not in your page list: add it in
 * page settings"). Once the page is added, the next sync renames its rows of the last 60 days (renameListed()).
 */
class AdPages
{
    /** The heading of the missing pages on the run log and the upload screen. */
    public const MISSING = 'Page not in your page list: add it in page settings';

    /** Spec 373: the run-log line of the ads that have no page id (not stored, and Meta gave none). */
    public const NO_PAGE_ID = 'No page id from Meta';

    /**
     * Spec 373 review: the line of the ads Meta was not asked about (no connection, over API_MAX, not an ad id) or whose
     * lookup failed (expired token, rate limit, server error): their page id is unknown, not missing.
     */
    public const NOT_ASKED = 'Meta lookup failed or not asked';

    /** The page_name of a row whose page id is known but not in the page list, and that no earlier row names. */
    public const PLACEHOLDER = 'Page %s';

    /** The page_name of a row without any page id, that no earlier row names. */
    public const NO_PAGE_ID_NAME = 'Page (no page id)';

    /** Days of rows renamed when a page is added to the page list. */
    public const RENAME_DAYS = 60;

    /** Rows read per rename batch. */
    public const RENAME_BATCH = 5000;

    /** Cache key (per company) of the page ids of the page list at the last rename. */
    public const RENAMED_KEY = 'meta_ads.ad_pages.renamed_list';

    /** Ads asked of Meta per upload at most (50 per call), so a file of unknown ads cannot keep the job on the API. */
    public const API_MAX = 1000;

    /** Meta's fields for an ad's page (as Insights::pageId reads them). */
    public const API_FIELDS = 'creative{object_story_spec,actor_id,effective_object_story_id}';

    /** @var \WeakMap<object, array<string, bool>>|null per database connection (its PDO): "table.column" => exists */
    private static ?\WeakMap $columns = null;

    /** @var array<string, string|false> ad id => page id (false: Meta was asked and had none) */
    private array $known = [];

    private int $asked = 0;

    /**
     * @var array<string, int> ad ids whose Meta lookup failed in this run: not asked again, not taken as "none". The
     * value is the Graph error code of the ad's last failed try (0: no code, e.g. no answer).
     */
    private array $failed = [];

    /** @var array<string, int> tokens that answered expired, rate limited or blocked: not used again in this run; spec 374: => the Graph code that retired it */
    private array $deadTokens = [];

    /** @var array{code: int, class: string}|null spec 373b: the last Graph error of a lookup in this run (never the token) */
    private ?array $lastError = null;

    /** @var array{all: list<string>, accounts: array<string, list<string>>}|null the company's Meta tokens, read once */
    private ?array $tokens = null;

    public function __construct(private ?Graph $graph = null, private ?Connections $connections = null)
    {
    }

    /**
     * Whether $table has $column (the amendment-2 columns exist only after migration 369450), read once per database
     * connection: a worker that reconnects (or a new test database) reads it again.
     */
    public static function has(string $table, string $column): bool
    {
        $pdo = DB::connection()->getPdo();
        self::$columns ??= new \WeakMap();
        $known = self::$columns[$pdo] ?? [];
        $key = $table . '.' . $column;
        if (!array_key_exists($key, $known)) {
            $known[$key] = Schema::hasTable($table) && Schema::hasColumn($table, $column);
            self::$columns[$pdo] = $known;
        }

        return $known[$key];
    }

    public static function flush(): void
    {
        self::$columns = null;
    }

    /**
     * The amendment-2 columns of a new row of $table: its page id (the key is always there when the table has the
     * column, so a batch insert has the same keys on every row) and its company (host()). Only the columns the table has.
     */
    public static function stamp(string $table, ?string $pageId, ?string $co = null): array
    {
        $out = self::has($table, 'page_id') ? ['page_id' => $pageId === '' ? null : $pageId] : [];

        return $out + self::host($table, $co);
    }

    /** The company of a new row of $table: none for the server's default company (the 368a pattern), else its slug. */
    public static function host(string $table, ?string $co = null): array
    {
        return self::has($table, 'host_scope') ? Company::hostColumns($co) : [];
    }

    /** A page id as text ("123", 123, 1.23E+14 from a spreadsheet cell; letters, digits, _ and - only), or null. */
    public static function clean(mixed $id): ?string
    {
        if (is_float($id)) $id = sprintf('%.0f', $id);
        $id = trim((string) $id);
        if ($id !== '' && preg_match('/^\d+(\.\d+)?E\+\d+$/i', $id)) $id = sprintf('%.0f', (float) $id);
        if (str_ends_with($id, '.0')) $id = substr($id, 0, -2);

        return preg_match('/^[A-Za-z0-9_-]{1,32}$/D', $id) ? $id : null;
    }

    /** @return array<string, string> page id => page name: the company's page list (default: the current company) */
    public static function pageList(?string $co = null): array
    {
        $co ??= Company::current();
        $out = [];
        foreach (BotcakeChat::pageMap() as $id => $name) {
            if (Company::ofPage((string) $name) === $co) $out[(string) $id] = (string) $name;
        }

        return $out;
    }

    /**
     * Upload and sync rows (spec 373: the sync too) with their page id found (the file or Meta's ad detail, stored, Meta
     * lookup) and their page name set (name()). Every row is kept. A row's account_id picks the connection asked for its ad.
     * @return array{0: list<array>, 1: array<string, array>} the rows, and the pages not in the page list (name())
     */
    public function resolve(array $rows, ?string $co = null): array
    {
        $co ??= Company::current();

        $need = [];
        foreach ($rows as $i => $r) {
            $rows[$i]['page_id'] = self::clean($r['page_id'] ?? null);
            if ($rows[$i]['page_id'] === null) $need[(string) ($r['ad_id'] ?? '')] ??= self::account($r['account_id'] ?? null);
        }
        unset($need['']);
        if ($need) $this->lookUp(array_map('strval', array_keys($need)), $co, array_filter($need, fn ($a) => $a !== null));
        $notAsked = [];
        foreach ($rows as $i => $r) {
            $ad = (string) ($r['ad_id'] ?? '');
            if ($r['page_id'] !== null || $ad === '') continue;
            if (!array_key_exists($ad, $this->known)) $notAsked[$ad] = true; // spec 373 review: unknown, not "none"
            elseif ($this->known[$ad] !== false) $rows[$i]['page_id'] = $this->known[$ad];
        }

        return self::name($rows, $co, $notAsked);
    }

    /**
     * Sets each row's page_name: the page list's name for a page of the company's list; otherwise the name of an earlier
     * row of the same ad (the company's rows), otherwise the file's own Page Name (release review; only with a page id, and
     * not another company's page name), otherwise the placeholder. Rows keep their page_id (cleaned).
     * @return array{0: list<array>, 1: array<string, array{page_id: ?string, page_name: string, rows: int, ads?: array<string, true>}>}
     *         the rows, and the pages not in the page list: by page id, and (spec 373) the rows without a page id by the
     *         name they were saved under ("\0<name>"), with their ad ids; those of the ads in $notAsked (resolve(): Meta not
     *         asked, or its lookup failed) apart ("\1<name>", not_asked: true)
     */
    public static function name(array $rows, ?string $co = null, array $notAsked = []): array
    {
        $co ??= Company::current();
        $list = self::pageList($co);

        $borrow = [];
        foreach ($rows as $i => $r) {
            $rows[$i]['page_id'] = self::clean($r['page_id'] ?? null);
            if ($rows[$i]['page_id'] === null || !isset($list[$rows[$i]['page_id']])) $borrow[(string) ($r['ad_id'] ?? '')] = true;
        }
        unset($borrow['']);
        $earlier = $borrow ? self::earlierNames(array_keys($borrow), $co) : [];

        $missing = [];
        foreach ($rows as $i => $r) {
            $page = $r['page_id'];
            if ($page !== null && isset($list[$page])) {
                $rows[$i]['page_name'] = $list[$page];
                continue;
            }
            // Release review: the file's own Page Name before the "Page <id>" placeholder. Not for a row with no page id:
            // "Page (no page id)" is how missingPages() (Pages without a page ID) tells it from the rows saved before page
            // ids. With two or more companies not when it is another company's page name either: the ads screens still
            // read by page name, so the row would show on that company's screens (slice 4: no other company's page name).
            $file = $page === null ? '' : trim((string) ($r['page_name'] ?? ''));
            if ($file !== '' && !Company::single() && !in_array(Company::tagOf($file), [null, $co], true)) $file = '';
            $name = $earlier[(string) ($r['ad_id'] ?? '')]
                ?? ($file !== '' ? $file : ($page === null ? self::NO_PAGE_ID_NAME : sprintf(self::PLACEHOLDER, $page)));
            $rows[$i]['page_name'] = mb_substr($name, 0, 255);
            // Spec 373: a row without a page id is listed under the name it was saved under, never pooled with others.
            $unknown = $page === null && isset($notAsked[(string) ($r['ad_id'] ?? '')]);
            $key = $page ?? ($unknown ? "\1" : "\0") . $rows[$i]['page_name'];
            $missing[$key] ??= ['page_id' => $page, 'page_name' => $rows[$i]['page_name'], 'rows' => 0]
                + ($page === null ? ['ads' => []] : []) + ($unknown ? ['not_asked' => true] : []);
            $missing[$key]['rows']++;
            if ($page === null) $missing[$key]['ads'][(string) ($r['ad_id'] ?? '')] = true;
        }

        return [array_values($rows), $missing];
    }

    /** Adds one run's missing pages to another's (by page id; the rows without one by their saved name, with their ads). */
    public static function addMissing(array $into, array $more): array
    {
        foreach ($more as $key => $m) {
            $into[$key] ??= ['page_id' => $m['page_id'], 'page_name' => $m['page_name'], 'rows' => 0] + (array_key_exists('ads', $m) ? ['ads' => []] : [])
                + (!empty($m['not_asked']) ? ['not_asked' => true] : []);
            $into[$key]['rows'] += $m['rows'];
            if (is_array($m['ads'] ?? null)) $into[$key]['ads'] = (array) ($into[$key]['ads'] ?? []) + $m['ads'];
        }

        return $into;
    }

    /** The missing pages as an upload log keeps them (protected_details): a no-page-id entry's ad ids become a count. */
    public static function forLog(array $missing): array
    {
        return array_values(array_map(fn ($m) => is_array($m['ads'] ?? null) ? array_replace($m, ['ads' => count($m['ads'])]) : $m, $missing));
    }

    /**
     * Spec 373: one line per page id not in the page list ("Page not in your page list: add it in page settings: page 8
     * (saved as "…"), 3 rows"), then one line for the ads without a page id with the names their rows were saved under
     * ("No page id from Meta: 3 ads, 12 rows (saved under: A, B)"), then (review) one line for the ads Meta was not asked
     * about or whose lookup failed ("Meta lookup failed or not asked: …"). @return list<string>
     */
    public static function lines(array $missing, string $noPageId = self::NO_PAGE_ID): array
    {
        $out = [];
        $none = $unknown = [];
        foreach ($missing as $m) {
            if ($m['page_id'] === null) {
                if (!empty($m['not_asked'])) $unknown[] = $m;
                else $none[] = $m;
                continue;
            }
            $out[] = self::MISSING . ': page ' . $m['page_id'] . ' (saved as "' . $m['page_name'] . '"), ' . self::count((int) $m['rows'], 'row');
        }
        if ($none) $out[] = self::noPageIdLine($none, $noPageId);
        if ($unknown) $out[] = self::noPageIdLine($unknown, self::NOT_ASKED);

        return $out;
    }

    /** The one line of the entries without a page id: their ads, rows and the names the rows were saved under. */
    public static function noPageIdLine(array $none, string $label = self::NO_PAGE_ID): string
    {
        $ads = $names = [];
        $counted = $rows = 0;
        foreach ($none as $m) {
            $rows += (int) ($m['rows'] ?? 0);
            $names[(string) ($m['page_name'] ?? '')] = true;
            if (is_array($m['ads'] ?? null)) $ads += $m['ads'];
            else $counted += (int) ($m['ads'] ?? 0); // an upload log keeps the count (forLog())
        }
        $names = array_map('strval', array_keys($names));
        sort($names, SORT_NATURAL | SORT_FLAG_CASE);
        $adCount = count($ads) + $counted;

        return $label . ': ' . ($adCount > 0 ? self::count($adCount, 'ad') . ', ' : '') . self::count($rows, 'row')
            . ' (saved under: ' . implode(', ', $names) . ')';
    }

    private static function count(int $n, string $what): string
    {
        return $n . ' ' . $what . ($n === 1 ? '' : 's');
    }

    /** An ad account id as the connections list it ("act_123" → "123"), or null. */
    private static function account(mixed $id): ?string
    {
        $id = preg_replace('/^act_/', '', trim(is_scalar($id) ? (string) $id : ''));

        return preg_match('/^\d{1,32}$/D', $id) ? $id : null;
    }

    /**
     * ad id => page_name of the latest earlier report row of the ad, among the company's rows (by host_scope once the
     * column is there; before it, by page name as 368b did). Read in chunks of 500 ad ids (ad_id is indexed).
     */
    private static function earlierNames(array $adIds, string $co): array
    {
        if (!Schema::hasTable('ads_manager_reports')) return [];
        $out = [];
        foreach (array_chunk($adIds, 500) as $chunk) {
            $q = DB::table('ads_manager_reports')->whereIn('ad_id', $chunk)->whereNotNull('page_name')->orderBy('day');
            if (!Company::single()) {
                self::has('ads_manager_reports', 'host_scope') ? Company::scopeHost($q, 'host_scope', $co) : Company::scope($q, 'page_name', $co);
            }
            $out += $q->pluck('page_name', 'ad_id')->all();
        }

        return array_filter(array_map('strval', $out), fn ($n) => trim($n) !== '');
    }

    /**
     * Amendment 4, for the owner's "No company" page (slice 1) and the ads screens: the pages of the company's ad rows of
     * the last $days days that are not in its page list, with their rows and spend, most spend first. Rows saved before
     * page ids were stored (NULL page id, a real name) are not counted; a row saved without any page id is. Read one day
     * at a time (the day-first unique key of ads_manager_reports).
     * @return list<array{page_id: ?string, page_name: string, rows: int, spend: float, last_day: string}> (last_day: the newest
     *   day with a row, for the Pages without a page ID screen)
     */
    public static function missingPages(?string $co = null, int $days = self::RENAME_DAYS): array
    {
        $co ??= Company::current();
        if (!self::has('ads_manager_reports', 'page_id')) return [];
        $list = self::pageList($co);
        $host = !Company::single() && self::has('ads_manager_reports', 'host_scope');
        $out = [];
        $today = now('Asia/Manila')->startOfDay();
        for ($d = $today->copy()->subDays($days); $d->lte($today); $d->addDay()) {
            $q = DB::table('ads_manager_reports')->where('day', $d->toDateString())
                ->where(fn ($w) => $w->whereNotNull('page_id')->orWhere('page_name', self::NO_PAGE_ID_NAME))
                ->groupBy('page_id', 'page_name')
                ->selectRaw('page_id, page_name, COUNT(*) AS n, COALESCE(SUM(amount_spent_php), 0) AS spend');
            if ($host) Company::scopeHost($q, 'host_scope', $co);
            foreach ($q->get() as $r) {
                $page = $r->page_id === null ? null : (string) $r->page_id;
                if ($page !== null && isset($list[$page])) continue;
                $key = ($page ?? '') . "\0" . $r->page_name; // spec 373: one entry per saved page name, never pooled
                $out[$key] ??= ['page_id' => $page, 'page_name' => (string) $r->page_name, 'rows' => 0, 'spend' => 0.0, 'last_day' => ''];
                $out[$key]['rows'] += (int) $r->n;
                $out[$key]['spend'] = round($out[$key]['spend'] + (float) $r->spend, 2);
                $out[$key]['last_day'] = $d->toDateString(); // days are read oldest first
            }
        }
        usort($out, fn ($a, $b) => $b['spend'] <=> $a['spend']);

        return $out;
    }
    /**
     * Amendment 4: after a page is added to the company's page list, the company's rows of its page id from the last 60
     * days take the list's name (ads_manager_reports, and the ad_catalog / ad_campaign_creatives rows of those ads). Only
     * the page ids that were not in the list at the last rename (a cache key per company; all of them the first time),
     * so renaming a page in page settings does not rewrite its rows. Read one day at a time (the day-first unique key)
     * in batches of 5,000 rows by id; updated_at is not touched (spec 280: it is the time the numbers changed).
     * @return int report rows renamed
     */
    public static function renameListed(?string $co = null, ?int $days = null): int
    {
        $co ??= Company::current();
        if (!self::has('ads_manager_reports', 'page_id')) return 0;
        $list = self::pageList($co);
        $key = self::RENAMED_KEY . Company::cacheSuffix($co);
        $before = \Illuminate\Support\Facades\Cache::get($key);
        $added = is_array($before) ? array_diff_key($list, array_flip($before)) : $list;
        $renamed = 0;
        if ($added) {
            $ids = array_map('strval', array_keys($added));
            $host = !Company::single() && self::has('ads_manager_reports', 'host_scope');
            $today = now('Asia/Manila')->startOfDay();
            for ($d = $today->copy()->subDays($days ?? self::RENAME_DAYS); $d->lte($today); $d->addDay()) {
                $last = 0;
                do {
                    $q = DB::table('ads_manager_reports')->where('day', $d->toDateString())->whereIn('page_id', $ids)
                        ->where('id', '>', $last)->orderBy('id')->limit(self::RENAME_BATCH);
                    if ($host) Company::scopeHost($q, 'host_scope', $co);
                    $rows = $q->get(['id', 'ad_id', 'page_id', 'page_name']);
                    $byName = [];
                    foreach ($rows as $r) {
                        $last = (int) $r->id;
                        $name = $added[(string) $r->page_id] ?? null;
                        if ($name === null || $r->page_name === $name) continue;
                        $byName[$name]['ids'][] = (int) $r->id;
                        $byName[$name]['ads'][(string) $r->ad_id] = true;
                    }
                    foreach ($byName as $name => $b) {
                        foreach (array_chunk($b['ids'], 1000) as $chunk) $renamed += DB::table('ads_manager_reports')->whereIn('id', $chunk)->update(['page_name' => $name]);
                        foreach (['ad_catalog', 'ad_campaign_creatives'] as $t) {
                            if (!Schema::hasTable($t)) continue;
                            foreach (array_chunk(array_map('strval', array_keys($b['ads'])), 1000) as $chunk) {
                                $u = DB::table($t)->whereIn('ad_id', $chunk)->where(fn ($w) => $w->whereNull('page_name')->orWhere('page_name', '<>', $name));
                                if ($host && self::has($t, 'host_scope')) Company::scopeHost($u, 'host_scope', $co);
                                $u->update(['page_name' => $name]);
                            }
                        }
                    }
                } while ($rows->count() === self::RENAME_BATCH);
            }
        }
        \Illuminate\Support\Facades\Cache::forever($key, array_map('strval', array_keys($list)));

        return $renamed;
    }

    /**
     * Spec 373 (the fill command): the page ids of these ads, as resolve() finds them: ad id => page id, or false when
     * Meta was asked and had none. An ad not looked up (no Meta connection, over API_MAX) is left out.
     * @param array<string, string> $accounts ad id => its ad account, when the caller knows it
     * @return array<string, string|false>
     */
    public function pageIds(array $adIds, ?string $co = null, array $accounts = []): array
    {
        $adIds = array_values(array_unique(array_filter(array_map('strval', $adIds), fn ($a) => $a !== '')));
        if ($adIds) $this->lookUp($adIds, $co ?? Company::current(), $accounts);

        return array_intersect_key($this->known, array_flip($adIds));
    }

    /**
     * Spec 373b: the ads whose Meta lookup failed in this run, with the Graph error code of their last try (0: no code).
     * An ad not asked (no connection, over API_MAX, not an ad id) is not here.
     * @return array<string, int>
     */
    public function failures(): array
    {
        return $this->failed;
    }

    /** @return array{code: int, class: string}|null spec 373b: the last Graph error a lookup saw in this run */
    public function lastError(): ?array
    {
        return $this->lastError;
    }

    /**
     * Spec 373b: one failed lookup try (the whole call, or one ad's sub-response): logged without the token, kept as
     * the last error, and the token retired when it answers the same for the rest of the run (expired, rate limited,
     * blocked). Returns the Graph error code (0: no code).
     */
    private function failedTry(Throwable $e, string $token, ?string $class = null): int
    {
        $code = $e instanceof GraphException ? $e->graphCode : 0;
        $class ??= match (true) {
            !$e instanceof GraphException => 'no answer',
            $e->tokenExpired()            => 'token',
            $e->rateLimited()             => 'rate limit',
            $e->blocked()                 => 'blocked',
            $code === 100                 => 'invalid parameter',
            $e->transient()               => 'transient',
            default                       => 'other',
        };
        $this->lastError = ['code' => $code, 'class' => $class];
        Log::info('[AdPages] Meta lookup failed (' . $class . '): ' . Graph::clean($e->getMessage()));
        // An expired, rate-limited or blocked token answers the same for the rest of the run.
        if ($e instanceof GraphException && ($e->tokenExpired() || $e->rateLimited() || $e->blocked())) $this->deadTokens[$token] = $code;

        return $code;
    }

    /**
     * The stored page ids of these ads, then Meta's for the rest (when the company has a Meta connection). Spec 373 (P4):
     * an ad is asked through the connections that list its ad account (the caller's, else ad_catalog.account_id, else
     * ad_campaign_creatives.account_id); an ad of no known or listed account through every connection of the company,
     * as before. At most API_MAX ads per instance (one sync run, one upload, one fill run), each asked once ($known).
     */
    private function lookUp(array $adIds, string $co, array $accounts = []): void
    {
        $adIds = array_values(array_filter($adIds, fn ($a) => !array_key_exists($a, $this->known)));
        if (!$adIds) return;

        // Stored by an earlier sync or upload. An ad belongs to one page, so the stored page id is the ad's whatever
        // company wrote it; the page list check decides whether it is this company's.
        foreach (['ad_catalog', 'ad_campaign_creatives'] as $t) {
            if (!self::has($t, 'page_id')) continue;
            $withAccount = self::has($t, 'account_id');
            $left = array_values(array_filter($adIds, fn ($a) => !isset($this->known[$a])));
            foreach (array_chunk($left, 500) as $chunk) {
                $q = DB::table($t)->whereIn('ad_id', $chunk);
                if (!$withAccount) $q->whereNotNull('page_id');
                foreach ($q->get($withAccount ? ['ad_id', 'page_id', 'account_id'] : ['ad_id', 'page_id']) as $r) {
                    if (($page = self::clean($r->page_id)) !== null) $this->known[(string) $r->ad_id] = $page;
                    elseif ($withAccount) $accounts[(string) $r->ad_id] ??= self::account($r->account_id);
                }
            }
        }

        // Spec 373 review: an ad whose lookup failed earlier in this run is not asked again (no storm on a rate limit);
        // an ad left out here (over API_MAX, no connection) stays out of $known: unknown, not "none".
        $left = array_values(array_filter($adIds, fn ($a) => !isset($this->known[$a]) && !isset($this->failed[$a]) && preg_match('/^\d+$/D', (string) $a)));
        $left = array_slice($left, 0, max(0, self::API_MAX - $this->asked));
        if (!$left || !$this->graph || !$this->connections) return;
        $tokens = $this->tokens ??= Company::as($co, fn () => $this->companyTokens());
        if (!$tokens['all']) return;

        $this->asked += count($left);
        $groups = [];
        foreach ($left as $ad) {
            $acc = $accounts[$ad] ?? null;
            $groups[$acc !== null && isset($tokens['accounts'][$acc]) ? $acc : ''][] = $ad;
        }
        foreach ($groups as $acc => $ads) {
            foreach (array_chunk($ads, 50) as $batch) {
                $answered = []; // ads Meta answered for (with or without a page)
                $why = [];      // ad => the Graph error code of its last failed try
                $skipped = null; // spec 374: the code that retired the batch's last skipped token
                foreach ($acc === '' ? $tokens['all'] : $tokens['accounts'][$acc] as $token) {
                    if (isset($this->deadTokens[$token])) {
                        $skipped = $this->deadTokens[$token];
                        continue;
                    }
                    $chunk = array_values(array_filter($batch, fn ($a) => !isset($this->known[$a])));
                    if (!$chunk) break;
                    // Spec 373b: one Graph batch call (Meta v26+ refuses the ids parameter), one GET per ad.
                    $calls = array_map(fn ($ad) => ['method' => 'GET', 'relative_url' => $ad . '?fields=' . rawurlencode(self::API_FIELDS)], $chunk);
                    try {
                        $res = $this->graph->post('', ['batch' => json_encode($calls), 'include_headers' => 'false'], $token, 1, 30);
                    } catch (Throwable $e) {
                        $code = $this->failedTry($e, $token);
                        foreach ($chunk as $ad) $why[$ad] = $code;
                        // 100 on the whole call: the request itself is wrong, and every connection would get the same.
                        if ($code === 100) break;
                        continue; // another connection may read these ads
                    }
                    foreach ($chunk as $i => $ad) {
                        $sub = $res[$i] ?? null; // null: Meta gave this sub-request no answer (it timed out)
                        $body = is_array($sub) && is_string($sub['body'] ?? null) ? json_decode($sub['body'], true) : null;
                        if (is_array($sub) && (int) ($sub['code'] ?? 0) === 200 && is_array($body) && !isset($body['error'])) {
                            $answered[$ad] = true;
                            $page = self::clean(Insights::pageId($body));
                            if ($page !== null) $this->known[$ad] = $page;
                            continue;
                        }
                        // Spec 374: no sub-response at all is Meta's answer for a sub-request that timed out: worth asking again.
                        if (!is_array($sub)) {
                            $why[$ad] = $this->failedTry(new GraphException('Graph error 0: no answer for this ad (the sub-request timed out)', 0, true), $token, 'no answer');
                            continue;
                        }
                        // An error for this ad only: the others of the batch are read as usual.
                        $err = $body['error'] ?? [];
                        $code = (int) ($err['code'] ?? 0);
                        $why[$ad] = $this->failedTry(new GraphException('Graph error ' . $code . ': ' . Graph::clean((string) ($err['message']
                            ?? ('HTTP ' . (is_array($sub) ? (int) ($sub['code'] ?? 0) : 0)))), $code, (bool) ($err['is_transient'] ?? false),
                            is_array($sub) ? (int) ($sub['code'] ?? 0) : 0), $token);
                    }
                }
                foreach ($batch as $ad) {
                    if (isset($this->known[$ad])) continue;
                    if (isset($answered[$ad])) $this->known[$ad] = false; // Meta answered: the ad has no page id
                    else $this->failed[$ad] = $why[$ad] ?? $skipped ?? 0; // every try failed (spec 374: or every token was retired): unknown
                }
            }
        }
    }

    /**
     * The Meta tokens of the current company's connections: all of them, and per ad account those of the connections
     * that list it. An expired connection is left out, as the sync leaves it out (review).
     * @return array{all: list<string>, accounts: array<string, list<string>>}
     */
    private function companyTokens(): array
    {
        $all = $accounts = [];
        foreach ($this->connections->all() as $c) {
            if (($c['status'] ?? 'ok') === 'expired') continue;
            $t = $this->connections->token($c);
            if ($t === null || $t === '') continue;
            $all[] = $t;
            foreach ($c['ad_accounts'] ?? [] as $acc) {
                $id = self::account($acc['id'] ?? null);
                if ($id !== null && !in_array($t, $accounts[$id] ?? [], true)) $accounts[$id][] = $t;
            }
        }

        return ['all' => array_values(array_unique($all)), 'accounts' => $accounts];
    }
}
