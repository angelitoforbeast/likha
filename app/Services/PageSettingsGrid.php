<?php

namespace App\Services;

use App\Models\BotcakePsid;
use App\Models\BotcakePsidImportRun;
use App\Models\PageSetting;
use App\Models\User;
use App\Services\Chatbot\ImageFlow;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Ang /page-settings bilang grid na parang Google Sheet: isang row kada page, isang column kada provider + key.
 * Ang storage ay Page | Key | Value pa rin (page_settings); dito lang ito inaayos bilang grid. Ilang query lang
 * kahit ilang page o key (settings, user names, huling sync), walang query kada cell. Ang bilang ng customers ay wala sa
 * grid, sa poll at sa plano ng Sync lahat (spec 341): mabagal ito, kaya may sariling request (customers()).
 * Ang secret ay hindi kailanman lumalabas: displayValue() lang (•••• + huling 4).
 */
class PageSettingsGrid
{
    /** Mga kilalang column, sa ganitong ayos, laging nakikita kahit wala pang value (para mapunan ng owner). */
    public const KNOWN = [
        'botcake.page_id'          => 'Botcake ID',
        'botcake.token'            => 'Botcake token',
        'botcake.flow.shipping'    => 'Shipping flow ID',
        'botcake.flow.on_delivery' => 'Delivering flow ID',
        'botcake.flow.in_transit'  => 'In transit flow ID',
        'botcake.flow.broadcast'   => 'Broadcast flow ID',
        'botcake.template.shipping' => 'Shipping template',
        'botcake.field.message'    => 'Message field ID',
        'botcake.test_psid'        => 'Test PSID',
        'botcake.test_ok'          => 'Test send', // system: huling matagumpay na Send test (ChatblastReady)
        'botcake.token_status'     => 'Token status',
        'forbeast.token'           => 'Forbeast token',
        'forbeast.token_status'    => 'Forbeast status', // system: ang Test ng Forbeast token (ForbeastPageSetup)
        'telesms.order_calls'      => 'TeleSMS order calls', // spec 314: on/off ang confirmation call ng bagong order; walang laman = off
    ];

    /**
     * Spec 412 (amendment 412-2): for an Appointments company the grid hides the columns that only orders use:
     * - the Chatblast shipping setup (shipping, delivering and in-transit flows, the shipping template, the message field
     *   the shipping message is written to, and the test PSID and test send of that flow): they send J&T order updates;
     * - order_encode.* (the sheet and macro encode of orders) and telesms.* (the confirmation call of a new order);
     * - the order botfields of the page (chatbot.price, quantity, item name in the J&T dashboard, shop details, the order
     *   forms and the after-order sequence).
     * The page, Botcake ID and token, the Forbeast token, the broadcast flow and every other chatbot key (flow, AI,
     * replies) stay. Orders companies see the grid as before.
     */
    public const ORDERS_ONLY = ['botcake.flow.shipping', 'botcake.flow.on_delivery', 'botcake.flow.in_transit', 'botcake.template.shipping',
        'botcake.field.message', 'botcake.test_psid', 'botcake.test_ok'];
    public const ORDERS_ONLY_PROVIDERS = ['order_encode', 'telesms'];
    private const ORDERS_ONLY_CHATBOT = '/^chatbot\.(price|quantity|item_name_in_jnt_dashboard|shop_details|fill_up_form|loop_3_form|after_order_(img_)?\d+)$/';

    /** Spec 412 (amendment 412-2): the booking columns of an Appointments company (page settings rows, provider booking). */
    public const BOOKING = [
        'booking.enabled' => 'Booking on/off', 'booking.slot_step' => 'Slot step (minutes)', 'booking.horizon_days' => 'Book ahead (days)',
        'booking.min_notice_min' => 'Minimum notice (minutes)', 'booking.reminder_lead_min' => 'Reminder before (minutes)',
    ];

    /** A column only orders use (hidden for an Appointments company). */
    public static function ordersOnly(string $key): bool
    {
        return in_array($key, self::ORDERS_ONLY, true) || in_array(strstr($key, '.', true), self::ORDERS_ONLY_PROVIDERS, true) || (bool) preg_match(self::ORDERS_ONLY_CHATBOT, $key);
    }

