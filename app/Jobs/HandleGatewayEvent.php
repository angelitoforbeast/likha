<?php

namespace App\Jobs;

use App\Models\BotcakeChat;
use App\Models\BotcakePsid;
use App\Services\BotcakeChatGuard;
use App\Services\Chatbot\ChatbotInbound;
use App\Services\Chatbot\ChatbotProvider;
use App\Services\Chatbot\ChatEchoes;
use App\Services\Chatbot\ChatMessageCleaner;
use App\Services\Chatbot\CommentReplies;
use App\Services\Chatbot\CustomerReach;
use App\Services\Chatbot\ForbeastWatch;
use App\Services\Chatbot\Gateways;
use App\Services\Chatbot\ReplyLife;
use App\Services\Chatbot\SendStatus;
use App\Services\PageSettings;
use App\Support\Company;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;

/**
 * Isang event ng Forbeast Gateway (pinirmahan na, GatewayEventController). Ang message, postback at referral ng page na
 * nasa gateway (chatbot.provider) ay iniimbak bilang chat gaya ng mula sa Botcake, saka ang parehong kasunod
 * (ChatbotInbound). Isang beses lang kada mid (o event_id kapag walang mid), pati laban sa chat na naimbak na ng Botcake.
 * Ang ibang event, at ang event ng page na nasa Botcake, ay binibilang lang (walang takbo).
 *
 * Dalawang gateway (Gateways): ang parehong mensahe ng Meta ay dumarating mula sa dalawa (isa kada app). Ang mid ay iisa
 * sa dalawa, kaya ang unang dating lang ang pinoproseso. Walang mid (hal. referral): ang susi ay ang page, customer, uri at
 * oras ng Meta (iisa sa dalawang app), bago ang event_id (sariling bilang ng bawat gateway, kaya may pangalan ng gateway
 * ang ref ng hindi forbeast). Ang chat mula sa hindi forbeast ay may payload.gateway.
 */
