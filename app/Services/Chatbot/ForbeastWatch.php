<?php

namespace App\Services\Chatbot;

use App\Jobs\RunChatbotFlow;
use App\Models\BotcakeChat;
use App\Models\ChatbotReply;
use App\Models\PageSetting;
use App\Services\ChatbotFields;
use App\Services\PageSettings;
use App\Support\Company;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Ang bantay ng Forbeast: ang page na nasa Forbeast (gateway) ay kusang inililipat sa Botcake kapag pumapalya ang Forbeast,
 * kung may Botcake token ang page. Ang mga kondisyon (ang bilang ay nasa services.gateway.auto_switch): sunod-sunod na
 * palyang padala (hindi kasama ang error na sa customer ang dahilan), error ng Meta sa koneksyon ng page (agad), walang sagot
 * ang Forbeast nang sunod-sunod, may chat ang Botcake pero wala ang Forbeast, at ang health check (GET /v1/pages/{id}) na
 * pumapalya o nagsasabing hindi konektado. Ang hindi kilalang error ng Meta ay binibilang kada page sa 10 minuto (tally):
 * ang mga sagot na pumapalya rito ay lumilipat (settleUnknown), ang UPDATE ay linya lang sa banner.
 *
 * Ang "inbound" ay lumilipat lang kapag ang Forbeast talaga ang mabagal: hindi kapag ang Likha ang huli sa pag-imbak ng
 * gateway events, at hindi kapag sinasabi ng Forbeast na mabilis ito (inbound_lag_seconds) — ang nawawalang mensahe ay hindi
 * ipinadala ng Meta, kaya sinasagot ito dito at nananatili ang page ("held"). Ang page na inilipat ng bantay dahil sa inbound,
 * sa padala o sa health ay kusang ibinabalik sa Forbeast pagkatapos ng ilang minutong sunod-sunod na maayos na health
 * (switchBack); ang lipat dahil sa koneksyon, at ang page na binago ng tao pagkatapos, ay tao ang nagbabalik.
 *
 * Bawat lipat, hindi makalipat, held at balik ay itinatala sa chatbot.auto_switch ng page (JSON: result, from, to, condition,
 * error, at mga dagdag na field), kasama ng history ng page settings; ito rin ang event feed (/api/chatbot/provider-events).
 *
 * Dalawang gateway (Gateways): ang aktibong gateway ng page ang binabantayan, at ang bawat gateway ay may sariling bilang
 * at health. Ang pumapalyang gateway ay inililipat muna sa kabilang gateway (naka-set up, gumagana ang token ng page doon,
 * maayos ang huling health), saka lang sa Botcake; ang inbound ay diretso sa Botcake. Ang event ay may "gateway" (ang
 * iniwan) at "chosen" (ang sariling pili ng page), at ang balik ay sa chosen pagkatapos ng back_minutes na maayos ito.
 */
class ForbeastWatch
{
    public const KEY = 'auto_switch';
    public const WHO = 'auto-switch';
    public const SWITCHED = 'switched';
    public const CANNOT = 'cannot_switch';
    public const HELD = 'held';
    public const SWITCHED_BACK = 'switched_back';
    /** Natapos ang hold ng gateway dahil sumagot na ulit ito (walang nailipat). */
    public const RECOVERED = 'recovered';
    /** Inilipat sa Forbeast ng tao o ng ibang sistema (hindi ng bantay): ang simula ng panahon sa Forbeast. */
    public const MOVED = 'moved';
    /** Ang mga lipat na kusang ibinabalik: ang sa koneksyon ng page (token, permiso) ay tao ang nag-aayos. */
    public const BACK_CONDITIONS = ['inbound', 'failed_sends', 'no_answer', 'health', 'unknown_error'];

    /**
     * Mga error ng Meta na sa customer ang dahilan (wala na, hindi na maabot, labas sa 24 oras, naka-block): hindi binibilang.
     * Ang #10 na may subcode sa RESTRICTED_SUBCODES ay hindi sa customer kundi restriction ng page (tingnan ang cause()).
     */
    public const CUSTOMER_CODES = [551, 10];
    public const CUSTOMER_SUBCODES = [1545041, 2018001, 2018108, 2018278];
    /** Subcode ng #10 na pinagbawalan ng Meta ang page na magpadala: pareho sa Botcake, kaya walang lipat at hindi binibilang. */
    public const RESTRICTED_SUBCODES = [1893063];
    /** Mga error ng Meta sa koneksyon ng page (token, permiso, rate limit): lipat agad. */
    public const CONNECTION_CODES = [190, 200, 2022, 613, 4, 32];

    /** Ang dahilan sa screen, kada kondisyon. */
    public const REASONS = [
        'failed_sends' => 'Forbeast sends failed in a row',
        'connection_error' => 'Meta connection error',
        'no_answer' => 'Forbeast did not answer',
        'inbound' => 'Botcake got chats, Forbeast none',
        'health' => 'Forbeast health check failed',
        'send_lag' => 'Forbeast send lag',
        'unknown_error' => 'Forbeast send failed at Meta with an unknown error',
        // Spec 324 (GatewayFailover): the same-error run, and the two ways back.
        'send_failures' => 'Forbeast sends failed at Meta in a row',
        'probe' => 'Forbeast probes sent',
        'botcake_failures' => 'Botcake failed in a row',
    ];

    /** Ilang segundo itinatago ang bilang ng palya, at ang "naitala na" ng hindi makalipat (isang event kada oras). */
    private const COUNT_TTL = 86400;
    private const CANNOT_TTL = 3600;
    /** Ang standby na dumating sa SETTLE ay sinasagot pagkalipas nito (ang ebidensya ng lipat ay inbound_seconds). */
    private const INBOUND_GRACE = 120;
    /** Ilang minuto ang layo ng standby at ng kopya ng Forbeast na may parehong text (walang parehong mid). */
    private const TWIN_MINUTES = 2;
    /** Ang kopya ng Botcake ay 60–80 s pagkatapos ng totoong mensahe: ang echo mula ganito kaaga bago ang kopya ay sagot pa rin. */
    private const ECHO_SLACK = 90;
    /** Ang huling lag ng Likha sa pag-imbak ng gateway event (HandleGatewayEvent), ilang segundo itong itinuturing na bago. */
    private const INGEST = 'forbeast-watch:ingest';
    private const INGEST_TTL = 300;
    /** Ang maayos na health ay "sunod-sunod" habang ang pagitan ng mga check ay hindi lalampas dito (segundo). */
    private const STREAK_GAP = 180;
    /** Ilang oras ipinapakita sa /chatbot/pages ang note ng held at ng balik. */
    private const NOTE_HOURS = 24;
    /** Ang "moved" event ay itinatala lang sa lipat na ganito kabago (oras): ang lumang lipat bago ang deploy ay hindi. */
    private const MOVED_HOURS = 1;
    /** Ang sagot ng bot na ilang segundo bago dumating ang standby ay sagot na rin dito (magkasabay na dating). */
    private const REPLIED_GRACE = 5;
    /** Ang tanda sa payload ng chat ng Forbeast na nabura na ang standby na kapares nito. */
    private const TWIN_USED = '_twin_used';
    /**
     * Ang tanda sa chat na sinagot mula sa standby: ebidensya pa rin ito ng kopyang wala sa Forbeast (inbound), para ang
     * mga customer na sinagot isa-isa ay naiipon pa rin hanggang inbound_customers.
     */
    private const FROM_STANDBY = '_from_standby';
    /** Ang tanda sa chat ng gateway na pinatakbo ulit pagkalipat sa kabilang gateway (isang beses lang). */
    private const RERUN = '_rerun';
    /** Ang window ng hindi kilalang error ng Meta (segundo), at ang buhay ng bawat minutong bilang nito (isang minuto pa). */
    private const UNKNOWN_WINDOW = 600;
    private const UNKNOWN_BUCKET_TTL = 660;
    /** Ang mga listahan ng hindi kilalang code: trip ng mga sagot, linya ng site, linya ng UPDATE, at ang unang kita kada araw. */
    private const UNKNOWN_TRIPS = 'forbeast-watch:unknown-trips';
    private const UNKNOWN_SITE = 'forbeast-watch:unknown-site';
    private const UNKNOWN_UPDATES = 'forbeast-watch:unknown-updates';
    private const UNKNOWN_DAY = 'forbeast-watch:unknown-day:';
    /** Spec 273: the per-minute Botcake send counts (botcakeSend), the probe verdict and how often a server-side hold is recorded. */
    private const SERVER_BUCKET_TTL = 300;
    private const PROBE = 'forbeast-watch:server-probe';
    private const PROBE_TTL = 30;
    private const HELD_TTL = 600;

    public function __construct(private PageSettings $settings)
    {
    }

    /**
     * Pagkatapos ng bawat padala sa gateway (GatewayProvider). $body: ang sagot ng gateway; $gateway: ang gateway na
     * ginamit. Ang palya ng gateway na hindi na aktibo (lumipat na ang page) ay hindi ebidensya. Ang dahilan sa customer at
     * ang restriction ng page (cause()) ay hindi binibilang: walang lipat, walang dagdag sa bilang ng palyang padala.
     * $type (RESPONSE o UPDATE): ang palyang may Meta code ay binibilang sa window ng page (tally), dahil walang darating
     * na send_status para dito; ang "sent" ay sa send_status binibilang. Walang $type = hindi binibilang.
     */
    public function afterSend(string $page, array $outcome, mixed $body, ?string $gateway = null, ?string $type = null): void
    {
        if (ChatbotProvider::name($page) !== ChatbotProvider::GATEWAY) return;
        $gw = $gateway ?? Gateways::active($page);
        if ($gw !== Gateways::active($page)) return;
        if ($outcome['status'] === 'sent') {
            $this->reset($page, $gw, 'fails', 'no_answer', 'recheck');
            $this->recovered($page, $gw, 'send');
            return;
        }
        if ($outcome['error'] === GatewayProvider::notSetUp($gw)) return; // walang tawag: hindi palya ng gateway

        [$code, $sub] = self::metaCode($body);
        if ($type !== null && $code !== null) {
            try {
                $this->tally($page, $gw, $type, true, $code, $sub);
            } catch (Throwable $e) {
                report($e); // ang bilang ay hindi dapat humarang sa lipat at sa bilang ng palyang padala sa ibaba
            }
        }
        // Spec 324: with the failover on, a failure with Meta's or the gateway's answer counts in the failover's same-error run
        // (GatewayFailover::count), not here; #2022-type classes wait for Botcake's verdict first. A send with no answer also
        // marks the run, then goes on to the no-answer rules below, which keep their burst hold.
        if (GatewayFailover::on()) {
            $fo = app(GatewayFailover::class);
            $http = (int) ($outcome['http'] ?? 0);
            $c = $fo->classify(GatewayFailover::failureOf($code, $sub, (string) $outcome['error'], $http, $body, null, $http !== 0));
            if ($c['class'] !== 'page_block_check') $fo->count($page, $gw, $c);
            if ($c['class'] !== 'no_answer') {
                // The gateway answered: not a network outage, so the no-answer strikes start over (as below).
                if ($http !== 0 && $http < 500) $this->reset($page, $gw, 'no_answer');
                return;
            }
        }
        $cause = self::cause($code, $sub);
        if ($cause === 'customer' || $cause === 'restricted') return;
        // Ang HTTP at ang code lang: ang text ng sagot ng gateway ay maaaring may laman ng mensahe (napupunta sa feed at sa screen).
        $http = (int) ($outcome['http'] ?? 0);
        $error = ($http === 0 ? Gateways::label($gw) . ' did not answer' : 'HTTP ' . $http) . ($code !== null ? ' (Meta #' . $code . ')' : '');
        if ($cause === 'connection') {
            $this->switch($page, 'connection_error', $error, [], [], $gw);
            return;
        }

        $noAnswer = $http === 0 || $http >= 500;
        // Spec 273: one stuck connection fails every send of the page in the same second; those count as one strike, in the
        // no-answer count and in the failed-send count, and the strikes must keep coming for minutes before a switch.
        $strike = !$noAnswer || $this->newStrike($page, $gw);
        $fails = $strike ? $this->bump($page, $gw, 'fails') : (int) Cache::get($this->counter($page, 'fails', $gw), 0);
        if ($noAnswer) {
            $strikes = $strike ? $this->bump($page, $gw, 'no_answer') : (int) Cache::get($this->counter($page, 'no_answer', $gw), 0);
            $since = (int) Cache::get($this->counter($page, 'no_answer_since', $gw), now()->getTimestamp());
            $reached = $strikes >= self::limit('no_answer')
                && now()->getTimestamp() - $since >= (int) config('services.gateway.auto_switch.no_answer_min_seconds');
            // Habang hold ang gateway (walang sagot sa maraming page nang sabay), ang walang sagot ay ebidensya ng daan, hindi
            // ng page: walang lipat dahil dito, pati sa bilang ng palyang padala.
            if ($this->burstHeld($page, $gw, $reached, $error)) return;
            if ($reached) {
                $this->switch($page, 'no_answer', $error, [], [], $gw);
                return;
            }
        }
        if ($fails >= self::limit('failed_sends')) $this->switch($page, 'failed_sends', $error, [], [], $gw);
        if (!$noAnswer) $this->reset($page, $gw, 'no_answer');
    }