    /** Ang resulta ng setup check at ng delivered check: nasa Check column (mula sa cells ng row), hindi sariling column. */
    public const CHECK_CELLS = ['botcake.setup.check', 'botcake.setup.delivery'];

    public function __construct(private PageSettings $settings, private BotcakeCustomerSync $sync, private BotcakeSyncAll $syncAll)
    {
    }

    /** Ilang segundo naka-cache ang bilang ng orders kada page (mabigat na query; hindi ito pinapatakbo ng poll). */
    public const ORDER_COUNT_TTL = 600;

    /**
     * Ang buong grid: columns, rows at ang oras na gagamitin sa susunod na poll. Rows = mga page na may order sa huling
     * N araw (pinakamaraming order muna), saka ang mga page na may settings pero walang order sa window (ayon sa pangalan).
     */
    public function build(): array
    {
        $now    = $this->now();
        // Ang "_all" (ang mga pangalan ng Setup box) ay hindi page: wala sa grid; ang mga pangalan ay para sa Setup box.
        // Spec 368m review fix 5: another company's rows of a shared channel are neither shown nor acted on (PageSettings::visibleRows).
        // Spec 381 L9: the viewer's company's rows only (PageRows::settings).
        [$all, $active] = \App\Support\PageRows::settings(PageSetting::where('active', true)->whereNotIn('provider', [\App\Services\AnalystRts::PROVIDER, \App\Services\Chatbot\AdGroups::PROVIDER]))
            ->partition(fn ($s) => in_array($this->settings->pageKey($s->page_name), \App\Support\Company::allPages(), true));
        $active = $active->values();
        $names  = $this->userNames($active);
        $checked = $this->imageChecks($active);

        $rows = [];
        foreach ($active as $s) {
            $pk = $this->settings->pageKey($s->page_name);
            $rows[$pk] ??= ['key' => $pk, 'name' => $this->settings->normPage($s->page_name), 'cells' => []];
            $rows[$pk]['cells'][$s->fullKey()] = $this->cell($s, $names, $checked);
        }

        // Ang page na may order pero walang settings: walang lamang cells, gaya ng row mula sa "+ Page".
        $orders = $this->orderCounts();
        // Spec 368e merge (E1 open question 4): a name whose only setting is its company row (a channel or sheet-only name
        // that company:tag-own tagged) is not a row of its own; it shows when it has orders, as before. It stays tagged.
        $companyCell = \App\Support\Company::PROVIDER . '.' . \App\Support\Company::KEY;
        foreach ($rows as $pk => $row) {
            if (array_keys($row['cells']) === [$companyCell] && !isset($orders[$pk])) unset($rows[$pk]);
        }
        foreach ($orders as $pk => $o) {
            $rows[$pk] ??= ['key' => $pk, 'name' => $o['name'], 'cells' => []];
        }

        $info = $this->info(array_keys($rows));
        // Ang huling totoong padala kada page: ang page ay "nasubukan" kapag ito o ang Send test ay pagkatapos ng setup.
        // Kasama ang page na may X: ang browser ang nagkukuwenta ulit ng Ready kapag nawala ang X, gamit ang last_send na ito.
        $ready = app(ChatblastReady::class)->states(true);
        foreach ($rows as $pk => &$row) {
            $row['info'] = $this->rowInfo($row['cells'], $info, $pk) + ['orders' => $orders[$pk]['orders'] ?? 0, 'last_send' => $ready[$pk]['last_send'] ?? null];
        }
        unset($row);

        // "Susunod na sync" kada page at ang plano ng Sync lahat.
        $next = $this->syncAll->next($rows);
        foreach ($next as $pk => $n) $rows[$pk]['info']['next'] = $n;

        uasort($rows, fn ($a, $b) => ($b['info']['orders'] <=> $a['info']['orders']) ?: strnatcasecmp($a['name'], $b['name']));

        $appointments = \App\Support\BusinessType::appointments(\App\Support\Company::current());

        return [
            'columns' => $this->columns($active, $appointments), 'rows' => array_values($rows), 'now' => $now,
            // Spec 412 (amendment 412-2): only an Appointments company's grid says so; an Orders company's data is as before.
            ...($appointments ? ['business_type' => 'appointments'] : []),
            'sync_lock' => $this->syncLock(), 'sync_all' => $this->syncAll->panel(), 'order_days' => $this->orderDays(),
            'plan_summary' => BotcakeSyncAll::summary($next),
            // Ang Setup box: ang mga pangalan para sa lahat ng page at ang huling Check all.
            'setup' => ['names' => ChatblastSetupCheck::namesFrom($all), 'progress' => \App\Jobs\RunChatblastSetupCheck::progress()],
        ];
    }

