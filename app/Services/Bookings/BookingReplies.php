<?php

namespace App\Services\Bookings;

use App\Models\Appointment;
use App\Models\AppointmentField;
use App\Models\AppointmentHistory;
use App\Models\BookingService;
use App\Models\BookingStaff;
use App\Models\BotcakeChat;
use App\Models\ChatbotReply;
use App\Services\Chatbot\BotcakeOutbox;
use App\Services\Chatbot\ChatbotEvents;
use App\Services\Chatbot\ChatbotInbound;
use App\Services\Chatbot\MessagingProvider;
use App\Services\Chatbot\ReplyLife;
use App\Support\Company;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Spec 447: the reminder reply handler. ChatbotRunner hands it each customer chat before the flow runs it (not while a
 * person answers the chat, not a chat too old); true = it was a reply to a booking reminder and is answered here, so
 * the flow does not run it. Everything in a chat is untrusted:
 *
 * - A tap (gateway quick reply) "BKR:<id>:yes|resched|cancel" or "BKR:<id>:move:<YmdHi>": acted on only when <id> is
 *   a booking of the chat's own page, company and customer (psid) that still holds its time; anything else gets a
 *   plain "no longer active" answer that tells nothing of any booking.
 * - A short typed reply (Botcake sends no quick replies): yes / reschedule / cancel words, as the customer's first
 *   message after the reminder, while exactly one of their bookings awaits that reply; or the number of an offered time,
 *   as the next message after the offer. Two bookings awaiting = "which booking" with one quick reply per booking
 *   (nothing changed). Anything else goes to the flow.
 * - Spec 449: a typed reply is taken only while the reminder (or our offer, or our cancel question) is the last message
 *   sent to the chat (no flow, sequence or staff message after it: quiet()) and within REPLY_HOURS of it. Typed text
 *   never cancels at once: a typed "cancel" only asks CANCEL_ASK (with the Cancel quick reply); the booking is cancelled
 *   by the Cancel tap, or by an exact CANCEL as the next message after that question.
 *
 * Confirm = reply_status reconfirmed (the visit status stays; the slot stays held). Reschedule = reschedule_requested
 * and the open times of up to two other days within 21 days with the same staff member (OpenTimes, Messenger rules);
 * the old slot is held until a picked time is saved through Bookings::reschedule (the same ID; taken = stays, offered
 * again). Cancel = Bookings::cancelFromMessenger. The answers are Taglish with po (Booking setup texts).
 */
class BookingReplies
{
    public const PREFIX = 'BKR';
    public const OFFER_DAYS = 21;
    public const OFFER_DAY_COUNT = 2;
    public const MAX_TEXT = 60;
    public const WHICH = 'Para po saan ang sagot ninyo? Pakipili po ang booking:';
    public const GONE = 'Pasensya na po, hindi na po aktibo ang booking na iyan. May staff po kaming sasagot sa inyo dito.';
    public const NOT_OFFERED = "Pakipili po ang isa sa mga bakanteng oras na ito kay {staff}:\n{options}";
    /** Spec 449: a typed cancel only asks this (with the Cancel quick reply); nothing is cancelled by typing alone. */
    public const CANCEL_ASK = 'I-cancel po ba ang appointment niyo sa {date}, {time}? I-tap po ang Cancel o i-reply ang CANCEL';
    /** Spec 449: a typed reply is taken only this many hours after the reminder (or our question); later it goes to the flow. */
    public const REPLY_HOURS = 48;

    /** Typed replies (lower case, without "po", punctuation and extra spaces). */
    public const YES = ['yes', 'y', 'yep', 'yup', 'oo', 'opo', 'oho', 'confirm', 'confirmed', 'confirm na', 'ok', 'okay', 'oki', 'sige', 'g', 'game', 'noted',
        'tuloy', 'tuloy tayo', 'darating', 'pupunta', 'makakapunta', 'yes confirm', 'oo confirm', 'opo confirm', 'yes makakapunta', 'oo makakapunta', 'see you'];
    public const RESCHED = ['reschedule', 'resched', 're sched', 're schedule', 'pa resched', 'pa reschedule', 'paresched', 'pareschedule', 'ilipat', 'palipat',
        'lipat', 'ilipat ang oras', 'palipat ng oras', 'ibang araw', 'ibang oras', 'change', 'change time', 'move', 'iba na lang'];
    /**
     * Spec 449: the words that say "cancel"; they only ask CANCEL_ASK. "hindi na", "di na", "hindi makakapunta"... are not
     * reminder replies at all (they answer the flow's questions, e.g. "May iba pa po ba?").
     */
    public const CANCEL = ['cancel', 'i cancel', 'icancel', 'cancel na', 'cancel ko na', 'cancel ko na lang', 'pa cancel', 'pacancel'];

