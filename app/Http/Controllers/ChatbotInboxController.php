<?php

namespace App\Http\Controllers;

use App\Models\BotcakeChat;
use App\Models\ChatbotReply;
use App\Services\Chatbot\BotcakeOutbox;
use App\Services\Chatbot\ChatbotProvider;
use App\Services\Chatbot\ChatbotTags;
use App\Services\Chatbot\CustomerFields;
use App\Services\Chatbot\FlowEngine;
use App\Services\Chatbot\Inbox;
use App\Services\Chatbot\InboxFilters;
use App\Services\Chatbot\InboxTooSlow;
use App\Services\PageSettings;
use App\Support\Company;
use App\Support\NavAccess;
use App\Support\OrgChart\TeamScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * /chatbot/inbox: ang inbox na parang Pancake. Basa: access gaya ng /chatblast (NavAccess; 403 sa iba). Manual na
 * sagot at pag-pause ng bot: ang CEO at ang mga role sa chatbot.reply_roles (app_settings), sa loob lang ng 24 oras ng
 * Messenger. Ang pagpili ng mga role ay CEO lang. Walang token o key na ibinabalik.
 *
 * Spec 368b: only the pages of the user's company are listed; any call on another company's page answers 404 (target()).
 * Spec 419: the same for a page outside the user's team while the company's "Page access follows the org chart" switch is on.
 */
class ChatbotInboxController extends Controller
{
    public const ROLES_SETTING = 'chatbot.reply_roles';
    public const MAX_TEXT = 2000;
    public const OUTSIDE_WINDOW = "Outside Messenger's 24-hour window: the customer must message first.";

    public function __construct(private Inbox $inbox, private PageSettings $settings)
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

    /** @return array<int, string> ang mga role na puwedeng sumagot (laging kasama ang CEO) */
    public static function replyRoles(): array
    {
        $json = json_decode((string) DB::table('app_settings')->where('key', self::ROLES_SETTING)->value('value'), true);
        $roles = is_array($json) ? array_values(array_filter($json, 'is_string')) : [];

        return array_values(array_unique(array_merge(['CEO'], $roles)));
    }

    /** Spec 385: the Owner sends as the CEO does (the list above names the CEO only, as the settings answer shows it). */
    private function canSend(): bool
    {
        return \App\Support\AccountRoles::isCeoOrOwner($this->role()) || in_array($this->role(), self::replyRoles(), true);
    }

    private function str(Request $request, string $key, int $max = 255): string
    {
        $v = $request->input($key);
        return is_scalar($v) ? mb_substr(trim((string) $v), 0, $max) : '';
    }

    /** Ang page (pangalan) ng isang Botcake ID na nasa listahan, o null. */
    private function page(string $pageId): ?string
    {
        return ctype_digit($pageId) ? (BotcakeChat::pageMap()[$pageId] ?? null) : null;
    }

    /**
     * @param bool $list the call reads a list of the page (conversations, field keys): the Team filter narrows it
     * @return array{0: string, 1: string, 2: string} [page_id, page, psid] o 422
     */
    private function target(Request $request, bool $needPsid = true, bool $list = false): array
    {
        $pageId = $this->str($request, 'page_id', 30);
        $psid = $this->str($request, 'psid', 30);
        $page = $this->page($pageId);
        abort_if($page === null || ($needPsid && !ctype_digit($psid)), response()->json(['error' => 'Pick a page and a customer.'], 422));
        Company::ensurePage($page); // spec 368b: another company's page is not found
        // Spec 419: with the company's "Page access follows the org chart" switch on, a page outside the team is not found
        // either (reads, sends, pauses, sequences); switch off, CEO/Owner: every page, as before. Spec 419 amendment 2:
        // the lists of a page outside the teams picked in the Team filter too (only narrows). Spec 419-5: the filter
        // never decides a permission, so the checks on one conversation (thread, panel, send, pause, sequence) follow the
        // org chart only.
        $pages = TeamScope::byChart();
        if (!TeamScope::has($list ? TeamScope::picked($pages) : $pages, $page)) abort(404);

        return [$pageId, $page, $psid];
    }