    public function orderDays(): int
    {
        return max(1, (int) config('services.botcake.grid_order_days', 30));
    }

    /**
     * Bilang ng orders kada page sa huling N araw (ts_date), sa isang grouped query na naka-cache nang 10 minuto.
     * Pinagsasama ang mga baybay na pareho ang pageKey; ang pangalan ay ang pinakamadalas na baybay. Blangkong PAGE = wala.
     * Spec 411: public, with $co (default: the current company; the same statement and cache key), for the org chart's
     * pages without a Facebook page id (TeamPages).
     * @return array<string, array{name:string, orders:int}> pageKey => pangalan at bilang
     */
    public function orderCounts(?string $co = null): array
    {
        $days = $this->orderDays();

        // Spec 368b: the company's pages, one cache per company (the server's own company keeps today's key).
        return Cache::remember('page-settings-grid:orders:' . $days . \App\Support\Company::cacheSuffix($co), self::ORDER_COUNT_TTL, function () use ($days, $co) {
            $counts = \App\Services\OrderEncode\OrderPages::scope(DB::table('macro_output'), 'PAGE', $co)
                ->where('ts_date', '>=', now('Asia/Manila')->subDays($days)->toDateString())
                ->whereNotNull('PAGE')
                ->select('PAGE')->selectRaw('COUNT(*) AS n')->groupBy('PAGE')->get();

            $out = [];
            $spellings = [];
            foreach ($counts as $c) {
                $name = $this->settings->normPage((string) $c->PAGE);
                if ($name === '') continue;
                $pk = $this->settings->pageKey($name);
                $out[$pk] = ['name' => $name, 'orders' => ($out[$pk]['orders'] ?? 0) + (int) $c->n];
                $spellings[$pk][$name] = ($spellings[$pk][$name] ?? 0) + (int) $c->n;
            }
            foreach ($spellings as $pk => $byName) {
                arsort($byName);
                $out[$pk]['name'] = (string) array_key_first($byName);
            }

            return $out;
        });
    }

    /**
     * Ang mga cell na nagbago mula sa $since (bago, pinalitan o na-clear), at ang info ng mga page na may sync mula noon.
     * Isang ACTIVE row lang kada cell: kapag ang cell ay walang active sa mga nagbago, na-clear ito (cell = null).
     */
    public function changes(Carbon $since): array
    {
        $now     = $this->now();
        // Spec 381 L9: the changes of the viewer's company's rows only, as build() (PageRows::settings).
        $changed = \App\Support\PageRows::settings(PageSetting::where(fn ($q) => $q->where('created_at', '>=', $since)->orWhere('replaced_at', '>=', $since))
            ->whereNotIn('provider', [\App\Services\AnalystRts::PROVIDER, \App\Services\Chatbot\AdGroups::PROVIDER])->whereNotIn('page_name', \App\Support\Company::allPages()));
        $names   = $this->userNames($changed->where('active', true));

        $cells = [];
        foreach ($changed as $s) {
            $pk = $this->settings->pageKey($s->page_name);
            $id = $pk . '|' . $s->fullKey();
            $cells[$id] ??= ['page' => $pk, 'name' => $this->settings->normPage($s->page_name), 'key' => $s->fullKey(), 'cell' => null];
            if ($s->active) $cells[$id]['cell'] = $this->cell($s, $names);
        }

        $runPages = \App\Support\Company::scope(BotcakePsidImportRun::where('source', 'api')->where('updated_at', '>=', $since), 'page_name')->distinct()->pluck('page_name')
            ->filter()->map(fn ($p) => $this->settings->pageKey($p))->unique()->values()->all();

        // Pagkatapos ng sync, nagbabago rin ang "Susunod na sync" ng page: kinukuha ulit para lang sa mga page na iyon.
        $info = $runPages ? $this->info($runPages) : [];
        if ($info) {
            $mini = [];
            $botcake = \App\Support\PageRows::settings(PageSetting::where('active', true)->where('provider', 'botcake')->whereIn('key', ['page_id', 'token', 'token_status']));
            foreach ($runPages as $pk) $mini[$pk] = ['key' => $pk, 'cells' => [], 'info' => []];
            foreach ($botcake as $s) {
                $pk = $this->settings->pageKey($s->page_name);
                if (isset($mini[$pk])) $mini[$pk]['cells'][$s->fullKey()] = ['value' => $s->is_secret ? '' : $s->value];
            }
            foreach ($mini as $pk => $m) {
                $mini[$pk]['info']['botcake'] = isset($m['cells']['botcake.page_id'], $m['cells']['botcake.token']);
            }
            foreach ($this->syncAll->next($mini) as $pk => $n) $info[$pk]['next'] = $n;
        }

        return [
            'cells' => array_values($cells), 'info' => $info, 'now' => $now,
            'sync_lock' => $this->syncLock(), 'sync_all' => $this->syncAll->panel(),
        ];
    }