    public function __construct(private Bookings $bookings, private OpenTimes $times, private BookingSettings $settings, private BookingMessenger $messenger)
    {
    }

    public static function payload(int $id, string $action, ?CarbonImmutable $at = null): string
    {
        return self::PREFIX . ':' . $id . ':' . $action . ($at !== null ? ':' . $at->format('YmdHi') : '');
    }

    /** The tap of a gateway chat (a quick reply or a postback), or null; a Botcake chat has none (as ChatbotRunner). */
    public static function tapOf(BotcakeChat $c): ?string
    {
        $p = (array) $c->payload;
        if (($p['source'] ?? null) !== 'gateway') return null;
        foreach (['quick_reply', 'postback'] as $k) if (is_string($p[$k] ?? null) && $p[$k] !== '') return $p[$k];

        return null;
    }

    /** The booking id a reminder's payload names (BookingSteps: a tap that names one), or null. */
    public static function idOf(?string $tap): ?int
    {
        return is_string($tap) && preg_match('/^' . self::PREFIX . ':(\d{1,12}):/', $tap, $m) ? (int) $m[1] : null;
    }

    /** What a typed reply means: yes, resched, cancel, a number ("1".."9"), or null (not a reminder reply). */
    public static function intent(string $text): ?string
    {
        if ($text === '' || mb_strlen($text) > self::MAX_TEXT) return null;
        $t = mb_strtolower(mb_scrub($text, 'UTF-8'));
        $t = (string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $t);
        $t = trim((string) preg_replace('/\b(po|na lang po|lang)\b/u', ' ', $t));
        $t = trim((string) preg_replace('/\s+/u', ' ', $t));
        if (preg_match('/^[1-9]$/', $t)) return $t;
        $t = (string) preg_replace('/^(ah|uhm|um|hello|hi)\s+/u', '', $t);
        foreach (['yes' => self::YES, 'resched' => self::RESCHED, 'cancel' => self::CANCEL] as $intent => $words) {
            if (in_array($t, $words, true)) return $intent;
        }

        return null;
    }

    /** true = a reply to a booking reminder, answered here (the flow does not run the chat). */
    public function handle(BotcakeChat $c, string $co): bool
    {
        if (!ctype_digit((string) $c->psid) || !ctype_digit((string) $c->page_id) || $c->page_name === null) return false;
        $tap = self::tapOf($c);
        if ($tap !== null) {
            if (!str_starts_with($tap, self::PREFIX . ':')) return false; // the flow's own buttons
            $this->tapped($c, $co, $tap);

            return true;
        }
        $intent = self::intent((string) $c->message);
        if ($intent === null) return false;

        return ctype_digit($intent) ? $this->picked($c, $co, (int) $intent) : $this->typed($c, $co, $intent);
    }

    private function tapped(BotcakeChat $c, string $co, string $tap): void
    {
        // Spec 449: "ask" (the pick of "which booking" after a typed cancel) asks the cancel question; only "cancel" cancels.
        if (!preg_match('/^' . self::PREFIX . ':(\d{1,12}):(yes|resched|cancel|move|ask)(?::(\d{12}))?$/', $tap, $m) || ($m[2] === 'move') !== isset($m[3])) {
            $this->answer($c, self::GONE, [], 'not_found', null);

            return;
        }
        $a = $this->own($c, $co, (int) $m[1]);
        if ($a === null) {
            $this->answer($c, self::GONE, [], 'not_found', null);

            return;
        }
        $at = isset($m[3]) ? CarbonImmutable::createFromFormat('YmdHi', $m[3], OpenTimes::TZ) : null;
        $this->act($c, $co, $a, $m[2], $at ?: null);
    }

