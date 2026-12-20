<?php

namespace App\Http\Controllers;

use App\Models\BotcakeChat;
use App\Models\PageSetting;
use App\Services\BotcakeChatBlock;
use App\Services\BotcakePageSetup;
use App\Services\Chatbot\ChatbotAiSettings;
use App\Services\Chatbot\ChatbotPage;
use App\Services\Chatbot\ChatbotPageCheck;
use App\Services\Chatbot\ChatbotProvider;
use App\Services\Chatbot\ChatbotVars;
use App\Services\Chatbot\FacebookName;
use App\Services\Chatbot\ForbeastPageSetup;
use App\Services\Chatbot\ForbeastSite;
use App\Services\Chatbot\ForbeastWatch;
use App\Services\Chatbot\GatewayFailover;
use App\Services\Chatbot\Gateways;
use App\Services\Chatbot\PageRestriction;
use App\Services\Chatbot\PagesListTimer;
use App\Services\Chatbot\PagesNewAds;
use App\Services\Chatbot\PageValues;
use App\Services\Chatbot\PasteFieldAi;
use App\Services\Chatbot\ShopDetails;
use App\Services\ChatbotFields;
use App\Services\PageSettings;
use App\Support\Company;
use App\Support\NavAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/**
 * /chatbot: ang listahan ng page ng sariling chatbot. Isang row kada page na may Botcake ID at token; ang ACTIVE (On/Off),
 * FLOW at mga botfield ay nasa page_settings (provider chatbot). Access gaya ng /chatblast (NavAccess; 403 sa iba); ang
 * On/Off, ang pagdagdag ng page at ang Connections (token, Test, chat block) ay CEO, Marketing - OIC at Marketing lang,
 * dahil binabago nito ang live na Botcake o Forbeast page; bawat kilos ay nasa Changes (sino at kailan). Walang token o
 * key na ibinabalik.
 */
class ChatbotController extends Controller
{
    private const MAX_CELLS = 5000; // kada Paste values: 60 page × mga 52 column ay mga 3,100
    private const MAX_PASTE_CELLS = 200; // kada paste sa Edit (isang row): higit pa sa lahat ng field ng modal
    private const SAMPLE_NAME = 'Juan Dela Cruz'; // ang sample na customer ng Preview
    private const HISTORY_LIMIT = 100;
    private const MAX_BULK_PAGES = 200; // ang bulk na "Replies via"
    private const CHANGES_PER_PAGE = 50;
    private const CLEAR_GAP = 5; // segundo: ang deactivate na sinundan ng bagong row sa loob nito ay palit, hindi clear
    private const HIDDEN_KEYS = ['flow_id', 'mock_ai', 'mock_ai_latency_ms']; // system lang: wala sa grid, wala sa Changes
    // Ang mga key ng Botcake at Forbeast na nasa Changes: ID at token (huling 4 lang), ang resulta ng bawat Test, ang chat block at ang keywords.
    private const SETUP_LABELS = ['botcake.page_id' => 'Botcake ID', 'botcake.token' => 'Botcake token', 'botcake.token_status' => 'Botcake test',
        'botcake.chat_block' => 'Botcake chat block', 'botcake.keywords' => 'Botcake keywords', 'forbeast.token' => 'Forbeast token', 'forbeast.token_status' => 'Forbeast test'];
    /**
     * Besides a CEO and the Owner (AccountRoles::isCeoOrOwner). Note 421-5: spec 419 renames "Marketing" to "Marketing
     * Staff 1"; both names are accepted, so it works before and after the rename (no other new role).
     */
    public const SETUP_ROLES = ['Marketing - OIC', 'Marketing', 'Marketing Staff 1'];

    public function __construct(private PageSettings $settings, private ChatbotFields $fields)
    {
    }

    private function role(): string
    {
        $raw = Auth::user()?->employeeProfile?->role ?? Auth::user()?->role ?? '';
        return preg_replace('/\s+/u', ' ', trim((string) $raw));
    }

    private function checkAccess(): void
    {
        if (!NavAccess::allows($this->role(), '/chatblast')) abort(403);
    }

    /** Ang setup ng live na page (On/Off, + Page, Connections): ang mga humahawak ng mga page lang. */
    private function checkSetup(): void
    {
        if (!$this->canSetUp()) abort(403);
    }

    private function canSetUp(): bool
    {
        return \App\Support\AccountRoles::isCeoOrOwner($this->role()) || in_array($this->role(), self::SETUP_ROLES, true);
    }

    public function index()
    {
        $this->checkAccess();
        $listed = array_map(fn ($p) => $this->settings->pageKey($p), $this->pages());
        // Para sa "+ Page": ang mga page sa page settings na wala pa sa listahan.
        $others = Company::scope(PageSetting::where('active', true)->whereNotIn('provider', [\App\Services\AnalystRts::PROVIDER, \App\Services\Chatbot\AdGroups::PROVIDER])->whereNotIn('page_name', \App\Support\Company::allPages()), 'page_name')->distinct()->orderBy('page_name')->pluck('page_name')
            ->unique(fn ($p) => $this->settings->pageKey($p))->reject(fn ($p) => in_array($this->settings->pageKey($p), $listed, true))
            ->filter(fn ($p) => Company::ofPage((string) $p) === Company::current())->values(); // spec 368b: the company's pages only

        return view('chatbot.index', ['canSetUp' => $this->canSetUp(), 'newTokenGateway' => $this->newTokenGateway(), 'otherPages' => $others, 'repliesOn' => \App\Services\Chatbot\BotcakeOutbox::enabled(),
            'sendLagAlarm' => app(\App\Services\Chatbot\ForbeastSendHealth::class)->activeAlarm()]);
    }

    /**
     * Ang mga column at row (isang query ng settings, at ang chats ngayong araw at ang huli kada page). Ang ?first=1 (spec
     * 337) ay ang parehong sagot na walang mabagal na bahagi (today, last_chat, check, ad_new) at may later: true; ang mga
     * iyon ay kinukuha ng page sa extra().
     */
    public function data()
    {
        $first = request()->query('first') === '1';

        // Sukat lang (spec 336): kapag mabagal, isang linya sa log kung aling hakbang. Hindi nagbabago ang sagot.
        return app(PagesListTimer::class)->run(fn (PagesListTimer $t) => $this->settings->snapshot(fn () => $this->listData($t, $first)));
    }

    /**
     * Isang bahagi ng listahan na wala sa unang sagot (spec 337), page => laman: stats (today at last_chat), checks (ang
     * naka-cache na Check, o null) at new_ads (PagesNewAds, 1 hanggang 5 page). Walang isinusulat kundi ang dati nang mga
     * cache ng mga ito, at ang lock at tanda ng new_ads.
     */
    public function extra(Request $request)
    {
        $this->checkAccess();
        $part = $request->query('part');
        if (!in_array($part, PagesListTimer::PARTS, true)) return response()->json(['error' => 'Unknown part.'], 422);

        $names = $part === 'new_ads' ? $this->newAdsPages($request->query('pages')) : [];
        if ($names === null) return response()->json(['error' => 'Send 1 to ' . PagesNewAds::MAX_PAGES . ' different pages of the chatbot list.'], 422);

        $answer = app(PagesListTimer::class)->part($part, fn (\Closure $count) => $this->settings->snapshot(fn () => match ($part) {
            'stats' => $this->statsPart($count),
            'checks' => $this->checksPart($count),
            'new_ads' => $this->newAdsPart($names, $count),
        }));

        return response()->json((object) $answer);
    }

    private function statsPart(\Closure $count): array
    {
        $pages = $this->pages();
        $count(count($pages));
        // Ang parehong page_id ng listData(): ang pinakahuling active na row ng page.
        $ids = [];
        foreach (PageSetting::where('active', true)->where('provider', 'botcake')->where('key', 'page_id')->orderBy('id')->get() as $s) {
            $ids[$this->settings->pageKey($s->page_name)] = (string) $s->plainValue();
        }
        $stats = $this->chatStats();
        $out = [];
        foreach ($pages as $page) $out[$page] = $this->rowStats($stats, $ids[$this->settings->pageKey($page)] ?? null);

        return $out;
    }

    private function checksPart(\Closure $count): array
    {
        $pages = $this->pages();
        $count(count($pages));
        $check = app(ChatbotPageCheck::class);

        return $check->cachedMany($pages, $check->prints());
    }

    private function newAdsPart(array $pages, \Closure $count): array
    {
        $count(count($pages));

        return app(PagesNewAds::class)->of($pages);
    }

    /**
     * Ang mga hiniling na page, gaya ng nakasulat sa listahan, o null: hindi 1 hanggang MAX_PAGES, may hindi text, may ulit
     * (kahit ibang baybay), may wala sa listahan, o may dalawang tugma sa listahan (hindi hinuhulaan). Ang input ay
     * inaalisan na ng Laravel (TrimStrings) ng mga di-nakikitang character sa dulo, kaya ganoon din ang mga nakalista.
     * @return array<int, string>|null
     */
    private function newAdsPages(mixed $names): ?array
    {
        if (!is_array($names) || !array_is_list($names) || $names === [] || count($names) > PagesNewAds::MAX_PAGES) return null;
        $key = fn (string $name) => $this->settings->pageKey(Str::trim($name));
        $keys = [];
        foreach ($names as $n) {
            if (!is_string($n) || !mb_check_encoding($n, 'UTF-8')) return null;
            $keys[] = $key($n);
        }
        if (count(array_unique($keys, SORT_STRING)) !== count($keys)) return null;
        $listed = [];
        foreach ($this->pages() as $p) $listed[$key($p)][] = $p;
        $out = [];
        foreach ($keys as $k) {
            if (count($listed[$k] ?? []) !== 1) return null;
            $out[] = $listed[$k][0];
        }

        return $out;
    }

    /** @return array{last_chat: ?string, today: int} ang chats ng page na may page_id na ito, mula sa chatStats() */
    private function rowStats(array $stats, ?string $pageId): array
    {
        return ['last_chat' => $stats['last'][$pageId] ?? null, 'today' => (int) ($stats['today'][$pageId] ?? 0)];
    }