    /**
     * Spec 348: ang unang data ng page na humihingi ng mga value ng chatbot kapag binuksan ang row (values()). Ang bagong page
     * lang ang tumatawag nito: ang build(), changes() at /grid ay buong data pa rin, kaya hindi ito mapupunta sa lumang page.
     * Ang cell na walang value ay may unloaded: hindi ito blangko. Ang page na hindi mahahanap sa pangalan nito (inaalis ng
     * Laravel ang mga di-nakikitang character sa dulo ng input) ay may buong value.
     */
    public function first(array $grid): array
    {
        foreach ($grid['rows'] as &$row) {
            $found = $this->settings->pageKey(Str::trim((string) $row['name'])) === (string) $row['key'];
            foreach ($row['cells'] as $full => &$cell) {
                if ($found && self::isLater((string) $full)) {
                    $cell = ['by' => $cell['by'], 'at' => $cell['at'], 'secret' => $cell['secret'], 'unloaded' => true];
                } elseif (PageSettings::isDetailKey((string) $full) && str_ends_with((string) $full, '.options')) {
                    unset($cell['line'], $cell['tone']); // kopya ng buong listahan, na walang gumagamit
                }
            }
            unset($cell);
        }
        unset($row);

        return $grid;
    }

    /**
     * Ang mga cell ng isang page na wala sa first(), gaya ng nasa build(); null kapag wala sa grid ang page. Ang pangalan ay
     * inihahambing sa PHP (pageKey), gaya sa grid. Sa MySQL, pinagsasama ng GROUP BY ang mga pangalang halos pareho (hal. may
     * accent at wala): kaya kasama sa binabasa ang key mismo at ang bawat pangalang kakaiba ang espasyo, at bawat row ay
     * tinitingnan ulit bago gamitin.
     * @return array{page: string, cells: array<string, array>}|null
     */
    public function values(string $page): ?array
    {
        $pk = $this->settings->pageKey($page);
        if ($pk === '' || in_array($pk, \App\Support\Company::allPages(), true)) return null;

        $names = DB::table('page_settings')->select('page_name')->groupBy('page_name')->pluck('page_name')->map(fn ($n) => (string) $n)
            ->filter(fn ($n) => $this->settings->pageKey($n) === $pk || $this->settings->normPage($n) !== $n)->push($pk)->unique()->values();
        $rows = PageSettings::visibleRows(PageSetting::where('active', true)->whereIn('page_name', $names)
            ->whereNotIn('provider', [\App\Services\AnalystRts::PROVIDER, \App\Services\Chatbot\AdGroups::PROVIDER])->get())
            ->filter(fn ($s) => $this->settings->pageKey($s->page_name) === $pk)->sortBy('id');
        if ($rows->isEmpty() && !isset($this->orderCounts()[$pk])) return null;

        $rows = $rows->filter(fn ($s) => self::isLater($s->fullKey()));
        $users = $this->userNames($rows);
        $cells = [];
        foreach ($rows as $s) $cells[$s->fullKey()] = $this->cell($s, $users);

        return ['page' => $pk, 'cells' => $cells];
    }

