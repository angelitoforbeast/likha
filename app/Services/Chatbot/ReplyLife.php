<?php

namespace App\Services\Chatbot;

use App\Models\ChatbotReply;
use Illuminate\Support\Facades\DB;

/**
 * Spec 366: one outgoing message is one chatbot_replies row that carries its whole life (sender, Meta message ids, echoed,
 * delivered, seen, clicked, error code). Every value from the gateway or from Botcake is untrusted: it is cleaned here and
 * only ever reaches the database as a binding.
 */
class ReplyLife
{
    public const MAX_IDS = 20;
    public const MAX_ID_LENGTH = 191;
    /** The error_code column is INT UNSIGNED; a Meta code is a small positive number. */
    public const MAX_CODE = 2147483647;

    /**
     * The Meta message ids of a send: strings only (a Meta mid is never a number), trimmed, without empty or over-long
     * ones, at most MAX_IDS. null = none.
     * @return list<string>|null
     */
    public static function messageIds(mixed $ids, int $max = self::MAX_IDS): ?array
    {
        if (!is_array($ids)) return null;
        $out = [];
        foreach ($ids as $id) {
            if (!is_string($id)) continue;
            $id = trim(mb_scrub($id, 'UTF-8'));
            if ($id === '' || mb_strlen($id) > self::MAX_ID_LENGTH) continue;
            $out[] = $id;
            if (count($out) === $max) break;
        }

        return $out ?: null;
    }

    /** The mids of a delivery event: the same cleaning, at most 100 (the caller cuts the list first). */
    public static function mids(array $ids): ?array
    {
        return self::messageIds($ids, 100);
    }

    /** How far back a watermark reaches: a delivery or read is about the customer's recent messages. */
    public const WATERMARK_DAYS = 7;

    /** A watermark later than this many seconds from now is refused (a wrong clock would mark replies not sent yet). */
    public const WATERMARK_AHEAD_SECONDS = 300;

    /** A watermark in ms, not more than WATERMARK_AHEAD_SECONDS ahead of now (like ChatEchoes::at's bound). */
    private static function sane(mixed $ms): bool
    {
        return is_int($ms) && intdiv($ms, 1000) <= now()->getTimestamp() + self::WATERMARK_AHEAD_SECONDS;
    }

    /** Meta's watermark (ms) as app time, cut to the second like sent_at. */
    private static function watermark(int $ms): \Carbon\Carbon
    {
        return \Carbon\Carbon::createFromTimestampMs($ms)->setTimezone(config('app.timezone'))->startOfSecond();
    }

    /**
     * The rows a watermark reaches: this customer on this page, sent in [W − WATERMARK_DAYS, W] (the (page_id, psid,
     * sent_at) index), the column still null, messages that reached Meta (sent or partial; ours, or another sender's echo
     * row) and, for a gateway reply, confirmed at or before W (accepted before W but sent after it is not delivered yet).
     */
    public static function watermarkQuery(int $pageId, int $psid, string $column, \Carbon\Carbon $w)
    {
        $at = $w->format('Y-m-d H:i:s');

        return DB::table('chatbot_replies')->where('page_id', $pageId)->where('psid', $psid)
            ->whereBetween('sent_at', [$w->copy()->subDays(self::WATERMARK_DAYS)->format('Y-m-d H:i:s'), $at])
            ->whereNull($column)->whereIn('status', SendStatus::DELIVERED)->whereIn('kind', ['send', 'manual', 'echo'])
            ->where(fn ($q) => $q->whereNull('confirmed_at')->orWhere('confirmed_at', '<=', $at));
    }