    /** A booking of the chat's own page, company and customer that still holds its time (and has not started), or null. */
    private function own(BotcakeChat $c, string $co, int $id): ?Appointment
    {
        $q = Appointment::query()->whereKey($id)->where('page_key', Company::pageKey((string) $c->page_name))->where('psid', (string) $c->psid)
            ->where('source', '!=', Appointment::BLOCK)->whereIn('status', Appointment::ACTIVE)->where('starts_at', '>', now()->format('Y-m-d H:i:s'));

        return Company::scopeHost($q, 'host_scope', $co)->first();
    }

    /** @return list<Appointment> the customer's upcoming active bookings on the chat's page (its company's) */
    private function upcoming(BotcakeChat $c, string $co): array
    {
        try {
            $list = $this->bookings->upcomingOf($co, (string) $c->page_name, (string) $c->psid);
        } catch (\Illuminate\Database\QueryException $e) {
            if (!\Illuminate\Support\Facades\Schema::hasTable('appointments')) return []; // a site without bookings: the flow answers
            throw $e;
        }

        return array_values(array_filter($list, fn (Appointment $a) => !$a->isBlock()));
    }

    /**
     * A typed yes / reschedule / cancel: the one booking whose reminder this is the first reply to, while the reminder is
     * still the last message sent to the chat (spec 449). A cancel only asks CANCEL_ASK. Once asked, the question is what
     * the next message answers: only an exact CANCEL then cancels; anything else goes to the flow.
     */
    private function typed(BotcakeChat $c, string $co, string $intent): bool
    {
        $exact = $intent === 'cancel' && self::exactCancel((string) $c->message);
        $waiting = [];
        $asked = [];
        foreach ($this->upcoming($c, $co) as $a) {
            if ($a->reminder_sent_at === null || $this->bookings->replyOf((int) $a->id) !== 'awaiting_reply') continue;
            $sent = $a->reminder_sent_at->format('Y-m-d H:i:s');
            $ask = $this->askOf((int) $a->id);
            if ($ask !== null && $ask['at'] >= $sent) {
                if ($exact && $this->answers($c, $ask['at'], $ask['chat'])) $asked[] = $a;
                continue;
            }
            if ($this->answers($c, $sent, null)) $waiting[] = $a;
        }
        if (count($asked) === 1) {
            $this->act($c, $co, $asked[0], 'cancel', null);

            return true;
        }
        if ($asked !== []) $waiting = $asked;
        if ($waiting === []) return false;
        $action = $intent === 'cancel' ? 'ask' : $intent;
        if (count($waiting) === 1) {
            $this->act($c, $co, $waiting[0], $action, null);

            return true;
        }
        $this->which($c, $waiting, $action);

        return true;
    }

    /** Spec 449: the reply is exactly CANCEL (any case; spaces and end punctuation aside), the answer to CANCEL_ASK. */
    public static function exactCancel(string $text): bool
    {
        return (bool) preg_match('/^\s*cancel\s*[.!]*\s*$/iu', $text);
    }

    /**
     * Spec 449: $c may answer what we sent at $since (the reminder, the offer, the cancel question): it is the customer's
     * first message since then (firstSince), nothing else was sent to the chat in between (quiet) and it came within
     * REPLY_HOURS.
     */
    private function answers(BotcakeChat $c, string $since, ?int $afterChat): bool
    {
        $at = CarbonImmutable::parse(($c->received_at ?? now())->format('Y-m-d H:i:s'));
        if ($since < $at->subHours(self::REPLY_HOURS)->format('Y-m-d H:i:s')) return false;

        return $this->firstSince($c, $since, $afterChat) && $this->quiet($c, $since, $at->format('Y-m-d H:i:s'));
    }

    /**
     * Spec 449: no message went to the chat from $since to $until other than ours: no flow or sequence send and no staff
     * reply from the Inbox (chatbot_replies kinds send, manual), no message of a person or another app in the page's
     * inbox (kind echo of a sender that is not our bot). Failed and skipped sends never reached the customer. The reminder
     * and these answers have no reply row (BookingMessenger); their echo is of our own bot (ReplyLife::OWN). One bounded
     * read on (page_id, psid, sent_at).
     */
    private function quiet(BotcakeChat $c, string $since, string $until): bool
    {
        $echoes = ChatbotReply::hasLife();
        $q = DB::table('chatbot_replies')->where('page_id', (int) $c->page_id)->where('psid', (int) $c->psid)
            ->where('sent_at', '>=', $since)->where('sent_at', '<=', $until)->whereNotIn('status', ['failed', 'skipped'])
            ->where(fn ($w) => $echoes
                ? $w->whereIn('kind', ['send', 'manual'])->orWhere(fn ($e) => $e->where('kind', 'echo')->whereNotIn('sender', ReplyLife::OWN))
                : $w->whereIn('kind', ['send', 'manual']));

        return !$q->exists();
    }