    /** Ang mga value na hinihingi kapag binuksan ang row: ang sa chatbot. Walang gumagamit ng mga ito bago iyon. */
    private static function isLater(string $full): bool
    {
        return str_starts_with($full, 'chatbot.');
    }

    /** Ang dating values ng isang cell (pinalitan o na-clear), pinakabago muna. Secret = huling 4 lang. */
    public function history(string $page, string $provider, string $key): array
    {
        $rows = $this->settings->pageQuery($page)->where('provider', strtolower(trim($provider)))->where('key', strtolower(trim($key)))
            ->where('active', false)->orderByDesc('id')->limit(50)->get();
        $names = $this->userNames($rows);
        // Ang nag-clear (replaced_by, isinusulat ng deactivate): para makita kung sino ang nagbura, hindi lang kailan.
        $hasBy = \Illuminate\Support\Facades\Schema::hasColumn('page_settings', 'replaced_by');
        $ids = $hasBy ? $rows->pluck('replaced_by')->filter()->unique()->values() : collect();
        $clearers = $ids->isEmpty() ? collect() : User::whereIn('id', $ids)->pluck('name', 'id');

        return $rows->map(fn ($s) => $this->cell($s, $names) + [
            'replaced_at' => $s->replaced_at?->timezone('Asia/Manila')->format('Y-m-d H:i'),
            'replaced_by' => $hasBy && $s->replaced_by ? ($clearers[$s->replaced_by] ?? 'user #' . $s->replaced_by) : null,
        ])->all();
    }

    /**
     * Ang ipinapadala sa browser para sa isang setting: hindi kailanman ang secret mismo. Ang pangalan ng flow at ang
     * body ng template ay may line (ang ipinapakita sa ilalim ng cell) at tone (red, grey o blangko). Ang image check ay may
     * checked: ang oras ng huling check, na sa cache lang kapag walang nagbago ($checked: imageChecks(), para sa maraming cell).
     */
    public function cell(PageSetting $s, ?Collection $names = null, ?array $checked = null): array
    {
        $names ??= $this->userNames(collect([$s]));
        $line = PageSettings::isDetailKey($s->fullKey()) ? BotcakeFlowNames::line((string) $s->value) : [];
        if (self::isImageCheck($s)) {
            $checked ??= $this->imageChecks(collect([$s]));
            $line = ['checked' => ImageFlow::checkedAt((array) json_decode((string) $s->plainValue(), true), $checked[$this->settings->pageKey($s->page_name)] ?? null)];
        }

        return $line + [
            'id'     => $s->id,
            'value'  => $s->displayValue(),
            'secret' => (bool) $s->is_secret,
            'by'     => $s->created_by ? ($names[$s->created_by] ?? 'user #' . $s->created_by) : (\App\Services\Chatbot\PageValues::by($s->source) ?? 'system'),
            'at'     => $s->created_at?->timezone('Asia/Manila')->format('Y-m-d H:i'),
            'ts'     => $s->created_at?->timezone('Asia/Manila')->format('Y-m-d H:i:s'), // para sa "nasubukan na" sa page
        ];
    }

    /**
     * Ang "since" ng susunod na poll. Segundo lang ang created_at, at maaaring ma-commit ang save pagkatapos ng query
     * ngunit may naunang segundo: kaya 2 segundong overlap. Ang naulit na cell ay walang pinsala.
     */
    /** Kailan nagsimula ang Botcake sync na may hawak ng lock (Manila), o null. Mula sa cache, hindi sa database. */
    private function syncLock(): ?string
    {
        return $this->sync->lockedSince()?->timezone('Asia/Manila')->format('Y-m-d H:i');
    }

    private function now(): string
    {
        return now()->subSeconds(2)->format('Y-m-d H:i:s');
    }