    /**
     * Ang huling resulta ng padala mula sa Meta (send_status ng gateway). Tinatanggap muna ng gateway ang padala (afterSend
     * ay "sent"), saka pa lang sumasagot ang Meta: ang palya ng koneksyon ng page roon (token na binawi #190, permiso #200,
     * rate limit) ay lipat agad, gaya ng palya sa mismong padala. Ang dahilan sa customer (#551, #10) at ang restriction ng
     * page (#10 subcode 1893063, pareho sa Botcake) ay hindi binibilang; ang #2022 (page na pinagbawalan ng Meta) ay pareho
     * sa ibang daan, kaya hawak ang follow-up (PageRestriction), walang lipat.
     */
    public function afterResult(int|string $pageId, ?string $gateway, ?int $code, ?int $sub, ?string $text = null): void
    {
        $page = BotcakeChat::pageMap()[(string) $pageId] ?? null;
        if ($page === null || $gateway === null || !Gateways::valid($gateway)) return;
        if (ChatbotProvider::name($page) !== ChatbotProvider::GATEWAY || $gateway !== Gateways::active($page)) return;
        // Spec 324: #2022 is not always the whole page (1404132 worked on Botcake every time), so with the failover on every
        // final failure counts in its same-error run; #2022-type classes count after Botcake's verdict (GatewayFailover).
        if (GatewayFailover::on()) {
            $fo = app(GatewayFailover::class);
            $c = $fo->classify(GatewayFailover::failureOf($code, $sub, $text));
            if ($c['class'] !== 'page_block_check') $fo->count($page, $gateway, $c);
            return;
        }
        if ($code === 2022 || self::cause($code, $sub) !== 'connection') return;
        $this->switch($page, 'connection_error', Gateways::label($gateway) . ' send failed at Meta (Meta #' . $code . ')', [], [], $gateway);
    }

    /**
     * Ang kumpirmadong resulta ng padala mula sa send_status (SendStatus): binibilang sa window ng page (tally). $pageId: ang
     * Facebook page ID ng reply; $gateway: ang via nito.
     */
    public function tallyResult(int|string $pageId, ?string $gateway, string $type, bool $failed, ?int $code, ?int $sub): void
    {
        $page = BotcakeChat::pageMap()[(string) $pageId] ?? null;
        if ($page === null || $gateway === null || !Gateways::valid($gateway)) return;
        $this->tally($page, $gateway, $type, $failed, $code, $sub);
    }

    /**
     * Ang uri ng padala ayon sa reply row: RESPONSE ang sagot mula sa Inbox (manual) at ang sagot sa chat ng customer na
     * hindi sequence (gaya ng pagpili ng BotcakeOutbox), UPDATE ang iba. Walang messaging_type ang chatbot_replies.
     */
    public static function replyType(object $reply): string
    {
        return ($reply->kind ?? null) === 'manual' || (($reply->chat_id ?? null) !== null && ($reply->sequence_id ?? null) === null)
            ? MessagingProvider::RESPONSE : MessagingProvider::UPDATE;
    }

    /**
     * Ang bawat kumpirmadong padala ng page sa aktibong gateway nito, sa 10 minutong window (kada minutong bilang sa cache),
     * hiwalay ang RESPONSE at UPDATE ($type). Lahat ay binibilang sa kabuuan; ang palya na hindi kilala ang code (cause()
     * 'unknown') ay binibilang din kada code. Ang palya sa customer, restriction, koneksyon o walang code ay sa kabuuan lang.
     * Ang window ay binabasa lang kapag may hindi kilalang code ang page sa huling 10 minuto (isang tanda), kaya ang
     * karaniwang padala ay isang dagdag at isang basa lang, at ang resulta ay hindi nakadepende sa pagkakasunod ng padala.
     */
    public function tally(string $page, string $gateway, string $type, bool $failed, ?int $code, ?int $sub): void
    {
        if (ChatbotProvider::name($page) !== ChatbotProvider::GATEWAY || $gateway !== Gateways::active($page)) return;
        $type = $type === MessagingProvider::UPDATE ? MessagingProvider::UPDATE : MessagingProvider::RESPONSE;
        $base = 'forbeast-watch:unknown:' . strtolower($type) . ':' . $gateway . ':' . sha1($this->settings->pageKey($page));
        $now = now()->getTimestamp();
        $minute = intdiv($now, 60);
        $this->bumpKey($base . ':t:' . $minute);
        $seen = Cache::get($base . ':seen');
        if ($failed && self::cause($code, $sub) === 'unknown') {
            $c = $code . ($sub !== null ? '-' . $sub : '');
            $this->bumpKey($base . ':c:' . $c . ':' . $minute);
            $seen = array_filter(is_array($seen) ? $seen : [], fn ($at) => (int) $at > $now - self::UNKNOWN_WINDOW);
            $seen[$c] = $now;
            Cache::put($base . ':seen', $seen, self::UNKNOWN_WINDOW);
            $this->firstToday($page, $c, $now);
        }
        if (!is_array($seen) || !$seen) return;

        $keys = []; // cache key => code (null = ang kabuuan)
        for ($m = $minute - intdiv(self::UNKNOWN_WINDOW, 60) + 1; $m <= $minute; $m++) {
            $keys[$base . ':t:' . $m] = null;
            foreach (array_keys($seen) as $c) $keys[$base . ':c:' . $c . ':' . $m] = (string) $c;
        }
        $total = 0;
        $per = [];
        foreach (Cache::many(array_keys($keys)) as $key => $n) {
            if ($keys[$key] === null) $total += (int) $n;
            else $per[$keys[$key]] = ($per[$keys[$key]] ?? 0) + (int) $n;
        }
        $unknown = array_sum($per);
        if ($unknown === 0 || $total < self::limit('unknown_min_sends')) return;
        // Raw ang porsyento (hindi limit(), na ginagawang 1 ang 0): ang 0 o mas mababa ay patay ang bahaging ito.
        $pct = (int) config('services.gateway.auto_switch.' . ($type === MessagingProvider::UPDATE ? 'unknown_update_pct' : 'unknown_response_pct'));
        if ($pct <= 0 || $unknown * 100 < $pct * $total) return;
        arsort($per);
        $top = (string) array_key_first($per);
        // Ang burst ay ayon sa code lang (walang subcode): iisang sira ng Meta kahit iba-iba ang subcode.
        $latest = ['code' => self::codeLabel($top), 'burst' => explode('-', $top)[0], 'failed' => $unknown, 'total' => $total, 'at' => $now];
        // Ang pinakabagong bilang ay sa sariling key ng page (walang lock). Ang listahan ng site ay isinusulat sa ilalim ng
        // lock nang isang beses lang kada minuto kada page (stamp), para walang agawan sa lock sa bawat palyang padala.
        Cache::put($base . ':latest', $latest, self::UNKNOWN_WINDOW);
        if (!Cache::add($base . ':stamp', 1, 60)) return;
        // Spec 324: with the failover on, unknown codes on replies count in its run (no "5+ pages = Meta" hold): no trip here.
        if ($type === MessagingProvider::RESPONSE) {
            if (!GatewayFailover::on()) $this->tripUnknown($page, $gateway, $base, $latest, $now);
        } else $this->alertUnknown($page, $base, $now);
    }

    /**
     * Ang mga sagot ng page na pumapalya sa hindi kilalang code: hindi agad lipat. Itinatala muna ("trip", may since), dahil
     * ang parehong code sa maraming page nang sabay ay sira ng Meta mismo, at ang Botcake ay dumadaan din doon; ang
     * settleUnknown ang nagpapasya. Ang ulit habang naghihintay ay nagpapalit lang ng oras; ang lumipat na (switched) ay
     * nananatiling lumipat habang nasa parehong gateway.
     */
    private function tripUnknown(string $page, string $gw, string $base, array $latest, int $now): void
    {
        $hash = sha1($this->settings->pageKey($page));
        $this->underUnknown(function () use ($page, $gw, $base, $latest, $hash, $now) {
            $trips = (array) Cache::get(self::UNKNOWN_TRIPS);
            $b = $latest['burst'];
            $old = $trips[$b][$hash] ?? null;
            $fresh = is_array($old) && (int) $old['at'] > $now - self::UNKNOWN_WINDOW;
            $trips[$b][$hash] = ['page' => $page, 'gateway' => $gw, 'base' => $base, 'error' => self::tripError($latest),
                'since' => $fresh ? (int) $old['since'] : $now, 'at' => $now] + ($fresh && !empty($old['switched']) && ($old['gateway'] ?? null) === $gw ? ['switched' => true] : []);
            Cache::put(self::UNKNOWN_TRIPS, $trips, 2 * self::UNKNOWN_WINDOW);
        });
    }

    private static function tripError(array $latest): string
    {
        return $latest['code'] . ': ' . (int) $latest['failed'] . ' of ' . (int) $latest['total'] . ' replies failed in 10 min';
    }

    /**
     * Ang UPDATE na pumapalya sa hindi kilalang code: walang lipat, linya lang sa banner (unknownUpdates) habang bago. Ang
     * listahan ay ang page lang; ang bilang ay binabasa mula sa pinakabagong bilang nito ($base:latest).
     */
    private function alertUnknown(string $page, string $base, int $now): void
    {
        $this->underUnknown(function () use ($page, $base, $now) {
            $all = array_filter((array) Cache::get(self::UNKNOWN_UPDATES), fn ($a) => is_array($a) && (int) $a['at'] > $now - self::UNKNOWN_WINDOW);
            $all[sha1($this->settings->pageKey($page))] = ['page' => $page, 'base' => $base, 'at' => $now];
            Cache::put(self::UNKNOWN_UPDATES, $all, self::UNKNOWN_WINDOW);
        });
    }

    /** Ang unang kita ng code ($c) sa site ngayong araw (Manila): itinatala nang isang beses sa listahan ng araw. */
    private function firstToday(string $page, string $c, int $now): void
    {
        $day = now('Asia/Manila');
        $ttl = max(60, $day->copy()->endOfDay()->getTimestamp() - $now + 1);
        if (!Cache::add('forbeast-watch:unknown-first:' . $day->toDateString() . ':' . $c, 1, $ttl)) return;
        $key = self::UNKNOWN_DAY . $day->toDateString();
        $this->underUnknown(function () use ($page, $c, $now, $ttl, $key) {
            $all = (array) Cache::get($key);
            $all[$c] ??= ['code' => self::codeLabel($c), 'page' => $page, 'at' => $now];
            Cache::put($key, $all, $ttl);
        });
    }