    /**
     * The one status staff see on an outgoing message (Inbox): Failed with the Meta code, else Seen, Delivered or Sent,
     * plus the click; the time of each is in title (hover). Only what the row has: a reply with no seen_at is never shown
     * as Seen. null = no status (skipped, a sheet row, or before the migration).
     * @return array{label: string, title: string, clicked: ?string}|null
     */
    public static function status(object $r): ?array
    {
        if (!ChatbotReply::hasLife()) return null;
        $t = fn ($v) => $v === null ? null : \Carbon\Carbon::parse($v)->format('Y-m-d H:i:s');
        if ($r->status === 'failed') {
            $code = $r->error_code ?? null;

            return ['label' => 'Failed' . ($code !== null ? ' (#' . (int) $code . ')' : ''), 'title' => 'Failed ' . $t($r->confirmed_at ?? $r->sent_at), 'clicked' => null];
        }
        if (!in_array($r->status, SendStatus::DELIVERED, true)) return null;
        [$label, $at] = match (true) {
            $r->seen_at !== null => ['Seen', $r->seen_at],
            $r->delivered_at !== null => ['Delivered', $r->delivered_at],
            default => ['Sent', $r->confirmed_at ?? $r->sent_at],
        };
        $clicked = $t($r->clicked_at ?? null);

        return ['label' => $label, 'title' => $label . ' ' . $t($at) . ($clicked !== null ? ' · Clicked ' . $clicked : ''), 'clicked' => $clicked];
    }

    /**
     * The Replies detail of one row: the sender, the Meta error code and every time it has, in order (Manila).
     * @return array{sender: string, error_code: ?int, times: list<array{0: string, 1: string}>}|null
     */
    public static function detail(object $r): ?array
    {
        if (!ChatbotReply::hasLife()) return null;
        $times = [];
        foreach (['Sent' => 'sent_at', 'Confirmed' => 'confirmed_at', 'Echoed' => 'echoed_at', 'Delivered' => 'delivered_at', 'Seen' => 'seen_at',
            'Clicked' => 'clicked_at', 'Replied' => 'replied_at'] as $label => $c) {
            $v = $r->{$c} ?? null;
            if ($v !== null) $times[] = [$label, \Carbon\Carbon::parse($v)->timezone('Asia/Manila')->format('Y-m-d H:i:s')];
        }

        return ['sender' => (string) $r->sender, 'error_code' => $r->error_code === null ? null : (int) $r->error_code, 'times' => $times];
    }

    /** How far back a tap looks for the reply that offered its button. */
    public const CLICK_DAYS = 7;
    private const CLICK_ROWS = 50;

    /**
     * A tap on a button or quick reply. Meta's tap names no message, so the reply is the newest of our sends to this
     * customer on this page, sent at or before the tap, whose content offered exactly this payload (an item sent without
     * its buttons, left_out, offered nothing). Only that reply is marked, once: an older reply with the same payload is
     * never tried. No such reply: nothing changes.
     */
    public static function click(int $pageId, string $psid, string $payload, \Carbon\Carbon $at): void
    {
        if (!ChatbotReply::hasLife() || !preg_match('/^\d{1,19}$/', $psid)) return;
        $time = $at->copy()->startOfSecond()->format('Y-m-d H:i:s');
        $offers = function ($content) use ($payload): bool {
            foreach ((array) (is_string($content) ? json_decode($content, true) : $content) as $m) {
                if (!is_array($m) || !empty($m['left_out'])) continue;
                foreach (['buttons', 'quick_replies'] as $key) {
                    foreach ((array) ($m[$key] ?? []) as $t) if (is_array($t) && ($t['payload'] ?? null) === $payload) return true;
                }
            }

            return false;
        };
        $row = DB::table('chatbot_replies')->where('page_id', $pageId)->where('psid', (int) $psid)
            ->whereBetween('sent_at', [$at->copy()->subDays(self::CLICK_DAYS)->format('Y-m-d H:i:s'), $time])
            ->where('sender', 'bot')->whereIn('kind', ['send', 'manual'])->whereIn('status', SendStatus::DELIVERED)
            ->orderByDesc('sent_at')->orderByDesc('id')->limit(self::CLICK_ROWS)->get(['id', 'content', 'clicked_at'])
            ->first(fn ($r) => $offers($r->content));
        if ($row !== null && $row->clicked_at === null) DB::table('chatbot_replies')->where('id', $row->id)->whereNull('clicked_at')->update(['clicked_at' => $time]);
    }