    private function columns(Collection $active, bool $appointments = false): array
    {
        $secret = $active->where('is_secret', true)->map(fn ($s) => $s->fullKey())->flip();

        $col = fn (string $key, ?string $label) => [
            'key'      => $key,
            'provider' => strstr($key, '.', true),
            'name'     => substr(strstr($key, '.'), 1),
            'label'    => $label ?? $key,
            'secret'   => in_array($key, PageSettings::SECRET_KEYS, true) || isset($secret[$key]),
            'readonly' => PageSettings::isSystemKey($key),
            'group'    => self::group($key),
            // Ang cell na nagtatanong muna bago mabura (ang text = kung ano ang titigil).
            'important' => PageSettings::clearWarning($key, in_array($key, PageSettings::SECRET_KEYS, true) || isset($secret[$key])),
        ];

        $other = $active->map(fn ($s) => $s->fullKey())->unique()
            // Ang webhook secret ng Forbeast, ang talaan ng kusang lipat at ng chat block ay hindi column: system lang ang gumagamit nito.
            ->reject(fn ($k) => isset(self::KNOWN[$k]) || PageSettings::isDetailKey($k) || in_array($k, [...self::CHECK_CELLS, 'forbeast.webhook_secret', 'chatbot.auto_switch', 'botcake.chat_block'], true))->sort()->values();

        // Spec 412 (amendment 412-2): booking.* rows are the booking columns of an Appointments company, never "other" keys.
        $other = $other->reject(fn ($k) => str_starts_with($k, 'booking.'))->values();
        if (!$appointments) {
            return array_merge(
                array_map($col, array_keys(self::KNOWN), array_values(self::KNOWN)),
                $other->map(fn ($k) => $col($k, null))->all()
            );
        }
        $known = array_filter(self::KNOWN, fn ($k) => !self::ordersOnly($k), ARRAY_FILTER_USE_KEY);

        return array_merge(
            array_map($col, array_keys($known), array_values($known)),
            array_map(fn ($k, $label) => ['group' => 'booking', 'readonly' => false] + $col($k, $label), array_keys(self::BOOKING), array_values(self::BOOKING)),
            $other->reject(fn ($k) => self::ordersOnly($k))->map(fn ($k) => $col($k, null))->values()->all()
        );
    }

    /**
     * Kung saang cell ng row nakalagay ang column, para walang horizontal scroll: "flows" (ang 4 na flow), "template" (ang
     * pangalan ng shipping template, nasa nabubuksang row; ang body ay nasa Flows cell), "botcake" (ang ibang kilalang key)
     * o "other" (ibang key, nasa nabubuksang row).
     */
    private static function group(string $key): string
    {
        if (!isset(self::KNOWN[$key])) return 'other';
        if ($key === 'botcake.template.shipping') return 'template';
        return str_starts_with($key, 'botcake.flow.') ? 'flows' : 'botcake';
    }

    private static function isImageCheck(PageSetting $s): bool
    {
        return $s->provider === 'botcake' && $s->key === ImageFlow::CHECK_KEY;
    }

    /** Ang oras ng huling image check na walang pagbabago ng mga page na may image check, sa isang basa sa cache: page key => oras. */
    private function imageChecks(Collection $settings): array
    {
        return app(ImageFlow::class)->lastChecks($settings->filter(fn ($s) => self::isImageCheck($s))->pluck('page_name')->all());
    }

    /** @return Collection<int, string> user id => pangalan, sa isang query */
    private function userNames(Collection $settings): Collection
    {
        $ids = $settings->pluck('created_by')->filter()->unique()->values();
        return $ids->isEmpty() ? collect() : User::whereIn('id', $ids)->pluck('name', 'id');
    }

    /** Ang cache ng mga grupo ng bilang ng customers (hindi ng bilang kada page), at kung ilang segundo ito ginagamit. */
    private const CUSTOMERS = 'page-settings-grid:customers';
    public const CUSTOMERS_TTL = 600;
    /** Mas mahaba sa pinakamabagal na bilang na nakita (54 s). Kusang natatapos kapag namatay ang nagbibilang. */
    private const CUSTOMERS_LOCK_SECONDS = 180;
    /** Pumalya ang bilang: walang susubok ulit nang ganito katagal, para hindi isa-isang umulit ang mga naghihintay na tab. */
    private const CUSTOMERS_FAILED_SECONDS = 15;