    /** @return ?array{at: string, chat: ?int} the cancel question asked for the booking (appointment_fields cancel_ask) */
    private function askOf(int $id): ?array
    {
        $v = json_decode((string) AppointmentField::query()->where('appointment_id', $id)->where('key', 'cancel_ask')->value('value'), true);

        return is_array($v) && is_string($v['at'] ?? null) ? ['at' => $v['at'], 'chat' => is_int($v['chat'] ?? null) ? $v['chat'] : null] : null;
    }

    /** A typed number: the offered time of that number, for the one booking whose offer this is the next message after. */
    private function picked(BotcakeChat $c, string $co, int $n): bool
    {
        $match = [];
        foreach ($this->upcoming($c, $co) as $a) {
            if ($this->bookings->replyOf((int) $a->id) !== 'reschedule_requested') continue;
            $offers = $this->offersOf((int) $a->id);
            if ($offers === null || $offers['times'] === [] || !$this->answers($c, $offers['at'], $offers['chat'])) continue;
            $match[] = [$a, $offers['times']];
        }
        if (count($match) !== 1) return false;
        [$a, $times] = $match[0];
        if (!isset($times[$n - 1])) return false;
        $this->act($c, $co, $a, 'move', CarbonImmutable::parse($times[$n - 1], OpenTimes::TZ));

        return true;
    }

    /**
     * Is $c the customer's first message on the page since $since (the reminder or the offer)? With $afterChat (the chat
     * that asked for the offer): no other chat between that one and $c. Ad opens and Botcake's standby copies are not messages.
     */
    private function firstSince(BotcakeChat $c, string $since, ?int $afterChat): bool
    {
        if ($c->received_at !== null && $c->received_at->format('Y-m-d H:i:s') < $since) return false;
        $q = BotcakeChat::query()->where('page_id', (string) $c->page_id)->where('psid', (string) $c->psid)->where('id', '<', $c->id);
        $q = $afterChat !== null ? $q->where('id', '>', $afterChat) : $q->where('received_at', '>=', $since);

        return !$q->limit(20)->get(['id', 'payload'])->contains(fn ($x) => empty($x->payload['_standby']) && empty($x->payload[ChatbotInbound::AD_OPEN]) && empty($x->payload['_ignored']));
    }

