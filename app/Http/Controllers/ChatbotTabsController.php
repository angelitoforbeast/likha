<?php

namespace App\Http\Controllers;

use App\Models\BotcakeChat;
use App\Models\ChatbotCommentEvent;
use App\Models\ChatbotFlow;
use App\Models\ChatbotReply;
use App\Services\Chatbot\BotcakeOutbox;
use App\Services\Chatbot\ChatbotPage;
use App\Services\Chatbot\ChatbotProvider;
use App\Services\Chatbot\ChatbotVars;
use App\Services\Chatbot\CommentReplies;
use App\Services\Chatbot\CustomerFields;
use App\Services\Chatbot\FlowEngine;
use App\Services\Chatbot\FlowRun;
use App\Services\Chatbot\TestOutbox;
use App\Services\Chatbot\FlowGraph;
use App\Services\Chatbot\ChatbotSheet;
use App\Services\Chatbot\TestHistory;
use App\Services\PageSettings;
use App\Support\Company;
use App\Support\NavAccess;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Ang mga tab ng /chatbot: Replies (ang talaan ng padala), Test (ang flow para sa test customer, walang Botcake o
 * sheet), at ang customer fields (CEO lang ang nagbabago). Access gaya ng /chatblast (403 sa iba).
 *
 * Spec 368b: the lists and pickers show the user's company's pages only; a reply, a test run or a customer field of
 * another company's page is not found (404).
 */
class ChatbotTabsController extends Controller
{
    public const PER_PAGE = 100;

    public function __construct(private PageSettings $settings)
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

    private function str(Request $request, string $key, int $max = 255): string
    {
        $v = $request->input($key);
        return is_scalar($v) ? mb_substr(trim((string) $v), 0, $max) : '';
    }

    /** Ang mga page na may Botcake ID (pangalan => ID), ayon sa pangalan. */
    private function pages(): array
    {
        $pages = array_filter(array_flip(BotcakeChat::pageMap()), fn ($id, $name) => Company::ofPage((string) $name) === Company::current(), ARRAY_FILTER_USE_BOTH);
        ksort($pages, SORT_NATURAL | SORT_FLAG_CASE);

        return $pages;
    }

    // ---- Replies ----

    public function replies()
    {
        $this->checkAccess();

        return view('chatbot.replies', ['pages' => $this->pages(), 'repliesOn' => BotcakeOutbox::enabled(), 'today' => now('Asia/Manila')->toDateString()]);
    }

    /**
     * Ang mga padala ng isang araw (laging may petsa: walang full scan), pinakabago muna, 100 kada pahina (?before=id).
     * Ang hanap ay sa laman at sa error ng araw na iyon lang.
     */
    public function repliesData(Request $request)
    {
        $this->checkAccess();
        $date = $this->str($request, 'date', 10);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !strtotime($date)) $date = now('Asia/Manila')->toDateString();
        $day = Carbon::parse($date, 'Asia/Manila')->startOfDay()->timezone(config('app.timezone'));
        $pageId = $this->str($request, 'page_id', 20);
        $status = $this->str($request, 'status', 10);
        $via = $this->str($request, 'via', 20);
        $q = $this->str($request, 'q', 100);
        $before = (int) $this->str($request, 'before', 20);
        if ($this->str($request, 'kind', 20) === 'comments') return $this->comments($date, $day, $pageId, $status, $q, $before);

        $rows = Company::scope(ChatbotReply::query(), 'page_id', null, 'id')->where('sent_at', '>=', $day)->where('sent_at', '<', $day->copy()->addDay())
            // Spec 366: the Replies tab lists our own sends; the rows of other senders show in the Inbox thread.
            ->when(ChatbotReply::hasLife(), fn ($w) => $w->where('sender', 'bot'))
            ->when(ctype_digit($pageId), fn ($w) => $w->where('page_id', (int) $pageId))
            ->when(in_array($status, ['sent', 'failed', 'skipped'], true), fn ($w) => $w->where('status', $status))
            ->when(($via === ChatbotProvider::BOTCAKE || ChatbotProvider::isGateway($via)) && ChatbotReply::hasVia(), fn ($w) => $w->where('via', $via))
            ->when($q !== '', function ($w) use ($q) {
                $like = '%' . strtr(mb_strtolower($q), ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
                // Ang JSON ay ginagawang text bago hanapin (mysql, pgsql at sqlite).
                $text = match (DB::getDriverName()) { 'pgsql' => 'content::text', 'mysql' => 'CAST(content AS CHAR)', default => 'content' };
                $w->where(fn ($o) => $o->whereRaw("LOWER($text) LIKE ? ESCAPE '!'", [$like])->orWhereRaw("LOWER(error) LIKE ? ESCAPE '!'", [$like]));
            })
            ->when($before > 0, fn ($w) => $w->where('id', '<', $before))
            ->orderByDesc('id')->limit(self::PER_PAGE + 1)->get();
        $more = $rows->count() > self::PER_PAGE;
        $names = BotcakeChat::pageMap();

        return response()->json([
            'date' => $date,
            'rows' => $rows->take(self::PER_PAGE)->map(fn ($r) => [
                'id' => $r->id, 'time' => $r->sent_at?->timezone('Asia/Manila')->format('H:i:s'), 'page' => $names[(string) $r->page_id] ?? ('Page ' . $r->page_id),
                'psid' => (string) $r->psid, 'kind' => $r->kind, 'status' => $r->status, 'error' => $r->error, 'summary' => $this->summary($r),
                'via' => $r->via ?? (is_array($r->tags) ? ($r->tags['via'] ?? null) : null),
            ] + ChatbotProvider::viaLabelColumn($r->via, $r->route))->values(),
            'next' => $more ? $rows->take(self::PER_PAGE)->last()->id : null,
        ]);
    }