    /** @return string what to count: read, read_repeat, read_unknown or read_bad */
    public static function read(array $e): string
    {
        return self::byWatermark($e, 'seen_at', 'read');
    }

    /**
     * A delivery: with mids, the rows holding them (newest first, like the echo), else the watermark. Mids that match no
     * row yet: NOT_YET (HandleGatewayEvent waits like send_status), on the last try delivery_unknown.
     * @return string delivery, delivery_repeat, delivery_unknown, delivery_bad or NOT_YET
     */
    public static function delivery(array $e, bool $final): string
    {
        $mids = $e['mids'] ?? null;
        if (!$mids) return self::byWatermark($e, 'delivered_at', 'delivery');
        if (!self::ids($e) || (isset($e['watermark']) && !self::sane($e['watermark']))) return 'delivery_bad';
        $ref = is_int($e['watermark'] ?? null) ? self::watermark($e['watermark']) : now()->startOfSecond();
        $rows = DB::table('chatbot_replies')->where('page_id', (int) $e['page_id'])->where('psid', (int) $e['psid'])->whereNotNull('message_ids')
            ->whereBetween('sent_at', [$ref->copy()->subHours(self::MID_HOURS)->format('Y-m-d H:i:s'), $ref->copy()->addSeconds(self::MATCH_SECONDS)->format('Y-m-d H:i:s')])
            ->orderByDesc('sent_at')->orderByDesc('id')->limit(self::LOOKUP_ROWS)->get(['id', 'message_ids', 'delivered_at'])
            ->filter(fn ($r) => array_intersect($mids, (array) json_decode((string) $r->message_ids, true)) !== []);
        if ($rows->isEmpty()) return $final ? 'delivery_unknown' : self::NOT_YET;
        $open = $rows->whereNull('delivered_at')->pluck('id')->all();
        $n = $open ? DB::table('chatbot_replies')->whereIn('id', $open)->whereNull('delivered_at')->update(['delivered_at' => $ref->format('Y-m-d H:i:s')]) : 0;

        return $n > 0 ? 'delivery' : 'delivery_repeat';
    }

    private static function ids(array $e): bool
    {
        return ChatbotReply::hasLife() && preg_match('/^\d{1,19}$/', (string) $e['page_id']) && preg_match('/^\d{1,19}$/', (string) $e['psid']) && $e['psid'] !== $e['page_id'];
    }

    /** Sets $column to the watermark on every reachable row (watermarkQuery); watermarks never wait. */
    private static function byWatermark(array $e, string $column, string $what): string
    {
        if (!self::sane($e['watermark'] ?? null) || !self::ids($e)) return $what . '_bad';
        $w = self::watermark($e['watermark']);
        // The ids first, through the (page_id, psid, sent_at) index (a plain read takes no lock), then an UPDATE by id
        // only: a range in the UPDATE would lock the index gaps of this customer on the reply path.
        $ids = self::watermarkQuery((int) $e['page_id'], (int) $e['psid'], $column, $w)->pluck('id')->all();
        $n = 0;
        foreach (array_chunk($ids, 500) as $chunk) {
            $n += DB::table('chatbot_replies')->whereIn('id', $chunk)->whereNull($column)->update([$column => $w->format('Y-m-d H:i:s')]);
        }
        if ($n > 0) return $what;

        return DB::table('chatbot_replies')->where('page_id', (int) $e['page_id'])->where('psid', (int) $e['psid'])->exists() ? $what . '_repeat' : $what . '_unknown';
    }

