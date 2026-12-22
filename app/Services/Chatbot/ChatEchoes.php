<?php

namespace App\Services\Chatbot;

use App\Models\BotcakeChat;
use App\Models\ChatbotReply;
use App\Services\BotcakeChatGuard;
use App\Services\BotcakeMock;
use App\Services\ChatbotFields;
use App\Services\PageSettings;
use App\Support\Company;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Ang echo: bawat mensaheng ipinadala ng page sa customer, mula sa alinmang app (Forbeast, Botcake, ang Page Inbox ng tao, …),
 * ay ipinapasa ng Meta sa bawat app na naka-subscribe sa page, kaya dumarating ito sa Likha sa Forbeast Gateway (ang Botcake
 * ay nagpapasa rin ng echo nito; sa page na Botcake ang route, ang echo na iyon ay ang sagot mismo ng Likha bot na ipinadala
 * sa API ng Botcake). Iniimbak nang maikli sa chatbot_events (type echo; psid = ang customer, created_at = ang
 * oras ng Meta): ang mid, ang app, ang nagpadala, ang hash ng text at ang unang 200 letra. Para lang makita kung sino ang
 * sumagot (Inbox), ang hindi nasagot at ang dobleng sagot (Bot Health), at ang ebidensya ng ForbeastWatch. Walang ginagawa
 * ang bot dahil dito (hindi ito nagpa-pause kapag tao ang sumagot).
 */
class ChatEchoes
{
    public const TYPE = 'echo';
    /** Ang mga kilalang app ng nagpadala (app_id ng echo). */
    public const APPS = [
        '1115162827653315' => 'forbeast',
        '556376998159104' => 'botcake',
        '573598697063667' => 'chatbot_builder',
        '263902037430900' => 'person', // Page Inbox / Business Suite: tao ang sumagot
    ];
    public const LABELS = ['forbeast' => 'Bot (Forbeast)', 'incepxionbot' => 'Bot (Incepxionbot)', 'botcake' => 'Botcake', 'chatbot_builder' => 'Chatbot Builder', 'meta' => 'Bot (Meta)', 'person' => 'Person', 'other' => 'Other app'];
    public const TEXT = 200;
    /**
     * Ang echo na ganito kaaga bago ang mensahe ng customer (segundo) ay sagot pa rin dito: ang oras ng chat ay ang pagdating
     * sa Likha, na ilang segundo pagkatapos ng sa Meta.
     */
    public const EARLY_SECONDS = 30;
    /** Ang Bot Health: ang huling ilang minuto, ilang halimbawa kada page. */
    public const HEALTH_MINUTES = 60;
    // v3 (spec 317): ang naimbak ng background (warm) na may oras (at); ang dating 60 s na cache ng web request ay hindi na binabasa.
    public const HEALTH_CACHE = 'bot-health:echoes:v3';
    /**
     * Spec 317: mas mahaba sa pagitan ng takbo ng chatbot:problems-warm (kada minuto), para ang isa o ilang pumalyang
     * takbo ay hindi nag-aalis ng huling mabuting sukat; pagkalipas nito ay wala na (mas mabuting walang sukat kaysa luma).
     */
    public const HEALTH_STORE_SECONDS = 900;
    /**
     * Spec 368c: with two or more companies, one warm() shares this many seconds across them (chatbot:problems-warm runs
     * every minute). The first company in turn always builds; a later one waits for the next run once the time is used
     * (its stored measure stays, HEALTH_STORE_SECONDS) and goes first then (WarmTurns). One company: no limit.
     */
    public const WARM_RUN_SECONDS = 40;
    public const WARM_TURN_KEY = 'bot-health:echoes:warm-turn';
    /**
     * Spec 317 (amendment 317-1): ang "lumang echo ng CBB" (hindi bago ang customer) ay hinahanap lang sa huling 7 araw bago
     * ang window, hindi sa buong kasaysayan: ang lahat ng araw sa ~53M na row ay ilang minuto sa MySQL, ang 7 araw ng iilang
     * customer ay ilang row lang sa index (page_id, psid, created_at). Ang customer na huling sinagot ng CBB nang lampas
     * 7 araw bago ang window ay bago ulit: ang sequence o loop ng CBB na ganoon katagal nang tahimik ay hindi na leftover.
     */
    public const ECHO_LOOKBACK_DAYS = 7;
    /**
     * Ilang psid kada query ng lumang echo: ang default na eq_range_index_dive_limit ng MySQL ay 200, kaya hanggang 200 na
     * range ay tinatantya sa mismong index (eksakto) at hindi napipili ang ibang index dahil sa maling tantya.
     */
    public const PSID_CHUNK = 200;
    /** Ang index ng customer sa chatbot_events (page_id, psid, created_at), ang pangalan ayon sa migration. */
    public const CUSTOMER_INDEX = 'chatbot_events_page_id_psid_created_at_index';
    /** Spec 366: the (page_id, psid, sent_at) index of chatbot_replies (migration 2026_10_30_100000). */
    public const REPLY_CUSTOMER_INDEX = 'chatbot_replies_page_id_psid_sent_at_index';
    private const EXAMPLES = 5;
    /**
     * Ang "CBB" ng dobleng sagot: ang Chatbot Builder lang, ang app na may sariling main flow, sequence at loop bukod sa Likha
     * bot. Ang Botcake ay hindi CBB: ito ang tagadala ng Likha bot sa page na Botcake ang route.
     */
    public const CBB = ['chatbot_builder'];
    public const MAIN_EXAMPLES = 3;
    /** Ang page na may echo sa huling ilang oras lang ang sinusukat (ang page na walang echo ay hindi nakakabit sa Forbeast). */
    private const ACTIVE_SECONDS = 86400;
    private const SEEN_SECONDS = 86400;