    public function index()
    {
        $this->checkAccess();
        // Spec 368b: the pages of the user's company only (every page with one company).
        // Spec 419: the team's pages only while the company's "Page access follows the org chart" switch is on; amendment 2:
        // the teams picked in the Team filter (only narrows).
        $team = TeamScope::picked(TeamScope::byChart());
        $pages = array_filter(array_flip(BotcakeChat::pageMap()), fn ($id, $name) => Company::ofPage((string) $name) === Company::current() && TeamScope::has($team, (string) $name), ARRAY_FILTER_USE_BOTH);
        ksort($pages, SORT_NATURAL | SORT_FLAG_CASE);
        // Spec 381 L23: the roles of the viewer's company's people only. One company: no clause.
        $roles = \App\Support\AccountRoles::isCeoOrOwner($this->role()) ? \App\Support\UserCompanies::scope(DB::table('employee_profiles'), 'user_id')->whereNotNull('role')->distinct()->orderBy('role')->pluck('role')
            ->map(fn ($r) => preg_replace('/\s+/u', ' ', trim((string) $r)))->filter()->unique()->values()->all() : [];

        return view('chatbot.inbox', [
            'pages' => $pages, 'canSend' => $this->canSend(), 'isCeo' => \App\Support\AccountRoles::isCeoOrOwner($this->role()),
            'replyRoles' => self::replyRoles(), 'allRoles' => $roles, 'repliesOn' => BotcakeOutbox::enabled(), 'botPause' => (bool) config('chatbot.inbox_bot_pause'),
        ]);
    }

