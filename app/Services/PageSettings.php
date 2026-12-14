<?php

namespace App\Services;

use App\Models\BotcakeChat;
use App\Models\PageSetting;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;

/**
 * Basa at sulat ng page_settings. Isang ACTIVE row kada page + provider + key: ang bagong value ay pumapalit
 * (ang luma ay active = false + replaced_at, naiiwan bilang history). Ang page ay inihahambing trim at
 * case-insensitive, gaya ng macro_output.PAGE: hinahanap sa mga naitalang baybay nito (spellings()), hindi sa function sa
 * column, para magamit ang index ng page_name.
 */
class PageSettings
{
    /**
     * Mga key na system lang ang sumusulat (hindi tinatanggap mula sa page). Kasama rin ang mga tugma sa
     * DETAIL_PATTERN: ang pangalan ng bawat flow (botcake.flow.<x>.name) at ang body ng shipping template.
     */
    public const SYSTEM_KEYS = ['botcake.token_status', 'botcake.template.shipping.text', 'botcake.test_ok',
        'botcake.flow.shipping.options', 'botcake.field.message.options', 'botcake.chat.key', 'chatbot.active', 'chatbot.flow_id',
        'botcake.setup.check', 'botcake.setup.delivery', 'botcake.mock', 'botcake.mock_latency_ms', 'botcake.mock_error_rate',
        'chatbot.mock_ai', 'chatbot.mock_ai_latency_ms', 'forbeast.token_status', 'forbeast.webhook_secret', 'forbeast.permissions', 'chatbot.auto_switch',
        'incepxionbot.token_status', 'incepxionbot.webhook_secret', 'incepxionbot.permissions', 'chatbot.gateway', 'botcake.chat_block',
        'chatbot.ai_provider', 'chatbot.ai_fallback', 'chatbot.ai_local_model', 'chatbot.ai_local_timeout', 'chatbot.ai_local_concurrency',
        'chatbot.ai_breaker_failures', 'chatbot.ai_breaker_seconds', 'chatbot.ai_local_reasoning_effort', 'facebook.name', 'facebook.name_checked',
        'chatbot.ai_anthropic_model', 'chatbot.ai_deepseek_model', 'chatbot.restricted_until', 'chatbot.restricted_by', 'forbeast.apps', 'incepxionbot.apps',
        'forbeast.comments', 'incepxionbot.comments', 'chatbot.auto_switch_alert', 'site.company'];

    /**
     * Ang chatbot key na mukhang key (api_key, ai_key, …): hindi tinatanggap mula sa page, dahil ang mga key ng AI ay nasa
     * config lang. Ang mga setting ng AI ng page (chatbot.ai_provider, …) ay nasa SYSTEM_KEYS: ang AI control lang ang sumusulat.
     */
    public static function keyLike(string $provider, string $key): bool
    {
        return $provider === 'chatbot' && (bool) preg_match('/(^|_)(api_?)?key$/', $key);
    }

    /**
     * Mga system key na ipinapakita sa loob ng cell ng ibang key (flow ID, template, message field), hindi bilang sariling
     * column: ang pangalan ng flow, ang body ng template, at ang mga kandidato para sa dropdown (JSON na [{id, name}]).
     */
    public const DETAIL_PATTERN = '/^botcake\.flow\.[a-z0-9_]+\.name$|^botcake\.template\.shipping\.text$|^botcake\.(flow\.shipping|field\.message)\.options$/';

    /** Mga key na laging secret. */
    public const SECRET_KEYS = ['botcake.token', 'botcake.chat.key', 'forbeast.token', 'forbeast.webhook_secret', 'incepxionbot.token', 'incepxionbot.webhook_secret'];

    /**
     * Ang mga key na nagkakabit ng page (ID, token, secret, chat key, flow): ang pagbura ng isa ay tahimik na pumuputol sa
     * bot o sa sync, kaya nabubura lang ito nang may kumpirmasyon. Ang sagot ay kung ano ang titigil (para sa tanong), o
     * null para sa ibang key. Ang iisang listahan para sa page settings at sa Connections.
     */
    public static function clearWarning(string $full, bool $secret = false): ?string
    {
        $provider = (string) strstr($full, '.', true);
        $named = [
            'botcake.page_id'  => 'Botcake chats of this page stop reaching the bot here, and Chatblast and the Botcake sync stop for it.',
            'botcake.token'    => 'Botcake sends, tests, Chatblast and the sync stop for this page.',
            'botcake.chat.key' => 'Botcake chats of this page are refused here until the chat block is set up again.',
            'chatbot.flow_id'  => 'The bot of this page has no flow and stops replying.',
        ];
        if (isset($named[$full])) return $named[$full];
        if (str_ends_with($full, '.page_id')) return 'The ' . $provider . ' connection of this page stops.';
        if (str_ends_with($full, '.token') || $secret || in_array($full, self::SECRET_KEYS, true)) return $provider . ' stops working for this page.';

        return null;
    }

    public static function isSystemKey(string $full): bool
    {
        // Ang ack ng isang problema (Chatbot\ProblemAcks): sa banner lang isinusulat, hindi sa page settings.
        return in_array($full, self::SYSTEM_KEYS, true) || self::isDetailKey($full) || str_starts_with($full, 'chatbot.problem_ack.');
    }

    public static function isDetailKey(string $full): bool
    {
        return (bool) preg_match(self::DETAIL_PATTERN, $full);
    }