    /**
     * Kada minuto (chatbot:forbeast-watch, pagkatapos ng settleHolds): ang mga trip ng hindi kilalang code. Ang luma sa
     * window ay tinatanggal. Kapag burst_pages o higit pang page ang may trip sa parehong code sa window (0 = walang ganitong
     * bantay), kasama ang mga lumipat na, wala nang lilipat habang bago ito: sira ng Meta, at isang linya sa banner
     * (unknownSite). Ang lumipat na bago umabot sa bilang ay nananatiling lumipat. Kung hindi, ang trip na hold_minutes nang
     * naghihintay ay lipat (unknown_error), gaya ng ibang kondisyon; ang unknown_response_pct na 0 ay walang lipat agad.
     */
    public function settleUnknown(): void
    {
        $now = now()->getTimestamp();
        $size = (int) config('services.gateway.auto_switch.burst_pages');
        $hold = self::limit('hold_minutes') * 60;
        $on = (int) config('services.gateway.auto_switch.unknown_response_pct') > 0;
        $due = $this->underUnknown(function () use ($now, $size, $hold, $on) {
            $trips = (array) Cache::get(self::UNKNOWN_TRIPS);
            $site = array_filter((array) Cache::get(self::UNKNOWN_SITE), fn ($s) => is_array($s) && (int) $s['at'] > $now - self::UNKNOWN_WINDOW);
            $due = [];
            foreach ($trips as $b => $pages) {
                $pages = array_filter((array) $pages, fn ($t) => is_array($t) && (int) $t['at'] > $now - self::UNKNOWN_WINDOW);
                $label = '#' . $b;
                if ($size > 0 && count($pages) >= $size) $site[$label] = ['code' => $label, 'pages' => count($pages), 'at' => $now];
                if (!isset($site[$label]) && $on) {
                    foreach ($pages as $hash => $t) {
                        if (!empty($t['switched']) || $now - (int) $t['since'] < $hold) continue;
                        $due[] = $t;
                        $pages[$hash]['switched'] = true;
                    }
                }
                if ($pages) $trips[$b] = $pages; else unset($trips[$b]);
            }
            Cache::put(self::UNKNOWN_TRIPS, $trips, 2 * self::UNKNOWN_WINDOW);
            Cache::put(self::UNKNOWN_SITE, $site, self::UNKNOWN_WINDOW);

            return $due;
        });
        foreach ((array) $due as $t) {
            try {
                // Ang pinakabagong bilang ng page kung bago pa; kung hindi, ang bilang noong trip.
                $latest = Cache::get($t['base'] . ':latest');
                $error = is_array($latest) && (int) $latest['at'] > $now - self::UNKNOWN_WINDOW ? self::tripError($latest) : (string) $t['error'];
                $this->switch((string) $t['page'], 'unknown_error', $error, [], [], (string) $t['gateway']);
            } catch (Throwable $e) {
                report($e); // isang page lang ang apektado
            }
        }
    }

    /** Ang UPDATE na pumapalya sa hindi kilalang code, kada page (huling 10 minuto). @return array<int, array{page: string, code: string, failed: int, total: int, at: int}> */
    public static function unknownUpdates(): array
    {
        $from = now()->getTimestamp() - self::UNKNOWN_WINDOW;
        $all = array_filter((array) Cache::get(self::UNKNOWN_UPDATES), fn ($a) => is_array($a) && (int) $a['at'] > $from);
        if (!$all) return [];
        $latest = Cache::many(array_map(fn ($a) => $a['base'] . ':latest', array_values($all)));
        $out = [];
        foreach ($all as $a) {
            $l = $latest[$a['base'] . ':latest'] ?? null;
            if (is_array($l) && (int) $l['at'] > $from) $out[] = ['page' => $a['page'], 'code' => $l['code'], 'failed' => (int) $l['failed'], 'total' => (int) $l['total'], 'at' => (int) $l['at']];
        }

        return $out;
    }

    /** Ang code na pumapalya sa maraming page nang sabay (walang nailipat). @return array<int, array{code: string, pages: int, at: int}> */
    public static function unknownSite(): array
    {
        $from = now()->getTimestamp() - self::UNKNOWN_WINDOW;

        return array_values(array_filter((array) Cache::get(self::UNKNOWN_SITE), fn ($s) => is_array($s) && (int) $s['at'] > $from));
    }

    /** Ang mga hindi kilalang code na unang nakita ngayong araw (Manila). @return array<int, array{code: string, page: string, at: int}> */
    public static function unknownToday(): array
    {
        return array_values(array_filter((array) Cache::get(self::UNKNOWN_DAY . now('Asia/Manila')->toDateString()), 'is_array'));
    }

    /** "#code" o "#code subcode N" mula sa "code" o "code-sub". */
    private static function codeLabel(string $c): string
    {
        [$code, $sub] = array_pad(explode('-', $c, 2), 2, null);

        return '#' . $code . ($sub !== null ? ' subcode ' . $sub : '');
    }

    /** Ang $fn sa ilalim ng lock ng mga listahan ng hindi kilalang code (maraming worker ang sumusulat). */
    private function underUnknown(callable $fn): mixed
    {
        try {
            return Cache::lock('forbeast-watch:unknown-lock', 10)->block(3, $fn);
        } catch (\Illuminate\Contracts\Cache\LockTimeoutException) {
            return $fn(); // ang lock na hindi makuha ay hindi dapat humarang sa padala
        }
    }

    /**
     * Ang walang sagot ng page sa burst ng gateway (ang mga page na walang sagot sa huling burst_seconds). Ang page na umabot
     * sa bilang ng no_answer ($reached) habang burst_pages o higit pa ang nasa burst: hold ang gateway nang hold_minutes (isang
     * "held" event) sa halip na lipat, dahil ang sabay-sabay na walang sagot ay sira sa daan, hindi sa page. Ang hold na
     * lumampas na ang oras ay tinatapos dito (tumagal ang sira): ang mga page na umabot sa bilang ay inililipat na, gaya ng
     * sa settleHolds. true: walang lipat dahil sa padalang ito (o kasama ang page sa mga inilipat ng hold).
     * Ang health check na walang sagot ($condition "health", umabot sa health_fails) ay parehong ebidensya ng daan: iisang
     * burst at iisang hold, at ang page ay inililipat sa dulo ng hold ayon sa unang bilang na inabot nito.
     */
    private function burstHeld(string $page, string $gw, bool $reached, string $error, string $condition = 'no_answer'): bool
    {
        $hash = sha1($this->settings->pageKey($page));
        $now = now()->getTimestamp();
        $start = $ended = null;
        $mark = [$page, $error, $condition];
        $held = $this->underHold($gw, function () use ($page, $gw, $reached, $mark, $hash, $now, &$start, &$ended) {
            $burst = array_filter((array) Cache::get(self::holdKey($gw, 'burst')), fn ($b) => is_array($b) && (int) ($b[1] ?? 0) > $now - self::limit('burst_seconds'));
            $burst[$hash] = [$page, $now];
            Cache::put(self::holdKey($gw, 'burst'), $burst, self::COUNT_TTL);
            $hold = Cache::get(self::holdKey($gw));
            // Ang hold na tinapos ng health check lang (sumagot ang GET, hindi pa napatunayan ng padala): walang bagong hold
            // hanggang may maipadala, para ang padalang pumapalya pa rin ay lumilipat gaya ng dati at hindi paulit-ulit na hold.
            if (is_array($hold) && isset($hold['probed'])) return false;
            // Nawala ang cache habang hold (flush, eviction): ang held row ang batayan, kaya hindi naiiba ang oras ng hold at
            // hindi sabay-sabay na lumilipat ang mga page bago ito matapos.
            if (!is_array($hold) && $reached) $hold = $this->heldRow($gw);
            if (is_array($hold)) {
                if (!empty($hold['ended'])) return false;
                if ($now >= (int) $hold['until']) {
                    // Ang unang walang sagot pagkatapos ng oras ang tumatapos (o ang settleHolds, alinman ang mauna).
                    if ($reached) $hold['reached'][$hash] ??= $mark;
                    Cache::put(self::holdKey($gw), ['ended' => $now] + $hold, self::CANNOT_TTL);
                    $ended = $hold;

                    return $reached;
                }
                $hold['seen'][$hash] = $page;
                if ($reached) $hold['reached'][$hash] ??= $mark;
                Cache::put(self::holdKey($gw), $hold, self::COUNT_TTL);

                return true;
            }
            // Ang burst_pages na 0 ay walang hold (ang dating lipat kada page).
            $size = (int) config('services.gateway.auto_switch.burst_pages');
            if (!$reached || $size <= 0 || count($burst) < $size) return false;
            $start = ['since' => $now, 'until' => $now + self::limit('hold_minutes') * 60, 'page' => $page,
                'seen' => array_map(fn ($b) => $b[0], $burst), 'reached' => [$hash => $mark], 'trigger' => $mark[2] === 'health' ? 'health' : 'send'];
            Cache::put(self::holdKey($gw), $start, self::COUNT_TTL);

            return true;
        });
        if ($start !== null) {
            $count = count($start['seen']);
            Log::warning('forbeast watch: held on a burst of no answer', ['gateway' => $gw, 'pages' => $count, 'page' => $page]);
            $this->event($page, self::HELD, null, 'no_answer', Gateways::label($gw) . ' did not answer on ' . $count . ' pages within '
                . self::limit('burst_seconds') . ' s' . ($start['trigger'] === 'health' ? ' (health checks)' : '') . '; holding ' . self::limit('hold_minutes') . ' min before switching',
                ['gateway' => $gw, 'page_count' => $count, 'trigger' => $start['trigger'], 'pages' => array_slice(array_values($start['seen']), 0, 50),
                    'until' => now()->setTimestamp($start['until'])->toIso8601String()]);
        }
        if ($ended !== null) $this->switchHeld($gw, $ended, $now);

        return $held;
    }

    /**
     * Sumagot ang gateway sa page na kasama sa hold ($via: "send" o "health"): bumalik ang daan. Tapos ang hold at ang burst,
     * mula sa simula ang bilang ng walang sagot at palya ng mga page sa hold, at isang "recovered" event (walang nailipat).
     * Ang sagot mula sa page na wala sa hold ay hindi patunay: maaaring ibang daan o ibang sira iyon. Pagkatapos ng hold na
     * nauwi sa lipat, ang sagot ay tahimik na nagtatapos dito (bagong burst, bagong hold). Ang tinapos ng health check lang
     * ay may tandang "probed" nang back_minutes (walang bagong hold) hanggang may maipadala ulit ang isang page ng burst.
     */
    private function recovered(string $page, string $gw, string $via): void
    {
        $hash = sha1($this->settings->pageKey($page));
        $peek = Cache::get(self::holdKey($gw));
        if (!is_array($peek)) return; // ang karaniwang padala: isang basa lang ng cache
        if (isset($peek['probed'])) {
            // Ang naipadala ng page na nasa burst lang ang patunay: ang ibang page ay maaaring dumaan sa gumaganang bahagi.
            if ($via === 'send' && isset($peek['seen'][$hash])) Cache::forget(self::holdKey($gw));
            return;
        }
        if (!isset($peek['seen'][$hash])) return;
        $hold = $this->underHold($gw, function () use ($gw, $hash, $via) {
            $hold = Cache::get(self::holdKey($gw));
            if (!is_array($hold) || !isset($hold['seen'][$hash])) return null;
            if ($via === 'health' && empty($hold['ended'])) Cache::put(self::holdKey($gw), ['probed' => now()->getTimestamp(), 'seen' => $hold['seen']], self::limit('back_minutes') * 60);
            else Cache::forget(self::holdKey($gw));
            Cache::forget(self::holdKey($gw, 'burst'));

            return $hold;
        });
        if ($hold === null || !empty($hold['ended'])) return;
        foreach ($hold['seen'] as $name) $this->reset((string) $name, $gw, 'no_answer', 'fails', 'health');
        $seconds = now()->getTimestamp() - (int) $hold['since'];
        $count = count($hold['seen']);
        Log::info('forbeast watch: recovered from a burst of no answer', ['gateway' => $gw, 'pages' => $count, 'held_seconds' => $seconds, 'via' => $via]);
        $this->event((string) $hold['page'], self::RECOVERED, null, 'no_answer', Gateways::label($gw) . ' answered again after ' . $seconds . ' s ('
            . ($via === 'health' ? 'health check' : 'a send') . ' of ' . $page . '); no page switched',
            ['gateway' => $gw, 'page_count' => $count, 'held_seconds' => $seconds, 'via' => $via]);
    }

    /**
     * Ang hold ng gateway ayon sa huling "held" row nito sa loob ng hold_minutes na walang "recovered" pagkatapos, o null.
     * Ang mga page na kasama ay hindi na alam: sumasali ulit sila sa susunod nilang walang sagot.
     */
    private function heldRow(string $gw): ?array
    {
        $rows = PageSetting::where('provider', ChatbotFields::PROVIDER)->where('key', self::KEY)
            ->where('created_at', '>=', now()->subMinutes(self::limit('hold_minutes')))->orderByDesc('id')->limit(200)->get();
        foreach ($rows as $s) {
            $e = json_decode((string) $s->plainValue(), true);
            if (!is_array($e) || ($e['condition'] ?? null) !== 'no_answer' || ($e['gateway'] ?? null) !== $gw) continue;
            if (isset($e['held'])) continue; // a hold of one page before its switch (spec 273), not a burst hold
            if (($e['result'] ?? null) === self::RECOVERED) return null;
            if (($e['result'] ?? null) !== self::HELD || $s->created_at === null) continue;
            $since = $s->created_at->getTimestamp();

            return ['since' => $since, 'until' => $since + self::limit('hold_minutes') * 60, 'page' => (string) $s->page_name, 'seen' => [], 'reached' => []];
        }

        return null;
    }