    /**
     * Ang nagpadala ayon sa app_id: forbeast, incepxionbot (ang Meta app nito, INCEPXIONBOT_APP_ID), botcake,
     * chatbot_builder, person, o other (hindi kilala o wala).
     */
    public static function sender(?string $appId): string
    {
        $ixb = Gateways::config(Gateways::INCEPXIONBOT)['app_id'];
        if ($ixb !== '' && (string) $appId === $ixb) return Gateways::INCEPXIONBOT;
        if (self::route($appId) !== null) return Gateways::FORBEAST;
        // Spec 454: the server's own Meta app (the site's direct sends). No app set up: never matches.
        $meta = \App\Services\Meta\MetaApp::current();
        if ($meta->configured() && (string) $appId === $meta->appId) return \App\Services\Chatbot\ChatbotProvider::META;

        return self::APPS[(string) $appId] ?? 'other';
    }

    /** Ang address ng forbeast gateway na ang Meta app ay $appId (Gateways::appIds), o null. */
    public static function route(?string $appId): ?string
    {
        return Gateways::appIds()[(string) $appId] ?? null;
    }

    /** Ang label; ang padala ng forbeast gateway sa ibang address ay ang pangalan ng address ("Bot (Incepxion)"). */
    public static function label(?string $sender, ?string $route = null): string
    {
        if ($sender === Gateways::FORBEAST && $route !== null && $route !== Gateways::FORBEAST) return 'Bot (' . Gateways::routeLabel($route) . ')';

        return self::LABELS[(string) $sender] ?? self::LABELS['other'];
    }

    /**
     * Ang nagpadala at label ng naimbak na echo (ang detail nito). Ang app ng isang address ng forbeast gateway ay ang bot
     * kahit naimbak ito bago pa ang GATEWAY_APP_IDS (sender other). @return array{0: string, 1: string}
     */
    public static function who(array $detail): array
    {
        $route = self::route(isset($detail['app_id']) ? (string) $detail['app_id'] : null);
        $sender = $route !== null ? Gateways::FORBEAST : (string) ($detail['sender'] ?? 'other');

        return [$sender, self::label($sender, $route)];
    }

    /** Ang maikling hash ng text (walang pagkakaiba sa laki ng titik at espasyo), para sa paghahambing sa sagot ng Likha. */
    public static function hash(?string $text): string
    {
        return substr(sha1(mb_strtolower(trim(preg_replace('/\s+/u', ' ', (string) $text)))), 0, 16);
    }