    public function normPage(?string $page): string
    {
        return preg_replace('/\s+/u', ' ', trim((string) $page));
    }

    public function pageKey(string $page): string
    {
        return mb_strtolower($this->normPage($page), 'UTF-8');
    }

    public function pageQuery(string $page)
    {
        return self::ownRows(PageSetting::whereIn('page_name', $this->spellings([$this->pageKey($page)])), $page);
    }

    /**
     * Spec 368m: the company whose rows of $page are read and written, for a shared channel (Company::sharedChannel: both
     * companies keep the name, each with its own settings; host_scope, NULL = the server's company), or null: every row
     * of the page, as before (one company, a page with one owner, or before the 368m migration).
     */
    private static function hostOf(string $page): ?string
    {
        if (\App\Support\Company::single() || !\App\Support\Company::sharedChannel($page) || !\App\Support\PageRows::hasHost('page_settings')) return null;

        return \App\Support\Company::current();
    }

    /**
     * Spec 368m: $rows (page_settings rows: page_name, provider, key, host_scope) without another company's rows of a shared
     * channel. The company row (site/company) is the name's owner tag: every company reads it. One company, or before the
     * 368m migration: $rows as they are, nothing read. Used by activeRows() and the page settings grid (review fix 5).
     */
    public static function visibleRows(Collection $rows): Collection
    {
        if (\App\Support\Company::single() || !\App\Support\PageRows::hasHost('page_settings')) return $rows;
        $own = (string) (\App\Support\Company::hostValue() ?? '');
        $shared = [];

        return $rows->filter(function ($r) use ($own, &$shared) {
            $pk = mb_strtolower(trim((string) $r->page_name, ' '), 'UTF-8');
            $shared[$pk] ??= \App\Support\Company::sharedChannel((string) $r->page_name);

            return !$shared[$pk] || (string) ($r->host_scope ?? '') === $own || self::isCompanyRow($r);
        });
    }

    /**
     * Spec 381: the rows of $q (a PageSetting query; ordered by id) that are the current company's: its pages, and its own
     * rows of a shared channel (368m). The SQL keeps the company's page names (Company::scope) or the rows stamped with its
     * company (PageRows: host_scope; NULL = the server's own company). Company::ownsPageRows then drops what a NULL stamp
     * can't tell (a page of no company, another company's page), and visibleRows another company's rows of a shared
     * channel. Of the "all pages" rows, the company's own stays. One company: no clause, every row (as before).
     */
    public static function companyRows($q): Collection
    {
        $rows = $q->where(fn ($w) => \App\Support\Company::scope($w, 'page_name')->orWhere(fn ($h) => \App\Support\PageRows::scope($h, 'page_settings')))
            ->orderBy('id')->get();
        if (\App\Support\Company::single()) return $rows;
        $key = fn (string $p) => mb_strtolower(trim($p, ' '), 'UTF-8');
        $allPage = $key(\App\Support\Company::allPage());
        $allPages = array_map($key, \App\Support\Company::allPages());
        $owns = [];

        return self::visibleRows($rows->filter(function ($s) use ($key, $allPage, $allPages, &$owns) {
            $pk = $key((string) $s->page_name);
            if (in_array($pk, $allPages, true)) return $pk === $allPage;

            return $owns[$pk] ??= \App\Support\Company::ownsPageRows((string) $s->page_name);
        }))->values();
    }

    /**
     * Spec 368m review fix 3: whether the current company may change row $s by its id (deactivate, restore): on a shared
     * channel only its own rows (the hostOf() rule), and the company row (site/company) only of its own page. The caller
     * checks the page itself (ensurePage / ensurePageRows). One company: always.
     */
    public static function ownsRow(PageSetting $s): bool
    {
        if (\App\Support\Company::single()) return true;
        if (self::isCompanyRow($s)) return \App\Support\Company::ofPage((string) $s->page_name) === \App\Support\Company::current();
        $co = self::hostOf((string) $s->page_name);

        return $co === null || (string) ($s->host_scope ?? '') === (string) (\App\Support\Company::hostValue($co) ?? '');
    }

    private static function isCompanyRow(object $r): bool
    {
        return $r->provider === \App\Support\Company::PROVIDER && $r->key === \App\Support\Company::KEY;
    }

    /** $query kept to the current company's rows of $page when it is a shared channel (hostOf()). */
    private static function ownRows($query, string $page)
    {
        $co = self::hostOf($page);

        return $co === null ? $query : \App\Support\Company::scopeHost($query, 'host_scope', $co);
    }

    /**
     * Spec 368m: the part of a page's cache and memo keys that names the company: for a shared channel the current
     * company's (Company::cacheSuffix: '' for the server's company, so its keys stay today's), else none.
     */
    private static function viewSuffix(string $page): string
    {
        return \App\Support\Company::sharedChannel($page) ? \App\Support\Company::cacheSuffix() : '';
    }

    /** The memo key of a page: its page key, with viewSuffix(). */
    private function memoKey(string $page): string
    {
        return $this->pageKey($page) . self::viewSuffix($page);
    }

    /**
     * Ang mga value ng page_name na hahanapin (IN) para sa mga page key na ito: ang parehong mga row ng
     * LOWER(TRIM(page_name)) = key, pero nagagamit ang index (page_name, provider, key, active) (spec 333). Binabasa ang mga
     * baybay sa bawat tawag at hindi itinatago: ang page na idinagdag o pinalitan ng pangalan ng ibang proseso ay kita agad.
     * @param array<int, string> $keys gaya ng pageKey()
     * @return array<int, string>
     */
    public function spellings(array $keys): array
    {
        return self::matching(self::storedNames()->pluck('page_name')->all(), $keys);
    }