    /**
     * Kada minuto (chatbot:forbeast-watch, pagkatapos ng health checks, para mauna ang sagot ng health): ang hold na lumampas
     * sa hold_minutes nang walang sagot ay tapos na (tumagal ang sira), at ang bawat page na umabot sa bilang ng walang sagot
     * ay inililipat gaya ng dati (parehong event, parehong balik). Ang tapos na hold ay naiiwan nang isang oras: ang page na
     * aabot pa sa bilang ay lumilipat agad, walang bagong hold sa parehong sira.
     */
    public function settleHolds(): void
    {
        foreach (Gateways::ALL as $gw) {
            $now = now()->getTimestamp();
            $hold = $this->underHold($gw, function () use ($gw, $now) {
                $hold = Cache::get(self::holdKey($gw));
                if (!is_array($hold) || !isset($hold['until']) || !empty($hold['ended']) || $now < (int) $hold['until']) return null;
                Cache::put(self::holdKey($gw), ['ended' => $now] + $hold, self::CANNOT_TTL);

                return $hold;
            });
            if ($hold !== null) $this->switchHeld($gw, $hold, $now);
        }
    }

    /** Ang hold na tumagal nang walang sagot: ang bawat page na umabot sa bilang ay inililipat gaya ng dati. */
    private function switchHeld(string $gw, array $hold, int $now): void
    {
        $seconds = $now - (int) $hold['since'];
        Log::warning('forbeast watch: hold ended without an answer', ['gateway' => $gw, 'pages' => count($hold['reached']), 'held_seconds' => $seconds]);
        foreach ($hold['reached'] as $r) {
            [$name, $error] = $r;
            try {
                $this->switch((string) $name, ($r[2] ?? 'no_answer') === 'health' ? 'health' : 'no_answer', (string) $error, [], ['held_seconds' => $seconds], $gw);
            } catch (Throwable $e) {
                report($e); // isang page lang ang apektado
            }
        }
    }

    /** Ang $fn sa ilalim ng lock ng hold ng gateway (ang burst at ang hold ay binabasa at isinusulat ng maraming worker). */
    private function underHold(string $gw, callable $fn): mixed
    {
        try {
            return Cache::lock('forbeast-watch:hold-lock:' . $gw, 10)->block(3, $fn);
        } catch (\Illuminate\Contracts\Cache\LockTimeoutException) {
            return $fn(); // ang lock na hindi makuha ay hindi dapat humarang sa padala
        }
    }

    /** Ang cache key ng hold ng gateway ($what "hold"), o ng burst nito ($what "burst"). */
    private static function holdKey(string $gw, string $what = 'hold'): string
    {
        return 'forbeast-watch:' . $what . ':' . $gw;
    }

    /**
     * Ang health check ng page sa isang gateway ($gateway; wala = ang aktibo): GET /v1/pages/{id} gamit ang token ng page
     * doon. Bawat gateway ay may sariling bilang at sunod-sunod na maayos (streak). Ang aktibong gateway lang ang
     * naglilipat ng page kapag pumalya; ang kabila ay sinusukat lang (kung handa itong lipatan, at ang balik).
     */
    public function health(string $page, ?string $gateway = null): void
    {
        $gw = $gateway ?? Gateways::active($page);
        $own = $gw === Gateways::active($page);
        [$possible, $res] = $this->pageCheck($page, $gw);
        if (!$possible) return;
        $l = Gateways::label($gw);

        if ($res !== null && $res->successful()) {
            // Ang token ng page kada Meta app (Bot N sa "Replies via"): itinatabi kapag nagbago, para ang mga pili ay totoo.
            // Ang comment permission kada Meta app ("comments", spec 279): ipinapakita lang, hindi kailanman dahilan ng lipat.
            try {
                $setup = app(ForbeastPageSetup::class)->on($gw);
                $setup->keepApps($page, ForbeastPageSetup::appStatuses($res));
                $setup->keepComments($page, ForbeastPageSetup::commentStatuses($res));
            } catch (Throwable $e) {
                report($e);
            }
            // Ang inbound_lag_seconds (bagong Forbeast lang): ang tagal ng mensahe sa gateway bago ipasa. Wala = hindi alam.
            $lag = $res->json('inbound_lag_seconds');
            $lag = is_numeric($lag) ? max(0, (int) $lag) : null;
            if ($lag === null) $this->reset($page, $gw, 'lag'); else Cache::put($this->counter($page, 'lag', $gw), $lag, self::INGEST_TTL);
            if ($res->json('connected') === false || $res->json('can_send') === false) {
                $this->streak($page, false, $gw);
                if ($own) $this->switch($page, 'health', $l . ' says the page is ' . ($res->json('connected') === false ? 'not connected' : 'not able to send'), [], [], $gw);
                return;
            }
            // Ang address (Bot N) ng page ay walang gumaganang token sa Meta app nito (wala, o kailangang i-reconnect): ang mga
            // sagot doon ay tatanggihan, kaya lipat (sa Botcake kapag walang ibang gateway na handa), gaya ng hindi konektado.
            $apps = ForbeastPageSetup::appStatuses($res);
            if ($own && $gw === Gateways::FORBEAST && $apps !== null && count(Gateways::routes()) > 1 && ChatbotProvider::name($page) === ChatbotProvider::GATEWAY) {
                $route = Gateways::route($page);
                if (($apps[$route] ?? null) !== 'ok') {
                    $this->streak($page, false, $gw);
                    $this->switch($page, 'connection_error', Gateways::routeLabel($route) . ' is not connected for this page (' . ($apps[$route] ?? 'no token') . ')', [], [], $gw);
                    return;
                }
            }
            // Sumagot at konektado ang page: bumalik ang daan (ang "hindi konektado" ay sira ng page, hindi patunay).
            $this->recovered($page, $gw, 'health');
            $this->reset($page, $gw, 'health');
            $this->streak($page, $lag === null || $lag < self::limit('lag_seconds'), $gw);
            return;
        }
        $this->reset($page, $gw, 'lag');
        $this->streak($page, false, $gw);
        $reached = $this->bump($page, $gw, 'health') >= self::limit('health_fails');
        $error = $res === null ? $l . ' did not answer' : $l . ' answered HTTP ' . $res->status();
        // Ang walang sagot (o 5xx) ng health ay ebidensya rin ng daan: kasama sa burst at hold ng gateway, gaya ng padala, kaya
        // ang sira ng daan ay hindi naglilipat ng lahat ng page sa ikatlong minuto bago matapos ang hold.
        if ($own && ($res === null || $res->status() >= 500) && $this->burstHeld($page, $gw, $reached, $error, 'health')) return;
        if ($reached && $own) $this->switch($page, 'health', $error, [], [], $gw);
    }

    /**
     * Ang GET /v1/pages/{id} ng health check: [false, null] kapag hindi masukat (walang URL, page ID o sariling token),
     * [true, null] kapag walang sagot. Also the live look at the gateway before a no_answer switch (spec 273).
     * @return array{0: bool, 1: ?\Illuminate\Http\Client\Response}
     */
    private function pageCheck(string $page, string $gw): array
    {
        $url = Gateways::url($gw) !== '' ? Gateways::pageUrl($gw, $page) : ''; // ang address ng page
        $pageId = trim((string) $this->settings->get($page, 'botcake', 'page_id'));
        // Sariling token lang ng page: ang system key (GATEWAY_KEY, fbs_) ay 404 sa /v1/pages/{id}, kaya hindi ito sukatan.
        $key = app(ForbeastPageSetup::class)->on($gw)->token($page);
        if ($url === '' || $pageId === '' || $key === '') return [false, null];

        try {
            return [true, Http::withToken($key)->acceptJson()->withOptions(Gateways::httpOptions())->connectTimeout(3)->timeout(5)->get($url . '/v1/pages/' . rawurlencode($pageId))];
        } catch (ConnectionException) {
            return [true, null];
        } catch (Throwable $e) {
            report($e);
            return [true, null];
        }
    }

    /** Maayos ang huling health check ng page sa gateway (may sunod-sunod na maayos na hindi pa luma). */
    public function healthy(string $page, string $gateway): bool
    {
        $s = Cache::get($this->counter($page, 'healthy', $gateway));

        return is_array($s) && (int) ($s['last'] ?? 0) >= now()->getTimestamp() - self::STREAK_GAP;
    }

    /**
     * May chat ang Botcake (standby) sa huling ilang minuto pero wala ang Forbeast: sira ang pagtanggap ng Forbeast. Ang
     * standby na kararating lang (wala pang INBOUND_GRACE segundo) ay hindi binibilang: ang kopya ng Forbeast ay maaaring
     * nasa queue pa. Sa scheduled command lang.
     */
    public function inbound(string $page, string $pageId): void
    {
        if (ChatbotProvider::name($page) !== ChatbotProvider::GATEWAY) return;
        $minutes = self::limit('inbound_minutes');
        // Kasama ang TWIN_MINUTES bago ang window: ang kapares ng pinakaunang standby ay maaaring nauna nang kaunti.
        $chats = BotcakeChat::where('page_id', $pageId)->where('received_at', '>=', now()->subMinutes($minutes + self::TWIN_MINUTES))
            ->orderBy('id')->get(['id', 'psid', 'message', 'message_id', 'payload', 'received_at']);
        $settled = now()->subSeconds(self::INBOUND_GRACE);
        $proof = now()->subSeconds(self::limit('inbound_seconds'));
        $from = now()->subMinutes($minutes);
        // Ang standby (kopya ng Botcake) na walang kapares mula sa Forbeast pagkalipas ng inbound_seconds. Ebidensya lang kapag
        // galing sa inbound_customers na magkaibang customer: ang isang kakaibang mensahe ay hindi dapat maglipat ng page.
        $paired = self::pairs($chats, true);
        // Ang attachment lang (larawan, voice, …) ay hindi ebidensya habang hindi ito sinasagot ng bot (ignore).
        $ignoring = ChatAttachments::ignoring();
        $unpaired = $chats->filter(fn ($c) => self::copy($c, true) && !isset($paired[$c->id]) && $c->received_at?->lte($settled) && $c->received_at?->gte($from));
        // Ang dumating bago ang lipat sa Forbeast + settle_seconds ay hindi ebidensya, pero sinasagot dito (walang ibang sasagot):
        // ang kopya ng Botcake ay dumarating 60–80 s pagkatapos ng sa Forbeast, kaya ang mensaheng dumating bago ang lipat
        // (itinapon ng Forbeast dahil nasa Botcake pa ang page) ay may standby na walang kapares kailanman. Kahit sino ang
        // naglipat: tao, ibang sistema, o ang balik ng bantay.
        $moved = $this->settings->pageQuery($page)->where('provider', ChatbotFields::PROVIDER)->where('key', 'provider')->where('active', true)
            ->orderByDesc('id')->first();
        $movedAt = $moved?->created_at;
        if ($moved !== null) $this->noticeMove($page, $moved);
        $late = $movedAt === null ? collect() : $unpaired->filter(fn ($c) => $c->received_at->lt($movedAt->copy()->addSeconds(self::limit('settle_seconds'))));
        $orphans = $unpaired->diffKeys($late)->filter(fn ($c) => $c->received_at->lte($proof) && !($ignoring && ChatAttachments::type($c->message, (array) $c->payload) !== null));
        // Ebidensya lang ang customer na wala ring echo mula sa anumang app sa loob ng inbound_seconds mula sa mensahe (ang kopya
        // ng Botcake ay dumarating hanggang ECHO_SLACK segundo pagkatapos ng totoong mensahe): ang may echo ay nasagot (ng tao,
        // Botcake o ng Forbeast mismo). Ang echo na mas huli (hal. ang sagot mula sa standby dito) ay hindi nagbubura ng
        // ebidensya. Ang pagsagot mula sa standby sa ibaba ay ayon pa rin sa $orphans.
        $echoes = $orphans->isEmpty() ? [] : $this->echoes($pageId, $from->copy()->subSeconds(self::ECHO_SLACK));
        $evidence = $orphans->reject(fn ($c) => ($echoes[(string) $c->psid] ?? collect())->contains(fn ($at) => $at >= $c->received_at->getTimestamp() - self::ECHO_SLACK
            && $at <= $c->received_at->getTimestamp() + self::limit('inbound_seconds')));
        $customers = $evidence->pluck('psid')->map(fn ($p) => (string) $p)->unique()->count();
        $answer = $late;
        if ($orphans->isNotEmpty()) {
            $enough = $evidence->count() >= self::limit('inbound_chats') && $customers >= self::limit('inbound_customers');
            $slow = self::limit('lag_seconds');
            $likha = $this->likhaLag();
            $forbeast = Cache::get($this->counter($page, 'lag', Gateways::active($page)));
            if ($likha >= $slow) {
                // Ang Likha ang huli: ang kopya ng Forbeast ay nasa queue pa, at iyon ang sasagot (walang dobleng sagot dito).
                if ($enough) $this->hold($page, 'likha', 'held: Likha ingest lag ' . $likha . ' s', ['customers' => $customers, 'likha_lag' => $likha]);
            } elseif ($forbeast !== null && $forbeast < $slow) {
                // Mabilis ang Forbeast: ang mensahe ay hindi ipinadala ng Meta sa Forbeast, kaya walang darating na kopya. Ang
                // page ay nananatili, at ang mga customer na ito ay sinasagot mula sa standby.
                if ($enough) $this->hold($page, 'forbeast', 'held: Forbeast healthy (lag ' . $forbeast . ' s), ' . $customers . ' customers missing — likely not delivered by Meta',
                    ['customers' => $customers, 'forbeast_lag' => (int) $forbeast]);
                $answer = $late->union($orphans);
            } elseif (!$enough) {
                // Kulang ang ebidensya para lumipat: ang customer na wala pa ring kopya pagkalipas ng inbound_seconds ay sinasagot
                // mula sa standby, maliban kung sinabi ng Forbeast na mabagal ito (ang kopya ay parating pa, iyon ang sasagot).
                if ($forbeast === null) $answer = $late->union($orphans);
            } else {
                $this->switch($page, 'inbound', ($forbeast !== null ? 'Forbeast slow: ' . $forbeast . ' s · ' : '') . 'Botcake chats from ' . $customers
                    . ' customers with no Forbeast copy after ' . self::limit('inbound_seconds') . ' seconds',
                    ['customers' => $customers, 'chat_ids' => $evidence->pluck('id')->take(50)->values()->all(), 'likha_lag' => $likha],
                    ['customers' => $customers, 'likha_lag' => $likha] + ($forbeast !== null ? ['forbeast_lag' => (int) $forbeast] : []));
                return; // ang lipat ang sumasagot sa lahat ng standby
            }
        }
        if ($answer->isNotEmpty()) $this->answerLate($page, $pageId, $answer->sortKeys()->pluck('id')->all());
    }