    /** An own echo with no reply row yet: HandleGatewayEvent tries it again later (ECHO_RETRIES). */
    public const NOT_YET = 'echo_not_yet';
    /** The senders whose echo is a send of our own bot (a gateway app, or Botcake carrying it on Botcake-route pages). */
    public const OWN = [Gateways::FORBEAST, Gateways::INCEPXIONBOT, 'botcake', ChatbotProvider::META];
    /** How far back a mid is looked for: a gateway send can wait in its queue, but not for a day. */
    public const MID_HOURS = 24;
    /** Same customer, same page, same text within this many seconds of the reply: the Botcake echo of that reply. */
    public const MATCH_SECONDS = 120;
    private const LOOKUP_ROWS = 200;

    /**
     * The echo of one of our own sends ($sender in OWN): sets echoed_at on the reply it belongs to, once (the first echo
     * wins). The gateway route matches on the Meta mid that send_status stored; the Botcake route has no mid, so it matches
     * on page + customer + text hash within MATCH_SECONDS, the oldest reply not echoed yet first (two same-text replies get
     * one echo each). An echo whose reply was already marked is a later message of the same send and adds nothing.
     * No reply yet: NOT_YET, or on the last try ($final) one echo row, so nothing is lost.
     * @param array $e the fields of HandleGatewayEvent::fields(), ids already checked by ChatEchoes::store
     * @return string what to count: echo_matched, echo_duplicate, echo, or NOT_YET
     */
    public static function ownEcho(array $e, string $sender, ?string $route, bool $final): string
    {
        $at = ChatEchoes::metaTime($e['timestamp'] ?? null);
        $text = ChatEchoes::echoText($e);
        $q = fn () => DB::table('chatbot_replies')->where('page_id', (int) $e['page_id'])->where('psid', (int) $e['psid'])->whereIn('kind', ['send', 'manual']);

        if ($sender === 'botcake') {
            $hash = ChatEchoes::hash($text);
            $rows = $q()->where('via', ChatbotProvider::BOTCAKE)
                ->whereBetween('sent_at', [$at->copy()->subSeconds(self::MATCH_SECONDS)->format('Y-m-d H:i:s'), $at->copy()->addSeconds(self::MATCH_SECONDS)->format('Y-m-d H:i:s')])
                ->orderBy('sent_at')->orderBy('id')->limit(self::LOOKUP_ROWS)->get(['id', 'content', 'echoed_at'])
                ->filter(fn ($r) => in_array($hash, self::hashes($r->content), true));
        } else {
            $mid = (string) $e['mid'];
            // Newest first: a customer with more than LOOKUP_ROWS replies in the window still has the likely match read.
            // Spec 454: the echo of the site's own Meta app matches the direct sends (via meta) only.
            $rows = $q()->whereIn('via', $sender === ChatbotProvider::META ? [ChatbotProvider::META] : Gateways::ALL)->whereNotNull('message_ids')
                ->whereBetween('sent_at', [$at->copy()->subHours(self::MID_HOURS)->format('Y-m-d H:i:s'), $at->copy()->addSeconds(self::MATCH_SECONDS)->format('Y-m-d H:i:s')])
                ->orderByDesc('sent_at')->orderByDesc('id')->limit(self::LOOKUP_ROWS)->get(['id', 'message_ids', 'echoed_at'])
                ->filter(fn ($r) => in_array($mid, (array) json_decode((string) $r->message_ids, true), true))->take(1);
        }
        foreach ($rows as $r) {
            if ($r->echoed_at !== null) continue;
            if (DB::table('chatbot_replies')->where('id', $r->id)->whereNull('echoed_at')->update(['echoed_at' => $at->format('Y-m-d H:i:s')]) === 1) return 'echo_matched';
        }
        if ($rows->isNotEmpty()) return 'echo_duplicate';
        if (!$final) return self::NOT_YET;

        return self::echoRow($e, $sender, $route);
    }