    /** Ang collation ng page_name sa MySQL: pareho ang malaki at maliit na titik, ang may accent at wala, at ang espasyo sa dulo. */
    private static function collated(): bool
    {
        return in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);
    }

    /**
     * Ang basa ng mga naitalang baybay: ang page_name lang, mula sa index nito. Sa MySQL, ang mga nagsisimula sa espasyo lang:
     * iyon lang ang hindi nakikita ng collation sa "page_name = key".
     */
    private static function storedNames(): \Illuminate\Database\Query\Builder
    {
        return DB::table('page_settings')->select('page_name')->when(self::collated(), fn ($q) => $q->where('page_name', 'like', ' %'))->groupBy('page_name');
    }

    /**
     * Ang mga hahanapin para sa mga key, mula sa mga naitalang baybay. MySQL: ang key mismo, at ang key na may kasindaming
     * espasyo sa harap ng mga naitala. SQLite at Postgres (walang ganoong collation): ang mga baybay na tugma sa PHP.
     * @param array<int, string> $stored
     * @param array<int, int|string> $keys
     * @return array<int, string>
     */
    private static function matching(array $stored, array $keys): array
    {
        $keys = array_map('strval', array_values($keys)); // ang key na puro numero ay text din, hindi numero
        if (!self::collated()) {
            $want = array_flip($keys);

            return array_values(array_filter(array_map('strval', $stored), fn ($name) => isset($want[self::fold($name)])));
        }
        $out = $keys;
        foreach (array_unique(array_map(fn ($name) => strspn((string) $name, ' '), $stored)) as $spaces) {
            if ($spaces > 0) foreach ($keys as $key) $out[] = str_repeat(' ', $spaces) . $key;
        }

        return array_values(array_unique($out, SORT_STRING));
    }

    /**
     * Ang LOWER(TRIM(name)) ng database, sa PHP. Ang TRIM ay espasyo lang. Ang LOWER ng SQLite ay ASCII lang (ang Postgres ay
     * hindi); ang SQLite ay ang database ng tests, kaya ang NBSP nito ay gaya ng sa MySQL: kapareho ng espasyo.
     */
    private static function fold(string $name): string
    {
        return DB::getDriverName() === 'pgsql' ? mb_strtolower(trim($name, ' '), 'UTF-8')
            : rtrim(str_replace("\u{00A0}", ' ', strtolower(trim($name, ' '))), ' ');
    }

    /**
     * Ang mga active na row ng mga page, ayon sa id. Iisang query sa karaniwan: ang mga row sa malamang na baybay (ang
     * ibinigay na pangalan at ang key), at kasama nito (UNION ALL, null ang id) ang basa ng mga naitalang baybay. Kapag may
     * iba pang tugma, isang query pa para sa mga iyon.
     * @param array<int, string> $pages
     * @return Collection<int, object{id: int, provider: string, key: string, value: ?string, is_secret: mixed, page_name: string}>
     */
    private function activeRows(array $pages): Collection
    {
        $cols = ['id', 'provider', 'key', 'value', 'is_secret'];
        // Spec 368m: with two or more companies the row's company is read too (a shared channel keeps the current company's).
        $hosted = !\App\Support\Company::single() && \App\Support\PageRows::hasHost('page_settings');
        if ($hosted) $cols[] = 'host_scope';
        $keys = array_map(fn ($p) => $this->pageKey($p), $pages);
        $likely = self::matching(self::collated() ? [] : array_unique(array_merge(array_map(fn ($p) => $this->normPage($p), $pages), $keys)), $keys);
        $read = fn (array $names) => DB::table('page_settings')->select([...$cols, 'page_name'])->whereIn('page_name', $names)->where('active', true);

        $names = self::storedNames()->select([...array_map(fn ($c) => DB::raw('null as ' . DB::getQueryGrammar()->wrap($c)), $cols), 'page_name']);
        [$stored, $rows] = $read($likely)->unionAll($names)->get()->partition(fn ($r) => $r->id === null);
        $more = array_values(array_diff(self::matching($stored->pluck('page_name')->all(), $keys), $likely));
        if ($more) $rows = $rows->concat($read($more)->get());
        if ($hosted) $rows = self::visibleRows($rows);

        return $rows->sortBy(fn ($r) => (int) $r->id)->values();
    }

    /** Isang row sa map ng page: [value gaya ng nasa table, is_secret, row id]. */
    private static function cell(object $r): array
    {
        return [$r->value, (bool) $r->is_secret, (int) $r->id];
    }

    /** Ang agwat ng mga subok sa lock na hawak ng iba (millisecond). */
    private const LOCK_STEP = 50;
    /** Ang lock ng nagpupuno ng cache ng page: ang buhay nito, at ang pinakamatagal na hintay sa resulta nito (segundo). */
    private const FILL_SECONDS = 5;
    private const FILL_WAIT = 2;
    /** Ang lock ng manunulat ng isang page at key: ang buhay nito, at ang pinakamatagal na hintay dito (segundo). */
    private const WRITE_SECONDS = 10;
    private const WRITE_WAIT = 5;

    /**
     * Kunin ang lock, nang hanggang $wait segundo. Ang null ay walang lock at tuloy pa rin ang tumawag: hindi binitawan ng iba,
     * pumalya ang lock store (iniuulat lang), o may sagot na ang $done, na tinatanong pagkatapos ng bawat subok. May $done at
     * nakuha ang lock: ibinabalik pa rin ang lock. Ang totoong orasan at ang bilang ng tulog ang hangganan, hindi ang now().
     */
    private static function take(string $name, int $seconds, int $wait, ?\Closure $done = null): ?Lock
    {
        $until = microtime(true) + $wait;
        for ($slept = 0; ; $slept += self::LOCK_STEP) {
            $lock = null;
            $busy = false;
            try {
                $lock = Cache::lock($name, $seconds);
                if (!$lock->get()) [$lock, $busy] = [null, true];
            } catch (\Throwable $e) {
                report($e);
                $lock = null;
            }
            try {
                if (($done !== null && $done()) || !$busy) return $lock;
            } catch (\Throwable $e) {
                self::release($lock);
                throw $e;
            }
            if ($slept + self::LOCK_STEP > $wait * 1000 || microtime(true) + self::LOCK_STEP / 1000 > $until) return null;
            Sleep::for(self::LOCK_STEP)->milliseconds();
        }
    }

    /** Bitawan ang lock. Ang palya ay iniuulat lang: matatapos ito sa sarili nitong buhay. */
    private static function release(?Lock $lock): void
    {
        try {
            $lock?->release();
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * Isang manunulat kada page, provider at key (spec 333): ang lock ay hawak mula bago basahin ang kasalukuyang row
     * hanggang pagkatapos ng commit, kaya ang pangalawa ay nakikita na ang isinulat ng una, kahit bago pa lang ang page o
     * ang key. Kapag hindi nakuha ang lock, o may bukas nang transaction (doon ay walang naghihintay habang may hawak na
     * row), ang row at gap lock ng MySQL sa binabasa ng set() ang pumipigil sa pangalawang active na row.
     */
    private function oneWriter(string $page, string $provider, string $key, \Closure $write): array
    {
        $lock = DB::transactionLevel() > 0 ? null
            : self::take('page-settings:write:' . sha1(implode("\0", [$this->pageKey($page), $provider, $key])), self::WRITE_SECONDS, self::WRITE_WAIT);
        try {
            // Bago ang transaction: ang unang karaniwang basa sa loob nito ang nagtatakda ng nakikita nito (MySQL), at dapat
            // itong pagkatapos ng hintay sa lock ng row.
            return $write($this->spellings([$this->pageKey($page)]));
        } finally {
            self::release($lock);
        }
    }

    /**
     * Ang mali sa input, o null kapag tama. Ang mga kilalang key ay may sariling rule; ang iba ay malayang text.
     * @return array<string, string>|null field => mensahe
     */
    public function validate(string $page, string $provider, string $key, ?string $value, bool $system = false): ?array
    {
        $provider = strtolower(trim($provider));
        $key      = strtolower(trim($key));
        $value    = trim((string) $value);
        $full     = $provider . '.' . $key;

        if ($this->normPage($page) === '') return ['page_name' => 'The page is required.'];
        // Ang "_all" ay ang mga pangalan ng Setup box (ChatblastSetupCheck), hindi page: isinusulat lang ng Setup box.
        if (!$system && in_array($this->pageKey($page), \App\Support\Company::allPages(), true)) return ['page_name' => '"' . \App\Support\Company::allPage() . '" is reserved for the Setup box.'];
        if (mb_strlen($this->normPage($page)) > 255) return ['page_name' => 'Page: 255 characters at most.'];
        if (!preg_match('/^[a-z0-9_]{1,50}$/', $provider)) return ['provider' => 'Provider: lowercase letters, digits and _ only.'];
        // Ang key ng analyst (rts_pct:<item>) ay may pangalan ng item sa dulo, kaya system lang at hindi sa karaniwang key rule.
        $analyst = $system && AnalystRts::isKey($provider, $key);
        if (strlen($key) > 100 || (!$analyst && !preg_match('/^[a-z0-9_]+(\.[a-z0-9_]+)*$/', $key))) {
            return ['key' => 'Key: lowercase letters, digits, _ and . only (e.g. flow.on_delivery).'];
        }

        // Ang mga ad group ay sa Ad groups ng page sa /chatbot/pages lang (Chatbot\AdGroups: pangalan, ad na iisa ang group).
        if (!$system && $provider === Chatbot\AdGroups::PROVIDER) return ['provider' => 'Ad groups are set in the page\'s Ad groups on /chatbot/pages.'];
        if (!$system && self::keyLike($provider, $key)) return ['key' => 'Keys are set on the server, not here.'];
        if (!$system && self::isSystemKey($full)) {
            return ['value' => $full . ' is written by the system (Test token / sync), not here.'];
        }

        // Order encode (spec 130): tatlong key lang, at tama ang value.
        if ($provider === OrderEncode\Settings::PROVIDER) {
            if (!in_array($key, OrderEncode\Settings::KEYS, true)) return ['key' => 'order_encode takes only: ' . implode(', ', OrderEncode\Settings::KEYS) . '.'];
            if ($key === 'mode' && !in_array(strtolower($value), OrderEncode\Settings::MODES, true)) return ['value' => 'order_encode.mode is off, shadow or live.'];
            if ($key !== 'mode' && Chatbot\FlowGraph::spreadsheetId($value) === null) return ['value' => 'order_encode.' . $key . ' takes a Google Sheets link or ID.'];
        }

        // Spec 314: ang confirmation call ng TeleSMS kada page; iisang key, on o off (walang setting = off).
        if ($provider === OrderEncode\TelesmsOrders::PROVIDER) {
            if ($key !== OrderEncode\TelesmsOrders::KEY) return ['key' => 'telesms takes only: ' . OrderEncode\TelesmsOrders::KEY . '.'];
            if (!in_array(strtolower($value), ['on', 'off'], true)) return ['value' => 'telesms.order_calls is on or off.'];
        }

        $digits = $full === 'botcake.page_id'
            || preg_match('/^botcake\.(flow|field)\.[a-z0-9_]+$/', $full);

        if ($digits && !preg_match('/^\d+$/', $value)) {
            return ['value' => $full . ' takes digits only (no spaces, slashes or letters).'];
        }
        if ($value === '') return ['value' => 'The value is required.'];

        return null;
    }

    /**
     * Isulat ang value. Parehong value ng active → walang bago. $source: ang sumulat mula sa labas ng Likha (walang user
     * id), hal. ang X-Forbeast-User ng page values API.
     * @return array{status:string, setting:PageSetting} status = created|replaced|unchanged
     */
    public function set(string $page, string $provider, string $key, string $value, bool $secret = false, ?int $userId = null, bool $system = false, ?string $source = null): array
    {
        $errors = $this->validate($page, $provider, $key, $value, $system);
        if ($errors) throw new \InvalidArgumentException(reset($errors));

        $provider = strtolower(trim($provider));
        $key      = strtolower(trim($key));
        $value    = trim($value);
        $secret   = $secret || in_array($provider . '.' . $key, self::SECRET_KEYS, true);

        $res = $this->oneWriter($page, $provider, $key, fn (array $names) => DB::transaction(function () use ($names, $page, $provider, $key, $value, $secret, $userId, $source) {
            // Spec 368m: a shared channel's own rows of the current company only, and its company on the new row. Read once,
            // before any write (a write of a page id or company row resets the company map). The page's company row itself
            // (site/company) is the name's owner tag, read by Company for every company: never kept per company.
            $companyRow = $provider === \App\Support\Company::PROVIDER && $key === \App\Support\Company::KEY;
            $host = $companyRow ? null : self::hostOf($page);
            // Re-review fix 1: with two or more companies (and the column) every other row carries its company, not only
            // while the name is shared, so a name that becomes shared later keeps each company's rows apart. The company:
            // hostOf() on a shared channel, else the page's company (tagOf), else the current one. One company: nothing.
            $stamp = $companyRow || \App\Support\Company::single() || !\App\Support\PageRows::hasHost('page_settings') ? []
                : \App\Support\Company::hostColumns($host ?? \App\Support\Company::tagOf($page) ?? \App\Support\Company::current());
            $current = ($host === null ? PageSetting::whereIn('page_name', $names) : \App\Support\Company::scopeHost(PageSetting::whereIn('page_name', $names), 'host_scope', $host))
                ->where('provider', $provider)->where('key', $key)
                ->where('active', true)->lockForUpdate()->orderByDesc('id')->get();

            $head = $current->first();
            if ($head && $current->count() === 1 && $head->is_secret === $secret && $head->plainValue() === $value) {
                return ['status' => 'unchanged', 'setting' => $head];
            }

            foreach ($current as $old) {
                $old->update(['active' => false, 'replaced_at' => now()]);
            }

            // Ang unang naitalang baybay ng page ang ginagamit, para iisa ang pangalan sa listahan.
            // Ang MIN(id) muna (mula sa index ng page), hindi ORDER BY id LIMIT 1, na maaaring maging basa ng buong table ayon sa id.
            $first = PageSetting::whereIn('page_name', $names)->min('id');
            $name = $first === null ? $this->normPage($page) : PageSetting::whereKey($first)->value('page_name');

            $setting = PageSetting::create([
                'page_name'  => $name,
                'provider'   => $provider,
                'key'        => $key,
                'value'      => $secret ? Crypt::encryptString($value) : $value,
                'is_secret'  => $secret,
                'active'     => true,
                'created_by' => $userId,
            ] + ($source !== null && \Illuminate\Support\Facades\Schema::hasColumn('page_settings', 'source') ? ['source' => $source] : [])
              + $stamp);

            // Walang value sa log: sino, kailan at aling key lang.
            $status = $current->isEmpty() ? 'created' : 'replaced';
            Log::info('PageSettings: ' . $status, [
                'page' => $name, 'key' => $provider . '.' . $key, 'setting_id' => $setting->id, 'by' => $userId,
            ]);

            // Ang naka-cache ng /api/botcake/chat (page_id => page, mga hash ng chat.key): binubura ngayon at pagkatapos ng commit.
            if ($provider === 'botcake' && in_array($key, ['page_id', 'chat.key'], true)) $this->forgetChatPageMap();
            // Ang listahan ng mock page (BotcakeMock): binubura kapag nagbago ang flag, ang page_id o ang bagal at error.
            if (($provider === 'botcake' && in_array($key, BotcakeMock::KEYS, true)) || ($provider === 'chatbot' && in_array($key, BotcakeMock::AI_KEYS, true))) {
                BotcakeMock::forget();
                DB::afterCommit(fn () => BotcakeMock::forget());
            }

            return ['status' => $status, 'setting' => $setting];
        }));
        // Spec 316: ang cache ng pangalang ibinigay ay binubura rin, at pati sa "unchanged" (walang sulat, walang saved event):
        // ang model ay ang naitalang baybay lang ang binubura, at ang ulit na set ay laging nagpapagaling ng lumang cache.
        self::forget($page);
        // Pagkatapos ng commit: ang Ready ng page (ChatblastReady) ay kinukuwenta ulit sa susunod na tanong.
        if ($res['status'] !== 'unchanged' && ChatblastReady::watches($provider, $key)) ChatblastReady::forget($this->pageKey($page));

        return $res;
    }

    private function forgetChatPageMap(): void
    {
        BotcakeChat::forgetPageMap();
        DB::afterCommit(fn () => BotcakeChat::forgetPageMap());
    }

    public function deactivate(PageSetting $setting, ?int $userId = null, ?string $source = null): void
    {
        if (!$setting->active) return;

        // Ang nag-clear ay itinatala (replaced_by, o replaced_source mula sa labas ng Likha) para sa Changes; ang walang user ay null.
        $setting->update(['active' => false, 'replaced_at' => now()] + ($userId && \Illuminate\Support\Facades\Schema::hasColumn('page_settings', 'replaced_by') ? ['replaced_by' => $userId] : [])
            + ($source !== null && \Illuminate\Support\Facades\Schema::hasColumn('page_settings', 'replaced_source') ? ['replaced_source' => $source] : []));
        if (ChatblastReady::watches($setting->provider, $setting->key)) ChatblastReady::forget($this->pageKey($setting->page_name));
        if ($setting->provider === 'botcake' && in_array($setting->key, ['page_id', 'chat.key'], true)) $this->forgetChatPageMap();
        if ($setting->provider === 'botcake' && in_array($setting->key, BotcakeMock::KEYS, true)) BotcakeMock::forget();
        Log::info('PageSettings: deactivated', [
            'page' => $setting->page_name, 'key' => $setting->fullKey(), 'setting_id' => $setting->id, 'by' => $userId,
        ]);
    }

    public function get(string $page, string $provider, string $key): ?string
    {
        $row = $this->map($page)[strtolower($provider) . '.' . strtolower($key)] ?? null;

        return $row === null ? null : self::plain($row);
    }

    /**
     * Lahat ng active na setting ng page para sa isang provider, ayon sa id (ang pinakabago ang masusunod sa parehong
     * key), mula sa parehong cache ng get(). @return array<string, string> key => plain value
     */
    public function all(string $page, string $provider): array
    {
        return array_map(fn (array $r) => $r['value'], $this->allWithIds($page, $provider));
    }

    /**
     * Gaya ng all(), kasama ang id ng page_settings row (ang version ng botfield sa Results).
     * @return array<string, array{value: string, id: int}> key => plain value at row id
     */
    public function allWithIds(string $page, string $provider): array
    {
        $out = [];
        $prefix = strtolower($provider) . '.';
        foreach ($this->map($page) as $full => $row) {
            if (str_starts_with($full, $prefix)) $out[substr($full, strlen($prefix))] = ['value' => (string) self::plain($row), 'id' => (int) $row[2]];
        }

        return $out;
    }

    /** Ilang segundo naka-cache ang settings ng isang page, at ilang segundo ang memo sa loob ng isang proseso. */
    public const CACHE_TTL = 600;
    public const MEMO_TTL = 2;
    /** Ang buhay ng generation ng page (spec 316): mas mahaba nang malayo sa CACHE_TTL. */
    public const GEN_TTL = 86400;

    /** @var array<string, array{0: float, 1: array<string, array{0: ?string, 1: bool, 2: int}>}> page key => [nabasa noong, map] */
    private array $memo = [];

    /**
     * Ang kopya ng settings habang may bukas na snapshot() (spec 337): walang edad, kaya pareho ang nababasa hanggang matapos
     * ito. $snapshots: ilan ang bukas (nested); $level: ang transaction level nang buksan ang pinakalabas.
     * @var array<string, array<string, array{0: ?string, 1: bool, 2: int}>> page key => map
     */
    private array $kept = [];
    private int $snapshots = 0;
    private int $level = 0;
    /** @var array<string, mixed> ang sagot ng once() habang may snapshot */
    private array $once = [];

    /**
     * Patakbuhin ang $work na may iisang kopya ng settings (spec 337), gaano man ito katagal: pagkatapos ng preload(), ang
     * get(), all() at allWithIds() ng mga page na iyon ay walang basa ng cache, query o hintay sa lock. Ang page na hindi
     * nakita ng preload() ay binabasa nang isang beses sa kasalukuyang paraan, saka nananatili. Ang forget() (bawat sulat)
     * ay nagtatanggal pa rin ng page. Sa request na ito lang (scoped ang PageSettings), at natatapos kahit may exception.
     */
    public function snapshot(\Closure $work): mixed
    {
        // Ang memo na nabasa bago nito ay hindi kasama sa kopya.
        if ($this->snapshots++ === 0) [$this->memo, $this->kept, $this->once, $this->level] = [[], [], [], DB::transactionLevel()];
        try {
            return $work();
        } finally {
            if (--$this->snapshots === 0) [$this->kept, $this->once] = [[], []];
        }
    }

    /** Ang sagot ng $read, isang beses lang sa loob ng snapshot() hanggang sa susunod na forget(); sa labas nito, laging bago. */
    public function once(string $key, \Closure $read): mixed
    {
        if (!$this->keeps()) return $read();
        if (!array_key_exists($key, $this->once)) $this->once[$key] = $read();

        return $this->once[$key];
    }

    /** May snapshot, at wala sa transaction na binuksan pagkatapos nito: ang nabasa roon ay maaaring ma-rollback. */
    private function keeps(): bool
    {
        return $this->snapshots > 0 && DB::transactionLevel() <= $this->level;
    }

    /**
     * Ang cache ng page: {g: generation, m: map}. v3 (spec 316): may generation na ang laman; ang v2 (map lang) ay hindi na
     * binabasa.
     */
    public static function cacheKey(string $page): string
    {
        return 'page-settings:v3:' . sha1((new self)->pageKey($page)) . self::viewSuffix($page);
    }

    /**
     * Ang generation ng page (spec 316): tumataas sa bawat sulat, pagkatapos ng commit. Ang map na binasa bago ang sulat ay
     * may lumang generation, kaya hindi na ito tinatanggap kahit mailagay pa sa cache pagkatapos ng forget() (ang sabay na
     * pagbasa at sulat: ang "Supply Corner" na null pagkatapos ng set).
     */
    public static function genKey(string $page): string
    {
        // Spec 368m: one generation per page for every company (a write makes every company's map of it stale).
        return 'page-settings:gen:' . sha1((new self)->pageKey($page));
    }

    /**
     * Ang mga active na setting ng page: provider.key => [value gaya ng nasa table (ang secret ay naka-encrypt pa rin, at
     * sa memory lang binubuksan), is_secret, row id], ayon sa id. Mula sa memo (hanggang MEMO_TTL), saka sa cache (ang map at
     * ang generation sa iisang Cache::many), saka sa isang query, na ginagawa ng iisang proseso kada page (fill(), spec 333;
     * sa loob ng bukas na transaction ay walang hintay). Ang cache ay tinatanggap lang kapag pareho ang generation;
     * ang bagong map ay inilalagay sa generation na nabasa BAGO ang query, at hindi kailanman mula sa loob ng bukas na
     * transaction (ang snapshot nito ay maaaring mas luma sa commit ng ibang sulat): memo lang doon.
     * @return array<string, array{0: ?string, 1: bool, 2: int}>
     */
    private function map(string $page): array
    {
        $pk = $this->memoKey($page); // spec 368m: per company for a shared channel
        if (isset($this->kept[$pk])) return $this->kept[$pk];
        $hit = $this->memo[$pk] ?? null;
        if ($hit !== null && microtime(true) - $hit[0] < self::MEMO_TTL) return $hit[1];

        [$map] = self::cached($page);
        $keep = true;
        if ($map === null) [$map, $keep] = DB::transactionLevel() > 0 ? [$this->read($page), true] : $this->fill($page);
        if ($keep) $this->memo[$pk] = [microtime(true), $map];
        if ($this->keeps()) $this->kept[$pk] = $map;

        return $map;
    }

    /** @return array{0: ?array, 1: int} ang naka-cache na map (null kapag wala o iba ang generation) at ang generation ngayon */
    private static function cached(string $page): array
    {
        $got = Cache::many([self::cacheKey($page), self::genKey($page)]);
        $gen = (int) ($got[self::genKey($page)] ?? 0);

        return [self::entry($got[self::cacheKey($page)] ?? null, $gen), $gen];
    }

    /** Ang map ng page mula sa database. */
    private function read(string $page): array
    {
        $map = [];
        foreach ($this->activeRows([$page]) as $r) $map[strtolower($r->provider) . '.' . strtolower($r->key)] = self::cell($r);

        return $map;
    }

    /**
     * Walang naka-cache na map: ang may hawak ng lock ng page ang nagbabasa at naglalagay, at ang iba ay kumukuha ng resulta
     * nito. Hanggang FILL_WAIT segundo ang hintay; pagkatapos nito (patay o mabagal ang may hawak), o kapag pumalya ang lock
     * store, sariling basa. Ang cache ay tinitingnan ulit pagkatapos ng bawat subok sa lock: maaaring tapos na ang iba, at ang
     * generation doon ang nabasa bago ang query. Kapag may sulat habang nagbabasa (iba na ang generation), ang nabasa ay sagot
     * lang ng tawag na ito, na nauna sa sulat: wala sa cache at wala sa memo.
     * @return array{0: array, 1: bool} ang map, at kung puwede ito sa memo
     */
    private function fill(string $page): array
    {
        $map = null;
        $gen = 0;
        $lock = self::take('page-settings:fill:' . sha1($this->pageKey($page)), self::FILL_SECONDS, self::FILL_WAIT, function () use ($page, &$map, &$gen) {
            [$map, $gen] = self::cached($page);

            return $map !== null;
        });
        try {
            if ($map !== null) return [$map, true];
            $map = $this->read($page);
            if ((int) Cache::get(self::genKey($page)) !== $gen) return [$map, false];
            Cache::put(self::cacheKey($page), ['g' => $gen, 'm' => $map], self::CACHE_TTL);

            return [$map, true];
        } finally {
            self::release($lock);
        }
    }

    /** Ang map ng naka-cache na laman, o null kapag wala o iba ang generation. */
    private static function entry(mixed $cached, int $gen): ?array
    {
        return is_array($cached) && ($cached['g'] ?? null) === $gen && is_array($cached['m'] ?? null) ? $cached['m'] : null;
    }

    /**
     * Ang settings ng maraming page nang sabay, para sa listahan na nagbabasa ng get() kada page (hal. /chatbot/data):
     * isang basa sa cache para sa lahat (ang map at ang generation ng bawat page), at isang query para sa mga wala pa roon,
     * sa parehong laman ng map(). Ang page na walang nakitang row sa iisang query ay iniiwan sa map() (ang sariling query
     * nito), para walang page na mukhang walang settings dahil lang sa ibang pagkakasulat ng pangalan. Ang nabasa sa query ay
     * sa memo lang (ang request na ito), hindi sa cache, kaya walang lock: ang set() na pumasok habang binabasa ang lahat ng
     * page ay hindi dapat matakpan ng lumang map nang 10 minuto.
     * @param array<int, string> $pages
     */
    public function preload(array $pages): void
    {
        $byKey = [];
        $gens = [];
        $names = [];
        foreach ($pages as $p) {
            if (isset($this->kept[$this->memoKey($p)])) continue; // nasa kopya na ng snapshot
            $byKey[self::cacheKey($p)] = $this->pageKey($p);
            $gens[self::cacheKey($p)] = self::genKey($p);
            $names[self::cacheKey($p)] ??= (string) $p;
        }
        if (!$byKey) return;
        $now = microtime(true);
        $missing = [];
        $got = Cache::many(array_merge(array_keys($byKey), array_values($gens)));
        foreach ($byKey as $ck => $pk) {
            $map = self::entry($got[$ck] ?? null, (int) ($got[$gens[$ck]] ?? 0));
            if ($map !== null) $this->loaded($pk . self::viewSuffix($pk), $map, $now);
            else $missing[$pk] = $names[$ck];
        }
        if (!$missing) return;

        $maps = [];
        foreach (array_chunk(array_values($missing), 500) as $chunk) {
            foreach ($this->activeRows($chunk) as $r) {
                $pk = mb_strtolower(trim((string) $r->page_name, ' '), 'UTF-8');
                if (isset($missing[$pk])) $maps[$pk][strtolower($r->provider) . '.' . strtolower($r->key)] = self::cell($r);
            }
        }
        foreach ($maps as $pk => $map) $this->loaded((string) $pk . self::viewSuffix((string) $pk), $map, $now);
    }

    private function loaded(string $pk, array $map, float $now): void
    {
        $this->memo[$pk] = [$now, $map];
        if ($this->keeps()) $this->kept[$pk] = $map;
    }

    /** @param array{0: ?string, 1: bool, 2: int} $row */
    private static function plain(array $row): ?string
    {
        $s = new PageSetting();
        $s->value = $row[0];
        $s->is_secret = $row[1];

        return $s->plainValue();
    }

    /**
     * Burahin ang naka-cache na settings ng page: ang generation ay tumataas (ngayon at pagkatapos ng commit) at ang map ay
     * binubura, kaya ang map na binasa bago ang sulat ay hindi na tinatanggap kahit mailagay pa ito pagkatapos nito.
     */
    public static function forget(string $page): void
    {
        $key = 'page-settings:v3:' . sha1((new self)->pageKey($page));
        $gen = self::genKey($page);
        $bump = function () use ($key, $gen) {
            // add muna: ang increment ng database store ay walang ginagawa sa wala pang key.
            Cache::add($gen, 0, self::GEN_TTL);
            Cache::increment($gen);
            Cache::forget($key);
        };
        $bump();
        DB::afterCommit($bump);
        if (app()->resolved(self::class)) {
            $now = app(self::class);
            $pk = $now->pageKey($page);
            // Spec 368m: a shared channel's map of another company (memo key "<page key>:<company>") goes too; its cache
            // entry is stale through the page's one generation, so nothing about the companies is read here.
            foreach ([...array_keys($now->memo), ...array_keys($now->kept)] as $k) {
                if ($k === $pk || str_starts_with((string) $k, $pk . ':')) unset($now->memo[$k], $now->kept[$k]);
            }
            $now->once = [];
        }
    }
    /**
     * Mga page na may active na lahat ng key na ito (pangalan gaya ng naitala). Spec 381 L16: the pages of $co (default:
     * the current company); with one company, every page as before.
     * @return array<int, string>
     */
    public function pagesWith(string $provider, array $keys, ?string $co = null): array
    {
        $keys = array_values(array_unique($keys));

        return $this->withAll(\App\Support\Company::scope(PageSetting::where('provider', $provider)->whereIn('key', $keys)->where('active', true)
            ->whereNotIn('page_name', \App\Support\Company::allPages()), 'page_name', $co)->orderBy('id')->get(['page_name', 'key']), $keys);
    }

    /**
     * Global by design (spec 381 L16): pagesWith() over every company, for the server-wide commands and jobs that work
     * each page as its own company (Botcake checks, the content check, the daily promo run, the hourly customer sync).
     * Never shown as one company's list.
     * @return array<int, string>
     */
    public function allCompaniesPagesWith(string $provider, array $keys): array
    {
        $keys = array_values(array_unique($keys));

        return $this->withAll(PageSetting::where('provider', $provider)->whereIn('key', $keys)->where('active', true)
            ->whereNotIn('page_name', \App\Support\Company::allPages())->orderBy('id')->get(['page_name', 'key']), $keys);
    }

    /** @return array<int, string> the names of the pages that have every key of $keys among $rows */
    private function withAll(\Illuminate\Support\Collection $rows, array $keys): array
    {
        return $rows->groupBy(fn ($r) => $this->pageKey($r->page_name))
            ->filter(fn ($g) => $g->pluck('key')->unique()->count() === count($keys))
            ->map(fn ($g) => $g->first()->page_name)
            ->sort()->values()->all();
    }
}
