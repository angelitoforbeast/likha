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
 *   (config company.default = APP_COMPANY). Spec 368c D9: with two or more active companies a page with no row has no
 *   company (null).
 * - Spec 368c D6: a company is active on this server when its `company.<slug>.active` row says so (the default company
 *   always is); active() = served(). runAs() and forEachActive() run background work as an active company.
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
    public const FIELDS = ['name', 'url', 'mail_from_address', 'mail_from_name', 'ref_prefix'];
    public const CONFIG_PREFIX = 'config.';
    /**
     * Spec 368c D6: `company.<slug>.active` says whether the company is active on this server. Missing: active for the
     * server's default company, inactive for any other company.
     */
    public const ACTIVE = 'active';
    /** Spec 368c D6: the sign-in error of a user of an inactive company. */
    public const INACTIVE_SIGN_IN = 'Your company is not active on this site yet.';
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
        // Spec 378: two companies served at one address: the server's own company is the site.
        $default = self::rows()[self::default()] ?? [];
        if (isset($default['name'], $default['url']) && self::bareHost((string) $default['url']) === $own) return self::default();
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
        // Spec 378: the first addresses of config company.list (database/companies.php) stay this app's hosts after a
        // company's url row moves to another address, so old links written with them (checklist text) still open here.
        foreach ((array) config('company.list', []) as $c) {
            $h = is_array($c) ? self::bareHost((string) ($c['url'] ?? '')) : '';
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
        // No `name` row (a database before the seed migration): the list of config company.list, with any rows found
        // (an `active` switch, a config value) kept on top.
        if (!array_filter($rows, fn ($c) => isset($c['name']))) {
            $rows = array_replace_recursive(array_map(fn ($c) => (array) $c, (array) config('company.list', [])), $rows);
        }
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
            if (in_array($m[2], self::FIELDS, true) || $m[2] === self::ACTIVE) {
                $out[$m[1]][$m[2]] = (string) $r->value;
            } elseif (str_starts_with($m[2], self::CONFIG_PREFIX)) {
                $out[$m[1]]['config'][substr($m[2], strlen(self::CONFIG_PREFIX))] = (string) $r->value;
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

    /** Spec 368c D6: the companies this server serves are its active companies (inactive ones never count). */
    public static function served(): array
    {
        return self::active();
    }

    /**
     * True when the server has one company: only the default company is active and no page or user row names another
     * company (today's servers). A row naming an inactive company (data moved in before activation) also makes it false,
     * so those rows stay filtered out and "Delete all" never truncates them.
     */
    public static function single(): bool
    {
        if (self::active() !== [self::default()]) return false;
        $map = self::map();
        foreach ([...array_values($map['names']), ...array_values($map['users'])] as $co) {
            if ($co !== self::default()) return false;
        }

        return true;
    }

    /**
     * Spec 368c D6: the slugs of the companies active on this server, the default company first, then the others in the
     * order of the rows. The default company is always active; another company is active when its `company.<slug>.active`
     * row says so. With APP_COMPANY_ROWS off (one company on the server) no row is read: only the default.
     *
     * @return array<int, string>
     */
    public static function active(): array
    {
        $default = self::default();
        if (!config('company.rows')) return [$default];
        $out = [$default];
        foreach (self::rows() as $slug => $c) {
            $slug = (string) $slug;
            if ($slug === $default || !isset($c['name'])) continue;
            if (self::truthy($c[self::ACTIVE] ?? null)) $out[] = $slug;
        }

        return $out;
    }

    public static function isActive(string $slug): bool
    {
        return in_array(mb_strtolower(trim($slug)), self::active(), true);
    }

    /** The app_settings key of a company's active switch. */
    public static function activeKey(string $slug): string
    {
        return 'company.' . $slug . '.' . self::ACTIVE;
    }

    /**
     * Spec 368c D6: turns a listed company on or off on this server (company:activate / company:deactivate). Returns
     * null when done, else why it was refused: an unknown company, or the server's own company (always active). Every
     * change is logged (COMPANY_ACTIVE_SET: company, before, after, OS user, time).
     */
    public static function setActive(string $slug, bool $on): ?string
    {
        $slug = mb_strtolower(trim($slug));
        if (!isset(self::rows()[$slug]['name'])) {
            return "Unknown company: {$slug} (companies: " . implode(', ', array_keys(self::companies())) . ').';
        }
        if ($slug === self::default()) {
            return $on ? null : "{$slug} is this server's own company (APP_COMPANY); it is always active.";
        }
        $before = self::isActive($slug);
        DB::table('app_settings')->updateOrInsert(['key' => self::activeKey($slug)], ['value' => $on ? '1' : '0']);
        self::flush();
        try {
            \Illuminate\Support\Facades\Log::notice('COMPANY_ACTIVE_SET', [
                'company' => $slug, 'before' => $before, 'after' => $on, 'by' => get_current_user(), 'at' => now()->toDateTimeString(),
            ]);
        } catch (\Throwable) {
        }

        return null;
    }

    /**
     * Amendment 462-2: the company's display name, its `company.<slug>.name` row (set by its Owner or CEO on
     * /company/settings). The slug, the address and every other row stay as they are; the rows cache is cleared.
     */
    public static function setName(string $slug, string $name): void
    {
        $key = 'company.' . $slug . '.name';
        $exists = DB::table('app_settings')->where('key', $key)->exists();
        DB::table('app_settings')->updateOrInsert(['key' => $key], ['value' => $name, 'updated_at' => now()] + ($exists ? [] : ['created_at' => now()]));
        self::flush();
    }

    /**
     * Spec 368c (review): a page or user is tagged only with a company active on this server, so single() and the
     * served companies never change by accident. Throws CompanyInactive for any other value (an unknown or inactive
     * company); an empty value (no company) passes. PageSetting and AppSetting call it before they save a tag.
     */
    public static function guardTag(?string $value): void
    {
        $co = mb_strtolower(trim((string) $value));
        if ($co === '' || $co === self::default() || self::isActive($co)) return;

        throw new CompanyInactive($co);
    }

    /** Spec 368c D6: may this user sign in? False for a user of a company that is not active on this server. */
    public static function canSignIn(mixed $user): bool
    {
        return self::isActive(self::ofUser($user));
    }

    /**
     * Spec 368c D9: true when two or more companies are active. Then rows with no owner (an unmapped page or page id, a
     * J&T sender with no mapping) belong to no company: ofPage()/ofPageId() return null and staff queries leave them out.
     */
    public static function hidesUnowned(): bool
    {
        return count(self::active()) >= 2;
    }

    /**
     * Runs $fn as company $slug (current company and its config), then restores the company and config before, also when
     * $fn throws. Nestable. For background work: an unknown company is an InvalidArgumentException, an inactive one a
     * CompanyInactive (D6: no background work for it).
     */
    public static function runAs(string $slug, callable $fn): mixed
    {
        $slug = mb_strtolower(trim($slug));
        if (!self::valid($slug)) throw new \InvalidArgumentException("Unknown company: {$slug}");
        if (!self::isActive($slug)) throw new CompanyInactive($slug);

        return self::as($slug, $fn);
    }

    /**
     * Calls $fn($slug) inside runAs() for each active company, in the order of active(). A failure is logged
     * (COMPANY_RUN_FAILED) and the loop goes on with the next company. Returns the slugs whose pass failed (review 2 of
     * 368e: a command can exit with a failure after every company had its turn).
     *
     * @return list<string>
     */
    public static function forEachActive(callable $fn): array
    {
        $failed = [];
        foreach (self::active() as $slug) {
            try {
                self::runAs($slug, fn () => $fn($slug));
            } catch (\Throwable $e) {
                $failed[] = $slug;
                try {
                    \Illuminate\Support\Facades\Log::error('COMPANY_RUN_FAILED', ['company' => $slug, 'error' => get_class($e) . ': ' . $e->getMessage()]);
                    report($e); // the stack trace (spec 368d release review); the loop still goes on
                } catch (\Throwable) {
                }
            }
        }

        return $failed;
    }

    private static function truthy(mixed $v): bool
    {
        return in_array(mb_strtolower(trim((string) $v)), ['1', 'true', 'yes', 'on'], true);
    }

    public static function ofUser(mixed $user): string
    {
        $id = is_object($user) ? (int) ($user->id ?? 0) : (int) $user;
        if ($id <= 0) return self::default();
        $map = self::map();
        $co = $map['users'][$id] ?? null;

        return self::valid($co) ? $co : self::default();
    }

    /**
     * The company of a page: its company row. A page with no row (or a row naming no known company) is the default
     * company's while one company is active; with two or more active (hidesUnowned(), D9) it has no company: null.
     */
    public static function ofPage(?string $pageName): ?string
    {
        $co = self::map()['names'][self::pageKey($pageName)] ?? null;
        if (self::valid($co)) return $co;

        return self::hidesUnowned() ? null : self::default();
    }

    /** Spec 368d item 6: the refusal of "+ Page" and the Page Settings first save for a name another company uses. */
    public const PAGE_NAME_TAKEN = 'This page name is used by another company';

    /**
     * Spec 368d item 6: true when $pageName (any case or spacing) has a company row of a company other than $co (default:
     * the current one). page_settings is unique on (page, provider, key), so two companies can't share a page name. One
     * company (no rows read): false.
     *
     * Spec 368e item 2 (E2): with two or more active companies, a name with no company row that already exists on the
     * server (pageNameUsed: page settings in any state, or orders that are not $co's) is taken too, except for the owner:
     * unowned rows are owner-only (D9), and the name's old orders would follow the page-name rule to whoever tags it.
     */
    public static function pageNameTaken(?string $pageName, ?string $co = null): bool
    {
        $co ??= self::current();
        $tag = self::tagOf($pageName);
        // Spec 368m: a shared channel (a channel of the page's company and of $co) is $co's name too.
        if ($tag !== null) return $tag !== $co && !self::sharedChannel($pageName, $co);
        if (!self::hidesUnowned() || self::pageKey($pageName) === '') return false; // one active company: no read, as before
        try {
            $user = Auth::user();
        } catch (\Throwable) {
            $user = null;
        }
        if (CompanyNoOwner::isOwner($user)) return false;

        return self::pageNameUsed((string) $pageName, $co);
    }

    /**
     * Spec 368e item 2: whether page name $pageName is already used on this server by anyone but $co: a page_settings row
     * of any spelling in any state (active or not), or an order of that name that is not $co's (an order with no
     * macro_output_pages row is the server's own company's, E1; else its row's company). Bounded: page_settings by its
     * page_name index, macro_output by its (PAGE, fb_name) index, one EXISTS each, the side table by its primary key.
     * Order names are matched trimmed: a stored name with trailing spaces counts too (review 2 of 368e: a NO PAD
     * collation does not ignore them), still by the index (pageOrdersQuery()).
     */
    public static function pageNameUsed(string $pageName, string $co): bool
    {
        if (app(\App\Services\PageSettings::class)->pageQuery($pageName)->exists()) return true;
        if (!Schema::hasTable('macro_output')) return false;
        $orders = self::pageOrdersQuery($pageName, in_array(DB::getDriverName(), ['mysql', 'mariadb'], true));
        $side = \App\Services\OrderEncode\OrderPages::TABLE;
        if (!\App\Services\OrderEncode\OrderPages::hasTable()) {
            // Before the side table: every order is one with no row, the server's own company's.
            return $co !== self::default() && $orders->exists();
        }
        $row = fn ($s) => $s->selectRaw('1')->from($side . ' as mop')->whereColumn('mop.macro_output_id', 'mo.id');
        if ($co === self::default()) {
            // The server's company: only an order whose row names another company.
            return $orders->whereExists(fn ($s) => $row($s)->whereNotNull('mop.host_scope')->where('mop.host_scope', '<>', $co))->exists();
        }

        // Another company: an order with no row (the server's), or with a row that is not $co's.
        return $orders->whereNotExists(fn ($s) => $row($s)->where('mop.host_scope', $co))->exists();
    }

    /**
     * The orders named $pageName (`macro_output as mo`), for pageNameUsed(). MySQL: each spelling (trimmed; inner spaces
     * as written and single) as an index range `PAGE LIKE '<name>%'` on the (PAGE, fb_name) index plus `TRIM(PAGE) = <name>`,
     * so a stored "FF " matches "FF" whatever the collation's PAD attribute; the collation ignores case. Other databases
     * (tests) have no such collation: the lower-case trimmed key. Public for its test.
     */
    public static function pageOrdersQuery(string $pageName, bool $mysql): \Illuminate\Database\Query\Builder
    {
        $names = array_values(array_unique(array_filter([trim($pageName), preg_replace('/\s+/u', ' ', trim($pageName))], fn ($n) => $n !== '')));
        if (!$mysql) {
            return DB::table('macro_output as mo')->whereRaw('LOWER(TRIM(mo.PAGE)) = ?', [self::sqlKey(preg_replace('/\s+/u', ' ', trim($pageName)))]);
        }

        return DB::table('macro_output as mo')->where(function ($w) use ($names) {
            foreach ($names as $n) {
                $w->orWhere(fn ($x) => $x->where('mo.PAGE', 'like', addcslashes($n, '\\%_') . '%')->whereRaw('TRIM(mo.PAGE) = ?', [$n]));
            }
            if ($names === []) $w->whereRaw('1 = 0');
        });
    }

    /**
     * Spec 368d item 1: the ids of the users whose company row says $co. A user with no row is the default company's, so
     * for the default company this lists only the tagged ones (callers that need "every user of the default company"
     * leave out the other companies' ids instead: otherUsers()).
     *
     * @return array<int, int>
     */
    public static function users(string $co): array
    {
        return array_keys(array_filter(self::map()['users'], fn ($c) => $c === $co));
    }

    /** @return array<int, int> the ids of the users whose company row says another company than $co */
    public static function otherUsers(string $co): array
    {
        return array_keys(array_filter(self::map()['users'], fn ($c) => $c !== $co));
    }

    /** Spec 368c #24: the company named by the page's own company row, or null when the page has none (whatever D9). */
    public static function tagOf(?string $pageName): ?string
    {
        $co = self::map()['names'][self::pageKey($pageName)] ?? null;

        return self::valid($co) ? $co : null;
    }

    /** The company of a page id (through BotcakeChat::pageMap), as ofPage(): an unmapped id is null under D9. */
    public static function ofPageId(?string $pageId): ?string
    {
        $hides = self::hidesUnowned();
        if (!$hides && self::map()['names'] === []) return self::default(); // no company rows: no page map read
        $name = BotcakeChat::pageMap()[trim((string) $pageId)] ?? null;
        if ($name === null) return $hides ? null : self::default();

        return self::ofPage($name);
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
     * column), `sender` (a J&T sender column), `key` (a column holding LOWER(TRIM(page)), e.g. page_key).
     *
     * - One company (no row names another company): the query is returned as it is (no SQL added).
     * - Page names and senders match whatever their case and surrounding spaces (spec 368c #2): the column is compared as
     *   LOWER(TRIM(COALESCE(col,''))) with sqlKey() of every recorded spelling.
     * - The default company keeps the rows with a NULL or empty page column (#1).
     * - One active company: the default company has every row but the other companies' pages (as before). Two or more
     *   active (hidesUnowned(), D9): every company, the default too, has only its own pages; a row of an unmapped page
     *   or sender belongs to no company and only the owner's "No company" screen lists it.
     */
    public static function scope($query, string $column, ?string $co = null, string $kind = 'name')
    {
        $co ??= self::current();
        $default = $co === self::default();
        $plain = $kind === 'id' || $kind === 'key';
        $col = $plain ? $column : DB::raw("LOWER(TRIM(COALESCE({$column},'')))");
        if ($default && !self::hidesUnowned()) {
            $foreign = self::matchList($kind, fn (string $c) => $c !== $co);
            if ($foreign === []) return $query;
            if (!$plain) return $query->whereNotIn($col, $foreign); // NULL is '' here: kept

            return $query->where(fn ($q) => $q->whereNotIn($column, $foreign)->orWhereNull($column));
        }
        $own = self::matchList($kind, fn (string $c) => $c === $co, $co);
        if (!$default) return $own === [] ? $query->whereRaw('1 = 0') : $query->whereIn($col, $own);
        if (!$plain) return $query->whereIn($col, [...$own, '']);

        return $query->where(function ($q) use ($column, $own) {
            if ($own !== []) $q->whereIn($column, $own);
            $q->orWhereNull($column)->orWhere($column, '');
        });
    }

    /**
     * The key SQL makes of a page name or sender with LOWER(TRIM(…)): spaces trimmed (only spaces, as SQL TRIM), lower
     * case. Written keys (page_key) and scope() compare with it, so PHP and SQL agree.
     */
    public static function sqlKey(?string $value): string
    {
        return mb_strtolower(trim((string) $value, ' '), 'UTF-8');
    }

    /**
     * @return array<int, string> the values scope() compares for the companies matching $match; for page names, each
     * company's reserved "all pages" page too ($own: the company asked for, listed even before it has a page row)
     */
    private static function matchList(string $kind, callable $match, ?string $own = null): array
    {
        if ($kind === 'id') return self::idsWhere($match);
        if ($kind === 'sender') return self::sendersWhere($match);
        $out = $own !== null ? [self::sqlKey(self::allPage($own))] : [];
        foreach (self::map()['spell'] as $c => $names) {
            if (!$match((string) $c)) continue;
            $out[] = self::sqlKey(self::allPage((string) $c));
            foreach ($names as $n) {
                $out[] = self::sqlKey($n);
                $out[] = self::pageKey($n);
            }
        }

        return array_values(array_unique(array_filter($out, fn ($s) => $s !== '')));
    }

    // ---- Slot for spec 368c amendment 368c-1 (slice 4, J&T waybill tables with a nullable company column) ----
    // The 368a helpers below already fit it: read with scopeHost($q, 'j.company'), write with hostColumns($co, 'company')
    // (NULL = the server's own company, so one company writes and reads exactly as today). A J&T-specific method that
    // slice 4 asks for goes here, after the coordinator forwards it.
    // ---- end of the slot ----

    /**
     * Keeps the rows of $co in a table with a nullable host_scope column (NULL or '' = the server's default company, as
     * JntRows::owns reads it; spec 381).
     */
    public static function scopeHost($query, string $column = 'host_scope', ?string $co = null)
    {
        if ($co === null && self::single()) return $query; // S-368.I: one company, every row is its own; the SQL stays as today
        $co ??= self::current();
        if ($co !== self::default()) return $query->where($column, $co);

        return $query->where(fn ($q) => $q->whereIn($column, [$co, ''])->orWhereNull($column));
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

    /**
     * The host of url($co), lower-case; `localhost` when the default company has no address, else the token. Callers use
     * it as the company's key (fee rates, cache keys, ofHost()), so it is one per company: spec 378, another company
     * whose address is the same host as the server's own company (both served at one address) gets its token.
     */
    public static function host(?string $co = null): string
    {
        $co ??= self::current();
        $host = parse_url(self::url($co), PHP_URL_HOST);
        if (is_string($host) && $host !== '') {
            $host = mb_strtolower($host);
            if ($co !== self::default() && self::bareHost(self::url($co)) === self::bareHost(self::url(self::default()))) return $co;

            return $host;
        }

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

    /**
     * Spec 378: true when two or more companies are active on this server. False with APP_COMPANY_ROWS off (no row read)
     * or with only the default company active: then the spec 378 code paths are today's, unchanged.
     */
    public static function several(): bool
    {
        return config('company.rows') && count(self::active()) >= 2;
    }

    /**
     * Spec 378: the active company whose address (url()) has the request's host, with or without `www.`; null when none,
     * or with one company. Only for the signed Forbeast calls (GatewaySiteController, SiteReadGuard), to choose whose site
     * secret is checked: the host grants nothing, the signature must still match that company's own secret.
     */
    public static function ofRequestHost(\Illuminate\Http\Request $request): ?string
    {
        if (!self::several()) return null;
        $host = mb_strtolower(trim((string) $request->getHost()));
        if (str_starts_with($host, 'www.')) $host = substr($host, 4);
        if ($host === '') return null;
        $found = array_values(array_filter(self::active(), fn (string $co) => self::bareHost(self::url($co)) === $host));

        // Two companies with the same address (APP_URL and another company's url row): none, every secret is tried.
        return count($found) === 1 ? $found[0] : null;
    }

    /**
     * Spec 391: the request's host (lower case) when it is one of this app's: APP_URL's, a company's address or a first
     * address of config company.list, with or without `www.`; else null. Google sign-in only sends its round trip back to
     * such a host.
     */
    public static function ownRequestHost(\Illuminate\Http\Request $request): ?string
    {
        $host = mb_strtolower(trim((string) $request->getHost()));
        if ($host === '') return null;
        $bare = str_starts_with($host, 'www.') ? substr($host, 4) : $host;
        $hosts = [self::bareHost((string) config('app.url'))];
        try {
            array_push($hosts, ...self::siteHosts());
            foreach (self::active() as $co) $hosts[] = self::bareHost(self::url($co));
        } catch (\Throwable) {
            // no company rows on this database: APP_URL's host only
        }

        return in_array($bare, array_filter($hosts), true) ? $host : null;
    }

    /**
     * Spec 391: the companies whose people may sign in with Google at the request's host: the active companies whose
     * address is that host (both, when two are served at one address), else the server's own company. The host only
     * narrows who is looked up: it grants nothing.
     *
     * @return list<string>
     */
    public static function signInCompanies(\Illuminate\Http\Request $request): array
    {
        $host = mb_strtolower(trim((string) $request->getHost()));
        if (str_starts_with($host, 'www.')) $host = substr($host, 4);
        $found = $host === '' ? [] : array_values(array_filter(self::active(), fn (string $co) => self::bareHost(self::url($co)) === $host));

        return $found !== [] ? $found : [self::default()];
    }

    /**
     * Spec 378: the address the callbacks of $co's pages go to (the gateway events webhook, the Botcake chat block): APP_URL
     * for the server's default company, exactly as before; else the company's `url` row, APP_URL when it has none.
     */
    public static function siteUrl(?string $co = null): string
    {
        $co = self::several() ? ($co ?? self::current()) : self::default();
        $url = $co === self::default() ? '' : self::field('url', $co);

        return rtrim($url !== '' ? $url : (string) config('app.url'), '/');
    }

    /** Spec 378: siteUrl() of $page's company. A page with no company (D9) or no page: the current company. */
    public static function siteUrlOf(?string $page): string
    {
        if (!self::several()) return self::siteUrl();

        return self::siteUrl(($page === null ? null : self::ofPage($page)) ?? self::current());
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
    /** @var array<string, string> spec 368d item 4: job id => the inactive company enterJob() refused */
    private static array $refusedJobs = [];

    /**
     * A queued job starts: it runs as the company that dispatched it. Spec 368d item 4: a company that is listed but not
     * active on this server (made inactive after the dispatch) is refused with CompanyInactive. The refusal is kept until
     * leaveJob(), so CompanyJobGuard (the Bus pipe around the job's handle) drops the job once with its log line, also when
     * the caller (the JobProcessing listener, which runs outside the pipe) swallows the throw. leaveJob() restores as before.
     * One company: the default company is always active (no row read with APP_COMPANY_ROWS off).
     */
    public static function enterJob(string $jobId, ?string $co): void
    {
        $valid = self::valid($co);
        self::$jobStack[$jobId] = [self::$context, CompanyConfig::apply($valid ? $co : self::default())];
        self::$context = $valid ? $co : null;
        if ($valid && $co !== self::default() && !self::isActive($co)) {
            self::$refusedJobs[$jobId] = $co;

            throw new CompanyInactive($co);
        }
    }

    /** Spec 368d item 4: throws CompanyInactive when the job running now (the last one entered) was refused by enterJob(). */
    public static function refuseJob(): void
    {
        $last = array_key_last(self::$jobStack);
        if ($last !== null && isset(self::$refusedJobs[$last])) throw new CompanyInactive(self::$refusedJobs[$last]);
    }

    public static function leaveJob(string $jobId): void
    {
        unset(self::$refusedJobs[$jobId]);
        if (!array_key_exists($jobId, self::$jobStack)) return;
        [self::$context, $config] = self::$jobStack[$jobId];
        unset(self::$jobStack[$jobId]);
        CompanyConfig::apply($config);
    }

    /**
     * 404 when the page belongs to another company than the current one. Strict: a shared channel is its tagged company's
     * only here (spec 368m review); the page-level screens that keep rows per company use ensurePageRows().
     */
    public static function ensurePage(?string $pageName): void
    {
        if (self::ofPage($pageName) !== self::current()) abort(404);
    }

    /**
     * Spec 368m: ensurePage() for the screens and writes whose rows carry their company (PageRows, the page settings of a
     * shared channel): a shared channel of the current company passes too.
     */
    public static function ensurePageRows(?string $pageName): void
    {
        if (!self::ownsPageRows($pageName)) abort(404);
    }

    /**
     * Spec 368m: whether $co (default: the current company) may read and write its own page-level rows of $pageName: its
     * page (ofPage), or a shared channel of $co. Only for the host-scoped rows (PageRows, HasPageRows, page settings);
     * every other check stays ofPage() (ensurePage, BelongsToCompanyPage). One company: ofPage() is always the current
     * company, nothing more is read.
     */
    public static function ownsPageRows(?string $pageName, ?string $co = null): bool
    {
        $co ??= self::current();

        return self::ofPage($pageName) === $co || self::sharedChannel($pageName, $co);
    }

    /**
     * Spec 368m, owner's ruling (shared channel names keep the same name in both companies): a page name tagged to a
     * company T (its site/company row) is a shared channel when it is a channel (OrderChannels, 368c-6: the
     * `company.<slug>.orders.channel_prefixes` lists that spec 372 and the 368g G3 check use) in T's list and in the list
     * of $co, another company (no $co: of any other active company). Such a name counts as each of those companies' own
     * page, and its page-level rows are kept per company (host_scope, PageRows). Any other name keeps one owner. One
     * company on the server: false, nothing read.
     */
    public static function sharedChannel(?string $pageName, ?string $co = null): bool
    {
        if (self::single()) return false;
        $tag = self::tagOf($pageName);
        // Review fix 4: each company's list is read once per app (OrderChannels::memoPrefixes), not once per page or row.
        $is = fn (string $c) => \App\Services\OrderEncode\OrderChannels::matches(\App\Services\OrderEncode\OrderChannels::memoPrefixes($c), $pageName);
        if ($tag === null || !$is($tag)) return false;
        foreach ($co !== null ? [$co] : self::active() as $c) {
            if ($c !== $tag && $is((string) $c)) return true;
        }

        return false;
    }
    public static function flush(): void
    {
        self::$memo = null;
        self::$users = [];
        self::$rows = null;
        app()->forgetInstance('order_channels.prefixes'); // spec 368m: OrderChannels::memoPrefixes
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
        self::$refusedJobs = [];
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

    /**
     * The normalised senders of the J&T sender-name mappings whose company $match accepts.
     * - One company (single()): today's rule and SQL: a mapping is the company's of its page.
     * - Otherwise (spec 368d amendment C1, at the merge): a mapping is its own company's, the `host_scope` it was saved
     *   with. Spec 368e item 4: a row with no stamp (NULL) is the server's own company's, whatever its page, as a J&T row
     *   with no stamp is (scopeHost). A moved-in company's mappings must be stamped by the data move (spec 372).
     */
    private static function sendersWhere(callable $match): array
    {
        // single() without its read when no row names another company (one company: today's SQL, in today's order).
        $map = self::map();
        $others = array_filter([...array_values($map['names']), ...array_values($map['users'])], fn ($co) => $co !== self::default());
        if ($others !== [] && !self::single()) return self::mappingSendersWhere($match);
        $names = array_filter($map['names'], fn ($co) => $match($co));
        if ($names === [] || !Schema::hasTable('page_sender_mappings')) return [];
        $out = [];
        foreach (DB::table('page_sender_mappings')->get(['PAGE', 'SENDER_NAME']) as $r) {
            if (isset($names[self::pageKey($r->PAGE)])) $out[] = self::sqlKey($r->SENDER_NAME);
        }

        return array_values(array_unique(array_filter($out, fn ($s) => $s !== '')));
    }

    /** sendersWhere() with two or more companies on the server: each mapping row's own company (see there). */
    private static function mappingSendersWhere(callable $match): array
    {
        if (!Schema::hasTable('page_sender_mappings')) return [];
        $host = Schema::hasColumn('page_sender_mappings', 'host_scope'); // before `migrate`: every row is NULL
        $out = [];
        foreach (DB::table('page_sender_mappings')->get($host ? ['SENDER_NAME', 'host_scope'] : ['SENDER_NAME']) as $r) {
            $co = $host ? mb_strtolower(trim((string) ($r->host_scope ?? ''))) : '';
            if (!self::valid($co)) $co = self::default(); // spec 368e item 4: no stamp = the server's own company
            if ($match($co)) $out[] = self::sqlKey($r->SENDER_NAME);
        }

        return array_values(array_unique(array_filter($out, fn ($s) => $s !== '')));
    }

    public static function pageKey(?string $page): string
    {
        return mb_strtolower(preg_replace('/\s+/u', ' ', trim((string) $page)), 'UTF-8');
    }
}