    /**
     * One chatbot_replies row for an echo that is not a reply of ours: kind echo, status sent, the sender, the full text,
     * Meta's time as sent_at and echoed_at, the mid. No flow, chat, sequence, via or user: the readers of our own sends
     * (kind send) never see it. Once per mid.
     */
    public static function echoRow(array $e, string $sender, ?string $route): string
    {
        $at = ChatEchoes::metaTime($e['timestamp'] ?? null);
        $mid = (string) $e['mid'];
        $same = DB::table('chatbot_replies')->where('page_id', (int) $e['page_id'])->where('psid', (int) $e['psid'])->where('kind', 'echo')
            ->whereBetween('sent_at', [$at->copy()->subDay()->format('Y-m-d H:i:s'), $at->copy()->addDay()->format('Y-m-d H:i:s')])
            ->limit(self::LOOKUP_ROWS)->pluck('message_ids')
            ->contains(fn ($ids) => in_array($mid, (array) json_decode((string) $ids, true), true));
        if ($same) return 'echo_duplicate';

        $time = $at->format('Y-m-d H:i:s');
        DB::table('chatbot_replies')->insert(['page_id' => (int) $e['page_id'], 'psid' => (int) $e['psid'], 'kind' => 'echo', 'status' => 'sent',
            'content' => json_encode([['type' => 'text', 'text' => ChatEchoes::echoText($e)]], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            'sent_at' => $time, 'echoed_at' => $time, 'sender' => mb_substr($sender, 0, 20), 'message_ids' => json_encode([$mid], JSON_UNESCAPED_UNICODE)]
            + ($route !== null && ChatbotReply::hasRoute() ? ['route' => mb_substr($route, 0, 30)] : [])
            // The app id tells two unknown apps apart (the double reply of Bot Health).
            + (ChatbotReply::hasRaw() && ($e['app_id'] ?? null) !== null ? ['raw' => json_encode(['app_id' => (string) $e['app_id']])] : []));

        return ChatEchoes::TYPE;
    }

    /**
     * How long after its sent_at a reply of ours can still be answered (echoed or confirmed): the readers widen their sent_at
     * range by this much so a reply accepted before the window but sent inside it is read.
     */
    public const ANSWER_LAG_SECONDS = 600;

    /**
     * The rows that can be an answer to a customer: our sends (send, manual) that reached Meta and kind = echo rows of other
     * senders, on these pages, sent from $from (minus ANSWER_LAG_SECONDS) to $to. Read through (page_id, sent_at) or, with
     * $psids, (page_id, psid, sent_at).
     */
    public static function answersQuery(array $pageIds, \DateTimeInterface $from, ?\DateTimeInterface $to = null, ?array $psids = null)
    {
        $cols = ['id', 'page_id', 'psid', 'kind', 'sender', 'via', 'status', 'sent_at', 'confirmed_at', 'echoed_at', 'raw', ...(ChatbotReply::hasRoute() ? ['route'] : [])];

        return DB::table('chatbot_replies')->whereIn('page_id', array_map('intval', $pageIds))
            ->when($psids !== null, fn ($q) => $q->whereIn('psid', array_map('intval', $psids)))
            ->where('sent_at', '>=', \Carbon\Carbon::instance($from)->subSeconds(self::ANSWER_LAG_SECONDS)->format('Y-m-d H:i:s'))
            ->when($to !== null, fn ($q) => $q->where('sent_at', '<', \Carbon\Carbon::instance($to)->format('Y-m-d H:i:s')))
            ->whereIn('kind', ['send', 'manual', 'echo'])->whereIn('status', SendStatus::DELIVERED)->select($cols);
    }

    /**
     * One answer of a row, in the shape of the old echo rows (ChatEchoes::build): page, psid, at (unix), app, sender, label.
     * Our reply counts when it reached Meta and was echoed, or was not sent through a gateway (Botcake and its pool answer
     * after Meta took the message); its time is echoed_at, else confirmed_at, else sent_at. A gateway reply that was only
     * accepted is not an answer: a broken gateway still shows as unanswered customers. null = not an answer.
     */
    public static function answer(object $r): ?array
    {
        if (!ChatbotReply::hasLife()) return null;
        if ($r->kind === 'echo') {
            $sender = (string) $r->sender;
            $app = $sender === 'other' ? ((json_decode((string) ($r->raw ?? ''), true)['app_id'] ?? null) ?: 'other') : $sender;
            $at = $r->echoed_at ?? $r->sent_at;
        } else {
            $gateway = in_array($r->via, Gateways::ALL, true) || $r->via === ChatbotProvider::META;
            if ($gateway && $r->echoed_at === null) return null;
            $sender = $r->via === ChatbotProvider::BOTCAKE ? 'botcake' : ($r->via === Gateways::INCEPXIONBOT ? Gateways::INCEPXIONBOT : ($r->via === ChatbotProvider::META ? ChatbotProvider::META : ($gateway ? Gateways::FORBEAST : null)));
            $app = $sender;
            $at = $r->echoed_at ?? $r->confirmed_at ?? $r->sent_at;
        }
        $route = $r->route ?? null;

        // strtotime reads the stored time in the app timezone, as Carbon::parse does, without an object per row.
        return ['page' => (string) $r->page_id, 'psid' => (string) $r->psid, 'at' => strtotime((string) $at), 'app' => $app,
            'sender' => $sender ?? 'bot', 'label' => $sender === null ? 'Bot' : ChatEchoes::label($sender, $route), 'id' => (int) $r->id];
    }

    /** The text hash of every message of a reply's content, an image as "[Image]" (the text of its echo). @return list<string> */
    public static function hashes(mixed $content): array
    {
        $list = is_string($content) ? json_decode($content, true) : $content;
        $out = [];
        foreach (is_array($list) ? array_filter($list, 'is_array') : [] as $m) {
            foreach (self::echoTexts($m) as $text) $out[] = ChatEchoes::hash($text);
        }

        return array_values(array_unique($out));
    }

    /**
     * The texts an echo of one sent item can carry (ChatEchoes::echoText): the text itself, or for an item with no text the
     * attachment placeholder "[Type]". A text with buttons goes out as a button template, whose echo may carry only
     * "[Template]"; a card or gallery is a template too.
     * @return list<string>
     */
    private static function echoTexts(array $m): array
    {
        $type = (string) ($m['type'] ?? 'text');
        if (in_array($type, ['card', 'cards', 'gallery', 'generic', 'template', 'button'], true)) return ['[Template]'];
        if ($type !== 'text') return ['[' . ucfirst($type) . ']'];
        $text = (string) ($m['text'] ?? '');

        return !empty($m['buttons']) && empty($m['left_out']) ? [$text, '[Template]'] : [$text];
    }

    /** A Meta error code when it is a positive number that fits the column; anything else is null. */
    public static function errorCode(mixed $code): ?int
    {
        if (is_string($code) && ctype_digit($code) && strlen($code) <= 10) $code = (int) $code;
        if (!is_int($code) || $code < 1 || $code > self::MAX_CODE) return null;

        return $code;
    }

    /**
     * The Meta code of a failed Botcake send: the code field of the stored answer (ForbeastWatch::metaCode), else the first
     * "(#N)" of the error text, else null.
     */
    public static function botcakeCode(?string $error, ?string $raw): ?int
    {
        $body = $raw !== null ? json_decode($raw, true) : null;
        if (is_array($body)) {
            $code = self::errorCode(ForbeastWatch::metaCode($body)[0]);
            if ($code !== null) return $code;
        }
        if ($error !== null && preg_match('/\(#(\d{1,10})\)/', $error, $m)) return self::errorCode($m[1]);

        return null;
    }
}