    /**
     * Ang bilang ng customers (available na API rows) ng bawat page na mayroon; 0 ang wala rito. Isa lang ang nagbibilang
     * at walang naghihintay sa lock: pending ang iba. Ang naka-cache (hanggang 10 minuto mula sa simula ng query) ay ang
     * mga grupo lang ng query. Ang pagtatapat sa page ay ginagawa sa bawat sagot, pagkatapos ng query, kaya kasama ang page
     * at page id na na-save habang nagbibilang o pagkatapos. Ang pumalya ay failed: hindi kailanman naka-cache o 0.
     * @return array{status: 'ok'|'pending'|'failed', counts?: array<int|string, int>}
     */
    public function customers(): array
    {
        try {
            $groups = $this->customerGroups();

            return is_array($groups) ? ['status' => 'ok', 'counts' => $this->customerCounts($groups)] : ['status' => $groups];
        } catch (Throwable $e) {
            report($e);

            return ['status' => 'failed'];
        }
    }

    /** @return array<int, array{0: string, 1: string, 2: int}>|'pending'|'failed' ang mga grupo: pangalan, page id at bilang */
    private function customerGroups(): array|string
    {
        $byId = BotcakePsid::hasPageId();
        // Spec 381 L9: one count per company (the server's own company keeps today's keys).
        $co = \App\Support\Company::cacheSuffix();
        $key = self::CUSTOMERS . ($byId ? ':id' : ':name') . $co;
        $failed = self::CUSTOMERS . ':failed' . $co;
        $groups = Cache::get($key);
        if (is_array($groups)) return $groups;
        if (Cache::get($failed)) return 'failed';

        $lock = Cache::lock(self::CUSTOMERS . ':lock' . $co, self::CUSTOMERS_LOCK_SECONDS);
        if (!$lock->get()) return 'pending';

        try {
            // Maaaring natapos o pumalya ang bilang ng iba bago nakuha ang lock na ito.
            $groups = Cache::get($key);
            if (is_array($groups)) return $groups;
            if (Cache::get($failed)) return 'failed';

            $until = now()->addSeconds(self::CUSTOMERS_TTL);
            try {
                $groups = $this->readCustomerGroups($byId);
            } catch (Throwable $e) {
                rescue(fn () => Cache::put($failed, true, self::CUSTOMERS_FAILED_SECONDS));
                throw $e;
            }
            rescue(fn () => Cache::put($key, $groups, $until));

            return $groups;
        } finally {
            rescue(fn () => $lock->release());
        }
    }

    private function readCustomerGroups(bool $byId): array
    {
        $trim = DB::getDriverName() === 'pgsql' ? 'BTRIM' : 'TRIM';

        return $this->companyCustomers(BotcakePsid::where('source', 'api')->where('status', 'available'), $byId)
            ->selectRaw("LOWER($trim(page)) as pk, " . ($byId ? 'page_id' : 'NULL') . ' as pid, COUNT(*) as n')
            ->groupByRaw("LOWER($trim(page))" . ($byId ? ', page_id' : ''))->get()
            ->map(fn ($c) => [(string) $c->pk, trim((string) $c->pid), (int) $c->n])->all();
    }

    /**
     * Spec 381 L9: the viewer's company's customers, a filter on the rows already read (one company: no clause). A row
     * with a page id is its page's (a renamed page keeps its customers); a row without one goes by its page name.
     */
    private function companyCustomers($q, bool $byId)
    {
        if (\App\Support\Company::single()) return $q;

        return $byId
            ? $q->where(fn ($w) => $w->where(fn ($a) => \App\Support\Company::scope($a->whereNotNull('page_id')->where('page_id', '<>', ''), 'page_id', null, 'id'))
                ->orWhere(fn ($b) => \App\Support\Company::scope($b->where(fn ($e) => $e->whereNull('page_id')->orWhere('page_id', '')), 'page')))
            : \App\Support\Company::scope($q, 'page');
    }