    public function conversations(Request $request)
    {
        $this->checkAccess();
        [$pageId] = $this->target($request, false, true);
        $window =array_key_exists($this->str($request, 'window', 5), Inbox::WINDOWS) ? $this->str($request, 'window', 5) : '7d';
        $tab = in_array($this->str($request, 'tab', 10), ['bot', 'human'], true) ? $this->str($request, 'tab', 10) : '';

        $status = in_array($this->str($request, 'status', 10), Inbox::STATUSES, true) ? $this->str($request, 'status', 10) : '';

        try {
            $conditions = InboxFilters::parse($request->query('conditions'));
        } catch (\InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        // Iisang pagbuo para sa parehong page at filter sa loob ng LIST_CACHE_SECONDS (maraming tab at user ang nagpo-poll
        // kada 5 segundo); ang "too slow" ay SLOW_CACHE_SECONDS para hindi ito subukan ulit ng bawat poll.
        $q = $this->str($request, 'q', 100);
        $key = 'chatbot.inbox.list.' . $pageId . '.' . Cache::get(self::listVersionKey($pageId), '0') . '.' . sha1(json_encode([$window, $q, $tab, $status, $conditions]));
        $data = Cache::get($key);
        if (!is_array($data)) {
            try {
                $data = $this->inbox->listWithCounts($pageId, $window, $q, $tab, $status, $conditions);
                Cache::put($key, $data, Inbox::LIST_CACHE_SECONDS);
            } catch (InboxTooSlow $e) {
                Log::warning('Chatbot inbox list too slow', ['page_id' => $pageId, 'window' => $window, 'tab' => $tab, 'status' => $status,
                    'search' => $q !== '', 'conditions' => count($conditions), 'reason' => mb_substr((string) ($e->getPrevious()?->getMessage() ?? 'deadline'), 0, 200)]);
                $data = ['rows' => [], 'counts' => [], 'total' => 0, 'slow' => true, 'error' => Inbox::TOO_SLOW];
                Cache::put($key, $data, Inbox::SLOW_CACHE_SECONDS);
            }
        }

        return response()->json($data);
    }

    /** Ang bersyon ng naka-cache na listahan ng page: pinapalitan ng pause at ng manual na sagot para lumabas agad. */
    private static function listVersionKey(string $pageId): string
    {
        return 'chatbot.inbox.list-version.' . $pageId;
    }

    private static function forgetLists(string $pageId): void
    {
        Cache::forever(self::listVersionKey($pageId), (string) hrtime(true));
    }

    /** Ang mga customer field ng page para sa filter builder (key at pangalang ipapakita), walang panloob na key (__). */
    public function fieldKeys(Request $request)
    {
        $this->checkAccess();
        [$pageId] = $this->target($request, false, true);
        $keys =Cache::remember('chatbot.inbox.field-keys.' . $pageId, 60, fn () => DB::table('chatbot_customer_values')->where('page_id', (int) $pageId)
            ->distinct()->limit(400)->pluck('key')->filter(fn ($k) => !str_starts_with((string) $k, '__'))->sort()->values()->all());

        return response()->json(['keys' => array_map(fn ($k) => ['key' => $k, 'label' => mb_strtoupper($k)], $keys)]);
    }

    public function thread(Request $request)
    {
        $this->checkAccess();
        [$pageId, , $psid] = $this->target($request);
        $cursor = function (string $key) use ($request): ?array {
            $v = $request->query($key);
            if (!is_array($v)) return null;
            return ['in' => (int) ($v['in'] ?? 0), 'out' => (int) ($v['out'] ?? 0), 'ev' => (int) ($v['ev'] ?? 0), 'echo' => (int) ($v['echo'] ?? 0),
                'at' => is_string($v['at'] ?? null) && strtotime($v['at']) ? $v['at'] : null];
        };

        return response()->json($this->inbox->thread($pageId, $psid, $cursor('before'), $cursor('after'), $request->boolean('events')));
    }

    public function panel(Request $request)
    {
        $this->checkAccess();
        [$pageId, $page, $psid] = $this->target($request);

        return response()->json($this->inbox->panel($pageId, $page, $psid) + ['can_edit' => \App\Support\AccountRoles::isCeoOrOwner($this->role()), 'can_send' => $this->canSend()]);
    }

    /**
     * Manual na sagot: send_content (text at/o larawan, walang message tag) sa loob ng 24 oras mula sa huling mensahe
     * ng customer. Itinatala sa chatbot_replies bilang manual. Opsyonal: i-pause ang bot para sa customer na ito.
     */
    public function send(Request $request)
    {
        $this->checkAccess();
        if (!$this->canSend()) abort(403);
        [$pageId, $page, $psid] = $this->target($request);
        $text = trim((string) (is_scalar($request->input('text')) ? $request->input('text') : ''));
        $image = $this->str($request, 'image_url', 2000);
        if (mb_strlen($text) > self::MAX_TEXT) return response()->json(['error' => 'At most ' . self::MAX_TEXT . ' characters.'], 422);
        if ($image !== '' && !FlowEngine::isUrl($image)) return response()->json(['error' => 'The image link must start with http:// or https://.'], 422);
        if ($text === '' && $image === '') return response()->json(['error' => 'Type a message or attach an image link.'], 422);
        if (!$this->inbox->insideWindow($pageId, $psid)) return response()->json(['error' => self::OUTSIDE_WINDOW], 422);

        $messages = [];
        if ($text !== '') $messages[] = ['type' => 'text', 'text' => $text];
        if ($image !== '') $messages[] = ['type' => 'image', 'url' => $image];

        // Pause muna bago ipadala: ang chat na dumating habang naghihintay sa Botcake ay hindi na sasagutin ng bot.
        if ($request->boolean('pause') && config('chatbot.inbox_bot_pause')) (new CustomerFields((int) $pageId, (int) $psid))->set(CustomerFields::BOT_PAUSED, '1');
        // Ang daan ng page (Botcake o ang Forbeast Gateway), isang subok lang.
        $provider = ChatbotProvider::for($page, true);
        $o = $provider->send($page, $pageId, $psid, $messages, $ref = ChatbotProvider::ref());
        [$status, $error, $http, $raw] = [$o['status'], $o['error'], $o['http'], $o['raw'] ?? null];
        $reply = ChatbotReply::create(['page_id' => (int) $pageId, 'psid' => (int) $psid, 'chat_id' => null, 'flow_id' => null, 'node_id' => null,
            'user_id' => Auth::id(), 'kind' => 'manual', 'content' => $messages, 'status' => $status, 'error' => $error, 'http' => $http, 'sent_at' => $now = now()]
            + ($raw !== null && ChatbotReply::hasRaw() ? ['raw' => $raw] : []) + ChatbotReply::viaColumn(ChatbotProvider::viaOf($provider))
            + ChatbotReply::routeColumn(ChatbotProvider::viaOf($provider), ChatbotProvider::routeOf($provider)) + ChatbotReply::confirmColumns($ref, ChatbotProvider::viaOf($provider), $status, $now)
            + ChatbotTags::columns($tags = ChatbotTags::manual((int) $pageId, (int) $psid, $page, count($messages))));
        ChatbotTags::storeRows($reply, $tags);
        self::forgetLists($pageId);

        return response()->json(['item' => ['key' => 'out-' . $reply->id, 'id' => $reply->id, 'side' => 'out', 'at' => Inbox::iso($reply->sent_at),
            'status' => $status, 'error' => $error, 'messages' => $messages, 'manual' => true, 'by' => Auth::user()?->name ?: 'You', 'via' => ChatbotProvider::viaOf($provider)]
            + ChatbotProvider::viaLabelColumn(ChatbotProvider::viaOf($provider), ChatbotProvider::routeOf($provider))]);
    }

    /** Subscribe o unsubscribe ang customer sa isang sequence (ang mga puwedeng sumagot). */
    public function sequence(Request $request)
    {
        $this->checkAccess();
        if (!$this->canSend()) abort(403);
        [$pageId, , $psid] = $this->target($request);
        $action = $this->str($request, 'action', 20);
        $id = $this->str($request, 'sequence_id', 20);
        if (strlen($psid) > 19 || !in_array($action, ['subscribe', 'unsubscribe'], true) || !ctype_digit($id) || !\App\Models\ChatbotSequence::visible((int) $id)) {
            return response()->json(['error' => 'Pick a sequence.'], 422);
        }
        $sequences = app(\App\Services\Chatbot\ChatbotSequences::class);
        if ($action === 'unsubscribe') {
            $names = $sequences->unsubscribe((int) $id, (int) $pageId, (int) $psid, 'inbox');
            return response()->json(['result' => $names ? 'unsubscribed' : 'not subscribed']);
        }
        $r = $sequences->subscribe((int) $id, (int) $pageId, (int) $psid, 'inbox', Auth::id());

        return response()->json(['result' => $r['result']] + (isset($r['reason']) ? ['error' => 'Not subscribed: ' . $r['reason'] . '.'] : []));
    }

    /** "Bot for this customer": On (walang laman) o Off (__bot_paused = 1). */
    public function pause(Request $request)
    {
        $this->checkAccess();
        if (!$this->canSend()) abort(403);
        [$pageId, , $psid] = $this->target($request);
        $fields = new CustomerFields((int) $pageId, (int) $psid);
        // Nakapatay ang pause sa Inbox: ang paused=1 mula sa lumang page ay hindi pinapansin; ang unpause ay laging gumagana.
        if ($request->boolean('paused')) { if (config('chatbot.inbox_bot_pause')) $fields->set(CustomerFields::BOT_PAUSED, '1'); } else $fields->clear(CustomerFields::BOT_PAUSED);
        self::forgetLists($pageId);

        return response()->json(['bot_paused' => $fields->get(CustomerFields::BOT_PAUSED) === '1']);
    }

    /** Ang mga role na puwedeng sumagot (CEO lang ang nagpapalit; laging kasama ang CEO). */
    public function roles(Request $request)
    {
        $this->checkAccess();
        if (!\App\Support\AccountRoles::isCeoOrOwner($this->role())) abort(403);
        $roles = array_values(array_unique(array_filter(array_map(fn ($r) => is_string($r) ? mb_substr(preg_replace('/\s+/u', ' ', trim($r)), 0, 100) : '',
            (array) $request->input('roles', [])), fn ($r) => $r !== '' && !\App\Support\AccountRoles::isCeoOrOwner($r))));
        DB::table('app_settings')->updateOrInsert(['key' => self::ROLES_SETTING], ['value' => json_encode(array_slice($roles, 0, 50)), 'updated_at' => now(), 'created_at' => now()]);

        return response()->json(['roles' => self::replyRoles()]);
    }
}