    /**
     * Ang lipat sa Forbeast na hindi gawa ng bantay (walang event ng page na mas bago sa provider row): isang "moved" event,
     * may sino at kailan, para makita sa history ang mano-manong lipat. Ang lipat na mas luma sa MOVED_HOURS ay hindi.
     */
    private function noticeMove(string $page, PageSetting $moved): void
    {
        if ($moved->plainValue() !== ChatbotProvider::GATEWAY || $moved->created_at === null || $moved->created_at->lt(now()->subHours(self::MOVED_HOURS))) return;
        $newer = $this->settings->pageQuery($page)->where('provider', ChatbotFields::PROVIDER)->where('key', self::KEY)->where('id', '>', $moved->id)->exists();
        if ($newer) return;
        $who = $moved->created_by ? (\App\Models\User::find($moved->created_by)?->name ?? 'user #' . $moved->created_by) : (PageValues::by($moved->source) ?? 'system');
        $this->event($page, self::MOVED, ChatbotProvider::GATEWAY, 'manual',
            'moved to Forbeast by ' . $who . ' at ' . $moved->created_at->copy()->timezone('Asia/Manila')->format('Y-m-d H:i'),
            ['from' => ChatbotProvider::BOTCAKE, 'by' => $who, 'gateway_since' => $moved->created_at->toIso8601String()]);
    }

    /** Ang oras (unix) ng mga echo ng page mula $since, kada customer (ChatEchoes). @return array<string, \Illuminate\Support\Collection> */
    private function echoes(string $pageId, \Carbon\Carbon $since): array
    {
        if (!preg_match('/^\d{1,19}$/', $pageId)) return [];

        // Both places (spec 366): the old echo rows and the answers on chatbot_replies.
        return ChatEchoes::answers([$pageId], $since->copy())->groupBy('psid')->map(fn ($rows) => $rows->pluck('at')->values())->all();
    }

    /** Hindi lumipat kahit may ebidensya: isang "held" event kada oras kada dahilan ($kind), at ang log tuwing minuto. */
    private function hold(string $page, string $kind, string $error, array $fields): void
    {
        Log::info('forbeast watch: held', ['page' => $page, 'error' => $error] + $fields);
        if (Cache::add('forbeast-watch:held:' . $kind . ':' . sha1($this->settings->pageKey($page)), 1, self::CANNOT_TTL)) {
            $this->event($page, self::HELD, null, 'inbound', $error, $fields);
        }
    }

    /** Naproseso ang isang gateway event na pumasok sa queue noong $queuedAt (unix): ang lag ng Likha. */
    public static function ingested(int $queuedAt): void
    {
        $now = now()->getTimestamp();
        Cache::put(self::INGEST, ['lag' => max(0, $now - $queuedAt), 'at' => $now], self::INGEST_TTL);
    }

    /**
     * Ilang segundo huli ang Likha sa pag-imbak ng gateway events: ang mas malaki sa (a) ang huling naprosesong event (ilang
     * segundo itong naghintay sa queue, sa huling INGEST_TTL) at (b) ang pinakamatagal na naghihintay na job sa queue ng
     * HandleGatewayEvent ngayon (database: ang jobs table; Redis: ang wait ng Horizon). Ang (b) ay para sa worker na tumigil.
     */
    private function likhaLag(): int
    {
        $last = Cache::get(self::INGEST);
        $lag = is_array($last) ? (int) ($last['lag'] ?? 0) : 0;
        $connection = (string) config('queue.chatbot_connection');
        $cfg = (array) config('queue.connections.' . $connection);
        try {
            if (($cfg['driver'] ?? null) === 'database') {
                $oldest = DB::connection($cfg['connection'] ?? null)->table($cfg['table'] ?? 'jobs')->where('queue', RunChatbotFlow::HIGH_QUEUE)
                    ->whereNull('reserved_at')->where('available_at', '<=', now()->getTimestamp())->min('available_at');
                if ($oldest !== null) $lag = max($lag, now()->getTimestamp() - (int) $oldest);
            } elseif (($cfg['driver'] ?? null) === 'redis' && class_exists(\Laravel\Horizon\WaitTimeCalculator::class)) {
                $lag = max($lag, (int) app(\Laravel\Horizon\WaitTimeCalculator::class)->calculateFor($connection . ':' . RunChatbotFlow::HIGH_QUEUE));
            }
        } catch (Throwable $e) {
            report($e);
        }

        return $lag;
    }

    /**
     * Ang standby na walang kapares na dumating pagkalipat sa Forbeast: tumatakbo gaya ng sa lipat (runStandby), sa ilalim
     * ng lock ng lipat, at ang mga chat ay binabasa ulit sa loob nito (ang lipat na nauna ay nakasagot na sa mga ito).
     */
    private function answerLate(string $page, string $pageId, array $ids): void
    {
        $lock = Cache::lock('forbeast-watch:switch:' . sha1($this->settings->pageKey($page)), 60);
        if (!$lock->get()) return; // susubukan ulit sa susunod na minuto

        try {
            if (ChatbotProvider::name($page) !== ChatbotProvider::GATEWAY) return;
            $this->runChats($page, $pageId, BotcakeChat::whereIn('id', $ids)->orderBy('id')->get()->filter(fn ($c) => self::standby($c))->values());
        } finally {
            $lock->release();
        }
    }

    /**
     * Ang anyo ng mensahe sa paghahambing ng dalawang kopya: ang text ay walang pagkakaiba sa laki ng titik at espasyo; ang
     * attachment ay ang uri lang (ang Forbeast ay "[Audio]", ang Botcake ay "[audio](url)" o "[audio] url"). Ang larawan, sticker at Like
     * ay iisa: ang sticker ay dumarating sa Forbeast bilang larawan, at ang Like ay maaaring "[sticker] <url>" sa Botcake.
     */
    public static function kindOf(?string $message): string
    {
        $m = trim((string) $message);
        if ($m === ChatMessageCleaner::LIKE || $m === ChatMessageCleaner::PHOTO) return 'att:image';
        // Iisang pagbasa ng marka sa lahat ng anyo ("[audio](link)", "[audio] link", "[Audio]"): ChatAttachments.
        $a = ChatAttachments::fromMarker($m);
        if ($a !== null) return 'att:' . match ($a['type']) { 'sticker' => 'image', 'ig_reel' => 'reel', default => $a['type'] };

        return 'text:' . mb_strtolower(preg_replace('/\s+/u', ' ', $m));
    }

    /**
     * Ang magkapares na kopya sa mga chat (iisang page): standby ng Botcake at chat ng Forbeast ng parehong customer, may
     * parehong mid, o parehong kindOf sa loob ng TWIN_MINUTES (alinman ang nauna). Bawat chat ay isang kapares lang;
     * ang pinakamalapit sa oras ang kinukuha. @return array<int, int> id => id ng kapares (parehong direksyon)
     */
    private static function pairs(\Illuminate\Support\Collection $chats, bool $answered = false): array
    {
        $out = [];
        // Ang chat ng Forbeast na nakapagbura na ng standby nito (answered) ay hindi na kapares ng iba.
        $forbeast = $chats->filter(fn ($c) => !self::standby($c) && ($c->payload['source'] ?? null) === 'gateway' && empty($c->payload[self::TWIN_USED]));
        foreach ($chats->filter(fn ($c) => self::copy($c, $answered))->sortBy('received_at') as $s) {
            $kind = self::kindOf($s->message);
            $best = $forbeast->filter(fn ($f) => !isset($out[$f->id]) && (string) $f->psid === (string) $s->psid && $f->received_at && $s->received_at
                && (($s->message_id && $f->message_id === $s->message_id)
                    || (abs($f->received_at->getTimestamp() - $s->received_at->getTimestamp()) <= self::TWIN_MINUTES * 60 && self::kindOf($f->message) === $kind)))
                ->sortBy(fn ($f) => [$s->message_id && $f->message_id === $s->message_id ? 0 : 1, abs($f->received_at->getTimestamp() - $s->received_at->getTimestamp())])
                ->first();
            if ($best !== null) {
                $out[$s->id] = $best->id;
                $out[$best->id] = $s->id;
            }
        }

        return $out;
    }

    /**
     * Ang lipat kapag pumalya ang aktibong gateway ng page. Una ang kabilang gateway (target): naka-set up, gumagana ang token
     * ng page doon, at maayos ang huling health check nito; ang chatbot.gateway ay pinapalitan (provider gateway pa rin). Ang
     * "inbound" (may chat ang Botcake, walang kopya mula sa alinmang gateway) ay diretso sa Botcake: parehong gateway ang
     * naghahatid sa iisang queue, kaya hindi rin naghatid ang kabila. Kung walang kabilang gateway: ang lipat sa Botcake,
     * gaya ng select sa /chatbot/pages (PageSettings::set ng chatbot.provider, may history). Saka ang event (may gateway na
     * iniwan at ang chosen: ang sariling pili ng page na binabalikan), saka ang mga standby chat (ang customer na pumalya ang
     * sagot ay sinasagot nang isang beses sa bagong daan). Walang Botcake token at walang kabilang gateway: hindi lumilipat,
     * isang "cannot switch" event kada oras.
     */
    public function switch(string $page, string $condition, string $error, array $evidence = [], array $fields = [], ?string $gateway = null): void
    {
        $hash = sha1($this->settings->pageKey($page));
        $lock = Cache::lock('forbeast-watch:switch:' . $hash, 60);
        if (!$lock->get()) return;

        try {
            if (ChatbotProvider::name($page) !== ChatbotProvider::GATEWAY) return;
            // Ang gateway na aktibo ngayon, mula sa table (hindi sa memo): ang palya ng gateway na naiwan na ng ibang worker
            // ay hindi naglilipat ulit ng page mula sa bagong gateway.
            $from = $this->activeNow($page);
            if ($gateway !== null && $gateway !== $from) return;
            if ($this->heldBeforeSwitch($page, $from, $condition, $error)) return;
            $chosen = $this->chosen($page, $from);
            // Spec 324: send_failures (Meta refuses the gateway's app) goes to Botcake, which routes around that app.
            $to = in_array($condition, ['inbound', GatewayFailover::CONDITION], true) ? null : $this->target($page, $from);
            if ($to !== null) {
                DB::transaction(function () use ($page, $condition, $error, $fields, $from, $to, $chosen) {
                    $this->settings->set($page, ChatbotFields::PROVIDER, Gateways::KEY, $to, false, null, true);
                    $this->event($page, self::SWITCHED, $to, $condition, $error, ['from' => $from, 'gateway' => $from, 'chosen' => $chosen] + $fields);
                });
            } else {
                if (trim((string) $this->settings->get($page, 'botcake', 'token')) === '') {
                    if (Cache::add('forbeast-watch:cannot:' . $hash, 1, self::CANNOT_TTL)) $this->record($page, self::CANNOT, null, $condition, $error);
                    return;
                }
                DB::transaction(function () use ($page, $condition, $error, $fields, $from, $chosen) {
                    $this->settings->set($page, ChatbotFields::PROVIDER, 'provider', ChatbotProvider::BOTCAKE);
                    $this->event($page, self::SWITCHED, ChatbotProvider::BOTCAKE, $condition, $error, ['gateway' => $from, 'chosen' => $chosen] + $fields);
                });
            }
            // Ang ebidensya ng lipat (bilang at ID lang; ang error ay HTTP at Meta code lang, walang text ng mensahe).
            Log::warning('forbeast watch: switched', ['page' => $page, 'condition' => $condition, 'error' => $error, 'from' => $from, 'to' => $to ?? ChatbotProvider::BOTCAKE] + $evidence);
            // Ang maayos na health bago ang lipat ay hindi binibilang sa balik: nagsisimula ang bilang pagkatapos nito.
            $this->reset($page, $from, 'fails', 'no_answer', 'health', 'healthy', 'recheck');
            Cache::forget('forbeast-watch:cannot:' . $hash);
            $this->runStandby($page);
            // Lipat sa kabilang gateway: ang customer na pumalya ang sagot (walang standby na kopya, hal. walang Botcake ang
            // page) ay sinasagot nang isang beses sa bagong gateway; ang naitala pa lang ay sa susunod na minuto (rerunAfterSwitch).
            if ($to !== null) $this->rerunFailed($page, now());
        } finally {
            $lock->release();
        }
    }