    private function listData(PagesListTimer $t, bool $first = false)
    {
        $t->step('access');
        $this->checkAccess();
        $t->step('columns');
        $columns = $this->fields->columns();
        $t->step('pages');
        $pages = $this->pages();

        $t->step('settings_read');
        // Spec 368b: the settings of the company's pages only (no clause with one company).
        $byPage = Company::scope(PageSetting::query(), 'page_name')->where('active', true)->whereIn('provider', ['botcake', ChatbotFields::PROVIDER, \App\Services\Chatbot\PromoAi::PROVIDER])
            ->whereIn('key', array_merge(['page_id', \App\Services\Chatbot\PromoAi::KEY, \App\Services\ChatblastSetupCheck::CHECK_KEY, \App\Services\Chatbot\ImageFlow::CHECK_KEY, 'active', 'flow_id', 'provider', Gateways::KEY, ForbeastWatch::KEY], array_column($columns, 'key')))->orderBy('id')->get()
            ->groupBy(fn ($s) => $this->settings->pageKey($s->page_name));
        if (!$first) {
            $t->step('chat_stats');
            $stats = $this->chatStats();
        }
        $t->step('flows');
        $flowNames = Schema::hasTable('chatbot_flows') ? \App\Models\ChatbotFlow::pluck('name', 'id') : collect();
        // Ang template code ng bawat flow na mayroon (ipinapakita sa FLOW ng page).
        $flowCodes = Schema::hasColumn('chatbot_flows', 'template_code') ? \App\Models\ChatbotFlow::whereNotNull('template_code')->pluck('template_code', 'id') : collect();
        // Ang settings ng lahat ng page sa isang basa (cache, saka isang query para sa wala roon): ang get() kada page sa
        // ibaba ay mula na sa memo, hindi isang basa o query kada page.
        $t->step('preload');
        $this->settings->preload($pages);
        $t->step('image_checks');
        // Ang oras ng huling image check na walang pagbabago (spec 333: sa cache lang), sa isang basa, at ng mga page na may
        // image check lang: walang badge ang iba, at walang basa kung wala kahit isa.
        $imageChecks = app(\App\Services\Chatbot\ImageFlow::class)->lastChecks($byPage->flatten(1)
            ->filter(fn ($s) => $s->provider === 'botcake' && $s->key === \App\Services\Chatbot\ImageFlow::CHECK_KEY)->pluck('page_name')->all());
        // Ang Check: ang naka-cache lang, sa isang basa (ang wala pa ay kinukuha ng page sa /chatbot/check, dalawa nang sabay).
        if (!$first) {
            $t->step('cached_checks');
            $check = app(ChatbotPageCheck::class);
            $checks = $check->cachedMany($pages, $t->time('check_prints', fn () => $check->prints()));
        }
        $t->step('keywords');
        $forbeast = app(ForbeastPageSetup::class);
        $connections = app(\App\Services\Chatbot\ChatbotConnections::class);
        $keywordsOn = $connections->keywordsOnAll();
        $t->step('ai_settings');
        $ai = app(\App\Services\Chatbot\ChatbotAiSettings::class);
        $aiSite = \App\Services\Chatbot\ChatbotAiChain::site();
        $adGroups = app(\App\Services\Chatbot\AdGroups::class);
        // Ang naitalang pangalan sa Facebook at ang mga row na may parehong page ID (dalawang query, walang tawag sa labas).
        $t->step('facebook');
        $facebook = app(FacebookName::class)->overview();
        // Ang mga address ng forbeast gateway (GATEWAY_URLS): ipinapakita lang kapag higit sa isa, kaya pareho ang JSON kung wala.
        $t->step('routes');
        $routes = Gateways::routes();
        $apps = count($routes) > 1 ? array_combine(array_keys($routes), array_map(fn ($k) => Gateways::routeLabel($k), array_keys($routes))) : null;

        $rows = [];
        foreach ($pages as $page) {
            $t->page('cells');
            $cells = [];
            $secret = []; // ang mga field na may secret na active row sa page na ito (spec 343: hindi kinokopya)
            $pageId = null;
            $active = true;
            $flowId = null;
            $provider = ChatbotProvider::BOTCAKE;
            $providerRow = $autoSwitch = $gatewayRow = null;
            $forbeastBy = []; // botfield key => sino sa Forbeast ang huling sumulat ng kasalukuyang value
            $imageFlow = null; // spec 274: the stored SEND IMAGE check as a badge (no Botcake call)
            $noShipping = null; // spec 271: ang kulang sa shipping status setup ayon sa huling check (naitala; walang tawag sa Botcake)
            $promo = null; // spec 377: the stored Promo (AI) analysis (no AI call here)
            foreach ($byPage[$this->settings->pageKey($page)] ?? [] as $s) {
                if ($s->provider === \App\Services\Chatbot\PromoAi::PROVIDER) {
                    if ($s->key === \App\Services\Chatbot\PromoAi::KEY) $promo = json_decode((string) $s->plainValue(), true);
                    continue;
                }
                if ($s->provider === 'botcake') {
                    if ($s->key === 'page_id') $pageId = (string) $s->plainValue();
                    elseif ($s->key === \App\Services\Chatbot\ImageFlow::CHECK_KEY) $imageFlow = \App\Services\Chatbot\ImageFlow::badge((string) $s->plainValue(), $imageChecks[$this->settings->pageKey($page)] ?? null);
                    elseif ($s->key === \App\Services\ChatblastSetupCheck::CHECK_KEY) {
                        $c = json_decode((string) $s->plainValue(), true);
                        $noShipping = is_array($c) && ($c['ok'] ?? null) === false ? (array_values(array_map('strval', (array) ($c['x'] ?? []))) ?: ['The setup check failed']) : null;
                    }
                    continue;
                }
                if ($s->key === 'active') $active = $s->plainValue() !== '0';
                elseif ($s->key === 'flow_id') $flowId = (int) $s->plainValue();
                elseif ($s->key === 'provider') {
                    $provider = $s->plainValue() === ChatbotProvider::GATEWAY ? ChatbotProvider::GATEWAY : ChatbotProvider::BOTCAKE;
                    $providerRow = $s;
                } elseif ($s->key === Gateways::KEY) $gatewayRow = $s;
                elseif ($s->key === ForbeastWatch::KEY) $autoSwitch = $s;
                else {
                    $cells[$s->key] = $s->plainValue();
                    if ($s->is_secret) $secret[$s->key] = true;
                    // Spec 450: a value saved from Generate is no Forbeast write.
                    if ($s->key !== 'flow' && (string) $s->source !== '' && (string) $s->source !== \App\Services\Chatbot\PageGenerate::SOURCE) $forbeastBy[$s->key] = (string) $s->source;
                    else unset($forbeastBy[$s->key]);
                }
            }
            // FLOW: ang flow na talagang nakatali (ayon sa id). Ang lumang text na hindi nakatali ay hiwalay, para
            // makita na hindi ito tumatakbo at mapili ang flow.
            $text = $cells['flow'] ?? null;
            $linked = $flowId ? ($flowNames[$flowId] ?? null) : null;
            if ($linked !== null) $cells['flow'] = $linked; else unset($cells['flow']);
            $cells[ShopDetails::KEY] = ShopDetails::build($page, $cells); // binubuo, ang naka-save ay hindi na binabasa
            ksort($secret, SORT_STRING);
            $t->step('row_rest');
            $rows[] = [
                'page' => $page, 'page_id' => $pageId, 'active' => $active, 'provider' => $provider, 'cells' => (object) $cells,
                // Spec 271: ang mga dahilan kapag ok = false ang huling setup check (ang pulang "No shipping setup"); null kung hindi.
                'no_shipping_setup' => $noShipping,
                // Spec 274: how the bot sends images on this page (via flow or send_content, with the reasons); null = never checked.
                'image_flow' => $imageFlow,
                // Kusang lumipat sa Botcake, held o ibinalik sa Forbeast (ForbeastWatch), hanggang may magpalit nang mano-mano.
                'auto_switched' => ForbeastWatch::note($autoSwitch, $providerRow, $provider, $gatewayRow),
                // Aling gateway ang sumasagot kapag gateway ang provider, at ang mapipili (naka-set up at gumagana ang token ng page).
                'gateway' => $t->time('gateways', fn () => Gateways::active($page)), 'gateways' => $t->time('gateways', fn () => Gateways::readyFor($page)),
            ]
                // Ang comment permission ng address na dinadaanan ngayon ng comment (ok | no_permission), kapag alam lang, kaya
                // pareho ang JSON kung wala pa: ang "Walang comment permission" ay label lang, nananatili sa gateway (spec 279).
                + $t->time('gateways', fn () => ($commentSetup = $forbeast->on(Gateways::active($page)))->commentStatus($page) !== null
                    ? ['comment_permission' => $commentSetup->commentStatus($page), 'comment_route' => $commentSetup->commentRoute($page)] : [])
                + $t->time('gateways', fn () => $apps !== null ? ['gateway_app' => Gateways::route($page),
                // Ang token ng page kada Meta app (address) ayon sa huling check ng Forbeast; null = hindi pa alam.
                'route_apps' => $forbeast->apps($page)] : []) + [ // ang address ng forbeast gateway ng page (chatbot.gateway_app)
                'flow_text' => $linked === null && $text !== null && $text !== '' ? $text : null,
                'flow_code' => $linked !== null ? ($flowCodes[$flowId] ?? null) : null,
                // Ang mga value na huling isinulat mula sa Forbeast (ang "via Forbeast" ng cell).
                'from_forbeast' => (object) $forbeastBy,
            ]
                // Wala sa unang sagot (spec 337), hindi 0 o null: kinukuha ng page pagkatapos, sa extra().
                + ($first ? [] : $this->rowStats($stats, $pageId) + ['check' => $checks[$page] ?? null]) + [
                'forbeast' => $t->time('forbeast', fn () => $forbeast->info($page)),
                // Ang mga kumpletong koneksyon (Connected column at ang Bot na mapipili).
                'connected' => $t->time('connections', fn () => $connections->connected($page)),
                // Ang huling keyword check ng Botcake (on | none | unknown; null kapag hindi pa nasubok o nasa Forbeast ang page).
                // Ang unknown matapos ang on ay on pa rin: ang hindi nasagot na basa ay hindi nagtatago ng kilalang problema.
                'botcake_keywords' => $provider !== ChatbotProvider::GATEWAY && ($k = (string) $this->settings->get($page, 'botcake', 'keywords')) !== ''
                    ? (($keywordsOn[$this->settings->pageKey($page)] ?? null) !== null ? 'on' : strtok($k, ' ')) : null,
                // Aling AI ang sumasagot (ang override ng page o ang site default).
                'ai' => $t->time('ai_row', fn () => $ai->row($page, $aiSite)),
                // Reply values: "page" (Page-based, ang default) o "ad" (Ad-based: ang mga ad group ng page).
                'reply' => ($adBased = $t->time('ad_based', fn () => $adGroups->adBased($page))) ? \App\Services\Chatbot\AdGroups::MODE_AD : 'page',
                // Ad-based lang: ilang bagong ad ang wala pa sa group (ang badge ng nakasarang row; naka-cache, ≤ 5 min).
            ]
                + ($first ? [] : ['ad_new' => $adBased ? $t->time('new_ads', fn () => $adGroups->newUnassigned($page)) : null]) + [
                // Ang pangalan sa Facebook (kapag iba sa pangalan ng row) at ang ibang row na may parehong page ID.
                'facebook' => $facebook[$this->settings->pageKey($page)] ?? null,
                // Laging nandoon, kahit walang laman: ang page na wala nito ay hindi nagkokopya (spec 343).
                'secret' => array_map('strval', array_keys($secret)),
                // Spec 377: where the page first shows the shipping fee, as stored by the analysis (PromoAi::view).
                'promo' => \App\Services\Chatbot\PromoAi::view(is_array($promo) ? $promo : null),
            ];
        }
        // Ang note ng Forbeast kapag low o stopped ang load ng account ng page (spec 210), mula sa cache lang (walang tawag).
        $t->step('ai_load');
        $loads = app(\App\Services\Chatbot\ChatbotAiLoad::class)->shown(array_column(array_map(fn ($r) => ['page' => $r['page'], 'id' => $r['page_id']], $rows), 'id', 'page'));
        foreach ($rows as &$r) $r['ai_load'] = $loads[$r['page']] ?? null;
        unset($r);

        $t->step('lists');
        $data = ['columns' => $columns, 'rows' => $rows, 'flows' => $this->flowNames(), 'gateway_ready' => ChatbotProvider::gatewayReady(),
            'gateway_labels' => Gateways::LABELS,
            'bots' => \App\Services\Chatbot\ChatbotConnections::bots(), 'ai_site' => $ai->site()]
            // Ang mga address na mapipili (key => pangalan), kapag higit sa isa lang.
            + ($apps !== null ? ['gateway_apps' => $apps] : [])
            // Ang mga field lang na kinokopya at pine-paste ng Copy (spec 343).
            + ['copy_fields' => array_values(array_filter(array_column($columns, 'key'), ChatbotFields::isCopyable(...)))]
            // Spec 377: the CEO's Re-analyse of the Promo (AI) column.
            + ['promo_reanalyse' => \App\Support\AccountRoles::isCeoOrOwner($this->role())]
            + ($first ? ['later' => true] : []);
        $t->step('json');

        return response()->json($data);
    }