    /**
     * Ang Comments ng Replies: ang mga comment mula sa Forbeast ng araw (chatbot_comment_events), pinakabago muna, at ang
     * ginawa sa bawat isa. Ang text ng comment ay wala rito (hindi iniimbak); ang ipinadala lang namin.
     */
    private function comments(string $date, Carbon $day, string $pageId, string $status, string $q, int $before)
    {
        if (!\Illuminate\Support\Facades\Schema::hasTable('chatbot_comment_events')) return response()->json(['date' => $date, 'rows' => [], 'next' => null]);
        $rows = Company::scope(ChatbotCommentEvent::query(), 'page_id', null, 'id')->where('received_at', '>=', $day)->where('received_at', '<', $day->copy()->addDay())
            ->when(ctype_digit($pageId), fn ($w) => $w->where('page_id', (int) $pageId))
            ->when(in_array($status, ['sent', 'failed', 'skipped', 'unknown'], true), fn ($w) => $w->where('status', $status))
            ->when($q !== '', function ($w) use ($q) {
                $like = '%' . strtr(mb_strtolower($q), ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
                $w->where(function ($o) use ($like) {
                    foreach (['comment_id', 'pm_text', 'reply_text', 'pm_error', 'reply_error'] as $col) $o->orWhereRaw("LOWER($col) LIKE ? ESCAPE '!'", [$like]);
                });
            })
            ->when($before > 0, fn ($w) => $w->where('id', '<', $before))
            ->orderByDesc('id')->limit(self::PER_PAGE + 1)->get();
        $more = $rows->count() > self::PER_PAGE;
        $names = BotcakeChat::pageMap();
        $part = fn (string $label, ?string $state, ?string $text) => $state === null ? null : $label . ': ' . str_replace('_', ' ', $state) . ' "' . $text . '"';

        return response()->json([
            'date' => $date,
            'rows' => $rows->take(self::PER_PAGE)->map(fn ($r) => [
                'id' => $r->id, 'time' => $r->received_at?->timezone('Asia/Manila')->format('H:i:s'), 'page' => $names[(string) $r->page_id] ?? ('Page ' . $r->page_id),
                'psid' => (string) $r->from_id, 'kind' => 'comment', 'comment_id' => $r->comment_id, 'status' => $r->status, 'via' => ChatbotProvider::FORBEAST,
                'error' => implode(' · ', array_filter([$r->pm_error ? 'Private message: ' . $r->pm_error : null, $r->reply_error ? 'Public reply: ' . $r->reply_error : null])) ?: null,
                'summary' => implode(' · ', array_filter(['Comment ' . $r->comment_id,
                    $r->status === 'skipped' && $r->reason !== null ? 'Skipped: ' . (CommentReplies::REASONS[$r->reason] ?? $r->reason) : null,
                    in_array($r->status, ['queued', 'sending'], true) ? 'Waiting to be sent' : null,
                    $part('Private message', $r->pm_status, $r->pm_text), $part('Public reply', $r->reply_status, $r->reply_text)])),
            ])->values(),
            'next' => $more ? $rows->take(self::PER_PAGE)->last()->id : null,
        ]);
    }

    public function reply(int $id)
    {
        $this->checkAccess();
        $r = ChatbotReply::findOrFail($id);
        if (Company::ofPageId((string) $r->page_id) !== Company::current()) abort(404); // spec 368b

        return response()->json([
            'id' => $r->id, 'time' => $r->sent_at?->timezone('Asia/Manila')->format('Y-m-d H:i:s'),
            'page' => BotcakeChat::pageMap()[(string) $r->page_id] ?? ('Page ' . $r->page_id), 'page_id' => (string) $r->page_id, 'psid' => (string) $r->psid,
            'chat_id' => $r->chat_id, 'flow' => $r->flow_id ? ChatbotFlow::whereKey($r->flow_id)->value('name') : null, 'node' => $r->node_id,
            'kind' => $r->kind, 'status' => $r->status, 'error' => $r->error, 'raw' => $r->raw, 'http' => $r->http, 'content' => $r->content, 'via' => $r->via,
            'link' => $r->kind === 'sheet' ? \App\Services\Chatbot\ChatbotSheet::rowLink((array) $r->content) : null,
            // Spec 366: the sender, the Meta error code and every time of the message's life.
            'life' => \App\Services\Chatbot\ReplyLife::detail($r),
        ] + ChatbotProvider::viaLabelColumn($r->via, $r->route));
    }

    /** @var array<int, string> pangalan ng user kada id, isang basa lang kada request */
    private array $userNames = [];

    private function summary(ChatbotReply $r): string
    {
        $c = (array) $r->content;
        if ($r->kind === 'sheet') return 'Sheet row: ' . implode(' | ', array_map('strval', (array) ($c['row'] ?? [])));

        $text = implode(' · ', array_map(fn ($m) => ($m['type'] ?? '') === 'image' ? '[image] ' . ($m['url'] ?? '') : (string) ($m['text'] ?? ''), $c));
        // Ang manual na sagot mula sa /chatbot/inbox: kita kung sino ang nagpadala.
        if ($r->kind === 'manual') return 'Manual by ' . (($this->userNames[(int) $r->user_id] ??= (string) \App\Models\User::whereKey($r->user_id)->value('name')) ?: 'a user') . ': ' . $text;

        return $text;
    }

    // ---- Test ----

    public function test(Request $request)
    {
        $this->checkAccess();
        $names = ChatbotFlow::pluck('name', 'id');
        // Spec 381 L16: the flow of the company's pages only (the flows are shared, the pages are not).
        $flows = \App\Support\Company::scope(DB::table('page_settings')->where('provider', 'chatbot')->where('key', 'flow_id')->where('active', true), 'page_name')->pluck('value', 'page_name')
            ->map(fn ($id) => $names[(int) $id] ?? null)->filter();

        return view('chatbot.test', [
            'pages' => $this->pages(), 'flows' => ChatbotFlow::orderBy('name')->pluck('name', 'id'), 'pageFlows' => $flows,
            'repliesOn' => BotcakeOutbox::enabled(),
            // Mula sa Preview / Test ng editor: ang flow na iyon at ang draft.
            'pickFlow' => (int) $this->str($request, 'flow', 20), 'pickVersion' => $this->str($request, 'version', 10) === 'published' ? 'published' : 'draft',
        ]);
    }

    /**
     * Isang mensahe ng test customer (PSID 0, hiwalay sa totoong customer): ang flow ng page (o ang napili), sa
     * TestOutbox (walang Botcake, walang sheet). Ang AI step ay totoong tumatawag sa OpenAI. version: ang draft (default)
     * o ang published; ang live na takbo ay laging published.
     */
    public function testSend(Request $request, ChatbotPage $chatbotPage, FlowEngine $engine)
    {
        $this->checkAccess();
        [$page, $pageId] = $this->testPage($request);
        if ($page === null) return response()->json(['error' => 'Pick a page that has a Botcake ID.'], 422);
        $flowId = (int) $this->str($request, 'flow_id', 20);
        [$group, $adNote] = $this->testAd($request, $page, $this->testGroup($request, $page));
        $flow = $flowId ? ChatbotFlow::find($flowId) : $this->pageFlow($page, $group);
        $version = $this->str($request, 'version', 10) === 'published' ? 'published' : 'draft';
        $graph = $flow ? ($version === 'published' ? $flow->graph : $flow->draft()) : null;
        if (!is_array($graph)) return response()->json(['error' => 'This page has no flow. Pick one.'], 422);

        $fields = new CustomerFields((int) $pageId, CustomerFields::TEST_PSID);
        $message = $this->str($request, 'message', 2000);
        $run = new FlowRun($flow->id, $graph, $page, $pageId, $chatbotPage->botfields($page, $group), $fields, null,
            $message, 'Test Customer', now('Asia/Manila')->format('Y-m-d H:i'), true);
        $run->adGroup = $group; // ang AI ng napiling group din
        // Ang click sa button ng Test: ang payload nito, gaya ng tap ng gateway (trim, hanggang 1000).
        $run->tap = ($tap = $this->str($request, 'tap', 1000)) !== '' ? $tap : null;
        $engine->run($run, $this->testOutbox($request));
        TestHistory::record($fields, $message, $run);

        return response()->json($this->testResult($flow, $version, $run, $fields) + ($adNote !== null ? ['ad_note' => $adNote] : []));
    }

    /**
     * Ang skip timer ng test customer (ang Test page ang nagtatanong habang may hinihintay): kapag lampas na sa oras, o
     * "Skip now", nagpapatuloy ang takbo sa port na skipped, sa parehong engine at TestOutbox (walang Botcake, walang
     * chatbot_waits). ran = false kapag wala pa o walang hinihintay.
     */
    public function testSkip(Request $request, ChatbotPage $chatbotPage, FlowEngine $engine)
    {
        $this->checkAccess();
        [$page, $pageId] = $this->testPage($request);
        if ($page === null) return response()->json(['error' => 'Pick a page that has a Botcake ID.'], 422);
        $fields = new CustomerFields((int) $pageId, CustomerFields::TEST_PSID);
        $due = $fields->get(CustomerFields::TEST_SKIP);
        $wait = (string) $fields->get(CustomerFields::WAIT);
        if ($due === null || $wait === '') return response()->json(['ran' => false, 'skip_in' => null]);
        if (!$request->boolean('now') && Carbon::parse($due)->isFuture()) return response()->json(['ran' => false, 'skip_in' => $this->skipIn($fields)]);

        [$flowId, $nodeId] = array_pad(explode(':', $wait, 2), 2, '');
        $flow = ChatbotFlow::find((int) $flowId);
        $version = $this->str($request, 'version', 10) === 'published' ? 'published' : 'draft';
        $graph = $flow ? ($version === 'published' ? $flow->graph : $flow->draft()) : null;
        $node = collect(is_array($graph) ? $graph['nodes'] ?? [] : [])->firstWhere('id', $nodeId);
        $fields->clear(CustomerFields::TEST_SKIP);
        if (!$node) return response()->json(['ran' => false, 'skip_in' => null, 'error' => 'The waiting step is not in this flow any more.']);

        [$group] = $this->testAd($request, $page, $this->testGroup($request, $page));
        $run = new FlowRun($flow->id, $graph, $page, $pageId, $chatbotPage->botfields($page, $group), $fields, null,
            '', 'Test Customer', now('Asia/Manila')->format('Y-m-d H:i'), true);
        $run->adGroup = $group;
        $run->skippedAfter = FlowGraph::skipLabel((int) FlowGraph::skipMinutes((array) ($node['config'] ?? [])));
        $engine->run($run, $this->testOutbox($request));
        TestHistory::record($fields, null, $run);

        return response()->json(['ran' => true] + $this->testResult($flow, $version, $run, $fields));
    }

    /** Ang outbox ng Test: ang sheet ay isinusulat lang kapag naka-on ang "Write sheet rows for real". */
    private function testOutbox(Request $request): TestOutbox
    {
        return new TestOutbox($request->boolean('write_sheet') ? app(ChatbotSheet::class) : null);
    }

    /** Ilang segundo pa bago lumaktaw ang hinihintay ng test customer, o null. */
    private function skipIn(CustomerFields $fields): ?int
    {
        $due = $fields->get(CustomerFields::TEST_SKIP);
        if ($due === null || $fields->get(CustomerFields::WAIT) === null) return null;

        return max(0, (int) ceil(now()->diffInSeconds(Carbon::parse($due), false)));
    }

    private function testResult(ChatbotFlow $flow, string $version, FlowRun $run, CustomerFields $fields): array
    {
        $now = $fields->fields();
        ksort($now);

        return [
            'flow' => $flow->name, 'version' => $version, 'path' => $run->path, 'sends' => $run->sends,
            // Ang linya sa Test chat: ang naisulat (TestOutbox) o "not written" kapag ipinapakita lang.
            'sheet_rows' => array_map(fn ($r) => $r + ['note' => $r['status'] === 'test' ? 'Sheet row (not written): ' . $r['tab'] : null], $run->sheetRows),
            'changes' => $fields->changes, 'fields' => (object) $now, 'stopped' => $run->stopped,
            'waiting' => $fields->get(CustomerFields::WAIT) !== null, 'skip_in' => $this->skipIn($fields),
        ];
    }

    public function testReset(Request $request)
    {
        $this->checkAccess();
        [$page, $pageId] = $this->testPage($request);
        if ($page === null) return response()->json(['error' => 'Pick a page that has a Botcake ID.'], 422);
        DB::table('chatbot_customer_values')->where('page_id', (int) $pageId)->where('psid', CustomerFields::TEST_PSID)->delete();

        return response()->json(['ok' => true]);
    }

    /** @return array{0: ?string, 1: ?string} [pangalan ng page, Botcake ID] */
    private function testPage(Request $request): array
    {
        $key = $this->settings->pageKey($this->str($request, 'page_name'));
        $all = array_flip(BotcakeChat::pageMap()); // as pages() (same order), every company
        ksort($all, SORT_NATURAL | SORT_FLAG_CASE);
        foreach ($all as $name => $id) {
            if ($this->settings->pageKey((string) $name) !== $key || !ctype_digit((string) $id)) continue;
            Company::ensurePage((string) $name); // spec 368b: another company's page is not found

            return [(string) $name, (string) $id];
        }

        return [null, null];
    }

    /** Ang ad group na pinili sa Test (ad_group), kapag group ito ng page; kung hindi null (ang page values). */
    private function testGroup(Request $request, string $page): ?int
    {
        $id = (int) $this->str($request, 'ad_group', 20);

        return $id > 0 && isset(app(\App\Services\Chatbot\AdGroups::class)->groups($page)[$id]) ? $id : null;
    }

    /**
     * Ang ad na pinili sa Test (ad): sa Ad-based na page, ang test customer ay galing sa ad na iyon, kaya ang group ay
     * hinahanap gaya ng sa takbo (ang ad mismo, ang ad set nito, saka ang campaign nito; walang tawag sa Meta). Ang ad ay
     * nananaig sa napiling Ad group. Ang Page-based na page, o walang ad (o hindi ID): ang napiling group, gaya ng dati.
     * @return array{0: ?int, 1: ?string} ang group (null = ang page values) at ang linya sa Test chat
     */
    private function testAd(Request $request, string $page, ?int $picked): array
    {
        $ad = $this->str($request, 'ad', 65);
        $groups = app(\App\Services\Chatbot\AdGroups::class);
        if (!preg_match('/^\d{1,64}$/', $ad) || !$groups->adBased($page)) return [$picked, null];
        $group = $groups->groupForAd($page, $ad);
        $name = $group !== null ? ($groups->groups($page)[$group]['name'] ?? null) : null;

        return [$group, 'Ad ' . $ad . ' → ' . ($name !== null ? 'group ' . $name : 'Default') . ($picked !== null ? ' (the Ad is used, not the Ad group picked)' : '')];
    }

    private function pageFlow(string $page, ?int $group = null): ?ChatbotFlow
    {
        // Ang flow na nakatali sa page (dropdown), kahit naka-Off ang bot: ang Test ay para subukan bago i-On. Ang
        // napiling ad group na may sariling flow: iyon.
        $own = $group !== null ? trim((string) (app(\App\Services\Chatbot\AdGroups::class)->groups($page)[$group]['values']['flow_id'] ?? '')) : '';
        if (ctype_digit($own) && ($flow = ChatbotFlow::find((int) $own))) return $flow;
        $id = trim((string) $this->settings->get($page, 'chatbot', 'flow_id'));
        // Spec 441: a page with no linked flow is tested with the default flow of its type, as it replies.
        if (!ctype_digit($id)) return ($d = \App\Services\Chatbot\DefaultFlows::forPage($page)) ? ChatbotFlow::find((int) $d['flow']->id) : null;

        return ChatbotFlow::find((int) $id);
    }

    // ---- Customer fields ----

    /** Palitan o burahin ang isang customer field (CEO). Ang run state ("__") ay hindi binabago dito. */
    public function customerFields(Request $request)
    {
        $this->checkAccess();
        if (!\App\Support\AccountRoles::isCeoOrOwner($this->role())) abort(403);
        $pageId = $this->str($request, 'page_id', 20);
        $psid = $this->str($request, 'psid', 20);
        $raw = $this->str($request, 'key', 100);
        $key = ChatbotVars::norm($raw);
        if (!ctype_digit($pageId) || !ctype_digit($psid)) return response()->json(['error' => 'Unknown customer.'], 422);
        if (Company::ofPageId($pageId) !== Company::current()) abort(404); // spec 368b
        if ($key === '' || str_starts_with($raw, '__')) return response()->json(['error' => 'Use a field name with letters or numbers.'], 422);

        $fields = new CustomerFields((int) $pageId, (int) $psid);
        if ($request->boolean('clear')) $fields->clear($key);
        else $fields->set($key, $this->str($request, 'value', 16000));

        return response()->json(['ok' => true, 'key' => $key]);
    }
}