    /** @return array<int|string, int> pageKey => bilang */
    private function customerCounts(array $groups): array
    {
        // Ang row na may page id ay sa page ng id na iyon (kahit pinalitan ang pangalan); ang wala pang page id, o ang id
        // na wala na sa page settings, ay sa pangalan, maliban kung may sariling id ang page na iyon (ibang page ang row).
        $idPage = [];
        foreach (\App\Models\BotcakeChat::pageMap() as $id => $name) $idPage[(string) $id] = $this->settings->pageKey((string) $name);
        $hasId = array_flip($idPage);
        $out = [];
        foreach ($groups as [$name, $pid, $n]) {
            $pk = $this->settings->pageKey($name);
            if ($pid !== '' && isset($idPage[$pid])) $pk = $idPage[$pid];
            elseif ($pid !== '' && isset($hasId[$pk])) continue;
            $out[$pk] = ($out[$pk] ?? 0) + $n;
        }

        return $out;
    }

    /**
     * Ang huling API sync kada page, sa isang grouped query.
     * @param array<int, string> $pageKeys
     * @return array<string, array{last_sync:?array}>
     */
    private function info(array $pageKeys): array
    {
        if (!$pageKeys) return [];

        $trim = DB::getDriverName() === 'pgsql' ? 'BTRIM' : 'TRIM';
        $out  = array_fill_keys($pageKeys, ['last_sync' => null]);

        $runs = BotcakePsidImportRun::whereIn('id', function ($q) use ($trim) {
            $q->from('botcake_psid_import_runs')->where('source', 'api')->whereNotNull('page_name')
                ->selectRaw('MAX(id)')->groupByRaw("LOWER($trim(page_name))");
        })->orderBy('id')->get();
        foreach ($runs as $run) {
            $pk = $this->settings->pageKey((string) $run->page_name);
            if (!isset($out[$pk])) continue;
            // Mga petsang nabasa ng run, pinakaluma → pinakabago (hal. "Okt 17 → Okt 18"); iisa kapag pareho.
            $dates = array_unique(array_filter([BotcakeCustomerSync::shortDate($run->subscribed_oldest), BotcakeCustomerSync::shortDate($run->subscribed_newest)]));
            $out[$pk]['last_sync'] = [
                'dates'       => $dates ? implode(' → ', $dates) : null,
                'failed'      => $run->status === 'failed',
                'at'          => $run->created_at?->timezone('Asia/Manila')->format('Y-m-d H:i'),
                'status'      => $run->status,
                'stop_reason' => $run->stop_reason,
                'kind'        => BotcakeCustomerSync::kindLabel($run->read_kind, $run->start_batch),
                'new'         => (int) $run->customers_new,
                'updated'     => (int) $run->customers_updated,
                'matched'     => (int) $run->matched_by_name + (int) $run->matched_by_phone,
                'ad_filled'   => (int) $run->ad_filled,
                'error'       => self::englishError($run->last_error),
            ];
        }

        return $out;
    }

    /** Ang Tagalog na error ng run na naitala bago naging English ang page: ipinapakita sa English (hindi binabago ang row). */
    private const OLD_ERRORS = [
        'Pinatay ang sync bago natapos (hal. timeout ng worker)' => 'The sync was killed before it finished (e.g. a worker timeout)',
        'Botcake: tinanggihan ang token (success:false)'         => 'Botcake: token refused (success:false)',
        'Walang botcake.page_id o botcake.token ang page'        => 'The page has no botcake.page_id or botcake.token',
        'Botcake: hindi listahan ang sagot ng customer list'     => 'Botcake: the customer list answer is not a list',
    ];

    private static function englishError(?string $error): ?string
    {
        if ($error === null) return null;
        return self::OLD_ERRORS[$error] ?? preg_replace('/ pagkatapos ng (\d+) retry$/', ' after $1 retries', $error);
    }

    private function rowInfo(array $cells, array $info, string $pk): array
    {
        return ($info[$pk] ?? ['last_sync' => null])
            + ['botcake' => isset($cells['botcake.page_id'], $cells['botcake.token'])];
    }
}