    /**
     * Spec 377: the CEO's Re-analyse of the Promo (AI) column: one page of the list, or (no page) every page of the viewer's
     * company. Queued (RunPromoAnalysis, force: asks the AI again even when nothing changed); the page reloads the list.
     */
    public function promo(Request $request)
    {
        $this->checkAccess();
        if (!\App\Support\AccountRoles::isCeoOrOwner($this->role())) abort(403);
        $name = $this->str($request, 'page_name');
        $page = $name === '' ? null : $this->listedPage($name);
        if ($name !== '' && $page === null) return response()->json(['error' => 'This page is not on the chatbot list.'], 422);
        if ((string) config('services.openai.key') === '') return response()->json(['error' => 'No OpenAI key is set, so nothing can be analysed.'], 422);
        \App\Jobs\RunPromoAnalysis::dispatch($page, 'force', $page === null ? Company::current() : null);

        return response()->json(['status' => 'queued', 'pages' => $page === null ? count($this->pages()) : 1]);
    }

    /** Auto-save ng isang botfield. Blangko = burahin. Last write wins. */
    public function cell(Request $request)
    {
        $this->checkAccess();
        $page = $this->listedPage($this->str($request, 'page_name'));
        $key = strtolower($this->str($request, 'key'));
        $value = trim($this->str($request, 'value', ChatbotFields::MAX_VALUE + 1));
        if ($page === null) return response()->json(['error' => 'This page is not on the chatbot list.'], 422);
        if (in_array($key, ChatbotFields::RESERVED, true)) return response()->json(['error' => 'ACTIVE is changed with the On/Off switch.'], 422);
        if (!$this->fields->isColumn($key)) return response()->json(['error' => 'Unknown column.'], 422);
        // Ang str() ay ginagawang "?" ang sirang byte: ang orihinal din ang sinusuri kung kopya (spec 343).
        $raw = is_scalar($request->input('value')) ? (string) $request->input('value') : '';
        if ($error = $this->valueError($key, $value) ?? (ChatbotFields::isCopy($raw) ? ChatbotFields::COPY_ERROR : null)) return response()->json(['error' => $error], 422);
        if ($value !== '' && $key === 'flow' && !in_array($value, $this->flowNames(), true)) {
            return response()->json(['error' => 'Pick a flow from the list.'], 422);
        }
        // FLOW: ang pinili sa dropdown ay itinatali ayon sa id (chatbot.flow_id), para ang FLOW text lang ay hindi tumakbo.
        if ($key === 'flow') {
            $had = $this->settings->get($page, ChatbotFields::PROVIDER, 'flow');
            $flow = $value === '' ? null : \App\Models\ChatbotFlow::where('name', $value)->first();
            app(\App\Services\Chatbot\ChatbotPage::class)->link($page, $flow, Auth::id());
            $status = $flow ? ($had === $flow->name ? 'linked' : 'created') : ($had === null ? 'unchanged' : 'cleared');

            return response()->json(['status' => $status, 'value' => $flow?->name]);
        }

        if ($value === '') {
            $actives = $this->settings->pageQuery($page)->where('provider', ChatbotFields::PROVIDER)->where('key', $key)->where('active', true)->get();
            foreach ($actives as $s) $this->settings->deactivate($s, Auth::id());
            return response()->json(['status' => $actives->isEmpty() ? 'unchanged' : 'cleared', 'value' => null]);
        }

        $res = $this->settings->set($page, ChatbotFields::PROVIDER, $key, $value, false, Auth::id());

        return response()->json(['status' => $res['status'], 'value' => $res['setting']->plainValue()]);
    }

    /**
     * Paste values: maraming botfield sa isang request at isang transaction, lahat o wala (isang mali = 422, walang
     * na-save). Bawat isa ay gaya ng isang cell (PageSettings, parehong limit at link check). Ang ACTIVE at FLOW ay
     * nilalaktawan; ang blangko ay walang binabago maliban kung blanks_empty. Ibinabalik ang dating value ng bawat
     * nabago ('' = wala dati), para sa Undo, na ipinapadala ulit dito na may blanks_empty.
     */
    public function cells(Request $request)
    {
        $this->checkAccess();
        $changes = $request->input('changes');
        if (!is_array($changes) || $changes === []) return response()->json(['error' => 'Nothing to save.'], 422);
        if (count($changes) > self::MAX_CELLS) return response()->json(['error' => 'At most ' . self::MAX_CELLS . ' fields per save.'], 422);
        $blanksEmpty = $request->boolean('blanks_empty');
        $columns = array_column($this->fields->columns(), 'key');
        $listed = [];
        foreach ($this->pages() as $p) $listed[$this->settings->pageKey($p)] = $p;

        $todo = [];
        $errors = [];
        $skipped = 0;
        foreach (array_values($changes) as $c) {
            $c = is_array($c) ? $c : [];
            [$pageIn, $key, $value] = array_map(fn ($f) => is_scalar($c[$f] ?? null) ? trim((string) $c[$f]) : '', ['page_name', 'key', 'value']);
            $key = strtolower($key);
            if ($key === 'flow' || $key === ShopDetails::KEY || in_array($key, ChatbotFields::RESERVED, true)) { $skipped++; continue; }
            $page = $listed[$this->settings->pageKey($pageIn)] ?? null;
            $error = $page === null ? 'This page is not on the chatbot list.' : (in_array($key, $columns, true) ? $this->valueError($key, $value) : 'Unknown column.');
            if ($error === null && isset($c['value']) && !is_scalar($c['value'])) $error = 'The value must be text.';
            if ($error !== null) { $errors[] = ['page_name' => $pageIn, 'key' => $key, 'error' => $error]; continue; }
            if ($value === '' && !$blanksEmpty) continue;
            $todo[$this->settings->pageKey($page) . "\0" . $key] = [$page, $key, $value]; // parehong cell: ang huli ang masusunod
        }
        if ($errors) {
            return response()->json(['error' => count($errors) . (count($errors) === 1 ? ' field' : ' fields') . ' cannot be saved, so nothing was saved.', 'errors' => array_slice($errors, 0, 50)], 422);
        }

        $undo = [];
        $unchanged = 0;
        $pages = [];
        DB::transaction(function () use ($todo, &$undo, &$unchanged, &$pages) {
            foreach ($todo as [$page, $key, $value]) {
                $before = (string) $this->settings->get($page, ChatbotFields::PROVIDER, $key);
                if ($value === '') {
                    $actives = $this->settings->pageQuery($page)->where('provider', ChatbotFields::PROVIDER)->where('key', $key)->where('active', true)->get();
                    foreach ($actives as $s) $this->settings->deactivate($s, Auth::id());
                    $changed = $actives->isNotEmpty();
                } else {
                    $changed = $this->settings->set($page, ChatbotFields::PROVIDER, $key, $value, false, Auth::id())['status'] !== 'unchanged';
                }
                if (!$changed) { $unchanged++; continue; }
                $undo[] = ['page_name' => $page, 'key' => $key, 'value' => $before];
                $pages[$this->settings->pageKey($page)] = true;
            }
        });

        return response()->json(['saved' => count($undo), 'unchanged' => $unchanged, 'skipped' => $skipped, 'pages' => count($pages), 'undo' => $undo]);
    }