    /**
     * Ang echo mula sa HandleGatewayEvent (ang mga field ng fields()): iniimbak isang beses kada mid. @return string ang
     * bibilangin: echo, echo_duplicate, echo_no_id
     */
    public static function store(array $e, bool $final = true): string
    {
        $pageId = (string) $e['page_id'];
        $psid = (string) $e['psid'];
        $mid = (string) $e['mid'];
        // Ang psid ay ang customer: ang page mismo (ang nagpadala) ay hindi customer.
        if ($mid === '' || !preg_match('/^\d{1,19}$/', $pageId) || !preg_match('/^\d{1,19}$/', $psid) || $psid === $pageId) return 'echo_no_id';
        $appId = $e['app_id'] ?? null;
        // route: ang address ng forbeast gateway kapag ang app ay isa sa mga address nito.
        $route = self::route($appId);
        $sender = self::sender($appId);
        // Spec 366: the echo of our own send marks its reply row; any other echo is one chatbot_replies row (kind echo).
        $life = ChatbotReply::hasLife();
        $own = $life && in_array($sender, ReplyLife::OWN, true);
        if (!$life && !Schema::hasTable('chatbot_events')) return self::TYPE;

        $seen = 'chat-echoes:seen:' . sha1($mid);
        // A retried echo (echo_try) already holds its mid: only a copy from the other gateway is a duplicate.
        $retry = is_int($e['echo_try'] ?? null) && $e['echo_try'] > 0;
        if (!$retry && !Cache::add($seen, 1, self::SEEN_SECONDS)) return 'echo_duplicate';
        if ($life) {
            try {
                $out = $own ? ReplyLife::ownEcho($e, $sender, $route, $final) : ReplyLife::echoRow($e, $sender, $route);
            } catch (\Throwable $ex) {
                if (!$retry) Cache::forget($seen); // nothing stored: the next copy is accepted
                throw $ex;
            }
            Cache::put('chat-echoes:page:' . $pageId, now()->getTimestamp(), self::ACTIVE_SECONDS);

            return $out;
        }
        $q = fn () => DB::table('chatbot_events')->where('page_id', (int) $pageId)->where('psid', (int) $psid)->where('type', self::TYPE);
        try {
            if ($q()->where('detail->mid', $mid)->exists()) return 'echo_duplicate';
            $text = self::echoText($e);
            DB::table('chatbot_events')->insert(['page_id' => (int) $pageId, 'psid' => (int) $psid, 'chat_id' => null, 'flow_id' => null, 'node_id' => null,
                'type' => self::TYPE, 'detail' => json_encode(['mid' => $mid, 'app_id' => $appId, 'sender' => self::sender($appId)] + ($route !== null ? ['route' => $route] : [])
                    + ['hash' => self::hash($text), 'text' => mb_substr($text, 0, self::TEXT)], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
                'created_at' => self::at($e['timestamp'] ?? null)->format('Y-m-d H:i:s')]);
        } catch (\Throwable $ex) {
            Cache::forget($seen); // hindi naimbak: ang ulit ay tatanggapin
            throw $ex;
        }
        Cache::put('chat-echoes:page:' . $pageId, now()->getTimestamp(), self::ACTIVE_SECONDS);

        return self::TYPE;
    }

    /** The text of an echo: its text, or "[Image]" / "[Video]" / … for an attachment only. */
    public static function echoText(array $e): string
    {
        $text = (string) ($e['text'] ?? '');
        if ($text === '' && ($e['attachments'][0]['type'] ?? null)) $text = '[' . ucfirst((string) $e['attachments'][0]['type']) . ']';

        return $text;
    }

    /** Meta's time of an echo or event (ms), as at() below. */
    public static function metaTime(mixed $ms): Carbon
    {
        return self::at($ms);
    }

    /** Ang oras ng Meta (ms) kapag makatwiran (sa loob ng isang araw mula ngayon), kung hindi ay ngayon. */
    private static function at(mixed $ms): Carbon
    {
        $now = now();
        if (!is_int($ms) || abs(intdiv($ms, 1000) - $now->getTimestamp()) > 86400) return $now;

        return Carbon::createFromTimestampMs($ms)->setTimezone(config('app.timezone'));
    }

    /**
     * Ang huling sumagot sa customer (para sa ibang feature): ang nagpadala, ang label at ang oras, o null.
     * @return array{sender: string, label: string, at: string}|null
     */
    public static function latest(string $pageId, string $psid): ?array
    {
        if (!preg_match('/^\d{1,19}$/', $pageId) || !preg_match('/^\d{1,19}$/', $psid)) return null;
        $old = null;
        if (Schema::hasTable('chatbot_events')) {
            $row = DB::table('chatbot_events')->where('page_id', (int) $pageId)->where('psid', (int) $psid)->where('type', self::TYPE)
                ->orderByDesc('created_at')->orderByDesc('id')->first(['detail', 'created_at']);
            if ($row !== null) {
                [$sender, $label] = self::who(json_decode((string) $row->detail, true) ?: []);
                $old = ['sender' => $sender, 'label' => $label, 'at' => (string) $row->created_at];
            }
        }
        // Spec 366: the newest answer on the customer's rows (a reply is answered at or after its sent_at, so the newest few
        // by sent_at hold it). Old echo rows age out after 30 days.
        $new = null;
        if (ChatbotReply::hasLife()) {
            $a = DB::table('chatbot_replies')->where('page_id', (int) $pageId)->where('psid', (int) $psid)->whereIn('kind', ['send', 'manual', 'echo'])
                ->whereIn('status', SendStatus::DELIVERED)->orderByDesc('sent_at')->orderByDesc('id')->limit(20)
                ->get(['id', 'page_id', 'psid', 'kind', 'sender', 'via', 'status', 'sent_at', 'confirmed_at', 'echoed_at', 'raw', ...(ChatbotReply::hasRoute() ? ['route'] : [])])
                ->map(fn ($r) => ReplyLife::answer($r))->filter()->sortBy([['at', 'desc'], ['id', 'desc']])->first();
            if ($a !== null) $new = ['sender' => $a['sender'], 'label' => $a['label'], 'at' => Carbon::createFromTimestamp($a['at'])->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s')];
        }
        if ($old === null || ($new !== null && $new['at'] >= $old['at'])) return $new;

        return $old;
    }

    /**
     * Ang Bot Health kada page sa huling HEALTH_MINUTES: ang hindi nasagot (customer na may mensahe na walang echo mula sa
     * anumang app sa loob ng unanswered_minutes) at ang dobleng sagot (dalawang magkaibang app sa iisang customer sa loob ng
     * double_seconds). Ang page na sinusukat: may echo sa huling 24 oras, naka-On ang bot, at hindi test page.
     * Ang doble ay hinahati (newCustomers): ang main-flow double (bagong customer na sinagot ng CBB at ng main flow ng
     * Likha bot) at ang leftover (lahat ng iba, hal. lumang customer sa sequence o loop ng CBB). Ang doubles ay ang kabuuan.
     * @return array{pages: array<int, array<string, mixed>>, measured: int}
     */
    public function health(): array
    {
        // Spec 317: binabasa lang ang naimbak ng background (warm); walang query sa web request. Wala pa: walang sukat.
        // Spec 368b: the current company's measure (today's key for the server's own company).
        $stored = Cache::get(self::HEALTH_CACHE . Company::cacheSuffix());

        return is_array($stored) && isset($stored['pages']) ? $stored : ['pages' => [], 'measured' => 0, 'at' => null];
    }

    /**
     * Spec 317: ang sukat ng health() ay binubuo rito (chatbot:problems-warm, sa background) at iniimbak nang
     * HEALTH_STORE_SECONDS, may oras ng pagbuo (at). Ang pumalyang build ay hindi nagsusulat: ang huling mabuti ay nananatili.
     * @return array{pages: array<int, array<string, mixed>>, measured: int, at: int}
     */
    public function warm(?float $budget = null): array
    {
        $budget ??= self::WARM_RUN_SECONDS;
        // Spec 368b: built once per company over its own pages and stored under its key (one pass and today's key with one
        // company); the current company's measure is returned.
        // Spec 368c: two or more companies share WARM_RUN_SECONDS, the one cut short last run first (WarmTurns).
        $mine = null;
        $t0 = microtime(true);
        $cut = [];
        $order = WarmTurns::order(self::WARM_TURN_KEY);
        foreach ($order as $i => $co) {
            if ($i > 0 && microtime(true) - $t0 >= $budget) {
                $cut[] = $co;
                continue;
            }
            $out = Company::as($co, fn () => (Schema::hasTable('chatbot_events') && Schema::hasTable('botcake_chats') ? $this->build() : ['pages' => [], 'measured' => 0])
                + ['at' => now()->getTimestamp()]);
            Cache::put(self::HEALTH_CACHE . Company::cacheSuffix($co), $out, self::HEALTH_STORE_SECONDS);
            if ($co === Company::current()) $mine = $out;
        }
        WarmTurns::next(self::WARM_TURN_KEY, $order, $cut);
        if ($mine === null) {
            $stored = Cache::get(self::HEALTH_CACHE . Company::cacheSuffix());
            if (is_array($stored) && isset($stored['pages'])) $mine = $stored;
        }

        return $mine ?? ['pages' => [], 'measured' => 0, 'at' => now()->getTimestamp()];
    }

    /**
     * Every answer to the customers of these pages from $from, oldest first, from both places: the old echo rows of
     * chatbot_events (until they age out) and, spec 366, the chatbot_replies rows (ReplyLife::answer). Two queries whatever
     * the number of customers. Each: page, psid, at (unix), app (who answered, for the double reply), sender, label.
     * @return \Illuminate\Support\Collection<int, array<string, mixed>>
     */
    public static function answers(array $pages, Carbon $from, ?array $psids = null): \Illuminate\Support\Collection
    {
        // A busy hour is about 100k rows: plain arrays and loops, strtotime (the app timezone, as Carbon::parse) and one
        // sender lookup per distinct app, not an object or a closure per row.
        $rows = [];
        if (Schema::hasTable('chatbot_events')) {
            $who = [];
            foreach (DB::table('chatbot_events')->where('type', self::TYPE)->whereIn('page_id', array_map('intval', $pages))
                ->when($psids !== null, fn ($q) => $q->whereIn('psid', array_map('intval', $psids)))
                ->where('created_at', '>=', $from->format('Y-m-d H:i:s'))->orderBy('created_at')->orderBy('id')
                ->get(['page_id', 'psid', 'detail', 'created_at']) as $r) {
                $d = json_decode((string) $r->detail, true) ?: [];
                [$aid, $snd] = [$d['app_id'] ?? null, $d['sender'] ?? null];
                $key = ($aid === null || is_scalar($aid)) && ($snd === null || is_scalar($snd)) ? ($aid === null ? "\0" : 'a' . $aid) . "\x1f" . $snd : null;
                [$sender, $label] = $key === null ? self::who($d) : ($who[$key] ??= self::who($d));
                // app: ang sumagot para sa doble, ang kilalang nagpadala (ang mga address ng forbeast gateway ay iisang bot),
                // o ang app_id kapag hindi kilala; null kapag walang app_id.
                $app = isset($d['app_id']) ? ($sender === 'other' ? (string) $d['app_id'] : $sender) : null;
                $rows[] = ['page' => (string) $r->page_id, 'psid' => (string) $r->psid, 'at' => strtotime((string) $r->created_at),
                    'app' => $app, 'sender' => $sender, 'label' => $label, 'id' => 0];
            }
        }
        if (ChatbotReply::hasLife()) {
            // The switch day: a reply sent before the deploy has its old echo row, and its reply row counts too. A new-place
            // answer of the same page, customer and app within MATCH_SECONDS of an old one is that same message: kept once.
            $seen = [];
            foreach ($rows as $a) $seen[$a['page'] . '|' . $a['psid'] . '|' . $a['app']][] = $a['at'];
            $start = $from->getTimestamp();
            foreach (ReplyLife::answersQuery($pages, $from, null, $psids)->get() as $r) {
                $a = ReplyLife::answer($r);
                if ($a === null || $a['at'] < $start) continue;
                foreach ($seen[$a['page'] . '|' . $a['psid'] . '|' . $a['app']] ?? [] as $at) {
                    if (abs($at - $a['at']) <= ReplyLife::MATCH_SECONDS) continue 2;
                }
                $rows[] = $a;
            }
        }
        // Time, then id (old rows are 0), then the order read: one multisort on three number columns.
        [$ats, $ids, $order] = [array_column($rows, 'at'), array_column($rows, 'id'), array_keys($rows)];
        array_multisort($ats, SORT_NUMERIC, $ids, SORT_NUMERIC, $order, SORT_NUMERIC, $rows);
        foreach ($rows as &$a) unset($a['id']);
        unset($a);

        return collect($rows);
    }

    private function build(): array
    {
        $names = BotcakeChat::pageMap();
        $guard = app(BotcakeChatGuard::class);
        $pages = [];
        $co = Company::current();
        foreach ($names as $id => $name) {
            if (Company::ofPage($name) !== $co) continue; // spec 368b: the current company's pages
            if (Cache::get('chat-echoes:page:' . $id) !== null && !BotcakeMock::isTestId((string) $id) && !$guard->botOff($name)) $pages[] = (string) $id;
        }
        if (!$pages) return ['pages' => [], 'measured' => 0];

        $wait = self::limit('unanswered_minutes') * 60;
        $since = now()->subMinutes(self::HEALTH_MINUTES);
        $echoes = self::answers($pages, $since->copy()->subSeconds(self::EARLY_SECONDS))->groupBy(fn ($x) => $x['page'] . '|' . $x['psid']);

        $out = [];
        $row = function (string $id) use (&$out, $names): void {
            $out[$id] ??= ['page_id' => $id, 'page' => $names[$id] ?? 'Page ' . $id, 'unanswered' => 0, 'unanswered_messages' => 0, 'first_at' => null,
                'examples' => [], 'doubles' => 0, 'double_examples' => [], 'main_doubles' => 0, 'main_examples' => [], 'leftovers' => 0,
                'leftover_examples' => [], 'new_customers' => 0, 'cbb_new' => 0];
        };
        $inbox = fn (string $id, string $psid) => route('chatbot.inbox', ['page_id' => $id, 'psid' => $psid], false);

        // Ang chat ng window: ang mga customer nito ang sinusuri kung bago (newCustomers); ang hindi nasagot ay ang lampas na
        // sa paghihintay lang.
        $ignoring = ChatAttachments::ignoring();
        $chats = BotcakeChat::active()->whereIn('page_id', $pages)->where('received_at', '>=', $since)
            ->orderBy('received_at')->get(['id', 'page_id', 'psid', 'message', 'payload', 'received_at']);
        $cut = now()->subSeconds($wait)->getTimestamp();
        $missed = $firstAt = $inWindow = [];
        // Ang hindi nasagot: ang mensahe ng customer na lampas na sa paghihintay, walang echo sa [dating − EARLY, dating + wait].
        foreach ($chats as $c) {
            // Ang pagbukas ng ad ay nasa window pa rin (doon nagiging bagong customer), pero hindi mensahe: walang sagot na hinihintay.
            $inWindow[(string) $c->page_id][(string) $c->psid] = true;
            if ($c->received_at->getTimestamp() > $cut) continue;
            if (!empty($c->payload[ChatbotInbound::AD_OPEN]) || is_string($c->payload['_ignored'] ?? null) || ($ignoring && ChatAttachments::type($c->message, (array) $c->payload) !== null)) continue;
            $at = $c->received_at->getTimestamp();
            $answered = ($echoes[$c->page_id . '|' . $c->psid] ?? collect())->contains(fn ($x) => $x['at'] >= $at - self::EARLY_SECONDS && $x['at'] <= $at + $wait);
            if ($answered) continue;
            $missed[(string) $c->page_id][(string) $c->psid][] = $c->received_at;
            $firstAt[(string) $c->page_id] ??= $c->received_at; // luma muna ang chats
        }
        foreach ($missed as $id => $customers) {
            $row((string) $id);
            $r = &$out[(string) $id];
            $r['unanswered'] = count($customers);
            $r['unanswered_messages'] = array_sum(array_map('count', $customers));
            $r['first_at'] = $firstAt[$id]->format('Y-m-d H:i:s');
            uasort($customers, fn ($a, $b) => end($b) <=> end($a));
            foreach (array_slice($customers, 0, self::EXAMPLES, true) as $psid => $list) {
                $r['examples'][] = ['at' => end($list)->format('Y-m-d H:i:s'), 'inbox' => $inbox((string) $id, (string) $psid)];
            }
            unset($r);
        }

        // Ang doble: magkasunod na echo ng iisang customer mula sa dalawang magkaibang app, sa loob ng double_seconds.
        $gap = self::limit('double_seconds');
        $from = $since->getTimestamp();
        $at = fn (int $ts) => Carbon::createFromTimestamp($ts)->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s');
        $pairs = [];
        foreach ($echoes as $list) {
            $list = $list->filter(fn ($x) => $x['at'] >= $from)->values();
            for ($i = 0; $i + 1 < $list->count(); $i++) {
                [$a, $b] = [$list[$i], $list[$i + 1]];
                if ($a['app'] === null || $b['app'] === null || $a['app'] === $b['app'] || $b['at'] - $a['at'] > $gap) continue;
                // cbb: kasama sa pares ang echo ng Chatbot Builder (ang iba ay hindi leftover ng CBB).
                $pairs[$a['page']][$a['psid']][] = ['at' => $at($b['at']), 'senders' => $a['label'] . ' + ' . $b['label'],
                    'inbox' => $inbox($a['page'], $a['psid']), 'cbb' => in_array($a['sender'], self::CBB, true) || in_array($b['sender'], self::CBB, true)];
                $i++; // ang pangalawa ay hindi na kapares ng susunod
            }
        }

        $fresh = $this->newCustomers($names, $since, $wait, $inWindow, $echoes);
        $latest = function (array $list, int $n): array {
            usort($list, fn ($a, $b) => $b['at'] <=> $a['at']);
            return array_slice($list, 0, $n);
        };
        foreach (array_unique(array_merge(array_keys($pairs), array_keys(array_filter($fresh, fn ($f) => $f['main'])))) as $id) {
            $id = (string) $id;
            $row($id);
            $r = &$out[$id];
            $main = $fresh[$id]['main'] ?? [];
            $all = $left = [];
            foreach ($pairs[$id] ?? [] as $psid => $list) {
                array_push($all, ...$list);
                if (!isset($main[$psid])) array_push($left, ...array_filter($list, fn ($p) => $p['cbb']));
            }
            $strip = fn (array $list) => array_map(fn ($p) => array_diff_key($p, ['cbb' => 1]), $list);
            $r['doubles'] = count($all);
            $r['double_examples'] = $strip($latest($all, self::EXAMPLES));
            $r['leftovers'] = count($left);
            $r['leftover_examples'] = $strip($latest($left, self::EXAMPLES));
            $r['main_doubles'] = count($main);
            arsort($main);
            $r['main_examples'] = array_map(fn ($psid, $ts) => ['at' => $at($ts), 'inbox' => $inbox($id, (string) $psid)],
                array_keys($top = array_slice($main, 0, self::MAIN_EXAMPLES, true)), $top);
            unset($r);
        }
        foreach ($out as $id => &$r) [$r['new_customers'], $r['cbb_new']] = [$fresh[$id]['new'] ?? 0, $fresh[$id]['cbb'] ?? 0];
        unset($r);
        $out = array_values($out);
        usort($out, fn ($a, $b) => [-$a['unanswered'], -$a['main_doubles'], -$a['doubles'], $a['page']] <=> [-$b['unanswered'], -$b['main_doubles'], -$b['doubles'], $b['page']]);

        return ['pages' => $out, 'measured' => count($pages)];
    }

    /**
     * Ang mga bagong customer ng window kada page, mula sa sariling talaan ng Likha (walang tawag sa Botcake o CBB):
     * - bago: ang unang chat niya sa page (botcake_chats, lahat ng row; ang ad referral at postback ay naiimbak din bilang
     *   chat) ay nasa window, at walang echo ng CBB sa kanya bago iyon (sa huling ECHO_LOOKBACK_DAYS bago ang window). Ang kilala na ng CBB pero
     *   bago sa Likha (bago pa ang talaan) ay bago. Ang customer ng ad ay bago mula sa pagbukas ng ad (spec 204: ang
     *   _ad_open na row ang una niya).
     * - sinagot ng CBB: may echo ng CBB sa [unang chat − EARLY, unang mensahe + wait] (ang parehong sukat ng "nasagot"). Ang
     *   unang mensahe ay ang unang row na hindi pagbukas ng ad (ang unang chat kung wala): ang CBB ay sumasagot sa pagbukas,
     *   ang Likha bot ay sa unang mensahe lang (spec 204), na minsan ilang minuto pagkatapos.
     * - main-flow double: sinagot ng CBB at, sa parehong sukat, may naipadalang sagot ang Likha bot mula sa main flow ng
     *   page: chatbot_replies na send, sent, walang sequence_id, at ang flow_id ay ang flow ng page (chatbot.flow_id) o ng
     *   active na ad group nito (ang tumatakbo para sa bagong customer, ChatbotPage::flow).
     * Tatlong query ng data lang, hindi kada pares o customer: ang unang chat (isang grouped query), ang lumang echo ng CBB at
     * sagot ng Likha (kapag may bagong customer na sinagot ng CBB).
     * @param array<string, array<string, true>> $customers page => psid ng may chat sa window
     * @return array<string, array{new: int, cbb: int, main: array<string, int>}> page => bilang, at psid => oras ng unang mensahe
     */
    private function newCustomers(array $names, Carbon $since, int $wait, array $customers, $echoes): array
    {
        if (!$customers) return [];
        $out = [];
        $psids = array_values(array_unique(array_merge(...array_map(fn ($l) => array_map('strval', array_keys($l)), array_values($customers)))));
        $from = $since->getTimestamp();
        $cbb = fn ($x) => in_array($x['sender'], self::CBB, true);
        $new = [];
        $query = BotcakeChat::query();
        $adOpen = $query->getQuery()->getGrammar()->wrap('payload->' . ChatbotInbound::AD_OPEN);
        foreach ($query->whereIn('page_id', array_map('strval', array_keys($customers)))->whereIn('psid', $psids)->groupBy('page_id', 'psid')
            ->selectRaw("page_id, psid, MIN(received_at) AS first_at, MIN(CASE WHEN {$adOpen} IS NULL THEN received_at END) AS first_message")->toBase()->get() as $f) {
            [$id, $psid] = [(string) $f->page_id, (string) $f->psid];
            $first = strtotime((string) $f->first_at); // ang oras ng DB ay sa app timezone (ang default ng PHP), gaya ng Carbon::parse
            $message = $f->first_message === null ? $first : strtotime((string) $f->first_message);
            if (!isset($customers[$id][$psid]) || $first < $from) continue;
            $list = $echoes[$id . '|' . $psid] ?? collect();
            if ($list->contains(fn ($x) => $cbb($x) && $x['at'] < $first - self::EARLY_SECONDS)) continue;
            $new[$id][$psid] = [$first, $message];
        }
        if (!$new) return [];

        // Ang echo ng CBB bago pa ang window (sequence o loop ng lumang customer, sa huling ECHO_LOOKBACK_DAYS): hindi bago.
        // Kada page, ang sariling mga customer lang nito, PSID_CHUNK kada query: page_id = ?, psid IN, at ang created_at na
        // may dalawang dulo, kaya ang index (page_id, psid, created_at) ang bumabasa at iilang row lang. Ipinipilit ang index
        // na iyon (gaya ng ResponseSpeed::lastBefore): ang (type, created_at) ay pinili ng planner (nakita sa SQLite), ang
        // lahat ng echo ng 7 araw. Kapag wala ang index (ibang pangalan), walang hint.
        $index = Schema::hasIndex('chatbot_events', self::CUSTOMER_INDEX) ? self::CUSTOMER_INDEX : null;
        $before = $since->copy()->subSeconds(self::EARLY_SECONDS);
        [$to, $from] = [$before->format('Y-m-d H:i:s'), $before->copy()->subDays(self::ECHO_LOOKBACK_DAYS)->format('Y-m-d H:i:s')];
        foreach ($new as $id => $list) {
            foreach (array_chunk(array_map('intval', array_keys($list)), self::PSID_CHUNK) as $chunk) {
                $older = DB::table('chatbot_events')->when($index !== null, fn ($q) => $q->forceIndex($index))->where('page_id', (int) $id)->whereIn('psid', $chunk)
                    ->where('created_at', '>=', $from)->where('created_at', '<', $to)
                    ->where('type', self::TYPE)->whereIn('detail->sender', self::CBB)->distinct()->pluck('psid');
                foreach ($older as $psid) unset($new[$id][(string) $psid]);
                // Spec 366: the CBB answers stored as chatbot_replies rows (page_id, psid, sent_at index).
                // The index is named (as for chatbot_events above): with up to PSID_CHUNK psids the planner may estimate from
                // statistics and pick the (page_id, sent_at) index, every reply of the page in 7 days. If the index is
                // missing, the same query runs without the name (ReplyRows::noIndex).
                if (ChatbotReply::hasLife()) {
                    $cbbRows = fn (bool $named) => DB::table('chatbot_replies')->when($named, fn ($q) => $q->forceIndex(self::REPLY_CUSTOMER_INDEX))
                        ->where('page_id', (int) $id)->whereIn('psid', $chunk)->where('sent_at', '>=', $from)->where('sent_at', '<', $to)
                        ->where('kind', 'echo')->whereIn('sender', self::CBB)->distinct()->pluck('psid');
                    try {
                        $rows = $cbbRows(true);
                    } catch (\Illuminate\Database\QueryException $e) {
                        if (!\App\Services\SiteRead\ReplyRows::noIndex($e)) throw $e;
                        $rows = $cbbRows(false);
                    }
                    foreach ($rows as $psid) unset($new[$id][(string) $psid]);
                }
            }
        }

        $answered = [];
        foreach ($new as $id => $list) {
            $out[$id] = ['new' => count($list), 'cbb' => 0, 'main' => []];
            foreach ($list as $psid => [$first, $message]) {
                $in = fn ($x) => $x['at'] >= $first - self::EARLY_SECONDS && $x['at'] <= $message + $wait;
                if (!($echoes[$id . '|' . $psid] ?? collect())->contains(fn ($x) => $cbb($x) && $in($x))) continue;
                $out[$id]['cbb']++;
                $answered[$id][(string) $psid] = [$first, $message];
            }
        }
        if (!$answered || !Schema::hasColumn('chatbot_replies', 'sequence_id')) return $out;

        $settings = app(PageSettings::class);
        $groups = app(AdGroups::class);
        $flows = [];
        foreach (array_keys($answered) as $id) {
            $name = (string) ($names[$id] ?? '');
            $ids = [trim((string) $settings->get($name, ChatbotFields::PROVIDER, 'flow_id'))];
            foreach ($groups->activeGroups($name) as $g) $ids[] = trim((string) ($g['values']['flow_id'] ?? ''));
            $flows[$id] = array_flip(array_filter($ids, 'ctype_digit'));
        }
        $replies = DB::table('chatbot_replies')->whereIn('page_id', array_map('intval', array_keys($answered)))
            ->whereIn('psid', array_map('intval', array_merge(...array_map('array_keys', array_values($answered)))))
            ->where('kind', 'send')->where('status', 'sent')->whereNull('sequence_id')->whereNotNull('flow_id')
            ->where('sent_at', '>=', $since->copy()->subSeconds(self::EARLY_SECONDS)->format('Y-m-d H:i:s'))->get(['page_id', 'psid', 'flow_id', 'sent_at']);
        foreach ($replies as $rep) {
            [$id, $psid] = [(string) $rep->page_id, (string) $rep->psid];
            [$first, $message] = $answered[$id][$psid] ?? [null, null];
            $sent = strtotime((string) $rep->sent_at);
            if ($first === null || !isset($flows[$id][(string) $rep->flow_id]) || $sent < $first - self::EARLY_SECONDS || $sent > $message + $wait) continue;
            $out[$id]['main'][$psid] = $message;
        }

        return $out;
    }

    public static function limit(string $key): int
    {
        return max(1, (int) config('services.gateway.echo.' . $key));
    }
}