class HandleGatewayEvent implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const CHATS = ['message', 'postback', 'referral'];
    private const DEDUPE_SECONDS = 86400;
    /** Ang hintay bago ang bawat ulit ng send_status na wala pang reply (segundo). */
    public const SEND_STATUS_RETRIES = [5, 15, 40, 60];
    /** Spec 366: the wait before each new try of an own echo with no reply row yet (seconds, about ten minutes). */
    public const ECHO_RETRIES = [5, 15, 40, 60, 120, 180, 180];
    /** Spec 366: the gateway's delivery and read events (one row per outgoing message gets delivered_at and seen_at). */
    public const LIFE_EVENTS = ['delivery', 'read'];
    private const MAX_MIDS = 100;

    public function __construct(public array $event)
    {
        $this->onConnection(config('queue.chatbot_connection'))->onQueue(RunChatbotFlow::HIGH_QUEUE);
    }

    /** Ang mga field na ginagamit lang, may hangganan ang haba (ang laman ng event ay galing sa customer). */
    public static function fields(array $e, string $gateway = Gateways::FORBEAST): array
    {
        $s = fn ($v, int $max) => is_scalar($v) ? mb_substr(mb_scrub(trim((string) $v), 'UTF-8'), 0, $max) : null;
        $attachments = [];
        foreach (array_slice(is_array($e['attachments'] ?? null) ? $e['attachments'] : [], 0, 10) as $a) {
            if (is_array($a)) $attachments[] = ['type' => $s($a['type'] ?? null, 20), 'url' => $s($a['url'] ?? null, 2000)];
        }
        $referral = is_array($e['referral'] ?? null) ? $e['referral'] : [];
        $postback = is_array($e['postback'] ?? null) ? $e['postback'] : [];

        return [
            'kind' => $s($e['kind'] ?? 'event', 30), 'event_id' => $s($e['event_id'] ?? null, 40), 'type' => $s($e['type'] ?? null, 20),
            'page_id' => $s($e['page_id'] ?? null, 64), 'psid' => $s($e['psid'] ?? null, 64), 'mid' => $s($e['mid'] ?? null, 191),
            'text' => $s($e['text'] ?? null, 5000), 'attachments' => $attachments, 'is_echo' => (bool) ($e['is_echo'] ?? false),
            // Ang app ng nagpadala (echo) at ang oras ng Meta (ms), para sa ChatEchoes.
            'app_id' => is_scalar($e['app_id'] ?? null) && preg_match('/^\d{1,32}$/', (string) $e['app_id']) ? (string) $e['app_id'] : null,
            'timestamp' => is_int($e['timestamp'] ?? null) ? $e['timestamp'] : null,
            // Spec 366: the tapped payload as sent (not trimmed, at most 1000 characters), matched exactly to the offer.
            'tap' => self::tap($e, $postback),
            'quick_reply' => $s($e['quick_reply_payload'] ?? null, 1000),
            'postback' => ['title' => $s($postback['title'] ?? null, 1000), 'payload' => $s($postback['payload'] ?? null, 1000)],
            'ad_id' => $s($referral['ad_id'] ?? null, 64),
            // Ang comment (type comment): ang mga ID lang; ang text ng comment ay hindi ipinapasa sa queue.
            'comment_id' => $s($e['comment_id'] ?? null, 100), 'post_id' => $s($e['post_id'] ?? null, 100), 'parent_id' => $s($e['parent_id'] ?? null, 100),
            'from_id' => $s($e['from_id'] ?? null, 64), 'is_reply' => (bool) ($e['is_reply'] ?? false), 'is_page_author' => (bool) ($e['is_page_author'] ?? false),
            // Ang oras ng pagpasok sa queue: ang tagal bago ito naproseso ang lag ng Likha (ForbeastWatch::ingested).
            'queued_at' => now()->getTimestamp(),
        ] + (($e['type'] ?? null) === 'send_status' ? ['send' => self::send($e['send'] ?? null, $s)] : [])
            // Spec 366: delivery and read (Meta's watermark in ms, and the delivered mids, at most 100).
            + (in_array($e['type'] ?? null, self::LIFE_EVENTS, true) ? self::life($e) : [])
            // Ang gateway na naghatid (wala = forbeast, gaya ng dati).
            + ($gateway !== Gateways::FORBEAST && Gateways::valid($gateway) ? ['gateway' => $gateway] : [])
            // Spec 454: an event straight from the server's Meta app (MetaInbound), with the customer's name from Meta's
            // profile when the site read one. A gateway's event never has these.
            + ($gateway === ChatbotProvider::META ? ['gateway' => ChatbotProvider::META] + (is_string($e['name'] ?? null) && trim($e['name']) !== '' ? ['name' => $s($e['name'], 255)] : []) : []);
    }

    /** The watermark (an int, or a digit string of at most 13 digits, in ms) and the mids of a delivery or read; anything else is null. */
    private static function life(array $e): array
    {
        $w = $e['watermark'] ?? null;
        if (is_string($w) && ctype_digit($w) && strlen($w) <= 13) $w = (int) $w;
        $mids = is_array($e['mids'] ?? null) ? ReplyLife::mids(array_slice($e['mids'], 0, self::MAX_MIDS)) : null;

        return ['watermark' => is_int($w) && $w > 0 ? $w : null, 'mids' => $mids];
    }

    /** The payload of a postback or quick-reply tap, untrimmed (cleaned of bad UTF-8, cut to 1000), else null. */
    private static function tap(array $e, array $postback): ?string
    {
        $v = ($e['type'] ?? null) === 'postback' ? ($postback['payload'] ?? null) : (($e['type'] ?? null) === 'message' ? ($e['quick_reply_payload'] ?? null) : null);

        return is_scalar($v) && (string) $v !== '' ? mb_substr(mb_scrub((string) $v, 'UTF-8'), 0, 1000) : null;
    }

    /** Ang send ng send_status (SendStatus): ang mga field na ginagamit lang. */
    private static function send(mixed $send, \Closure $s): array
    {
        $d = is_array($send) ? $send : [];
        $int = fn ($v) => is_int($v) || (is_string($v) && ctype_digit($v)) ? (int) $v : null;

        return ['client_ref' => $s($d['client_ref'] ?? null, 100), 'status' => $s($d['status'] ?? null, 10), 'accepted_at' => $s($d['accepted_at'] ?? null, 40),
            'sent_at' => $s($d['sent_at'] ?? null, 40), 'message_count' => $int($d['message_count'] ?? null), 'sent_count' => $int($d['sent_count'] ?? null),
            'error_code' => $int($d['error_code'] ?? null), 'error_subcode' => $int($d['error_subcode'] ?? null), 'error' => $s($d['error'] ?? null, 500),
            // Spec 324: Meta's explanation when the gateway sends it (data; GatewayFailover keeps it cut and masked).
            'message' => $s($d['message'] ?? null, 500),
            // Spec 366: the Meta ids of the sent messages, for the echo, delivery and read of each one.
            'message_ids' => ReplyLife::messageIds($d['message_ids'] ?? null)];
    }

    /**
     * Ang send_status na nauna sa talaan ng padala (SendStatus::NOT_YET): ipinapasa ulit ang parehong event pagkalipas ng
     * SEND_STATUS_RETRIES[subok] segundo (mga 2 minuto lahat). Ang bilang ng subok ay nasa event (send_try; wala = 0, gaya
     * ng event na naka-queue bago ito), at walang queued_at para hindi mabasang lag ng queue ang paghihintay.
     * false = tapos na ang mga subok.
     */
    private static function later(array $e): bool
    {
        $try = is_int($e['send_try'] ?? null) ? $e['send_try'] : 0;
        if (!isset(self::SEND_STATUS_RETRIES[$try])) return false;
        unset($e['queued_at']);
        self::dispatch(['send_try' => $try + 1] + $e)->delay(self::SEND_STATUS_RETRIES[$try]);
        self::count('send_status_retry');

        return true;
    }

    /**
     * Spec 366: an own echo whose reply is not known yet (no row, or no mids before its send_status) is tried again after
     * ECHO_RETRIES[try] seconds, about ten minutes in all. It waits on the normal chatbot queue, never on the reply path, so
     * waiting echoes never delay a customer's answer. false = no tries left.
     */
    private static function echoLater(array $e): bool
    {
        return self::laterOnChatbot($e, 'echo', self::ECHO_RETRIES);
    }

    private static function echoTry(array $e): int
    {
        return self::tryNumber($e, 'echo');
    }

    /** A delivery whose mids match no row yet: the same waits as send_status, but on the chatbot queue. */
    private static function laterOnChatbot(array $e, string $what, array $ladder): bool
    {
        $try = self::tryNumber($e, $what);
        if (!isset($ladder[$try])) return false;
        unset($e['queued_at']);
        self::dispatch([$what . '_try' => $try + 1] + $e)->onQueue(RunChatbotFlow::QUEUE)->delay($ladder[$try]);
        self::count($what . '_retry');

        return true;
    }

    private static function tryNumber(array $e, string $what): int
    {
        return is_int($e[$what . '_try'] ?? null) ? $e[$what . '_try'] : 0;
    }

    /**
     * Bilang kada araw (Manila), 3 araw: ang type ng event, 'echo', 'botcake_page', 'duplicate', … Spec 368c #21: per company
     * (the current one: the page's company inside handle()); the default company keeps today's key.
     */
    public static function count(string $what): void
    {
        $key = 'gateway-events:' . now('Asia/Manila')->toDateString() . ':' . $what . Company::cacheSuffix();
        Cache::add($key, 0, now()->addDays(3));
        Cache::increment($key);
    }

    public function handle(PageSettings $settings, BotcakeChatGuard $guard): void
    {
        $e = $this->event;
        if (isset($e['queued_at'])) ForbeastWatch::ingested((int) $e['queued_at']);
        // Spec 368c #21: the event is its page's company's work (its Botcake, Meta and AI keys, its counts), whoever queued
        // it. One company: the page's company is the current one, nothing changes. A page with no company while two or more
        // companies are active (D9), or whose company is not active here, is only counted.
        $co = Company::ofPageId((string) ($e['page_id'] ?? ''));
        if ($co === null || !Company::isActive($co)) {
            self::count($co !== null ? 'inactive_company' : ((BotcakeChat::pageMap()[(string) ($e['page_id'] ?? '')] ?? null) === null ? 'unknown_page' : 'no_company'));
            return;
        }
        if ($co !== Company::current()) {
            Company::runAs($co, fn () => $this->work($e, $settings, $guard));
            return;
        }
        $this->work($e, $settings, $guard);
    }

    private function work(array $e, PageSettings $settings, BotcakeChatGuard $guard): void
    {
        // Ang totoong oras ng padala (para sa Bot Health): walang takbo ng bot.
        if ($e['kind'] === 'event' && $e['type'] === 'send_status' && isset($e['send'])) {
            $result = app(SendStatus::class)->receive($e);
            if ($result === SendStatus::NOT_YET) $result = self::later($e) ? null : 'send_status_unknown';
            if ($result !== null) self::count($result);
            return;
        }
        if ($e['kind'] === 'event' && $e['type'] === 'comment' && array_key_exists('comment_id', $e)) {
            $pageName = BotcakeChat::pageMap()[(string) $e['page_id']] ?? null;
            self::count($pageName === null ? 'unknown_page' : app(CommentReplies::class)->receive($e, $pageName));
            return;
        }
        // Spec 366: delivery and read set delivered_at / seen_at on any page (Botcake route too), no run of the bot. Before the migration they are counted as before.
        if ($e['kind'] === 'event' && in_array($e['type'], self::LIFE_EVENTS, true) && !$e['is_echo'] && \App\Models\ChatbotReply::hasLife()) {
            if ((BotcakeChat::pageMap()[(string) $e['page_id']] ?? null) === null) {
                self::count('unknown_page');
                return;
            }
            $final = !isset(self::SEND_STATUS_RETRIES[self::tryNumber($e, 'delivery')]);
            $result = $e['type'] === 'read' ? ReplyLife::read($e) : ReplyLife::delivery($e, $final);
            if ($result === ReplyLife::NOT_YET) $result = self::laterOnChatbot($e, 'delivery', self::SEND_STATUS_RETRIES) ? null : 'delivery_unknown';
            if ($result !== null) self::count($result);
            return;
        }
        // Ang echo (padala ng page, alinmang app): iniimbak kahit nasa Botcake ang page o naka-Off ang bot, walang takbo.
        if ($e['kind'] === 'event' && $e['is_echo'] && array_key_exists('app_id', $e)) {
            // The last try (no retry left) stores the echo as its own row instead of waiting.
            $result = ChatEchoes::store($e, !isset(self::ECHO_RETRIES[self::echoTry($e)]));
            if ($result === ReplyLife::NOT_YET) $result = self::echoLater($e) ? null : 'echo_unknown';
            if ($result !== null) self::count($result);
            return;
        }
        if ($e['kind'] !== 'event' || !in_array($e['type'], self::CHATS, true) || $e['is_echo']) {
            self::count($e['is_echo'] ? 'echo' : ($e['kind'] !== 'event' ? 'other' : (string) $e['type']));
            return;
        }
        $pageName = BotcakeChat::pageMap()[(string) $e['page_id']] ?? null;
        if ($pageName === null || (string) $e['psid'] === '') {
            self::count('unknown_page');
            return;
        }
        // Spec 366: a button or quick-reply tap marks the reply that offered it, on any route and before the duplicate check
        // (a second copy keeps the first time). It never stops the chat from being handled.
        $tapped = $e['tap'] ?? ($e['type'] === 'postback' ? ($e['postback']['payload'] ?? null) : ($e['type'] === 'message' ? ($e['quick_reply'] ?? null) : null));
        if (is_string($tapped) && $tapped !== '') {
            try {
                ReplyLife::click((int) $e['page_id'], (string) $e['psid'], $tapped, ChatEchoes::metaTime($e['timestamp'] ?? null));
            } catch (\Throwable $ex) {
                report($ex);
            }
        }
        // Sumulat ang customer (mensahe, postback o quick reply; hindi ang pagbukas ng ad) sa page na hindi tatakbo rito: naaabot
        // na ulit, dahil ang Chatblast ay tumatakbo pa rin sa mga iyon. Ang chat na iimbak ay inaalis sa afterStore (pagkatapos ng ulit).
        $reached = fn () => $e['type'] !== 'referral' ? CustomerReach::clear((string) $e['page_id'], (string) $e['psid']) : null;
        // Ang page na nasa Botcake: doon nanggagaling ang takbo; binibilang lang ito (para sa paghahambing balang araw).
        // Spec 454: an event from the server's Meta app runs only on a meta page, a gateway's only on a gateway page.
        $fromMeta = ($e['gateway'] ?? null) === ChatbotProvider::META;
        if (ChatbotProvider::name($pageName) !== ($fromMeta ? ChatbotProvider::META : ChatbotProvider::GATEWAY)) {
            self::count('botcake_page');
            $reached();
            return;
        }
        if ($guard->botOff($pageName)) {
            self::count('bot_off');
            $reached();
            return;
        }

        // Walang mid at walang event_id: hindi masusuri kung ulit, kaya hindi iniimbak (walang dobleng sagot).
        if (!$e['mid'] && (string) $e['event_id'] === '') {
            self::count('no_id');
            return;
        }
        $gw = $fromMeta ? ChatbotProvider::META : (Gateways::valid($e['gateway'] ?? null) ? $e['gateway'] : Gateways::FORBEAST);
        // Ang event_id ay sariling bilang ng gateway: ang ref ng hindi forbeast ay may pangalan nito (walang banggaan).
        $ref = $e['mid'] ?: ($gw === Gateways::FORBEAST ? 'gw-event-' : 'gw-' . $gw . '-event-') . $e['event_id'];
        // Walang mid: ang susi na iisa sa dalawang gateway (page, customer, uri at oras ng Meta), kapag may oras at kapag
        // dalawa ang naka-set up na gateway (iisang gateway: gaya ng dati, ang event_id lang). Spec 454: a meta event's
        // event_id is already the hash of Meta's item (EventNormalizer), the same on every copy.
        $meta = !$fromMeta && !$e['mid'] && is_int($e['timestamp'] ?? null) && count(Gateways::setUpList()) > 1 ?'gateway-events:meta:' . sha1($e['page_id'] . '|' . $e['psid'] . '|' . $e['type'] . '|' . $e['timestamp']) : null;
        // Ang standby na kopya ng Botcake (hindi tumakbo) ay hindi ulit: ang gateway ang sasagot.
        $stored = BotcakeChat::where('message_id', $ref)->get(['id', 'payload'])->contains(fn ($c) => !ForbeastWatch::standby($c));
        if (!Cache::add('gateway-events:seen:' . sha1($ref), 1, self::DEDUPE_SECONDS) || $stored) {
            self::count('duplicate');
            return;
        }
        if ($meta !== null && !Cache::add($meta, 1, self::DEDUPE_SECONDS)) {
            self::count('duplicate');
            return;
        }

        try {
            $message = $this->message($e, $payload);
            if ($gw !== Gateways::FORBEAST) $payload['gateway'] = $gw;
            // Ang marka ng pinagmulan (forbeast / incepxionbot / botcake), sa bawat chat: ang pumasok kada bot sa Live.
            $payload['_via'] = $gw;
            $chat = BotcakeChat::create([
                'page_id' => (string) $e['page_id'], 'page_name' => $pageName, 'psid' => (string) $e['psid'], 'name' => $this->name($settings, $pageName, $e),
                'message' => $message, 'message_id' => $ref, 'payload' => $payload, 'received_at' => now(),
            ]);
        } catch (\Throwable $ex) {
            // hindi naimbak: ang ulit ng job (o ang kopya mula sa kabilang gateway) ay tatanggapin
            Cache::forget('gateway-events:seen:' . sha1($ref));
            if ($meta !== null) Cache::forget($meta);
            throw $ex;
        }
        self::count((string) $e['type']);
        // Ang pagbukas ng ad ay itinatala lang; ang mensahe o postback ng customer ang nagsisimula ng takbo.
        if ($e['type'] !== 'referral') ChatbotInbound::afterStore($chat, $pageName);
    }

    /** Ang pangalan: sa botcake_psids (page id o pangalan ng page + PSID), saka sa huling chat na may pangalan; kung wala, blangko. */
    private function name(PageSettings $settings, string $pageName, array $e): ?string
    {
        $known = BotcakePsid::where('psid', (string) $e['psid'])->get(BotcakePsid::withPageId(['page', 'fb_name']))
            ->first(fn ($r) => $r->onPage((string) $e['page_id'], $pageName) && trim((string) $r->fb_name) !== '');
        if ($known) return mb_substr((string) $known->fb_name, 0, 255);
        // Spec 454: the name Meta's profile gave (an event straight from Meta only).
        if (is_string($e['name'] ?? null) && $e['name'] !== '') return $e['name'];

        return BotcakeChat::where('page_id', (string) $e['page_id'])->where('psid', (string) $e['psid'])->whereNotNull('name')->where('name', '!=', '')
            ->orderByDesc('id')->value('name');
    }

    /** Ang mensahe gaya ng sa Botcake: ang text, ang pamagat ng postback, o 👍 / [Photo] / [Video] para sa attachment. */
    private function message(array $e, ?array &$payload): ?string
    {
        $payload = ['source' => 'gateway'];
        if ($e['ad_id'] !== null && preg_match('/^\d{1,64}$/', $e['ad_id'])) $payload['ad_id'] = $e['ad_id'];
        // Ang pagbukas ng ad (walang isinulat ang customer): binabasa ang ad gaya ng dati, pero hindi ito sinasagot.
        if ($e['type'] === 'referral') $payload[ChatbotInbound::AD_OPEN] = true;
        if ($e['quick_reply'] !== null && $e['quick_reply'] !== '') $payload['quick_reply'] = $e['quick_reply'];
        if ($e['type'] === 'postback') {
            $payload['postback'] = $e['postback']['payload'];
            return $e['postback']['title'] ?: $e['postback']['payload'];
        }
        $first = $e['attachments'][0] ?? null;
        // Ang uri at link ng unang attachment, para sa susunod na transcribe o paglalarawan.
        if ($first && $first['type']) {
            $payload['attachment'] = ['type' => $first['type'], 'url' => $first['url'] !== null && preg_match('#^https?://#i', $first['url']) ? $first['url'] : null];
        }
        if ($e['text'] !== null && $e['text'] !== '') return $e['text'];
        if (!$first) return null;
        if ($first['type'] === 'image' && $first['url']) {
            if (ChatMessageCleaner::clean($first['url'])['kind'] === 'like') return ChatMessageCleaner::LIKE;
            $payload['image_url'] = $first['url'];
            return ChatMessageCleaner::PHOTO;
        }

        return '[' . ucfirst((string) ($first['type'] ?: 'attachment')) . ']';
    }
}