    /**
     * Ang paste sa Edit ng isang page: ang AI ang pumipili ng field ng bawat cell (PasteFieldAi). Mapping lang ang sagot,
     * hindi value; walang sine-save dito. fallback: walang key, pumalya o mali ang sagot: ang dating header/position.
     */
    public function pasteMap(Request $request, PasteFieldAi $ai)
    {
        $this->checkAccess();
        $page = $this->listedPage($this->str($request, 'page_name'));
        if ($page === null) return response()->json(['error' => 'This page is not on the chatbot list.'], 422);
        $text = fn ($list) => is_array($list) && array_is_list($list) && count($list) <= self::MAX_PASTE_CELLS
            && !array_filter($list, fn ($c) => !is_scalar($c) && $c !== null) ? array_map(fn ($c) => (string) $c, $list) : null;
        $cells = $text($request->input('cells'));
        if (!$cells || !array_filter($cells, fn ($c) => trim($c) !== '')) return response()->json(['error' => 'Nothing to map.'], 422);
        $header = $request->filled('header') ? $text($request->input('header')) : null;

        $fields = array_values(array_filter($this->fields->columns(), fn ($c) => $c['key'] !== 'flow' && $c['key'] !== ShopDetails::KEY));
        $guesses = $request->input('guesses');
        $res = $ai->map($cells, $header, $fields, is_array($guesses) && array_is_list($guesses) ? $guesses : []);
        if ($res === null) {
            $note = (string) config('services.openai.key') === '' ? 'AI mapping is off (no OpenAI key), so the header/position mapping was used.'
                : 'AI could not map this paste, so the header/position mapping was used.';
            return response()->json(['fallback' => true, 'note' => $note]);
        }
        Log::info('chatbot paste map', ['page' => $page, 'cells' => count($cells), 'model' => $res['model'],
            'tokens_in' => $res['tokens_in'], 'tokens_out' => $res['tokens_out'], 'cost_usd' => $res['cost_usd']]);

        // missing: ang mga Seq na walang column pa (ang "Add Seq" sa preview ang gagawa).
        return response()->json(['mapping' => $res['mapping']] + ($res['missing'] ? ['missing' => $res['missing']] : []));
    }

    /** "+ Column": bagong botfield para sa lahat ng page. */
    public function column(Request $request)
    {
        $this->checkAccess();
        // Spec 424: what the column is used for (Orders, Appointments or Both); none = Both, as every column before.
        $usedFor = $this->str($request, 'used_for', 20);
        if ($usedFor !== '' && !isset(ChatbotFields::USED_FOR[$usedFor])) return response()->json(['error' => 'Used for: Orders, Appointments or Both.'], 422);
        // Amendment 424-1: the explicit change of an existing column's Used for (this company only), by the set-up roles.
        if ($request->boolean('change')) {
            if (!$this->canSetUp()) return response()->json(['error' => 'Only the CEO or Owner can change what a column is used for.'], 403);
            $col = $usedFor === '' ? null : $this->fields->changeUsedFor($this->str($request, 'name', 100), $usedFor);
            if ($col === null) return response()->json(['error' => 'Only a column added with + Column can change what it is used for.'], 422);

            return response()->json($col + ['kind' => ChatbotFields::kind($col['key']), 'changed' => true]);
        }
        $col = $this->fields->add($this->str($request, 'name', 100), $usedFor === '' ? null : $usedFor);
        if ($col === null) return response()->json(['error' => 'Use letters or numbers (ACTIVE is taken); at most ' . ChatbotFields::MAX_ADDED . ' added columns.'], 422);

        return response()->json($col + ['kind' => ChatbotFields::kind($col['key'])]);
    }

    /**
     * Ang daan ng chatbot ng page: Botcake o ang Forbeast Gateway (chatbot.provider, may history). Access gaya ng isang cell;
     * ang gateway ay mapipili lang kapag naka-set up (GATEWAY_URL) at may gumaganang Forbeast token ang bawat page (o GATEWAY_KEY).
     */
    public function provider(Request $request)
    {
        $this->checkAccess();
        $names = $request->input('page_names');
        $names = is_array($names) ? array_values($names) : [$request->input('page_name')];
        $provider = strtolower($this->str($request, 'provider', 20));
        if (count($names) < 1 || count($names) > self::MAX_BULK_PAGES) return response()->json(['error' => 'Pick 1 to ' . self::MAX_BULK_PAGES . ' pages.'], 422);
        // Lahat o wala: isang page na wala sa listahan ay walang binabago.
        $pages = [];
        foreach ($names as $name) {
            $page = is_scalar($name) ? $this->listedPage(mb_substr(trim((string) $name), 0, 255)) : null;
            if ($page === null) return response()->json(['error' => 'This page is not on the chatbot list.'], 422);
            $pages[$page] = $page;
        }
        if (!in_array($provider, ChatbotProvider::ALL, true)) return response()->json(['error' => 'Pick Botcake or Forbeast.'], 422);
        if ($provider === ChatbotProvider::GATEWAY && !ChatbotProvider::gatewayReady()) {
            return response()->json(['error' => 'Forbeast is not set up yet.'], 422);
        }
        // Gateway: ang bawat page ay may gumaganang token sa aktibong gateway nito (forbeast, o incepxionbot).
        $missing = $provider === ChatbotProvider::GATEWAY ? array_filter($pages, fn ($p) => !app(ForbeastPageSetup::class)->on(Gateways::active($p))->ready($p)) : [];
        if ($missing) return response()->json(['error' => ForbeastPageSetup::NEEDS_TOKEN . ': ' . implode(', ', array_slice(array_values($missing), 0, 10)) . '. ' . ForbeastPageSetup::NEW_TOKEN_HINT], 422);
        // Ang iisang "Replies via" (Bot N): kasama ang address ng gateway (chatbot.gateway_app) sa parehong save. Ang
        // Botcake ay hindi gumagalaw sa address.
        $route = $provider === ChatbotProvider::GATEWAY && $request->filled('gateway_app') ? strtolower($this->str($request, 'gateway_app', 30)) : null;
        if ($route !== null) {
            $routes = Gateways::routes();
            if (count($routes) < 2) return response()->json(['error' => 'Only one gateway address is set up.'], 422);
            if (!array_key_exists($route, $routes)) {
                return response()->json(['error' => 'Pick ' . implode(' or ', array_map(fn ($k) => Gateways::routeLabel($k), array_keys($routes))) . '.'], 422);
            }
            // Ang page na walang gumaganang token sa Meta app ng address na ito ay hindi malilipat doon (ang kasalukuyang pili
            // ay pwedeng i-save ulit). Hindi pa alam (hal. galing sa Botcake, kaya walang health check): itinatanong ngayon sa
            // gateway (ang Test ng page); hindi masagot: hindi rin pinapayagan.
            $setup = app(ForbeastPageSetup::class);
            $notOk = array_filter($pages, function ($p) use ($route, $provider, $setup) {
                if (ChatbotProvider::name($p) === $provider && Gateways::route($p) === $route) return false;
                $apps = $setup->apps($p);
                if ($apps === null) {
                    // Basa lang (walang isinusulat na status o webhook): ang token ng page kada app, saka itinatabi.
                    $probe = $setup->probe(trim((string) $this->settings->get($p, 'botcake', 'page_id')), $setup->token($p), $p);
                    if ($probe['status'] === 'ok') {
                        $setup->keepApps($p, $probe['apps'] ?? null);
                        $setup->keepComments($p, $probe['comments'] ?? null);
                    }
                    $apps = $probe['apps'] ?? null;
                    // Sumagot ang gateway pero walang "apps" (lumang bersyon): hindi alam, kaya gaya ng dati. Hindi sumagot: hindi.
                    if ($apps === null) return $probe['status'] !== 'ok';
                }

                return ($apps[$route] ?? null) !== 'ok';
            });
            if ($notOk) {
                return response()->json(['error' => Gateways::routeLabel($route) . ' is not connected for: ' . implode(', ', array_slice(array_values($notOk), 0, 10))
                    . '. Connect the page to that app first (incepxionbot.com or app.forbeast.app), then pick it again.'], 422);
            }
        }
        // Spec 324: a page that Botcake says Meta restricts (a known block) is moved to the gateway only after the person saw the
        // block and its date and confirmed (the page asks, then sends confirm_block).
        if ($provider === ChatbotProvider::GATEWAY && GatewayFailover::on() && !$request->boolean('confirm_block')) {
            $blocks = [];
            foreach ($pages as $p) {
                if (ChatbotProvider::name($p) === ChatbotProvider::GATEWAY) continue;
                $until = app(PageRestriction::class)->until(trim((string) $this->settings->get($p, 'botcake', 'page_id')));
                if ($until !== null) $blocks[] = ['page' => $p, 'until' => $until->format('Y-m-d H:i')];
            }
            if ($blocks) {
                return response()->json(['needs_confirm' => true, 'blocks' => $blocks, 'error' => 'Meta restricts ' . implode(', ', array_map(fn ($b) => $b['page'] . ' until ' . $b['until'], array_slice($blocks, 0, 10)))
                    . ' (Botcake said so). Replies on the gateway may fail until then. Move to the gateway anyway?'], 409);
            }
        }
        $status = DB::transaction(fn () => array_map(function ($page) use ($provider, $route) {
            if ($route !== null) $this->settings->set($page, ChatbotFields::PROVIDER, Gateways::ROUTE_KEY, $route, false, Auth::id(), true);

            return $this->settings->set($page, ChatbotFields::PROVIDER, 'provider', $provider, false, Auth::id())['status'];
        }, $pages));

        return response()->json(['status' => reset($status), 'provider' => $provider, 'pages' => array_values($pages)] + ($route !== null ? ['gateway_app' => $route] : []));
    }