    /** Ang aktibong gateway ng page ayon sa table ngayon (walang cache), gaya ng Gateways::active. */
    private function activeNow(string $page): string
    {
        $g = $this->settings->pageQuery($page)->where('provider', ChatbotFields::PROVIDER)->where('key', Gateways::KEY)->where('active', true)
            ->orderByDesc('id')->first();
        $g = $g !== null ? trim((string) $g->plainValue()) : '';

        return Gateways::valid($g) && Gateways::setUp($g) ? $g : Gateways::default();
    }

    /**
     * Ang kabilang gateway na malilipatan ng page mula $from, o null: naka-set up, gumagana ang token ng page doon, at maayos
     * ang huling health. Ang gateway na iniwan ng bantay sa huling back_minutes ay kailangan ng buong back_minutes na
     * sunod-sunod na maayos: ang health check ay hindi nakakakita ng palyang padala, kaya walang palipat-lipat sa dalawang
     * gateway na parehong pumapalya (ang Botcake ang sasalo).
     */
    private function target(string $page, string $from): ?string
    {
        $to = Gateways::other($from);
        if (!Gateways::setUp($to) || !app(ForbeastPageSetup::class)->on($to)->ready($page) || !$this->healthy($page, $to)) return null;
        $since = now()->subMinutes(self::limit('back_minutes'));
        $left = $this->settings->pageQuery($page)->where('provider', ChatbotFields::PROVIDER)->where('key', self::KEY)->where('created_at', '>=', $since)
            ->get()->contains(function ($s) use ($to) {
                $e = json_decode((string) $s->plainValue(), true);
                return is_array($e) && ($e['result'] ?? null) === self::SWITCHED && ($e['gateway'] ?? null) === $to;
            });
        $streak = Cache::get($this->counter($page, 'healthy', $to));

        return !$left || (is_array($streak) && (int) $streak['since'] <= $since->getTimestamp()) ? $to : null;
    }

    /**
     * Kada minuto (chatbot:forbeast-watch), sa loob ng standby_minutes mula sa huling lipat sa kabilang gateway: ang
     * pumalyang sagot na naitala pagkatapos ng lipat (hal. ang padalang nagpalipat) ay sinasagot din nang isang beses.
     */
    public function rerunAfterSwitch(string $page): void
    {
        $event = $this->settings->pageQuery($page)->where('provider', ChatbotFields::PROVIDER)->where('key', self::KEY)
            ->where('created_at', '>=', now()->subMinutes(self::limit('standby_minutes')))->orderByDesc('id')->get()
            ->first(function ($s) {
                $e = json_decode((string) $s->plainValue(), true);
                return is_array($e) && ($e['result'] ?? null) === self::SWITCHED && Gateways::valid($e['to'] ?? null);
            });
        if ($event === null || $event->created_at === null) return;
        $lock = Cache::lock('forbeast-watch:switch:' . sha1($this->settings->pageKey($page)), 60);
        if (!$lock->get()) return;
        try {
            $this->rerunFailed($page, $event->created_at);
        } finally {
            $lock->release();
        }
    }

    /**
     * Ang mga chat mula sa gateway na dumating hanggang $until (sa huling standby_minutes) na pumalya ang sagot (may failed
     * na send, walang naipadalang sagot sa customer mula noon): ang huli kada customer ay tumatakbo ulit nang isang beses
     * (bagong chat, may tanda ang dati). Hindi ang customer na may mas bagong chat (bagong mensahe, o ang kopya ng standby
     * na pinatakbo na: iyon ang sasagot), may naghihintay pang AI o padala, o hindi pa naaabot ng runner.
     */
    private function rerunFailed(string $page, \Carbon\CarbonInterface $until): void
    {
        $pageId = trim((string) $this->settings->get($page, 'botcake', 'page_id'));
        if (!ctype_digit($pageId)) return;
        $chats = BotcakeChat::where('page_id', $pageId)->where('received_at', '>=', now()->subMinutes(self::limit('standby_minutes')))
            ->where('received_at', '<=', $until)->orderBy('id')->get()
            ->filter(fn ($c) => !self::standby($c) && ($c->payload['source'] ?? null) === 'gateway' && empty($c->payload[self::RERUN]) && ctype_digit((string) $c->psid));
        if ($chats->isEmpty()) return;
        $failed = ChatbotReply::whereIn('chat_id', $chats->pluck('id'))->where('kind', 'send')->where('status', 'failed')->pluck('chat_id')->flip();
        foreach ($chats->filter(fn ($c) => isset($failed[$c->id]))->groupBy(fn ($c) => (string) $c->psid) as $psid => $list) {
            $c = $list->last();
            try {
                $fields = new CustomerFields((int) $pageId, (int) $psid);
                // Ang mas bagong pagbukas ng ad ay hindi mas bagong chat: hindi ito sinasagot.
                $skip = BotcakeChat::where('page_id', $pageId)->where('psid', (string) $psid)->where('id', '>', $c->id)->whereNull('payload->' . ChatbotInbound::AD_OPEN)->exists() ? 'newer_chat'
                    : (ChatbotReply::where('page_id', (int) $pageId)->where('psid', (int) $psid)->where('kind', 'send')->where('status', 'sent')
                        ->where('sent_at', '>=', ($c->received_at ?? now())->copy()->subSeconds(self::REPLIED_GRACE))->exists() ? 'already_answered'
                    : ((int) $fields->get(CustomerFields::LAST_CHAT) !== $c->id || ChatbotAiQueue::pending($fields) ? 'pending' : null));
                if ($skip !== null) {
                    Log::info('forbeast watch: failed reply not re-run', ['page' => $page, 'chat_id' => $c->id, 'reason' => $skip]);
                    continue;
                }
                $chat = DB::transaction(function () use ($c) {
                    $c->update(['payload' => (array) $c->payload + [self::RERUN => true]]);
                    $new = $c->replicate();
                    $new->message_id = null; // ang dati ang may mid (ang dedupe ng event ay doon)
                    $new->payload = (array) $c->payload + [self::RERUN => true];
                    $new->save();

                    return $new;
                });
                ChatbotInbound::afterStore($chat, $page);
            } catch (Throwable $e) {
                report($e);
            }
        }
    }

    /**
     * Ang sariling pili ng page (ang binabalikan): ang chosen ng huling lipat ng bantay na hindi pa binabago ng tao (kapag
     * lipat sa loob ng lipat), kung hindi ay ang gateway na iniiwan ngayon.
     */
    private function chosen(string $page, string $current): string
    {
        [$event, $e] = $this->lastSwitch($page);

        return $event !== null && Gateways::valid($e['chosen'] ?? null) ? $e['chosen'] : $current;
    }

    /**
     * Ang huling lipat ng bantay na kusang ibinabalik at walang nagpalit ng provider o gateway pagkatapos nito (laging panalo
     * ang tao). @return array{0: ?PageSetting, 1: array}
     */
    private function lastSwitch(string $page): array
    {
        $rows = fn (string $key) => $this->settings->pageQuery($page)->where('provider', ChatbotFields::PROVIDER)->where('key', $key);
        // Ang send lag alarm (ForbeastSendHealth) ay sumusulat din dito: hindi ito lipat, kaya nilalaktawan. Gayundin ang held
        // at ang hindi makalipat (habang nasa kabilang gateway ang page): hindi nito binubura ang lipat na babalikan.
        $event = $rows(self::KEY)->orderByDesc('id')->limit(20)->get()
            ->first(fn ($s) => !self::alarm($s) && !in_array(json_decode((string) $s->plainValue(), true)['result'] ?? null, [self::HELD, self::CANNOT], true));
        if ($event === null || !self::returnable($event)) return [null, []];
        foreach (['provider', Gateways::KEY] as $key) {
            $row = $rows($key)->where('active', true)->orderByDesc('id')->first(['id']);
            if ($row !== null && $row->id > $event->id) return [null, []];
        }

        return [$event, (array) json_decode((string) $event->plainValue(), true)];
    }

    /**
     * Ang balik sa sariling pili ng page (ang chosen) ng page na inilipat ng bantay (mayGoBack): mula sa Botcake, o mula sa
     * kabilang gateway. Ang health check ng chosen, at kapag back_minutes na itong sunod-sunod na maayos (konektado,
     * makapagpadala, inbound_lag_seconds < lag_seconds o wala), ibinabalik gaya ng lipat (PageSettings::set ng provider at
     * ng gateway, may event "switched_back" at ang ebidensya). Sa scheduled command lang.
     */
    public function switchBack(string $page): void
    {
        // Ang health ay sinusukat kahit nasa puwang pa ng huling balik (back_gap_minutes): ang puwang ay sa mismong balik lang.
        $chosen = $this->mayGoBack($page, false);
        if ($chosen === null) return;
        $this->health($page, $chosen);
        $streak = Cache::get($this->counter($page, 'healthy', $chosen));
        if (!is_array($streak) || (int) $streak['since'] > now()->getTimestamp() - self::limit('back_minutes') * 60) return;

        $lock = Cache::lock('forbeast-watch:switch:' . sha1($this->settings->pageKey($page)), 60);
        if (!$lock->get()) return;
        try {
            if ($this->mayGoBack($page) !== $chosen) return;
            $healthy = intdiv(now()->getTimestamp() - (int) $streak['since'], 60);
            $lag = Cache::get($this->counter($page, 'lag', $chosen));
            $onBotcake = ChatbotProvider::name($page) === ChatbotProvider::BOTCAKE;
            $from = $onBotcake ? ChatbotProvider::BOTCAKE : Gateways::active($page);
            DB::transaction(function () use ($page, $healthy, $lag, $chosen, $onBotcake, $from) {
                if (Gateways::active($page) !== $chosen) $this->settings->set($page, ChatbotFields::PROVIDER, Gateways::KEY, $chosen, false, null, true);
                if ($onBotcake) $this->settings->set($page, ChatbotFields::PROVIDER, 'provider', ChatbotProvider::GATEWAY);
                $this->event($page, self::SWITCHED_BACK, $onBotcake ? ChatbotProvider::GATEWAY : $chosen, 'healthy', 'back on ' . Gateways::label($chosen) . ' after ' . $healthy . ' min healthy',
                    ['from' => $from, 'gateway' => $chosen, 'healthy_minutes' => $healthy] + ($lag !== null ? ['forbeast_lag' => (int) $lag] : []));
            });
            Log::warning('forbeast watch: switched back', ['page' => $page, 'gateway' => $chosen, 'healthy_minutes' => $healthy, 'forbeast_lag' => $lag]);
            $this->reset($page, $chosen, 'fails', 'no_answer', 'health', 'healthy');
        } finally {
            $lock->release();
        }
    }

