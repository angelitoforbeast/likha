<?php

namespace App\Support;

use App\Models\AppSetting;
use App\Models\BotcakeChat;
use App\Models\PageSetting;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 368: the company of a page, a user and the work in progress. The only place that decides it.
 *
 * - The companies are app_settings rows (amendment 368-1): `company.<slug>.name` lists a company, with `.url`,
 *   `.mail_from_address`, `.mail_from_name`, `.ref_prefix` beside it (companies(), name(), url(), refPrefix()). No code
 *   names a company; the 368 seed migration writes the first two rows.
 * - The server's own company is APP_COMPANY (config company.default); problem() says when it is empty or unknown.
 * - A page's company is its page_settings row (page, provider `site`, key `company`), else the server's default
 *   (config company.default = APP_COMPANY).
 * - A user's company is app_settings `company.user.<id>`, else the default.
 * - current(): the company set with as() (jobs, commands, row runs), else the signed-in user's, else the default.
 *   Never the request host, a query string or a form field.
 *
 * Filtering: scope() keeps the rows of the company's pages. For the default company it only leaves out the pages that
 * have a row saying another company, so with no company rows (today's servers) it adds no SQL at all.
 */
final class Company
{
    public const PROVIDER = 'site';
    public const KEY = 'company';
    public const USER_PREFIX = 'company.user.';

    public const CACHE = 'company:pages:v1';
    /** The company rows of app_settings (list fields and company.<slug>.config.* values). */
    public const ROWS_CACHE = 'company:rows:v1';
    /** The list fields of a company row: `company.<slug>.<field>`. A company is listed when it has a `name` row. */
    public const FIELDS = ['name', 'url', 'mail_from_address', 'mail_from_name', 'ref_prefix', 'active'];
    public const CONFIG_PREFIX = 'config.';
    private const CACHE_SECONDS = 600;
    /** A long-running worker reads the map again after this many seconds. */
    private const MEMO_SECONDS = 30;

    /** The reserved page of the settings "for all pages" (ChatblastSetupCheck::ALL_PAGE). */
    public const ALL_PAGE = '_all';

    private static ?string $context = null;
    private static ?array $memo = null;
    private static float $memoAt = 0.0;
    /** @var array<int, string> */
    private static array $users = [];
    private static ?array $rows = null;
    private static float $rowsAt = 0.0;
    private static ?string $guess = null;

    /**
     * The server's own company: APP_COMPANY as it is written (no row read). Empty APP_COMPANY is a broken setup: the
     * company whose slug is in the host of APP_URL is used, it is logged as critical and `company:check` fails.
     */
    public static function default(): string
    {
        $co = mb_strtolower(trim((string) config('company.default')));

        return $co !== '' ? $co : self::guess();
    }

    /** A company slug of the list (or the default company). */
    public static function valid(?string $co): bool
    {
        if ($co === null || $co === '') return false;

        return $co === self::default() || isset(self::companies()[$co]);
    }

    /** @return array<string, string> slug => name of every company, in the order of the rows; the default company is always in */
    public static function companies(): array
    {
        $out = [];
        foreach (self::rows() as $slug => $c) if (isset($c['name'])) $out[$slug] = (string) $c['name'];
        $default = mb_strtolower(trim((string) config('company.default')));
        if ($default !== '' && !isset($out[$default])) $out[$default] = self::fallbackName($default);

        return $out;
    }

    /** The company's name (its `name` row), else the slug with a capital. */
    public static function name(?string $co = null): string
    {
        $co ??= self::current();
        $name = trim((string) (self::rows()[$co]['name'] ?? ''));

        return $name !== '' ? $name : self::fallbackName($co);
    }

    /**
     * The prefix of the company's order references (J&T txlogisticid): its `ref_prefix` row, else the one of config
     * company.list (today's value while the row is missing), else the slug in capitals.
     */
    public static function refPrefix(?string $co = null): string
    {
        $co ??= self::current();
        $p = trim((string) (self::rows()[$co]['ref_prefix'] ?? ''));
        if ($p === '') $p = trim((string) (((array) config('company.list', []))[$co]['ref_prefix'] ?? ''));

        return $p !== '' ? $p : mb_strtoupper($co);
    }

    /** One list field of a company row (`company.<slug>.<field>`), '' when none. */
    public static function field(string $field, ?string $co = null): string
    {
        $co ??= self::current();

        return trim((string) (self::rows()[$co][$field] ?? ''));
    }

    /**
     * The company whose `url` row has the host of APP_URL (exact, or with/without `www.`), else null. Used where the
     * server must prove which site it is (SiteIdentity), never the request host.
     */
    public static function ofOwnUrl(): ?string
    {
        $own = self::bareHost((string) config('app.url'));
        if ($own === '') return null;
        foreach (self::rows() as $slug => $c) {
            if (isset($c['name'], $c['url']) && self::bareHost((string) $c['url']) === $own) return (string) $slug;
        }

        return null;
    }

    /** @return array<int, string> the hosts (without `www.`) of the listed companies' `url` rows */
    public static function siteHosts(): array
    {
        $out = [];
        foreach (self::rows() as $c) {
            $h = isset($c['name'], $c['url']) ? self::bareHost((string) $c['url']) : '';
            if ($h !== '') $out[] = $h;
        }

        return array_values(array_unique($out));
    }

    /** What is wrong with APP_COMPANY, or null: empty, or not a company of the list. */
    public static function problem(): ?string
    {
        $co = mb_strtolower(trim((string) config('company.default')));
        $listed = [];
        foreach (self::rows() as $slug => $c) if (isset($c['name'])) $listed[] = (string) $slug;
        if ($co === '') return 'APP_COMPANY is empty; set it to one of: ' . (implode(', ', $listed) ?: '(no company rows)') . '.';
        if ($listed === []) return 'There are no company rows (app_settings company.<slug>.name); run php artisan migrate.';
        if (!in_array($co, $listed, true)) return "APP_COMPANY '{$co}' is not a company of the list (" . implode(', ', $listed) . ').';

        return null;
    }

    /**
     * The company rows: slug => [field => value, 'config' => [config key => stored value]], in the order of the rows.
     * Read only where the list or another company's value is needed: kept in memory for 30 s (a worker; a web request
     * reads once), else one cache read, else one query (cached 10 minutes). A database without company rows caches
     * nothing and uses config company.list (database/companies.php).
     */
    public static function rows(): array
    {
        if (self::$rows !== null && microtime(true) - self::$rowsAt < self::MEMO_SECONDS) return self::$rows;
        try {
            $rows = Cache::get(self::ROWS_CACHE);
        } catch (\Throwable) {
            $rows = null;
        }
        if (!is_array($rows)) {
            $rows = self::loadRows();
            // Only a found list is kept: a database without company rows writes nothing to the cache.
            try {
                if ($rows !== []) Cache::put(self::ROWS_CACHE, $rows, self::CACHE_SECONDS);
            } catch (\Throwable) {
            }
        }
        if ($rows === []) $rows = array_map(fn ($c) => (array) $c, (array) config('company.list', []));
        self::$rowsAt = microtime(true);

        return self::$rows = $rows;
    }

    private static function loadRows(): array
    {
        try {
            $found = DB::table('app_settings')->where('key', 'like', 'company.%')->where('key', 'not like', self::USER_PREFIX . '%')
                ->orderBy('id')->get(['key', 'value']);
        } catch (\Throwable) {
            return [];
        }
        $out = [];
        foreach ($found as $r) {
            if (!preg_match('/^company\.([a-z0-9_-]+)\.(.+)$/', (string) $r->key, $m) || $m[1] === 'user') continue;
            if (in_array($m[2], self::FIELDS, true)) {
                $out[$m[1]][$m[2]] = (string) $r->value;
            } elseif (str_starts_with($m[2], self::CONFIG_PREFIX)) {
                $out[$m[1]]['config'][substr($m[2], strlen(self::CONFIG_PREFIX))] = (string) $r->value;
            } elseif ($m[2] === 'moved.macro_output') {
                // spec 372: the ids the moved company's orders got here, {"offset": O, "top": T}
                $moved = json_decode((string) $r->value, true);
                if (isset($moved['offset'], $moved['top'])) $out[$m[1]]['moved'] = ['offset' => (int) $moved['offset'], 'top' => (int) $moved['top']];
            }
        }

        return $out;
    }

    private static function fallbackName(string $co): string
    {
        $listed = trim((string) (((array) config('company.list', []))[$co]['name'] ?? ''));

        return $listed !== '' ? $listed : ucfirst($co);
    }

    /** Empty APP_COMPANY: the listed company whose slug is in the host of APP_URL, else the first one; logged once. */
    private static function guess(): string
    {
        if (self::$guess !== null) return self::$guess;
        $host = mb_strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));
        $slugs = [];
        foreach (self::rows() as $slug => $c) if (isset($c['name'])) $slugs[] = (string) $slug;
        $pick = null;
        foreach ($slugs as $s) if ($host !== '' && str_contains($host, $s)) $pick ??= $s;
        $pick ??= $slugs[0] ?? (preg_replace('/[^a-z0-9_-]/', '', explode('.', $host)[0] ?? '') ?: 'default');
        try {
            \Illuminate\Support\Facades\Log::critical('COMPANY_DEFAULT_MISSING', ['used' => $pick, 'fix' => 'set APP_COMPANY']);
        } catch (\Throwable) {
        }

        return self::$guess = $pick;
    }

    private static function bareHost(string $url): string
    {
        $host = mb_strtolower(trim((string) parse_url(trim($url), PHP_URL_HOST)));

        return str_starts_with($host, 'www.') ? substr($host, 4) : $host;
    }

    /**
     * Spec 372: a company can be on this server before it works here (its data is being moved): app_settings
     * `company.<slug>.active` = 0. Such a company gets no schedule entries, its pages run no bot, flow, sequence or
     * wait, and its users cannot sign in, until `php artisan company:activate <slug>`. No row = active. The server's own
     * company is always active.
     */
    public static function active(?string $co = null): bool
    {
        $co ??= self::current();
        if ($co === self::default()) return true;

        return (self::rows()[$co]['active'] ?? '1') !== '0';
    }

    /** The served companies that are active (the ones background work runs for). */
    public static function working(): array
    {
        return array_values(array_filter(self::served(), fn ($co) => self::active($co)));
    }

    /** False when the page belongs to a company that is not active yet; no read on a one-company server. */
    public static function pageWorks(?string $pageName): bool
    {
        if (self::single()) return true;

        return self::active(self::ofPage($pageName));
    }

    /**
     * Spec 372: the company whose moved orders hold this macro_output id, and the id the order had on its old server
     * ([company, old id]), or null. A moved order keeps its old ref (likha-mo-<old id>). No read on a one-company server.
     */
    public static function movedOrder(int $id): ?array
    {
        if (self::single()) return null;
        foreach (self::rows() as $co => $c) {
            $m = $c['moved'] ?? null;
            if ($m !== null && $id > $m['offset'] && $id <= $m['top']) return [(string) $co, $id - $m['offset']];
        }

        return null;
    }

    /** Spec 372: the moved range of a company's orders here, or null. @return array{offset: int, top: int}|null */
    public static function movedRange(string $co): ?array
    {
        if (self::single()) return null;

        return self::rows()[$co]['moved'] ?? null;
    }

    public static function isDefault(?string $co = null): bool
    {
        return ($co ?? self::current()) === self::default();
    }

    /** The company of the work in progress. */
    public static function current(): string
    {
        if (self::$context !== null) return self::$context;
        try {
            $user = Auth::user();
        } catch (\Throwable) {
            $user = null;
        }

        return $user ? self::ofUser($user) : self::default();
    }

    /** Runs $work with $co as the current company, then restores the one before. */
    public static function as(string $co, callable $work): mixed
    {
        if (!self::valid($co)) throw new \InvalidArgumentException("Unknown company: {$co}");
        $before = self::$context;
        self::$context = $co;
        $config = CompanyConfig::apply($co);
        try {
            return $work();
        } finally {
            self::$context = $before;
            CompanyConfig::apply($config);
        }
    }

    /** The companies this server serves: the default, plus any company named by a page or user row. */
    public static function served(): array
    {
        $map = self::map();
        $out = [self::default()];
        foreach (array_unique([...array_values($map['names']), ...array_values($map['users'])]) as $co) {
            if ($co !== self::default()) $out[] = $co;
        }

        return $out;
    }

    /** True when no page or user row names a company other than the default (today's servers): nothing to tell apart. */
    public static function single(): bool
    {
        return self::served() === [self::default()];
    }

    public static function ofUser(mixed $user): string
    {
        $id = is_object($user) ? (int) ($user->id ?? 0) : (int) $user;
        if ($id <= 0) return self::default();
        $map = self::map();
        $co = $map['users'][$id] ?? null;

        return self::valid($co) ? $co : self::default();
    }

    public static function ofPage(?string $pageName): string
    {
        $co = self::map()['names'][self::pageKey($pageName)] ?? null;

        return self::valid($co) ? $co : self::default();
    }

    public static function ofPageId(?string $pageId): string
    {
        if (self::map()['names'] === []) return self::default(); // no company rows: no page map read
        $name = BotcakeChat::pageMap()[trim((string) $pageId)] ?? null;

        return $name === null ? self::default() : self::ofPage($name);
    }

    /** @return array<int, string> the recorded spellings of the pages whose row says $co */
    public static function pages(string $co): array
    {
        return self::map()['spell'][$co] ?? [];
    }

    /** @return array<int, string> the page names whose row says another company than $co */
    public static function foreignPages(string $co): array
    {
        $out = [];
        foreach (self::map()['spell'] as $c => $names) if ($c !== $co) array_push($out, ...$names);

        return array_values(array_unique($out));
    }

    /** @return array<int, string> the page ids (BotcakeChat::pageMap) of the pages whose row says $co */
    public static function pageIds(string $co): array
    {
        return self::idsWhere(fn (string $c) => $c === $co);
    }

    /** @return array<int, string> */
    public static function foreignPageIds(string $co): array
    {
        return self::idsWhere(fn (string $c) => $c !== $co);
    }

    /** @return array<int, string> normalised senders (LOWER(TRIM)) of the page_sender_mappings of the pages whose row says $co */
    public static function senders(string $co): array
    {
        return self::sendersWhere(fn (string $c) => $c === $co);
    }

    /** @return array<int, string> */
    public static function foreignSenders(string $co): array
    {
        return self::sendersWhere(fn (string $c) => $c !== $co);
    }

    /**
     * Keeps the rows of $co's pages (default: the current company). $kind: `name` (a page name column), `id` (a page id
     * column), `sender` (a J&T sender column, matched lower-trimmed).
     */
    public static function scope($query, string $column, ?string $co = null, string $kind = 'name')
    {
        $co ??= self::current();
        $col = $kind === 'sender' ? DB::raw("LOWER(TRIM(COALESCE({$column},'')))") : $column;
        if ($co === self::default()) {
            $foreign = match ($kind) { 'id' => self::foreignPageIds($co), 'sender' => self::foreignSenders($co), default => self::foreignPages($co) };

            return $foreign === [] ? $query : $query->whereNotIn($col, $foreign);
        }
        $own = match ($kind) { 'id' => self::pageIds($co), 'sender' => self::senders($co), default => self::pages($co) };

        return $own === [] ? $query->whereRaw('1 = 0') : $query->whereIn($col, $own);
    }

    /** Keeps the rows of $co in a table with a nullable host_scope column (NULL = the server's default company). */
    public static function scopeHost($query, string $column = 'host_scope', ?string $co = null)
    {
        if ($co === null && self::single()) return $query; // S-368.I: one company, every row is its own; the SQL stays as today
        $co ??= self::current();
        if ($co !== self::default()) return $query->where($column, $co);

        return $query->where(fn ($q) => $q->where($column, $co)->orWhereNull($column));
    }

    /**
     * DB::table() of a company table with a host_scope column ("cogs" or "cogs as c"), kept to the current company's
     * rows. With one company on the server it is DB::table() as today. An insert through it still needs hostColumns().
     */
    public static function table(string $table): \Illuminate\Database\Query\Builder
    {
        $alias = preg_match('/\s+as\s+(\w+)$/i', $table, $m) ? $m[1] : $table;

        return self::scopeHost(DB::table($table), $alias . '.host_scope');
    }

    /** The host_scope value to write for $co: NULL for the default company (today's rows), else the token. */
    public static function hostValue(?string $co = null): ?string
    {
        $co ??= self::current();

        return $co === self::default() ? null : $co;
    }

    /** The host_scope column to add to an insert: none for the default company (today's inserts unchanged), else the token. */
    public static function hostColumns(?string $co = null, string $column = 'host_scope'): array
    {
        $v = self::hostValue($co);

        return $v === null ? [] : [$column => $v];
    }

    /** A cache key part: '' for the default company (today's keys unchanged), else ':<co>'. */
    public static function cacheSuffix(?string $co = null): string
    {
        $co ??= self::current();

        return $co === self::default() ? '' : ':' . $co;
    }

    /**
     * The address of $co's site: APP_URL for the server's default company (the address this server answers on, kept in
     * env), else the company's `url` row. Used for cache keys, labels and links that carried the request host before spec
     * 368 (same value on today's servers).
     */
    public static function url(?string $co = null): string
    {
        $co ??= self::current();
        $url = $co === self::default() ? trim((string) config('app.url')) : '';
        if ($url === '') $url = self::field('url', $co);

        return rtrim($url, '/');
    }

    /** The host of url($co), lower-case; `localhost` when the default company has no address, else the token. */
    public static function host(?string $co = null): string
    {
        $co ??= self::current();
        $host = parse_url(self::url($co), PHP_URL_HOST);
        if (is_string($host) && $host !== '') return mb_strtolower($host);

        return $co === self::default() ? 'localhost' : $co;
    }

    /** The company whose host() is $host, else the default company (a token is returned as it is). */
    public static function ofHost(?string $host): string
    {
        $host = mb_strtolower(trim((string) $host));
        if (self::valid($host)) return $host;
        if ($host === '') return self::default();
        foreach (array_keys(self::companies()) as $co) if ($co !== self::default() && $host === self::host($co)) return $co;

        return self::default();
    }

    /** The reserved "all pages" settings page of $co: `_all` for the default company, else `_all@<co>`. */
    public static function allPage(?string $co = null): string
    {
        $co ??= self::current();

        return $co === self::default() ? self::ALL_PAGE : self::ALL_PAGE . '@' . $co;
    }

    /** @return array<int, string> the "all pages" page name of every company on this server (to leave them out of page lists) */
    public static function allPages(): array
    {
        return array_map(fn (string $co) => self::allPage($co), self::served());
    }

    /**
     * "Delete all" of a table, for the current company only (S-368.H). $kind: `name` (page name column), `id` (page id
     * column) or `host` (a host_scope column). A server with one company (single()) empties the table as before (TRUNCATE).
     * Returns the rows deleted, or null after a TRUNCATE.
     */
    public static function deleteAll(string $table, string $column, string $kind = 'name', ?string $co = null): ?int
    {
        $co ??= self::current();
        if (self::single()) {
            DB::table($table)->truncate();

            return null;
        }
        $scoped = fn () => $kind === 'host' ? self::scopeHost(DB::table($table), $column, $co) : self::scope(DB::table($table), $column, $co, $kind);
        $deleted = 0;
        do {
            $ids = $scoped()->orderBy('id')->limit(2000)->pluck('id')->all();
            if ($ids) $deleted += DB::table($table)->whereIn('id', $ids)->delete();
        } while (count($ids) === 2000);

        return $deleted;
    }

    /** Queue jobs: the company of the dispatcher is restored while the job runs (keyed by the job id). */
    private static array $jobStack = [];

    public static function enterJob(string $jobId, ?string $co): void
    {
        self::$jobStack[$jobId] = [self::$context, CompanyConfig::apply(self::valid($co) ? $co : self::default())];
        self::$context = self::valid($co) ? $co : null;
    }

    public static function leaveJob(string $jobId): void
    {
        if (!array_key_exists($jobId, self::$jobStack)) return;
        [self::$context, $config] = self::$jobStack[$jobId];
        unset(self::$jobStack[$jobId]);
        CompanyConfig::apply($config);
    }

    /** 404 when the page belongs to another company than the current one. */
    public static function ensurePage(?string $pageName): void
    {
        if (self::ofPage($pageName) !== self::current()) abort(404);
    }

    public static function flush(): void
    {
        self::$memo = null;
        self::$users = [];
        self::$rows = null;
        try {
            Cache::forget(self::CACHE);
            Cache::forget(self::ROWS_CACHE);
        } catch (\Throwable) {
        }
    }

    /** Tests: forget the in-process memo and context (a new app does not reset statics). */
    public static function reset(): void
    {
        self::$memo = null;
        self::$users = [];
        self::$context = null;
        self::$rows = null;
        self::$guess = null;
        self::$jobStack = [];
        CompanyConfig::reset();
    }

    /**
     * @return array{names: array<string, string>, spell: array<string, array<int, string>>, users: array<int, string>}
     *   names: page key => company; spell: company => recorded page_name values; users: user id => company
     */
    private static function map(): array
    {
        if (!config('company.rows')) return ['names' => [], 'spell' => [], 'users' => []]; // one company: nothing to read
        if (self::$memo !== null && microtime(true) - self::$memoAt < self::MEMO_SECONDS) return self::$memo;
        try {
            $map = Cache::remember(self::CACHE, self::CACHE_SECONDS, fn () => self::load());
        } catch (\Throwable) {
            $map = ['names' => [], 'spell' => [], 'users' => []];
        }
        self::$memoAt = microtime(true);

        return self::$memo = $map;
    }

    private static function load(): array
    {
        $names = $spell = $users = [];
        if (Schema::hasTable('page_settings')) {
            $rows = PageSetting::where('provider', self::PROVIDER)->where('key', self::KEY)->where('active', true)->orderBy('id')->get();
            foreach ($rows as $s) {
                $co = mb_strtolower(trim((string) $s->plainValue()));
                if (!self::valid($co)) continue;
                $names[self::pageKey($s->page_name)] = $co;
            }
            if ($names !== []) {
                // Every recorded spelling of those pages (page_settings keeps the names as the sheets spell them).
                foreach (PageSetting::query()->distinct()->pluck('page_name') as $name) {
                    $co = $names[self::pageKey($name)] ?? null;
                    if ($co !== null) $spell[$co][] = (string) $name;
                }
            }
        }
        if (Schema::hasTable('app_settings')) {
            foreach (AppSetting::where('key', 'like', self::USER_PREFIX . '%')->get(['key', 'value']) as $r) {
                $id = (int) substr((string) $r->key, strlen(self::USER_PREFIX));
                $co = mb_strtolower(trim((string) $r->value));
                if ($id > 0 && self::valid($co)) $users[$id] = $co;
            }
        }
        foreach ($spell as $co => $list) $spell[$co] = array_values(array_unique($list));

        return ['names' => $names, 'spell' => $spell, 'users' => $users];
    }

    private static function idsWhere(callable $match): array
    {
        if (self::map()['names'] === []) return []; // no company rows: no page map read
        $out = [];
        foreach (BotcakeChat::pageMap() as $id => $name) {
            $co = self::map()['names'][self::pageKey($name)] ?? null;
            if ($co !== null && $match($co)) $out[] = (string) $id;
        }

        return $out;
    }

    private static function sendersWhere(callable $match): array
    {
        $names = array_filter(self::map()['names'], fn ($co) => $match($co));
        if ($names === [] || !Schema::hasTable('page_sender_mappings')) return [];
        $out = [];
        foreach (DB::table('page_sender_mappings')->get(['PAGE', 'SENDER_NAME']) as $r) {
            if (isset($names[self::pageKey($r->PAGE)])) $out[] = mb_strtolower(trim((string) $r->SENDER_NAME));
        }

        return array_values(array_unique(array_filter($out, fn ($s) => $s !== '')));
    }

    public static function pageKey(?string $page): string
    {
        return mb_strtolower(preg_replace('/\s+/u', ' ', trim((string) $page)), 'UTF-8');
    }
}