    /**
     * Aling gateway ang sumasagot (chatbot.gateway) kapag gateway ang provider ng page: forbeast o incepxionbot, naka-set up
     * at may gumaganang token ang page doon. Lahat o wala, may history (ang user). Ang pili ng tao ay hindi kailanman
     * ibinabalik ng bantay.
     */
    public function gateway(Request $request)
    {
        $this->checkAccess();
        $names = $request->input('page_names');
        $names = is_array($names) ? array_values($names) : [$request->input('page_name')];
        $gateway = strtolower($this->str($request, 'gateway', 20));
        if (count($names) < 1 || count($names) > self::MAX_BULK_PAGES) return response()->json(['error' => 'Pick 1 to ' . self::MAX_BULK_PAGES . ' pages.'], 422);
        $pages = [];
        foreach ($names as $name) {
            $page = is_scalar($name) ? $this->listedPage(mb_substr(trim((string) $name), 0, 255)) : null;
            if ($page === null) return response()->json(['error' => 'This page is not on the chatbot list.'], 422);
            $pages[$page] = $page;
        }
        if (!Gateways::valid($gateway) || !Gateways::setUp($gateway)) {
            return response()->json(['error' => 'Pick ' . implode(' or ', array_map(fn ($g) => Gateways::label($g), Gateways::setUpList()) ?: ['a gateway that is set up']) . '.'], 422);
        }
        $missing = array_filter($pages, fn ($p) => !app(ForbeastPageSetup::class)->on($gateway)->ready($p));
        if ($missing) return response()->json(['error' => 'Add the ' . Gateways::label($gateway) . ' token first: ' . implode(', ', array_slice(array_values($missing), 0, 10))], 422);
        $status = DB::transaction(fn () => array_map(fn ($page) => $this->settings->set($page, ChatbotFields::PROVIDER, Gateways::KEY, $gateway, false, Auth::id(), true)['status'], $pages));

        return response()->json(['status' => reset($status), 'gateway' => $gateway, 'pages' => array_values($pages)]);
    }

    /**
     * Aling address ng forbeast gateway ang tinatawag para sa page (chatbot.gateway_app): isa sa GATEWAY_URL at GATEWAY_URLS,
     * kapag higit sa isa ang naka-configure. Lahat o wala, may history (ang user).
     */
    public function gatewayApp(Request $request)
    {
        $this->checkAccess();
        $names = $request->input('page_names');
        $names = is_array($names) ? array_values($names) : [$request->input('page_name')];
        $route = strtolower($this->str($request, 'gateway_app', 30));
        if (count($names) < 1 || count($names) > self::MAX_BULK_PAGES) return response()->json(['error' => 'Pick 1 to ' . self::MAX_BULK_PAGES . ' pages.'], 422);
        $pages = [];
        foreach ($names as $name) {
            $page = is_scalar($name) ? $this->listedPage(mb_substr(trim((string) $name), 0, 255)) : null;
            if ($page === null) return response()->json(['error' => 'This page is not on the chatbot list.'], 422);
            $pages[$page] = $page;
        }
        $routes = Gateways::routes();
        if (count($routes) < 2) return response()->json(['error' => 'Only one gateway address is set up.'], 422);
        if (!array_key_exists($route, $routes)) {
            return response()->json(['error' => 'Pick ' . implode(' or ', array_map(fn ($k) => Gateways::routeLabel($k), array_keys($routes))) . '.'], 422);
        }
        $status = DB::transaction(fn () => array_map(fn ($page) => $this->settings->set($page, ChatbotFields::PROVIDER, Gateways::ROUTE_KEY, $route, false, Auth::id(), true)['status'], $pages));

        return response()->json(['status' => reset($status), 'gateway_app' => $route, 'pages' => array_values($pages)]);
    }

    /**
     * Ang Forbeast token ng page mula sa row (access gaya ng isang cell): may token = i-save, saka Test at webhook; clear =
     * DELETE ng webhook at tanggal ang token at secret; wala sa dalawa = Test ulit. Ang sagot ay ang info lang (huling 4).
     */
    public function forbeastToken(Request $request)
    {
        $this->checkSetup();
        $page = $this->listedPage($this->str($request, 'page_name'));
        if ($page === null) return response()->json(['error' => 'This page is not on the chatbot list.'], 422);
        $setup = app(ForbeastPageSetup::class);

        if ($request->boolean('clear')) {
            $setup->disconnect($page, Auth::id());
            return response()->json(['status' => 'cleared', 'forbeast' => $setup->info($page)]);
        }
        $token = trim($this->str($request, 'token', 500));
        if ($token !== '') $this->settings->set($page, ForbeastPageSetup::PROVIDER, 'token', $token, true, Auth::id());
        $res = $setup->connect($page, Auth::id());

        return response()->json(['status' => $res['status'], 'forbeast' => ['status' => $res['status'], 'name' => $res['name'], 'error' => $res['error']] + $setup->info($page)]);
    }

    /**
     * Spec 354: ang gateway na may "Get a new token from incepxionbot" sa Connections, o null. CEO lang, at kapag naka-link
     * ang site: ang gateway na tinatawag ng site (ForbeastSite::gateway(), forbeast muna), dahil ang adopt ng bagong
     * token ay pinipirmahan nito at sa token nito isinusulat.
     */
    private function newTokenGateway(): ?string
    {
        return \App\Support\AccountRoles::isCeoOrOwner($this->role()) ? ForbeastSite::gateway() : null;
    }

    /**
     * Spec 354: "Get a new token from incepxionbot" (CEO lang). Hinihingi sa Forbeast, sa parehong client at auth ng take at
     * transfer (POST /v1/site/pages/{id}/token, actor = pangalan ng user). 202 = hiningi; ang token ay darating sa adopt na
     * mode token, saka ang Test nito. Walang isinusulat dito, at hindi nalilipat ang page.
     */
    public function newToken(Request $request)
    {
        if (!\App\Support\AccountRoles::isCeoOrOwner($this->role())) abort(403);
        if (!ForbeastSite::linked()) return response()->json(['error' => 'This site is not linked to Forbeast.'], 422);
        $page = $this->listedPage($this->str($request, 'page_name'));
        if ($page === null) return response()->json(['error' => 'This page is not on the chatbot list.'], 422);
        $metaPageId = trim((string) $this->settings->get($page, 'botcake', 'page_id'));
        if (!preg_match('/^\d{1,20}$/', $metaPageId)) return response()->json(['error' => 'This page has no Page ID, so no token can be asked for.'], 422);
        $user = Auth::user();
        $actor = mb_substr(ForbeastSite::squash((string) $user->name) ?: (string) $user->email, 0, 150);

        $res = app(ForbeastSite::class)->newToken($metaPageId, $actor);
        if (!$res['ok']) return response()->json(['error' => $res['error']], $res['status'] === 0 ? 502 : 422);

        return response()->json(['status' => 'requested', 'message' => 'Requested. Waiting for the new token from incepxionbot…'], 202);
    }

    /**
     * Ang Connections popup ng page (setup roles): GET = ang dalawang card; POST botcake / forbeast = subok, takeover check
     * (409 hanggang may confirm), saka save; botcake-test / forbeast-test = Test ng naka-save na token; forbeast-clear / botcake-clear =
     * Clear; chat-block = "Fix chat block". Huling 4 lang ng token.
     */
    public function connections(Request $request, string $provider = '')
    {
        $this->checkSetup();
        $page = $this->listedPage($this->str($request, 'page_name'));
        if ($page === null) return response()->json(['error' => 'This page is not on the chatbot list.'], 422);
        $connections = app(\App\Services\Chatbot\ChatbotConnections::class);
        if ($provider === '') return response()->json($connections->info($page));

        $args = [$page, $this->str($request, 'page_id', 100), $this->str($request, 'token', 1000), $request->boolean('confirm'), Auth::id()];
        $started = now();
        // Ang pangalawang gateway: ang card nito ay kapag naka-set up lang (INCEPXIONBOT_URL).
        if (str_starts_with($provider, Gateways::INCEPXIONBOT) && !Gateways::setUp(Gateways::INCEPXIONBOT)) {
            return response()->json(['error' => Gateways::label(Gateways::INCEPXIONBOT) . ' is not set up yet.'], 422);
        }
        $res = match ($provider) {
            'botcake' => $connections->saveBotcake(...$args),
            'forbeast' => $connections->saveForbeast(...$args),
            'incepxionbot' => $connections->saveForbeast(...[...$args, Gateways::INCEPXIONBOT]),
            'botcake-test' => $connections->testBotcake($page, Auth::id()),
            'forbeast-test' => $connections->testForbeast($page, Auth::id()),
            'incepxionbot-test' => $connections->testForbeast($page, Auth::id(), Gateways::INCEPXIONBOT),
            'forbeast-clear' => $connections->clearForbeast($page, Auth::id()),
            'botcake-clear' => $connections->clearBotcake($page, $args[1], Auth::id()),
            'incepxionbot-clear' => $connections->clearForbeast($page, Auth::id(), Gateways::INCEPXIONBOT),
            default => $connections->fixChatBlock($page, $request->boolean('confirm'), Auth::id()),
        };
        // Ang pangalan ng page sa Facebook: sa Botcake Save (naitala) at Test, at sa gateway Save at Test (ang nabasa ng probe
        // nito ay naitala na, kaya ang iba lang ang sinusubukan kapag hindi). Hindi sa pagbukas ng popup.
        $skip = match (true) {
            $provider === 'botcake' && $res['http'] === 200, $provider === 'botcake-test' => [],
            in_array($provider, ['forbeast-test', 'incepxionbot-test'], true) && $res['http'] === 200 => [strtok($provider, '-')],
            in_array($provider, ['forbeast', 'incepxionbot'], true) && $res['http'] === 200 => [$provider],
            default => null,
        };
        if ($skip !== null) $this->facebookName($page, $skip, $skip ? $started : null);

        return response()->json($res['body'] + ['connections' => $connections->info($this->listedPage($page) ?? $page)], $res['http']);
    }

    /** ACTIVE On (isulat ang block at i-publish) o Off (i-unpublish lang). Ang error ng Botcake ay walang binabago dito. */
    public function active(Request $request)
    {
        $this->checkSetup();
        $page = $this->listedPage($this->str($request, 'page_name'));
        if ($page === null) return response()->json(['error' => 'This page is not on the chatbot list.'], 422);

        $connections = app(\App\Services\Chatbot\ChatbotConnections::class);
        // Pindot ng staff: sa rate key ng setup, hindi naghihintay sa mga padala ng page.
        if ($request->boolean('on')) {
            // Ang On ay pinapalitan ang buong Default Reply: ang ibang site ay kailangan ng confirm (ang hindi masuri ay hindi humaharang, gaya ng dati).
            $ask = $request->boolean('confirm') ? null : $connections->guard(trim((string) $this->settings->get($page, 'botcake', 'page_id')),
                trim((string) $this->settings->get($page, 'botcake', 'token')), (string) $this->settings->get($page, 'botcake', 'chat.key'), true, $page);
            if ($ask !== null) return response()->json($ask['body'] + ['active' => $this->settings->get($page, ChatbotFields::PROVIDER, 'active') !== '0'], $ask['http']);
            $r = $connections->chatBlock($page, Auth::id(), true);
        } else {
            $r = app(BotcakeChatBlock::class)->turnOff($page, Auth::id(), true);
            if ($r['ok']) $connections->stampOff($page, Auth::id());
        }

        return response()->json([
            'active' => $this->settings->get($page, ChatbotFields::PROVIDER, 'active') !== '0',
            'error' => $r['ok'] ? null : $r['error'],
        ]);
    }