    /**
     * Spec 324: the failover's way back (GatewayFailover: probes sent, or Botcake failing while the last probe was sent):
     * the page on Botcake goes to gateway $gw, like switchBack (provider and gateway rows, a "switched_back" event with the
     * evidence in $fields), under the switch lock. Never a page with an active known block. true = moved.
     */
    public function moveBack(string $page, string $gw, string $condition, string $error, array $fields = []): bool
    {
        $lock = Cache::lock('forbeast-watch:switch:' . sha1($this->settings->pageKey($page)), 60);
        if (!$lock->get()) return false;
        try {
            if (ChatbotProvider::name($page) !== ChatbotProvider::BOTCAKE || !Gateways::valid($gw) || !Gateways::setUp($gw)) return false;
            if (app(GatewayFailover::class)->blocked(trim((string) $this->settings->get($page, 'botcake', 'page_id')))) return false;
            DB::transaction(function () use ($page, $gw, $condition, $error, $fields) {
                if (Gateways::active($page) !== $gw) $this->settings->set($page, ChatbotFields::PROVIDER, Gateways::KEY, $gw, false, null, true);
                $this->settings->set($page, ChatbotFields::PROVIDER, 'provider', ChatbotProvider::GATEWAY);
                $this->event($page, self::SWITCHED_BACK, ChatbotProvider::GATEWAY, $condition, $error, ['from' => ChatbotProvider::BOTCAKE, 'gateway' => $gw] + $fields);
            });
            Log::warning('forbeast watch: switched back', ['page' => $page, 'gateway' => $gw, 'condition' => $condition]);
            $this->reset($page, $gw, 'fails', 'no_answer', 'health', 'healthy');

            return true;
        } finally {
            $lock->release();
        }
    }

    /**
     * Ang event ay lipat ng bantay na kusang ibinabalik (inbound, padala o health; papuntang Botcake o sa kabilang gateway).
     */
    public static function returnable(PageSetting $event): bool
    {
        $e = json_decode((string) $event->plainValue(), true);

        return is_array($e) && ($e['result'] ?? null) === self::SWITCHED && (($e['to'] ?? null) === ChatbotProvider::BOTCAKE || Gateways::valid($e['to'] ?? null))
            && in_array($e['condition'] ?? null, self::BACK_CONDITIONS, true);
    }

    /** Ang event ay alarm o recovered ng send lag (ForbeastSendHealth), hindi lipat. */
    public static function alarm(PageSetting $event): bool
    {
        $result = json_decode((string) $event->plainValue(), true)['result'] ?? null;

        return in_array($result, [ForbeastSendHealth::ALARM, ForbeastSendHealth::RECOVERED], true);
    }

    /**
     * Ang gateway na mababalikan (ang chosen), o null: ang huling event ay lipat na kusang ibinabalik at walang nagpalit ng
     * provider o gateway pagkatapos nito (laging panalo ang tao), wala pa ang page sa chosen (nasa Botcake, o nasa kabilang
     * gateway), naka-set up ang chosen at handa ang token ng page doon, at ($gap) walang balik sa huling back_gap_minutes.
     * Ang lumang event (walang chosen) ay ang aktibong gateway ng page.
     */
    private function mayGoBack(string $page, bool $gap = true): ?string
    {
        [$event, $e] = $this->lastSwitch($page);
        if ($event === null) return null;
        $chosen = Gateways::valid($e['chosen'] ?? null) ? $e['chosen'] : Gateways::active($page);
        if (ChatbotProvider::name($page) === ChatbotProvider::GATEWAY && Gateways::active($page) === $chosen) return null;
        if (!Gateways::setUp($chosen) || !app(ForbeastPageSetup::class)->on($chosen)->ready($page)) return null;
        // Spec 324: a page that Botcake says Meta restricts (a known block) stays where it is until the block ends.
        if (GatewayFailover::on() && app(GatewayFailover::class)->blocked(trim((string) $this->settings->get($page, 'botcake', 'page_id')))) return null;
        $rows = $this->settings->pageQuery($page)->where('provider', ChatbotFields::PROVIDER)->where('key', self::KEY);

        return !$gap || !$rows->where('created_at', '>=', now()->subMinutes(self::limit('back_gap_minutes')))->get()
            ->contains(fn ($s) => (json_decode((string) $s->plainValue(), true)['result'] ?? null) === self::SWITCHED_BACK) ? $chosen : null;
    }

    /** Ang sunod-sunod na maayos na health ng page sa gateway: since = ang unang maayos; nagsisimula ulit kapag pumalya o may puwang. */
    private function streak(string $page, bool $ok, string $gateway = Gateways::FORBEAST): void
    {
        $key = $this->counter($page, 'healthy', $gateway);
        if (!$ok) {
            Cache::forget($key);
            return;
        }
        $now = now()->getTimestamp();
        $s = Cache::get($key);
        $since = is_array($s) && (int) ($s['last'] ?? 0) >= $now - self::STREAK_GAP ? (int) $s['since'] : $now;
        Cache::put($key, ['since' => $since, 'last' => $now], self::COUNT_TTL);
    }

    /**
     * Ang note sa /chatbot/pages: ang huling event ay mas bago sa provider row (walang lumipat nang mano-mano pagkatapos).
     * Lipat: habang nasa Botcake ang page. Held at balik: habang nasa Forbeast, sa huling NOTE_HOURS.
     * @return array{at: string, reason: string, label: string}|null
     */
    public static function note(?PageSetting $event, ?PageSetting $provider, string $current = ChatbotProvider::BOTCAKE, ?PageSetting $gateway = null): ?array
    {
        if ($event === null || ($provider !== null && $provider->id > $event->id)) return null;
        $e = json_decode((string) $event->plainValue(), true);
        if (!is_array($e)) return null;
        $recent = $current === ChatbotProvider::GATEWAY && $event->created_at?->gte(now()->subHours(self::NOTE_HOURS));
        // Ang lipat sa kabilang gateway: habang nasa gateway ang page at walang nagpalit ng gateway pagkatapos.
        $toGateway = Gateways::valid($e['to'] ?? null);
        $label = match ($e['result'] ?? null) {
            self::SWITCHED => $toGateway
                ? ($current === ChatbotProvider::GATEWAY && ($gateway === null || $gateway->id <= $event->id) ? 'Auto-switched to ' . Gateways::label($e['to']) : null)
                : ($current === ChatbotProvider::BOTCAKE ? 'Auto-switched' : null),
            self::HELD => $recent ? 'Held on Forbeast' : null,
            self::SWITCHED_BACK => $recent ? 'Back on ' . Gateways::label($e['gateway'] ?? null) : null,
            default => null,
        };
        if ($label === null) return null;

        return ['at' => (string) $event->created_at?->timezone('Asia/Manila')->format('Y-m-d H:i'), 'reason' => self::reason($e), 'label' => $label];
    }

    /**
     * Ang dahilan bilang text: ang kondisyon at ang huling error; ang held at ang balik ay ang error lang (buo na ang dahilan).
     * Ang lipat mula sa ibang gateway ay may pangalan nito sa halip na Forbeast.
     */
    public static function reason(array $e): string
    {
        if (in_array($e['result'] ?? null, [self::HELD, self::SWITCHED_BACK, self::MOVED], true)) return (string) ($e['error'] ?? '');
        // Ang natapos na hold ng walang sagot: buo na rin ang dahilan (ang recovered ng send lag ay may kondisyon pa rin).
        if (($e['result'] ?? null) === self::RECOVERED && ($e['condition'] ?? null) === 'no_answer') return (string) ($e['error'] ?? '');
        $label = self::REASONS[$e['condition'] ?? ''] ?? (string) ($e['condition'] ?? '');
        $gw = $e['gateway'] ?? null;
        if (Gateways::valid($gw) && $gw !== Gateways::FORBEAST) $label = str_replace('Forbeast', Gateways::label($gw), $label);

        return $label . (($e['error'] ?? '') !== '' ? ': ' . $e['error'] : '');
    }

    /** Ang kopya ng Botcake: standby, at (kung $answered) ang standby na nasagot na (FROM_STANDBY). */
    private static function copy(BotcakeChat $chat, bool $answered): bool
    {
        return self::standby($chat) || ($answered && !empty($chat->payload[self::FROM_STANDBY]));
    }

    /** Ang chat ng Botcake na iniimbak lang habang nasa Forbeast ang page (walang takbo). */
    public static function standby(BotcakeChat $chat): bool
    {
        return !empty($chat->payload['_standby']);
    }

    /**
     * Ang kopya ng parehong mensahe sa kabila: ang chat ng Forbeast ng isang standby, o ang standby ng isang chat ng
     * Forbeast, ayon sa pairs() (parehong mid, o parehong customer at kindOf sa loob ng TWIN_MINUTES, isa-sa-isa).
     */
    private static function twin(BotcakeChat $chat, bool $wantStandby): ?BotcakeChat
    {
        $at = $chat->received_at ?? now();
        // Ang mga chat ng customer sa paligid (doble ng TWIN_MINUTES), para tama ang isa-sa-isang pagpares sa magkakasunod na kopya.
        $group = BotcakeChat::where('page_id', $chat->page_id)->where('psid', $chat->psid)
            ->whereBetween('received_at', [$at->copy()->subMinutes(2 * self::TWIN_MINUTES), $at->copy()->addMinutes(2 * self::TWIN_MINUTES)])
            ->orderBy('id')->get();
        if (!$group->contains('id', $chat->id)) $group->push($chat);
        $id = self::pairs($group)[$chat->id] ?? null;
        $twin = $id !== null ? $group->firstWhere('id', $id) : null;

        return $twin !== null && self::standby($twin) === $wantStandby ? $twin : null;
    }

    /**
     * Naipadala ang sagot ng Forbeast sa chat na ito: ang standby na kopya nito (kung mayroon) ay hindi na kailangan. Habang
     * walang naipadalang sagot, naiiwan ang standby para masagot ito kapag lumipat sa Botcake.
     */
    public function answered(int $chatId): void
    {
        $chat = BotcakeChat::find($chatId);
        if ($chat === null || self::standby($chat) || ($chat->payload['source'] ?? null) !== 'gateway' || !empty($chat->payload[self::TWIN_USED])) return;
        $twin = self::twin($chat, true);
        if ($twin === null) return;
        // Isang standby lang kada chat ng Forbeast: may tanda ang chat, para ang susunod na send ng parehong flow ay hindi
        // magbura ng standby ng ibang mensahe (hal. ang pangalawang voice note na hindi natanggap ng Forbeast).
        DB::transaction(function () use ($chat, $twin) {
            $chat->update(['payload' => (array) $chat->payload + [self::TWIN_USED => true]]);
            $twin->delete();
        });
    }

    /**
     * Binubura ang standby na mas luma sa standby_minutes + 5 (ang lipat ay hindi na ito kukuha): ang kopya ng chat na
     * walang naipadalang sagot (hal. wait step) ay hindi mananatili habambuhay. Spec 368b: once per company on this server,
     * each reading its own pages only (one run without a page clause with one company). @return int ilang row ang nabura
     */
    public function prune(): int
    {
        if (!Schema::hasTable('botcake_chats')) return 0;

        // Sa isang araw lang ang saklaw (index ng received_at), at burahin ayon sa id: tumatakbo ito kada minuto, kaya hindi
        // dapat mag-scan at mag-lock ng 90 araw ng table. Ang mas luma pa ay kukunin ng 90-araw na prune (BotcakeChat::prune).
        $cutoff = now()->subMinutes(self::limit('standby_minutes') + 5);
        $deleted = 0;
        foreach (Company::served() as $co) {
            $deleted += Company::as($co, function () use ($cutoff, $co) {
                // A standby row without a page id is the default company's (as a page without a company row).
                $foreign = Company::isDefault($co) ? Company::foreignPageIds($co) : null;
                $q = $foreign === null ? Company::scope(BotcakeChat::query(), 'page_id', $co, 'id')
                    : BotcakeChat::query()->when($foreign !== [], fn ($w) => $w->where(fn ($x) => $x->whereNotIn('page_id', $foreign)->orWhereNull('page_id')));
                $ids = $q->whereNotNull('payload->_standby')->where('received_at', '<', $cutoff)
                    ->where('received_at', '>=', $cutoff->copy()->subDay())->pluck('id');

                return $ids->isEmpty() ? 0 : BotcakeChat::whereIn('id', $ids)->delete();
            });
        }

        return $deleted;
    }