    /** @return ?array{at: string, chat: ?int, times: list<string>} */
    private function offersOf(int $id): ?array
    {
        $v = json_decode((string) AppointmentField::query()->where('appointment_id', $id)->where('key', 'reschedule_offers')->value('value'), true);
        if (!is_array($v) || !is_string($v['at'] ?? null) || !is_array($v['times'] ?? null)) return null;

        return ['at' => $v['at'], 'chat' => is_int($v['chat'] ?? null) ? $v['chat'] : null,
            'times' => array_values(array_filter($v['times'], fn ($t) => is_string($t) && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $t)))];
    }

    private function act(BotcakeChat $c, string $co, Appointment $a, string $action, ?CarbonImmutable $at): void
    {
        $cfg = $this->settings->of((string) $a->page_name);
        try {
            match ($action) {
                'yes' => $this->confirm($c, $a, $cfg),
                'resched' => $this->offer($c, $co, $a, $cfg, 'reply_offer_text'),
                'cancel' => $this->cancel($c, $a, $cfg),
                'ask' => $this->askCancel($c, $a),
                'move' => $this->move($c, $co, $a, $cfg, $at),
            };
        } catch (BookingError $e) {
            // The booking changed meanwhile (cancelled, moved past, not active): a plain answer, nothing more.
            $this->answer($c, self::GONE, [], 'refused: ' . $e->getMessage(), (int) $a->id);
        }
    }

    private function confirm(BotcakeChat $c, Appointment $a, array $cfg): void
    {
        $a = $this->bookings->reply($a, 'reconfirmed');
        $this->answer($c, BookingSettings::fill($cfg['reply_confirm_text'], Reminders::values($a)), [], 'reconfirmed', (int) $a->id);
    }

    private function cancel(BotcakeChat $c, Appointment $a, array $cfg): void
    {
        $values = Reminders::values($a);
        $this->bookings->cancelFromMessenger($a);
        $this->answer($c, BookingSettings::fill($cfg['reply_cancel_text'], $values), [], 'cancelled', (int) $a->id);
    }

    /**
     * Spec 449: a typed cancel asks first: CANCEL_ASK with the Cancel quick reply; the question is kept (appointment_fields
     * cancel_ask {at, chat}) so an exact CANCEL as the next message answers it. Nothing is cancelled here.
     */
    private function askCancel(BotcakeChat $c, Appointment $a): void
    {
        if (!$a->active()) throw new BookingError('not_found', 'This booking is not active.');
        AppointmentField::query()->updateOrCreate(['appointment_id' => $a->id, 'key' => 'cancel_ask'],
            ['value' => json_encode(['at' => now()->format('Y-m-d H:i:s'), 'chat' => (int) $c->id])]);
        $this->answer($c, BookingSettings::fill(self::CANCEL_ASK, Reminders::values($a)), [['title' => 'Cancel', 'payload' => self::payload((int) $a->id, 'cancel')]],
            'cancel asked', (int) $a->id);
    }

    /** reschedule_requested, and the open times offered (none: the plain line; the request stays for the desk). */
    private function offer(BotcakeChat $c, string $co, Appointment $a, array $cfg, string $textKey): void
    {
        $times = $this->openOffers($co, $a);
        $a = $this->bookings->reply($a, 'reschedule_requested', array_map(fn (CarbonImmutable $t) => $t->format('Y-m-d H:i'), $times), (int) $c->id);
        $values = Reminders::values($a);
        if ($times === []) {
            $this->answer($c, BookingSettings::fill($cfg['reply_none_text'], $values), [], 'no open time', (int) $a->id);

            return;
        }
        $text = str_contains($cfg[$textKey] ?? '', '{options}') ? (string) $cfg[$textKey] : (string) ($cfg[$textKey] ?? '') . "\n{options}";
        $this->answer($c, BookingSettings::fill($text, $values + ['options' => self::options($times)]), self::offerButtons((int) $a->id, $times), 'offered ' . count($times), (int) $a->id);
    }

    private function move(BotcakeChat $c, string $co, Appointment $a, array $cfg, ?CarbonImmutable $at): void
    {
        $offers = $this->offersOf((int) $a->id);
        $picked = $at?->format('Y-m-d H:i');
        // Spec 449: a time tapped again after the booking was moved in Messenger (its offer is used up): the same answer,
        // nothing changed, no new offer.
        if ($picked !== null && $this->bookings->replyOf((int) $a->id) !== 'reschedule_requested' && $this->movedInMessenger((int) $a->id)) {
            $this->answer($c, BookingSettings::fill($cfg['reply_moved_text'], Reminders::values($a)), [], 'already moved', (int) $a->id);

            return;
        }
        if ($picked === null ||$this->bookings->replyOf((int) $a->id) !== 'reschedule_requested' || $offers === null || !in_array($picked, $offers['times'], true)) {
            $this->offer($c, $co, $a, ['pick_text' => self::NOT_OFFERED] + $cfg, 'pick_text'); // only an offered time is taken

            return;
        }
        try {
            $moved = $this->bookings->reschedule($co, $a, $at->toDateString(), $at->format('H:i'), $a->staff_id ? (string) $a->staff_id : null);
        } catch (BookingError $e) {
            if (!in_array($e->errorCode, ['taken', 'outside_hours'], true)) throw $e;
            $this->offer($c, $co, $a->fresh(), $cfg, 'reply_taken_text'); // stays at the old time; the open times again

            return;
        }
        $this->answer($c, BookingSettings::fill($cfg['reply_moved_text'], Reminders::values($moved)), [], 'moved', (int) $a->id);
    }

    /** Spec 449: was the booking moved from Messenger (a picked offer; history "reschedule" by Messenger, no user)? */
    private function movedInMessenger(int $id): bool
    {
        return AppointmentHistory::query()->where('appointment_id', $id)->where('action', 'reschedule')->whereNull('by_user_id')->exists();
    }

    /**
     * The open times offered: of up to two other days (not the booking's own) from today to 21 days ahead, with the same
     * staff member, as Messenger books them (OpenTimes: hours, breaks, closed dates, blocks, buffers, chairs, minimum
     * notice, book-ahead days); per day the first in the morning, the first from noon and the first from 3 PM.
     * @return list<CarbonImmutable>
     */
    private function openOffers(string $co, Appointment $a): array
    {
        $page = (string) $a->page_name;
        $service = $a->service_id ? Company::scopeHost(BookingService::query()->whereKey($a->service_id), 'host_scope', $co)->first() : null;
        $staff = $a->staff_id ? Company::scopeHost(BookingStaff::query()->whereKey($a->staff_id), 'host_scope', $co)->first() : null;
        if ($service === null) return [];
        $own = $a->starts_at->format('Y-m-d');
        $today = CarbonImmutable::now(OpenTimes::TZ)->startOfDay();
        $out = [];
        $days = 0;
        for ($i = 0; $i <= self::OFFER_DAYS && $days < self::OFFER_DAY_COUNT; $i++) {
            $day = $today->addDays($i);
            if ($day->toDateString() === $own) continue;
            $list = $this->times->times($co, $page, $day->toDateString(), $service, $staff, (int) $a->id, null, ['duration' => (int) $a->duration_min]);
            if ($list === []) continue;
            $picked = [];
            foreach (['00:00', '12:00', '15:00'] as $from) {
                foreach ($list as $o) {
                    if ($o['at']->format('H:i') >= $from) {
                        $picked[$o['at']->format('H:i')] = $o['at'];
                        break;
                    }
                }
            }
            ksort($picked);
            foreach ($picked as $t) $out[] = CarbonImmutable::parse($t->format('Y-m-d H:i:s'), OpenTimes::TZ);
            $days++;
        }

        return $out;
    }

    /** "1. Thursday, Dec 17 · 9:00 AM" lines. */
    public static function options(array $times): string
    {
        $lines = [];
        foreach (array_values($times) as $i => $t) $lines[] = ($i + 1) . '. ' . $t->format('l, M j') . ' · ' . OpenTimes::label($t);

        return implode("\n", $lines);
    }

    /** One quick reply per offered time ("Thu Dec 17 9:00 AM", at most 20 letters). */
    private static function offerButtons(int $id, array $times): array
    {
        return array_map(fn (CarbonImmutable $t) => ['title' => mb_substr($t->format('D M j') . ' ' . OpenTimes::label($t), 0, 20), 'payload' => self::payload($id, 'move', $t)], array_values($times));
    }

    /** Two or more bookings wait for this typed reply: ask which, one quick reply per booking with the same meaning. */
    private function which(BotcakeChat $c, array $waiting, string $intent): void
    {
        $lines = [self::WHICH];
        $quick = [];
        foreach (array_slice($waiting, 0, 10) as $i => $a) {
            $v = Reminders::values($a);
            $start = CarbonImmutable::parse($a->starts_at->format('Y-m-d H:i:s'), OpenTimes::TZ);
            $lines[] = ($i + 1) . '. ' . $v['name'] . ' – ' . $v['service'] . ', ' . $v['date'] . ' · ' . $v['time'];
            $first = mb_substr((string) (preg_split('/\s+/u', trim($v['name']))[0] ?? ''), 0, 8);
            $quick[] = ['title' => mb_substr(trim($first . ' ' . $start->format('M j g:iA')), 0, 20), 'payload' => self::payload((int) $a->id, $intent)];
        }
        $this->answer($c, implode("\n", $lines), $quick, 'which booking', null);
    }

    /** The answer in the chat (an answer to the customer's message: RESPONSE), and a line in the chat's run log. */
    private function answer(BotcakeChat $c, string $text, array $quick, string $result, ?int $id): void
    {
        $status = 'skipped';
        if (BotcakeOutbox::enabled()) {
            try {
                $status = $this->messenger->message((string) $c->page_name, (string) $c->page_id, (string) $c->psid, $text, $quick, MessagingProvider::RESPONSE)['status'];
            } catch (Throwable $e) {
                report($e);
                $status = 'failed';
            }
        }
        try {
            ChatbotEvents::write((int) $c->page_id, (int) $c->psid, 'booking_reply', ['result' => $result, 'send' => $status] + ($id !== null ? ['booking' => (string) $id] : []));
        } catch (Throwable) {
        }
    }
}