    /**
     * "+ Page": bago (pangalan, Botcake ID at token) o mula sa page na nasa page settings na (ang kulang lang ang
     * kailangan). Isinusulat gaya ng page settings (PageSettings::set; ang token ay secret), saka ang Test token nito, at
     * kapag pumasa, ang On (BotcakeChatBlock::turnOn). Spec 271: kailangang pumasa rin ang shipping status setup check
     * (ChatblastSetupCheck); pumalya ang token test, ang check o ang Botcake: hindi naidagdag at walang naiiwang bago (422,
     * may "missing" at "retry"). Pumalya lang ang On: naka-save ang page pero Off.
     */
    public function addPage(Request $request)
    {
        $this->checkSetup();
        $page = $this->settings->normPage($this->str($request, 'page_name'));
        $pageId = $this->str($request, 'page_id', 100);
        $token = $this->str($request, 'token', 1000);
        if ($page === '') return response()->json(['error' => 'The page name is required.'], 422);
        // Spec 368c #24: a page with a company row must be the user's company's (368b); a new page gets the adding user's
        // company row, except on a server with one company (no row, as today).
        $tagged = Company::tagOf($page);
        // Spec 368d item 6: page_settings is unique on (page, provider, key), so another company's page name is refused.
        // Spec 368e item 2: also a name with no company row that already exists on the server (page settings in any state,
        // or orders that are not the company's): only the owner may tag it. One active company: no read, as before.
        if (Company::pageNameTaken($page)) return response()->json(['error' => Company::PAGE_NAME_TAKEN], 422);
        if ($tagged !== null) Company::ensurePage($page); // spec 368b: never another company's page
        $tag = $tagged === null && !(Company::single() && Company::isDefault()) ? Company::current() : null;
        if ($this->listedPage($page) !== null) return response()->json(['error' => 'This page is already on the list.'], 422);

        $idGiven = $pageId !== '';
        $pageId = $pageId !== '' ? $pageId : trim((string) $this->settings->get($page, 'botcake', 'page_id'));
        $hasToken = $token !== '' || trim((string) $this->settings->get($page, 'botcake', 'token')) !== '';
        if ($pageId === '' || !$hasToken) return response()->json(['error' => 'A Botcake ID and a token are needed.'], 422);
        if ($errors = $this->settings->validate($page, 'botcake', 'page_id', $pageId)) return response()->json(['error' => reset($errors)], 422);
        // Isang Botcake ID, isang page: ang pangalawang page na may parehong ID ay aagaw sa mga chat ng una (mawawala).
        $owner = PageSetting::where('provider', 'botcake')->where('key', 'page_id')->where('active', true)->where('value', $pageId)
            ->pluck('page_name')->first(fn ($p) => $this->settings->pageKey($p) !== $this->settings->pageKey($page));
        if ($owner !== null && Company::ofPage($owner) !== Company::current()) {
            // Spec 368b: another company's page is not named.
            return response()->json(['error' => "Botcake ID {$pageId} is already used by a page of another company."], 422);
        }
        if ($owner !== null) {
            // Ang kilalang pangalan ng ID sa Facebook (naitala na; walang tawag dito), para makita kung aling row ang tama.
            $fb = collect(app(FacebookName::class)->overview())->first(fn ($o) => $o['page_id'] === $pageId && $o['name'] !== null);
            return response()->json(['error' => "Botcake ID {$pageId} is already used by {$owner}." . ($fb ? ' Facebook name: ' . $fb['name'] . '.' : '')], 422);
        }
        // Ang block ay papalit sa Default Reply: ang ibang site ay kailangan ng confirm bago may isulat.
        $connections = app(\App\Services\Chatbot\ChatbotConnections::class);
        $ask = $request->boolean('confirm') ? null : $connections->guard($pageId, $token !== '' ? $token : trim((string) $this->settings->get($page, 'botcake', 'token')),
            (string) $this->settings->get($page, 'botcake', 'chat.key'), false, $page);
        if ($ask !== null) return response()->json($ask['body'], $ask['http']);

        // Spec 271: ang hindi naidagdag ay ibinabalik sa dati (undoAdd), kaya tinatandaan muna ang huling id at ang active na row ng page.
        // Amendment 441-4: a page that never had a row (before this add) gets the default flow of its type once it is added.
        $new = \App\Services\Chatbot\DefaultFlows::isNewPage($page);
        $lastId = (int) PageSetting::max('id');
        $activeBefore = $this->settings->pageQuery($page)->where('active', true)->pluck('id')->all();
        if ($tag !== null) $this->settings->set($page, Company::PROVIDER, Company::KEY, $tag, false, Auth::id(), true); // undone with the rest (undoAdd)
        $this->settings->set($page, 'botcake', 'page_id', $pageId, false, Auth::id());
        if ($token !== '') $this->settings->set($page, 'botcake', 'token', $token, true, Auth::id());
        BotcakeChat::forgetPageMap();

        try {
            $check = app(BotcakePageSetup::class)->check($page);
        } catch (Throwable $e) {
            report($e);
            $check = ['status' => 'error', 'error' => 'Botcake: no answer'];
        }

        // Spec 271: idinadagdag lang kapag pumasa ang token at kumpleto ang shipping status setup (flow, custom field, template).
        $refused = $this->setupRefusal($check);
        if ($refused !== null) {
            $this->undoAdd($page, $lastId, $activeBefore);
            return response()->json($refused + ['token_test' => $check['status'], 'retry' => true], 422);
        }

        // Pumasa ang token at ang setup: ise-setup agad gaya ng On (key, block, publish). Pumalya ang On: naka-save pero Off.
        $listed = $this->listedPage($page) ?? $page;
        \App\Services\Chatbot\DefaultFlows::linkNewPage($listed, $new, Auth::id());
        $r = $connections->chatBlock($listed, Auth::id());
        $on = $r['ok'];
        $error = $on ? null : $r['error'] . ' The bot stays Off.';
        if (!$on) $this->settings->set($listed, ChatbotFields::PROVIDER, 'active', '0', false, Auth::id(), true);
        if ($idGiven) $this->facebookName($listed);

        return response()->json(['page' => $listed, 'token_test' => $check['status'], 'active' => $on, 'error' => $error]);
    }

    /**
     * Bakit hindi maidadagdag ang page (null = maidadagdag): ang error ng Botcake, ang pumalyang token test, o ang kulang
     * sa shipping status setup (ang mga dahilan ng ChatblastSetupCheck, isa kada linya sa "missing").
     * @return array{error: string, missing?: array<int, string>}|null
     */
    private function setupRefusal(array $check): ?array
    {
        $setup = $check['check'] ?? null;
        if ($check['status'] === 'invalid') {
            return ['error' => 'The token test failed (token invalid), so the page was not added. Check the Botcake ID and token, then Check again.'];
        }
        if ($check['status'] !== 'ok' || !is_array($setup) || ($setup['status'] ?? null) !== 'checked') {
            $why = (string) ($setup['error'] ?? $check['error'] ?? '') ?: 'Botcake: no answer';
            return ['error' => 'Botcake did not answer (' . $why . '), so the page was not added. Try Check again in a minute.'];
        }
        if (empty($setup['ok'])) {
            return ['error' => 'The shipping status setup is not complete in Botcake, so the page was not added. Fix these in Botcake, then Check again:',
                'missing' => array_values(array_map('strval', (array) ($setup['x'] ?? []))) ?: ['The setup check failed']];
        }

        return null;
    }

    /**
     * Ang "+ Page" na hindi naidagdag ay walang naiiwan: ang mga row ng page na isinulat nito (id > $lastId: ang ID, ang
     * token, ang token status at ang resulta ng check) ay inaalis, at ang dating active na napalitan nito ay ibinabalik.
     * @param array<int, int> $activeBefore
     */
    private function undoAdd(string $page, int $lastId, array $activeBefore): void
    {
        // Amendment 441-4: marked, so a retry of this page still counts as a new page (DefaultFlows::isNewPage).
        foreach ($this->settings->pageQuery($page)->where('active', true)->where('id', '>', $lastId)->get() as $s) $this->settings->deactivate($s, Auth::id(), \App\Services\Chatbot\DefaultFlows::UNDONE_ADD);
        if ($activeBefore) {
            foreach ($this->settings->pageQuery($page)->whereIn('id', $activeBefore)->where('active', false)->get() as $s) {
                $s->update(['active' => true, 'replaced_at' => null]);
            }
        }
        PageSettings::forget($page);
        BotcakeChat::forgetPageMap();
        \App\Services\ChatblastReady::forget($this->settings->pageKey($page));
    }

    /**
     * Ang Check ng isang page: ang naka-cache (GET), o kinukuwenta ulit kasama ang mga link ng larawan (POST, "Check
     * again"; naka-queue rin ang content check ng page, dahil may tanong ito sa AI).
     */
    public function check(Request $request, ChatbotPageCheck $check)
    {
        $this->checkAccess();
        $page = $this->listedPage($this->str($request, 'page_name'));
        if ($page === null) return response()->json(['error' => 'This page is not on the chatbot list.'], 422);
        if ($request->isMethod('post')) \App\Jobs\RunChatbotContentCheck::dispatch($page);

        return response()->json(['page' => $page] + $check->check($page, $request->isMethod('post')));
    }