    /**
     * Ang mga standby chat ng huling ilang minuto, luma muna. Tumatakbo lang kapag walang naipadalang sagot ng bot sa
     * customer na iyon sa page mula sa pagdating nito (bawas REPLIED_GRACE segundo): kung mayroon, dobleng sagot. Ang
     * kopya sa Forbeast na pumalya ang sagot ay sinasagot dito.
     * Ang nilaktawan ay nasa log (id at dahilan lang). Ang tumatakbo: bagong chat (para sa takbo ayon sa id), at ang
     * standby ay tinatanggal, kaya isang beses lang.
     */
    /** @return array<int, string> ang mga customer (PSID) na pinatakbo */
    private function runStandby(string $page): array
    {
        $pageId = trim((string) $this->settings->get($page, 'botcake', 'page_id'));
        if ($pageId === '') return [];
        $chats = BotcakeChat::where('page_id', $pageId)->where('received_at', '>=', now()->subMinutes(self::limit('standby_minutes')))
            ->orderBy('id')->get()->filter(fn ($c) => self::standby($c))->values();

        return $this->runChats($page, $pageId, $chats);
    }

    /**
     * Ang pagpapatakbo ng mga standby chat (luma muna), ayon sa mga patakaran ng runStandby.
     * @return array<int, string> ang mga customer (PSID) na pinatakbo
     */
    private function runChats(string $page, string $pageId, \Illuminate\Support\Collection $chats): array
    {
        $ran = [];
        foreach ($chats as $c) {
            try {
                // Ang kopya sa Forbeast lang ay hindi dahilan: kung pumalya ang sagot doon, ang Botcake ang sasagot. Pero kapag
                // tumatakbo pa ang takbo ng kopyang iyon (hindi pa naaabot ng runner, o may AI o padalang hinihintay), iyon
                // ang sasagot (sa Botcake na, dahil ang daan ay pinipili sa padala): dobleng sagot kapag pinatakbo pa ito.
                $skip = ChatbotReply::where('page_id', (int) $pageId)->where('psid', (int) $c->psid)->where('kind', 'send')->where('status', 'sent')
                    ->where('sent_at', '>=', ($c->received_at ?? now())->copy()->subSeconds(self::REPLIED_GRACE))->exists() ? 'already_answered' : null;
                if ($skip === null && ($twin = self::twin($c, false)) !== null && ctype_digit((string) $c->psid)) {
                    $fields = new CustomerFields((int) $pageId, (int) $c->psid);
                    if ($twin->id > (int) $fields->get(CustomerFields::LAST_CHAT) || ChatbotAiQueue::pending($fields)) $skip = 'forbeast_pending';
                }
                if ($skip !== null) {
                    Log::info('forbeast watch: standby skipped', ['page' => $page, 'chat_id' => $c->id, 'reason' => $skip]);
                    continue;
                }
                $chat = DB::transaction(function () use ($c) {
                    $new = $c->replicate();
                    $payload = (array) $c->payload;
                    unset($payload['_standby']);
                    $payload[self::FROM_STANDBY] = true;
                    $new->payload = $payload;
                    $new->save();
                    $c->delete();

                    return $new;
                });
                $ran[] = (string) $c->psid;
                ChatbotInbound::afterStore($chat, $page);
            } catch (Throwable $e) {
                report($e);
            }
        }

        return array_values(array_unique($ran));
    }

    private function record(string $page, string $result, ?string $to, string $condition, string $error): void
    {
        $this->event($page, $result, $to, $condition, $error);
    }

    /** Isang event row sa chatbot.auto_switch ng page (ang feed ng owner); $extra: dagdag na field (hal. pages ng send lag alarm) o ibang "from". */
    public function event(string $page, string $result, ?string $to, string $condition, string $error, array $extra = []): void
    {
        $this->settings->set($page, ChatbotFields::PROVIDER, self::KEY, json_encode(array_replace([
            'result' => $result, 'from' => ChatbotProvider::GATEWAY, 'to' => $to, 'condition' => $condition,
            'error' => mb_substr(trim($error), 0, 200), 'at' => now()->toIso8601String(),
        ], $extra), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), false, null, true);
    }

    /**
     * Ang code at subcode ng error ng Meta sa sagot ng Forbeast: sa error / meta / meta_error, o ang "#123" sa mensahe.
     * @return array{0: ?int, 1: ?int}
     */
    public static function metaCode(mixed $body): array
    {
        if (!is_array($body)) return [null, null];
        $int = fn ($v) => is_int($v) || (is_string($v) && ctype_digit($v)) ? (int) $v : null;
        $code = $sub = null;
        foreach (['error', 'meta', 'meta_error', 'error.meta', null] as $root) {
            $node = $root === null ? $body : data_get($body, $root);
            if (!is_array($node)) continue;
            $code ??= $int($node['code'] ?? null);
            $sub ??= $int($node['error_subcode'] ?? null);
        }
        if ($code === null && preg_match('/#(\d{1,7})\b/', \App\Services\BotcakeClient::messageText($body), $m)) $code = (int) $m[1];

        return [$code, $sub];
    }

    /**
     * Ang dahilan ng error ng Meta: 'restricted' (#10 na pinagbawalan ang page, RESTRICTED_SUBCODES), 'customer'
     * (CUSTOMER_CODES o CUSTOMER_SUBCODES, kahit walang code), 'connection' (CONNECTION_CODES), 'unknown' (ibang code), o
     * null kapag walang code. Ang restriction muna, dahil code 10 din ito na kung hindi ay mabibilang na sa customer.
     */
    public static function cause(?int $code, ?int $sub): ?string
    {
        if ($code === 10 && in_array($sub, self::RESTRICTED_SUBCODES, true)) return 'restricted';
        if (in_array($code, self::CUSTOMER_CODES, true) || in_array($sub, self::CUSTOMER_SUBCODES, true)) return 'customer';
        if ($code === null) return null;

        return in_array($code, self::CONNECTION_CODES, true) ? 'connection' : 'unknown';
    }

    private static function limit(string $key): int
    {
        return max(1, (int) config('services.gateway.auto_switch.' . $key));
    }

    private function bump(string $page, string $gateway, string $what): int
    {
        $key = $this->counter($page, $what, $gateway);
        Cache::add($key, 0, self::COUNT_TTL);

        return (int) Cache::increment($key);
    }

    /** Ang minutong bilang ng window ng hindi kilalang code (add muna, para may TTL ang key sa lahat ng cache store). */
    private function bumpKey(string $key): void
    {
        Cache::add($key, 0, self::UNKNOWN_BUCKET_TTL);
        Cache::increment($key);
    }

    private function reset(string $page, string $gateway, string ...$what): void
    {
        foreach ($what as $w) {
            Cache::forget($this->counter($page, $w, $gateway));
            // The strike window and the first strike's time belong to the no-answer count (spec 273).
            if ($w === 'no_answer') foreach (['no_answer_burst', 'no_answer_since'] as $x) Cache::forget($this->counter($page, $x, $gateway));
        }
    }

    /**
     * Spec 273: true when this no-answer failure starts a new strike, false when it lands within burst_window_seconds of
     * the strike before (the same stuck connection). Cache::add is atomic, so workers failing in the same second agree.
     * The first strike's time is kept for no_answer_min_seconds. A window of 0 makes every failure a strike (the old way).
     */
    private function newStrike(string $page, string $gw): bool
    {
        $window = (int) config('services.gateway.auto_switch.burst_window_seconds');
        if ($window > 0 && !Cache::add($this->counter($page, 'no_answer_burst', $gw), 1, $window)) return false;
        Cache::add($this->counter($page, 'no_answer_since', $gw), now()->getTimestamp(), self::COUNT_TTL);

        return true;
    }

    /**
     * Spec 273: every Botcake send result (BotcakeOutbox::outcome) is counted per minute, all sends and those with no HTTP
     * answer, so the watcher can tell a gateway failure from our own server losing the network (serverSide).
     */
    public static function botcakeSend(int $http): void
    {
        $minute = intdiv(now()->getTimestamp(), 60);
        foreach ($http === 0 ? ['t', 'n'] : ['t'] as $w) {
            $key = 'forbeast-watch:botcake-sends:' . $w . ':' . $minute;
            Cache::add($key, 0, self::SERVER_BUCKET_TTL);
            Cache::increment($key);
        }
    }

    /**
     * Spec 273: why our own server's network looks down, or null. Botcake sends without an HTTP answer in the last
     * server_side_minutes (at least server_side_min, or server_side_pct % of the Botcake sends), else one probe GET to
     * server_probe_url; any HTTP answer there means the network works. The probe's verdict is kept PROBE_TTL seconds so a
     * run of failing sends does not wait on the probe each time.
     */
    public function serverSide(): ?string
    {
        $c = (array) config('services.gateway.auto_switch');
        $minutes = max(1, (int) ($c['server_side_minutes'] ?? 2));
        $minute = intdiv(now()->getTimestamp(), 60);
        $total = $none = 0;
        for ($m = $minute - $minutes + 1; $m <= $minute; $m++) {
            $total += (int) Cache::get('forbeast-watch:botcake-sends:t:' . $m, 0);
            $none += (int) Cache::get('forbeast-watch:botcake-sends:n:' . $m, 0);
        }
        $pct = (int) ($c['server_side_pct'] ?? 0);
        if ($none > 0 && ($none >= self::limit('server_side_min') || ($pct > 0 && $none * 100 >= $pct * $total))) {
            return 'Botcake: ' . $none . ' of ' . $total . ' sends got no answer in ' . $minutes . ' min';
        }
        $url = trim((string) ($c['server_probe_url'] ?? ''));
        if ($url === '') return null;
        $host = parse_url($url, PHP_URL_HOST) ?: $url;
        $verdict = Cache::get(self::PROBE);
        if ($verdict === null) {
            try {
                Http::withOptions(Gateways::httpOptions())->connectTimeout(max(1, (int) ($c['server_probe_connect_seconds'] ?? 5)))
                    ->timeout(max(1, (int) ($c['server_probe_timeout_seconds'] ?? 8)))->get($url);
                $verdict = 'ok';
            } catch (Throwable) {
                $verdict = 'down';
            }
            Cache::put(self::PROBE, $verdict, self::PROBE_TTL);
        }

        return $verdict === 'down' ? $host . ' did not answer either' : null;
    }

    /**
     * Spec 273: the checks right before a switch away from the gateway on no_answer, failed_sends or health. Our own
     * server's network is down (serverSide): no switch, the problem is ours. A no_answer switch also takes one live look at
     * the gateway (the same GET as health()); when it answers now, the strikes start over. Either way a "held" event with
     * its reason (the server-side one at most once per HELD_TTL per page, as it repeats on every failing send).
     */
    private function heldBeforeSwitch(string $page, string $gw, string $condition, string $error): bool
    {
        if (!in_array($condition, ['no_answer', 'failed_sends', 'health'], true)) return false;
        $l = Gateways::label($gw);
        if (($why = $this->serverSide()) !== null) {
            Log::warning('forbeast watch: held, server-side network problem', ['page' => $page, 'gateway' => $gw, 'condition' => $condition, 'why' => $why]);
            if (Cache::add('forbeast-watch:held-server:' . sha1($this->settings->pageKey($page)), 1, self::HELD_TTL)) {
                $this->event($page, self::HELD, null, $condition, 'Held: server-side network problem (' . $why . '); stayed on ' . $l . ' (' . $error . ')',
                    ['gateway' => $gw, 'held' => 'server_side']);
            }

            return true;
        }
        // A gateway whose page GET answers while its sends stall would otherwise never be left: the live look holds a page
        // at most recheck_max_holds times until a send gets through (0 = no live look).
        $max = (int) config('services.gateway.auto_switch.recheck_max_holds');
        if ($condition !== 'no_answer' || $max <= 0 || (int) Cache::get($this->counter($page, 'recheck', $gw), 0) >= $max) return false;
        [$possible, $res] = $this->pageCheck($page, $gw);
        if (!$possible || $res === null || !$res->successful() || $res->json('connected') === false || $res->json('can_send') === false) return false;
        $this->bump($page, $gw, 'recheck');
        $this->reset($page, $gw, 'no_answer', 'fails');
        Log::warning('forbeast watch: held, gateway answered on re-check', ['page' => $page, 'gateway' => $gw]);
        $this->event($page, self::HELD, null, $condition, 'Held: ' . $l . ' answered on re-check; stayed on ' . $l . ' (' . $error . ')', ['gateway' => $gw, 'held' => 'recheck']);

        return true;
    }

    /** Ang bilang ng page sa isang gateway (ang sa forbeast ay ang dating susi, walang pangalan ng gateway). */
    private function counter(string $page, string $what, string $gateway = Gateways::FORBEAST): string
    {
        return 'forbeast-watch:' . $what . ':' . ($gateway === Gateways::FORBEAST ? '' : $gateway . ':') . sha1($this->settings->pageKey($page));
    }
}