    /**
     * Preview: ang mga pangunahing text (Main Flow, Main Flow 2, Fill-Up Form, Loop 3 Form, Seq 1–20) gaya ng makikita ng
     * isang sample na customer, pinupunan gaya ng FlowRun::vars (ang botfield na may variable ay isang antas lang). Walang
     * isinusulat.
     */
    public function preview(Request $request)
    {
        $this->checkAccess();
        $page = $this->listedPage($this->str($request, 'page_name'));
        if ($page === null) return response()->json(['error' => 'This page is not on the chatbot list.'], 422);

        $bot = app(ChatbotPage::class)->botfields($page);
        $run = [
            'last_input' => '', 'full_name' => self::SAMPLE_NAME, 'first_name' => explode(' ', self::SAMPLE_NAME)[0], 'psid' => 'SAMPLE',
            'page_id' => (string) $this->settings->get($page, 'botcake', 'page_id'), 'page_name' => $page,
            'current_date' => now('Asia/Manila')->toDateString(), 'last_interaction' => now('Asia/Manila')->format('Y-m-d H:i'),
            'replies_via' => ChatbotProvider::repliesVia($page, ChatbotProvider::via($page, null)),
        ];
        $base = ChatbotVars::merge($bot, $run);
        $labels = array_column($this->fields->columns(), 'label', 'key');
        $text = fn (string $key) => trim($bot[$key] ?? '') === '' ? null : ChatbotVars::interpolate((string) $bot[$key], $base);
        $image = fn (string $key) => $this->isImageUrl(trim($bot[$key] ?? '')) ? trim($bot[$key]) : null;

        $items = [];
        $add = function (string $label, ?string $text, ?string $image) use (&$items) {
            if ($text !== null || $image !== null) $items[] = ['label' => $label, 'text' => $text, 'image' => $image];
        };
        $add($labels['picture'] ?? 'PICTURE', null, $image('picture'));
        foreach (['main_flow', 'main_flow_2', 'fill_up_form', 'loop_3_form'] as $key) $add($labels[$key] ?? $key, $text($key), null);
        for ($i = 1; $i <= 20; $i++) $add($labels['seq_' . $i] ?? 'Seq ' . $i, $text('seq_' . $i), $image('seq_img_' . $i));
        for ($i = 1; $i <= 4; $i++) $add($labels['after_order_' . $i] ?? 'After Order ' . $i, $text('after_order_' . $i), $image('after_order_img_' . $i));

        return response()->json(['page' => $page, 'sample' => self::SAMPLE_NAME, 'items' => $items]);
    }

    /** History ng isang botfield ng page: lahat ng bersyon, bago muna. Ang secret ay "(hidden)". */
    public function history(Request $request)
    {
        $this->checkAccess();
        $page = $this->listedPage($this->str($request, 'page_name'));
        $key = strtolower($this->str($request, 'key'));
        if ($page === null) return response()->json(['error' => 'This page is not on the chatbot list.'], 422);
        // Spec 421: the new Product fields have a history before any page uses them (an empty one); 'flow' reads flow_id.
        $known = $this->fields->isColumn($key) || in_array($key, ['active', 'flow', ...\App\Services\Chatbot\PageSettingsScreen::EXTRA_KEYS], true);
        if (!$known || \App\Services\PageSettings::isSystemKey(ChatbotFields::PROVIDER . '.' . $key) && !in_array($key, ['active'], true)) return response()->json(['error' => 'Unknown column.'], 422);

        $rows = $this->settings->pageQuery($page)->where('provider', ChatbotFields::PROVIDER)->where('key', $key)->orderByDesc('id')->limit(self::HISTORY_LIMIT)->get();
        $names = $this->userNames($rows->pluck('created_by'));

        return response()->json(['versions' => $rows->map(fn ($s) => [
            'id' => $s->id, 'value' => $this->shown($s), 'secret' => (bool) $s->is_secret, 'current' => (bool) $s->active,
            'by' => $this->who($s, $names), 'at' => $s->created_at?->timezone('Asia/Manila')->format('Y-m-d H:i'),
            'restorable' => !$s->active && $this->restorable($s),
        ])->all()]);
    }

    /** Restore: ibinabalik ang lumang bersyon sa pamamagitan ng PageSettings::set (kaya bagong row din ito sa history). */
    public function restore(Request $request)
    {
        $this->checkAccess();
        $s = PageSetting::find((int) $this->str($request, 'id', 20));
        $page = $s ? $this->listedPage((string) $s->page_name) : null;
        // Spec 368m review: a shared channel's old row of another company is not restored here (PageSettings::ownsRow).
        if (!$s || $page === null || !$this->restorable($s) || !PageSettings::ownsRow($s)) return response()->json(['error' => 'This version cannot be restored here.'], 422);
        $value = trim((string) $s->plainValue());
        if ($value === '' || ($error = $this->valueError($s->key, $value))) return response()->json(['error' => $error ?? 'This version is empty.'], 422);

        $res = $this->settings->set($page, ChatbotFields::PROVIDER, $s->key, $value, false, Auth::id());

        return response()->json(['status' => $res['status'], 'key' => $s->key, 'value' => $res['setting']->plainValue()]);
    }

    /**
     * Changes: ang mga pagbabago sa lahat ng chatbot page (provider chatbot, at ang Botcake ID at token ng grid), bago
     * muna, 50 kada pahina. Bawat row ay ipinapares sa nauna nitong bersyon (parehong page, provider at key). Filter:
     * page, user, field (key, o "botcake.page_id"), at petsa (Manila, kasama ang dulo).
     */
    public function changes(Request $request)
    {
        $this->checkAccess();
        $page = $this->str($request, 'page');
        $field = strtolower($this->str($request, 'field', 120));
        $user = $this->str($request, 'user', 20);

        // Ang "_all" ay hindi page; ang AI site default lang nito ang kasama (ipinapakita bilang "Site default").
        // Spec 368b: the changes of the company's pages and its own "all pages" row only (no clause with one company).
        $q = $page !== '' ? $this->settings->pageQuery($page) : PageSetting::query();
        if (Company::single()) {
            Company::scope($q, 'page_name');
        } else {
            $co = Company::current();
            $q->whereNotIn('page_name', array_values(array_diff(Company::allPages(), [Company::allPage($co)])));
            if (Company::isDefault($co)) Company::scope($q, 'page_name', $co);
            else $q->where(fn ($w) => $w->whereIn('page_name', Company::pages($co))->orWhere('page_name', Company::allPage($co)));
        }
        // Spec 421: another team's pages are not shown while the org chart switch is on (the "all pages" rows stay).
        if (($team = \App\Support\OrgChart\TeamScope::byChart()) !== null) {
            $q->where(fn ($w) => \App\Support\OrgChart\TeamScope::narrow($w, 'page_name', $team)->orWhereIn('page_name', \App\Support\Company::allPages()));
        }
        $q->where(fn ($s) => $s->whereNotIn('page_name', \App\Support\Company::allPages())
                ->orWhere(fn ($a) => $a->where('provider', ChatbotFields::PROVIDER)->whereIn('key', ChatbotAiSettings::keys())))
            // Spec 421: nor the problem acks and the restriction marks (system keys).
            ->where(fn ($w) => $w->where(fn ($a) => $a->where('provider', ChatbotFields::PROVIDER)->whereNotIn('key', [...self::HIDDEN_KEYS, 'restricted_until', 'restricted_by'])
                    ->where('key', 'not like', 'problem_ack.%'))
                ->orWhere(function ($b) {
                    foreach (collect(array_keys(self::SETUP_LABELS))->map(fn ($k) => explode('.', $k, 2))->groupBy(0) as $provider => $keys) {
                        $b->orWhere(fn ($c) => $c->where('provider', $provider)->whereIn('key', $keys->pluck(1)->all()));
                    }
                }));
        $hasBy = Schema::hasColumn('page_settings', 'replaced_by');
        // Ang na-clear na value ay isang event sa oras ng replaced_at, kahit may mas bagong value na: inactive na hindi
        // pinalitan ng bagong row sa sandaling iyon (walang row ng page + provider + key na ginawa sa loob ng ilang segundo).
        $within = match (DB::connection()->getDriverName()) {
            'pgsql' => "page_settings.replaced_at + interval '" . self::CLEAR_GAP . " seconds'",
            'sqlite' => "datetime(page_settings.replaced_at, '+" . self::CLEAR_GAP . " seconds')",
            default => 'DATE_ADD(page_settings.replaced_at, INTERVAL ' . self::CLEAR_GAP . ' SECOND)',
        };
        $cleared = (clone $q)->where('active', false)->whereNotNull('replaced_at')->where('key', '!=', ForbeastWatch::KEY)
            ->whereNotExists(fn ($n) => $n->from('page_settings as newer')->whereColumn('newer.page_name', 'page_settings.page_name')
                ->whereColumn('newer.provider', 'page_settings.provider')->whereColumn('newer.key', 'page_settings.key')->whereColumn('newer.id', '>', 'page_settings.id')
                ->whereRaw('newer.created_at <= ' . $within));
        $users = $this->userNames((clone $q)->whereNotNull('created_by')->distinct()->pluck('created_by')
            ->merge($hasBy ? (clone $cleared)->whereNotNull('replaced_by')->distinct()->pluck('replaced_by') : []));

        if ($field !== '') {
            [$provider, $key] = isset(self::SETUP_LABELS[$field]) ? explode('.', $field, 2) : [ChatbotFields::PROVIDER, $field];
            $q->where('provider', $provider)->where('key', $key);
            $cleared->where('provider', $provider)->where('key', $key);
        }
        if (ctype_digit($user)) {
            $q->where('created_by', (int) $user);
            $cleared->where($hasBy ? 'replaced_by' : 'id', $hasBy ? (int) $user : 0);
        }
        foreach (['from' => 'startOfDay', 'to' => 'endOfDay'] as $param => $edge) {
            $day = $this->str($request, $param, 10);
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) continue;
            try {
                $at = \Carbon\Carbon::createFromFormat('Y-m-d', $day, 'Asia/Manila')->{$edge}()->timezone(config('app.timezone'));
            } catch (Throwable $e) {
                continue;
            }
            $q->where('created_at', $param === 'from' ? '>=' : '<=', $at);
            $cleared->where('replaced_at', $param === 'from' ? '>=' : '<=', $at);
        }

        if (!$hasBy) $cleared->whereRaw('1 = 0');
        $total = (clone $q)->count() + (clone $cleared)->count();
        $last = max(1, (int) ceil($total / self::CHANGES_PER_PAGE));
        $p = min($last, max(1, (int) $this->str($request, 'p', 6)));
        // Bagong-una sa oras: ang mga sulat (created_at) at ang mga clear (replaced_at) ay pinagsasama, saka hinihiwa.
        $take = $p * self::CHANGES_PER_PAGE;
        $events = $q->orderByDesc('id')->limit($take)->get()->map(fn ($s) => [$s->created_at, $s->id, $s, false])
            ->concat((clone $cleared)->orderByDesc('id')->limit($take)->get()->map(fn ($s) => [$s->replaced_at, $s->id, $s, true]))
            ->sort(fn ($a, $b) => [$b[0], $b[1]] <=> [$a[0], $a[1]])->slice(($p - 1) * self::CHANGES_PER_PAGE, self::CHANGES_PER_PAGE);
        $labels = array_column($this->fields->columns(), 'label', 'key') + ['active' => 'ACTIVE'] + ChatbotAiSettings::LABELS;

        $entries = $events->map(function ($ev) use ($users, $labels, $hasBy) {
            [$when, , $s, $clear] = $ev;
            $before = $clear ? $s : PageSetting::where('page_name', $s->page_name)->where('provider', $s->provider)->where('key', $s->key)->where('id', '<', $s->id)->orderByDesc('id')->first();
            return [
                'id' => $s->id, 'at' => $when?->timezone('Asia/Manila')->format('Y-m-d H:i'),
                'by' => $clear ? ($s->replaced_by ? ($users[$s->replaced_by] ?? 'user #' . $s->replaced_by) : (PageValues::by($s->replaced_source) ?? 'system')) : $this->who($s, $users),
                'page' => in_array($s->page_name, \App\Support\Company::allPages(), true) ? 'Site default' : $s->page_name, 'provider' => $s->provider, 'key' => $s->key,
                'field' => self::SETUP_LABELS[$s->provider . '.' . $s->key] ?? ($labels[$s->key] ?? ucwords(str_replace('_', ' ', $s->key))),
                'old' => $before ? ($this->clearedBefore($before, $s) ? '(none)' : $this->shown($before)) : null, 'new' => $clear ? '(none)' : $this->shown($s),
            ];
        })->values()->all();

        $fields = array_merge(
            array_map(fn ($k, $l) => ['key' => (string) $k, 'label' => $l], array_keys($labels), $labels),
            array_map(fn ($k, $l) => ['key' => $k, 'label' => $l], array_keys(self::SETUP_LABELS), self::SETUP_LABELS),
        );

        return response()->json([
            'entries' => $entries, 'total' => $total, 'page' => $p, 'last_page' => $last, 'per_page' => self::CHANGES_PER_PAGE,
            'users' => collect($users)->map(fn ($n, $id) => ['id' => (int) $id, 'name' => $n])->values()->all(),
            'pages' => $this->pages(), 'fields' => $fields,
        ]);
    }

    /** Ang value na maipapakita: ang secret ay hindi kailanman. */
    private function shown(PageSetting $s): string
    {
        if ($s->key === ForbeastWatch::KEY && is_array($e = json_decode((string) $s->plainValue(), true))) {
            $what = match ($e['result'] ?? '') {
                ForbeastWatch::SWITCHED => 'Switched to Botcake',
                ForbeastWatch::HELD => 'Held on Forbeast',
                ForbeastWatch::SWITCHED_BACK => 'Switched back to Forbeast',
                ForbeastWatch::MOVED => 'Moved to Forbeast',
                \App\Services\Chatbot\ForbeastSendHealth::ALARM => 'Alarm (no switch)',
                \App\Services\Chatbot\ForbeastSendHealth::RECOVERED => 'Recovered',
                default => 'Cannot switch: no Botcake',
            };

            return $what . ' · ' . ForbeastWatch::reason($e);
        }

        if ($s->provider === ChatbotFields::PROVIDER && $s->key === 'active') return $s->plainValue() === '0' ? 'Off' : 'On';
        if ($s->provider === ChatbotFields::PROVIDER && isset(ChatbotAiSettings::LABELS[$s->key])) return ChatbotAiSettings::shown($s->key, (string) $s->plainValue());

        return $s->is_secret ? '(hidden)' : (string) $s->plainValue();
    }

    /** Na-clear ang field bago ang sulat na ito: ang naunang row ay na-deactivate ilang segundo o higit pa bago nito. */
    private function clearedBefore(PageSetting $before, PageSetting $s): bool
    {
        return $before->id !== $s->id && $before->replaced_at && $s->created_at
            && $before->replaced_at->lt($s->created_at->copy()->subSeconds(self::CLEAR_GAP));
    }

    private function who(PageSetting $s, array $names): string
    {
        // Ang provider row na walang user ay "auto-switch" kapag may lipat o balik ng bantay sa oras na iyon (sabay silang sinusulat), kung hindi, system.
        if (!$s->created_by && $s->provider === ChatbotFields::PROVIDER && $s->key === ForbeastWatch::KEY) return ForbeastWatch::WHO;
        if (!$s->created_by && $s->provider === ChatbotFields::PROVIDER && $s->key === 'provider'
            && PageSetting::where('page_name', $s->page_name)->where('provider', ChatbotFields::PROVIDER)->where('key', ForbeastWatch::KEY)
                ->whereBetween('created_at', [$s->created_at?->copy()->subMinute(), $s->created_at?->copy()->addMinute()])->get()
                ->contains(fn ($e) => in_array(json_decode((string) $e->plainValue(), true)['result'] ?? null, [ForbeastWatch::SWITCHED, ForbeastWatch::SWITCHED_BACK], true))) return ForbeastWatch::WHO;

        return $s->created_by ? ($names[$s->created_by] ?? 'user #' . $s->created_by) : (PageValues::by($s->source) ?? 'system');
    }

    /** @return array<int, string> id => pangalan */
    private function userNames($ids): array
    {
        $ids = collect($ids)->filter()->unique()->values();

        return $ids->isEmpty() ? [] : \App\Models\User::whereIn('id', $ids)->pluck('name', 'id')->all();
    }

    /** Ang bersyong maibabalik: botfield ng chatbot na nae-edit sa cell (hindi ACTIVE, FLOW o secret). */
    private function restorable(PageSetting $s): bool
    {
        return $s->provider === ChatbotFields::PROVIDER && !$s->is_secret && $s->key !== 'flow'
            && !in_array($s->key, ChatbotFields::RESERVED, true) && $this->fields->isColumn($s->key);
    }

    /**
     * @return array<int, string> ang mga page na may Botcake ID at token, ayon sa pangalan. Spec 368b: the company's pages
     * only; spec 421: kept to the viewer's team pages while the org chart switch is on (ChatbotPageList).
     */
    private function pages(): array
    {
        return app(\App\Services\Chatbot\ChatbotPageList::class)->pages();
    }

    /** Ang lookup ng pangalan sa Facebook pagkatapos ng Save o Test: ang pagkabigo nito ay hindi sumisira sa sagot. */
    private function facebookName(string $page, array $skip = [], ?\DateTimeInterface $since = null): void
    {
        try {
            app(FacebookName::class)->lookup($page, $skip, $since);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** Ang pangalan (gaya ng naitala) kapag nasa listahan ang page, kung hindi null. */
    private function listedPage(string $page): ?string
    {
        $key = $this->settings->pageKey($page);
        foreach ($this->pages() as $p) if ($this->settings->pageKey($p) === $key) return $p;

        return null;
    }

    /**
     * Ang chats ngayong araw at ang huling chat kada Botcake page ID (naka-cache 1 minuto). Ang huli: ang pinakabagong
     * received_at kada page sa index na (page_id, received_at), hindi isang GROUP BY sa buong table; lahat ng page ay nasa
     * iisang query (isang subquery kada page), hindi isang query kada page.
     * @return array{today: array<string, int>, last: array<string, string>}
     */
    private function chatStats(): array
    {
        if (!Schema::hasTable('botcake_chats')) return ['today' => [], 'last' => []];

        // Spec 368b: the company's pages, cached per company (today's key for the default company).
        return Cache::remember('chatbot:chat-stats' . Company::cacheSuffix(), 60, function () {
            $today = Company::scope(BotcakeChat::active(), 'page_id', null, 'id')->where('received_at', '>=', now('Asia/Manila')->startOfDay()->timezone(config('app.timezone')))
                ->whereNotNull('page_id')->selectRaw('page_id, COUNT(*) AS n')->groupBy('page_id')->pluck('n', 'page_id')->map(fn ($n) => (int) $n)->all();
            $last = [];
            $own = array_filter(array_map('strval', array_keys(BotcakeChat::pageMap())), fn ($id) => Company::ofPageId($id) === Company::current());
            foreach (array_chunk(array_values($own), 100) as $ids) {
                $q = DB::query();
                foreach ($ids as $i => $id) {
                    $q->selectSub(BotcakeChat::active()->where('page_id', $id)->whereNotNull('received_at')->orderByDesc('received_at')->limit(1)->select('received_at'), 'p' . $i);
                }
                foreach ((array) $q->first() as $alias => $at) {
                    if ($at) $last[$ids[(int) substr($alias, 1)]] = \Carbon\Carbon::parse($at)->timezone('Asia/Manila')->format('Y-m-d H:i');
                }
            }
            return ['today' => $today, 'last' => $last];
        });
    }

    /** @return array<int, string> ang mga flow (para sa FLOW na dropdown) */
    private function flowNames(): array
    {
        return Schema::hasTable('chatbot_flows') ? \App\Models\ChatbotFlow::orderBy('name')->pluck('name')->all() : [];
    }

    /** Ang mali sa value ng isang botfield (haba, bytes, link ng larawan), o null. Iisa para sa isang cell at sa paste. */
    private function valueError(string $key, string $value): ?string
    {
        return ChatbotFields::valueError($key, $value);
    }

    private function isImageUrl(string $value): bool
    {
        return (bool) filter_var($value, FILTER_VALIDATE_URL) && in_array(strtolower((string) parse_url($value, PHP_URL_SCHEME)), ['http', 'https'], true);
    }

    private function str(Request $request, string $key, int $max = 255): string
    {
        $v = $request->input($key);
        return is_scalar($v) ? mb_substr(trim((string) $v), 0, $max) : '';
    }
}
