<?php

namespace App\Services\Chatbot;

use App\Models\ChatbotReply;
use App\Services\BotcakeChatGuard;
use App\Support\Company;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * /chatbot/speed: gaano kabilis sumagot ang bot kada oras (00–23 Manila) sa isang araw. Ang sukat: mula sa oras ng
 * mensahe ng customer (received_at ng chat) hanggang sa unang padala ng bot sa parehong customer (page + PSID) pagkatapos
 * nito na talagang naipadala: ang oras ng Meta mula sa send_status (confirmed_at) kapag mayroon, kung wala ay ang sent_at
 * ng talaan (binibilang bilang "unconfirmed"). Hindi ang delivered o seen: oras iyon ng telepono ng customer, hindi ng bot.
 * Dalawang query na may petsa sa index (botcake_chats.received_at at chatbot_replies.sent_at), ang pagtutugma ay sa PHP.
 * Ang dobleng tala ng isang mensahe ay isa lang; ang pumalyang padala sa parehong pagbasa ang "Not sent".
 *
 * Spec 306: ang page ay hindi na kumukuwenta (milyon-milyong row ang isang araw; 7–27 s, minsan 60 s). Ang
 * chatbot:speed-warm (warmDefault) ang bumubuo ng buong araw sa isang basa (buildDay): bawat chat at padala ay idinadagdag
 * sa bilang ng lahat, ng page nito at ng bot nito, kaya sabay ang numero ng bawat filter (page, bot, page + bot), gaya ng
 * dating kuwenta kada filter. Ngayon bawat takbo, kahapon bawat 20 minuto hanggang tapos ito, ang araw bago kahapon isang
 * beses, at ang araw na hiniling ng page (wanted). Ang page ay nagbabasa lang ng cache (stored); kapag wala pa ang araw o
 * ang naunang araw nito: "computing" (idinadagdag sa wanted), hindi kinukuwenta rito. Bawat entry ay may built_at ("as of"
 * sa screen). Ang Sequences ay sariling cache at endpoint (sequencesOutput), gaya ng dati.
 *
 * Spec 368b: every read keeps the current company's pages (Company::scope on page_id; no clause with one company), the
 * stored days are per company (key(): today's keys for the default company), and the warm builds each company's days.
 */
class ResponseSpeed
{
    /** Spec 368b: a cache key of the current company (unchanged for the default company). */
    private static function key(string $k): string
    {
        $suffix = Company::cacheSuffix();

        return $suffix === '' ? $k : (str_ends_with($k, ':') ? $k . substr($suffix, 1) . ':' : $k . $suffix);
    }

    public const TODAY_CACHE_SECONDS = 120;
    public const PAST_CACHE_SECONDS = 1800;
    /** Ang sagot na lampas dito mula sa mensahe ay hindi na sagot dito (unanswered). */
    public const MAX_WAIT_SECONDS = 86400;
    public const WITHIN = [30, 60, 300];

    /** @return array{date: string, page_id: ?string, bot: ?string} */
    public static function filters(array $q): array
    {
        $today = now()->toDateString();
        $d = is_string($q['date'] ?? null) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $q['date']) : false;
        $date = $d && $d->format('Y-m-d') === $q['date'] && $q['date'] <= $today ? $q['date'] : $today;
        $page = $q['page_id'] ?? null;
        $bot = $q['bot'] ?? null;

        return ['date' => $date, 'page_id' => is_string($page) && ctype_digit($page) && strlen($page) <= 30 ? $page : null,
            'bot' => is_string($bot) && in_array($bot, ChatbotConnections::bots(), true) ? $bot : null];
    }

    /** Ang mga chart ng page mismo; ang sa Sequences ay galing sa sariling endpoint nito (sequencesOutput). */
    private const PAGE_CHARTS = ['reply', 'ai', 'push'];
    /**
     * Ang dalawang cache: ang mga numero ng page (walang Sequences) at ang Sequences. Ang bersyon sa key ay pinapalitan
     * kapag nagbago ang hugis ng laman, para hindi mabasa ng bagong code ang lumang entry pagkatapos ng deploy.
     */
    public const PAGE_KEY = 'response-speed:v7:';
    /** Ang entry ng Sequences: {built_at, final, sequences}. */
    public const SEQUENCES_KEY = 'response-speed-seq:v3:';
    /**
     * Spec 306: ang tala ng isang nabuong araw (DAY_KEY + petsa): {built_at, final, pages, blank}. pages: ang mga page na
     * may sariling entry (PAGE_KEY + petsa:page, '' = lahat ng page; bawat isa ay [bot o '' => numero]); blank: ang numero
     * ng page na walang kahit anong data sa araw (walang sariling entry). Isinusulat pagkatapos ng mga entry.
     */
    public const DAY_KEY = 'response-speed-day:v2:';
    /** Ang mga listahan ng "Not sent" ng isang araw at page ('' = lahat): [bot o '' => listahan], kasabay ng entry ng page. */
    public const NOT_SENT_KEY = 'response-speed-not-sent:v3:';
    /** Spec 306: ang mga araw na hiniling ng page at wala pa (petsa => oras ng hiling), binubuo ng warm. */
    public const WANTED = 'response-speed:wanted:v1';
    private const WANTED_LOCK = 'response-speed:wanted-lock';
    /** Ilang hiniling na araw ang binubuo kada takbo (ang araw at ang naunang araw nito: isang page view noon), ang pinakamatanda muna. */
    public const WANTED_PER_RUN = 2;
    /** Ang hiling na hindi pa nabubuo pagkalipas nito ay tinatanggal (idadagdag ulit ng page kapag may tumitingin pa). */
    public const WANTED_MAX_AGE = 1800;
    public const WANTED_MAX = 30;
    /**
     * Spec 306: ang bilang ng sequence step kada page ng isang oras (SEQ_HOUR_KEY + simula + dulo). Ang page ay wala sa index
     * na (sequence_id, sent_at), kaya bawat step ay isang basa ng row: ang oras na sarado na nang SEQ_HOUR_SETTLE segundo
     * ay isang beses binibilang at itinatago, kaya ang takbo ng ngayon ay ang kasalukuyang oras lang ang binabasa.
     */
    public const SEQ_HOUR_KEY = 'response-speed-seq-hour:v1:';
    public const SEQ_HOUR_SETTLE = 600;
    /**
     * Spec 306: ang hangganan ng bawat SELECT ng web request ng page (session max_execution_time, segundo): cache at listahan
     * ng page lang ang binabasa nito, kaya ang lampas dito ay sagot na "too slow" agad, hindi isang worker na hawak nang isang minuto.
     */
    public const PAGE_SECONDS = 5;
    /** MySQL: ang query na pinutol ng max_execution_time (3024), o na-interrupt (1317). */
    private const TIMEOUT_CODES = [3024, 1317];
    /** Ang pinakamaraming row ng listahan na ipinapakita (ang pinakabago); ang bilang ay ang lahat. */
    public const NOT_SENT_SHOWN = 200;
    /**
     * Ang isinusulat ng pre-warm ay mas matagal kaysa sa sariling pagitan nito nang isang mabagal na takbo (ang takbo ay
     * umaabot nang ilang minuto), para hindi ito mag-expire habang tumatakbo pa ang susunod at walang naghihintay na tao.
     */
    public const WARM_GRACE_SECONDS = 900;
    /** Ang entry ng ngayon na isinulat ng warm: pinapalitan bawat takbo, kaya ilang minuto lang ang edad nito. */
    public const TODAY_WARM_SECONDS = 900;
    /** Ang kahapon ay halos hindi na nagbabago: pinapainit ulit kapag ganito na katagal ang huling init nito. */
    public const YESTERDAY_WARM_SECONDS = 1200;
    public const WARM_STAMP_KEY = 'response-speed:warmed:';
    /** The Sequences section is pre-warmed at most this often per day (and kept that long plus the grace). */
    public const SEQUENCES_WARM_SECONDS = 1800;
    public const SEQUENCES_WARM_STAMP_KEY = 'response-speed:seq-warmed:';
    /**
     * Spec 368c: with two or more companies on the server, one run of chatbot:speed-warm shares this many seconds across
     * them (it runs every 2 minutes). Each company always builds its today (and its yesterday when due); its other parts
     * wait for the next run once the time is used, and that company goes first then (WarmTurns). One company: no limit.
     */
    public const WARM_RUN_SECONDS = 90;
    public const WARM_TURN_KEY = 'response-speed:warm-turn';
    /**
     * Ang tapos nang araw (lampas na ang palugit ng sagot, o ng huling step para sa Sequences): hindi na nagbabago ang
     * numero, kaya ang default na view nito ay isang beses kinukuwenta at itinatago nang 7 araw.
     */
    public const FINAL_KEEP_SECONDS = 7 * 86400;

    /**
     * Ang mga numero ng page para sa filter, mula lang sa nabuo ng warm (stored). Kapag wala pa ang araw o ang naunang araw
     * nito (ang reference ng mga chart): {filters, computing: true, dates}, at ang mga araw na iyon ay nasa wanted.
     */
    public function output(array $q): array
    {
        $f = self::filters($q);
        $dates = self::dates($f['date']);
        $out = $this->stored($f);
        // Ang reference ng mga chart: ang naunang araw na may parehong filter, mula sa parehong pagbuo ng araw na iyon.
        $prev = $this->stored(['date' => $dates['prev']] + $f);
        if ($out === null || $prev === null) {
            $this->want(array_keys(array_filter([$f['date'] => $out === null, $dates['prev'] => $prev === null])));

            return ['filters' => $f, 'computing' => true, 'dates' => $dates];
        }

        return $out + ['dates' => $dates,
            'refused_off' => $f['page_id'] === null && $f['bot'] === null ? $this->refusedOff($f['date']) : null,
            'charts' => self::charts($out, $prev, self::PAGE_CHARTS)];
    }

    /** Ang mga petsa ng navigation ng page para sa araw na $date: ngayon, kahapon, ang naunang araw at ang kasunod (null kapag ngayon). */
    public static function dates(string $date): array
    {
        $today = now()->toDateString();
        $day = CarbonImmutable::parse($date);

        return ['today' => $today, 'yesterday' => CarbonImmutable::parse($today)->subDay()->toDateString(),
            'prev' => $day->subDay()->toDateString(), 'next' => $date < $today ? $day->addDay()->toDateString() : null];
    }

    /**
     * Ang nabuong numero ng isang araw at filter, o null kapag wala pa (o nag-expire na) ang araw. Ang page na walang
     * sariling entry ay walang data sa araw: ang blank ng araw.
     */
    public function stored(array $f): ?array
    {
        $day = Cache::get(self::key(self::DAY_KEY) . $f['date']);
        if (!is_array($day) || !is_array($day['pages'] ?? null)) return null;
        $scope = $f['page_id'] ?? '';
        if (!isset($day['pages'][$scope])) return ['filters' => $f] + $day['blank'];
        $entry = self::unsqueeze(Cache::get(self::key(self::PAGE_KEY) . $f['date'] . ':' . $scope));
        $out = is_array($entry) ? ($entry[$f['bot'] ?? ''] ?? null) : null;

        return is_array($out) ? ['filters' => $f] + $out : null;
    }

    /** Idinadagdag sa wanted ang mga araw na wala pa; ang naunang oras ng hiling ang naiiwan (pinakamatanda muna ang warm). */
    private function want(array $dates): void
    {
        if (!$dates) return;
        $this->editWanted(function (array $list) use ($dates) {
            // May hangganan ang listahan: kapag puno, hindi muna idinadagdag (idadagdag ulit ng page sa susunod na bukas).
            foreach ($dates as $d) if (!isset($list[$d]) && count($list) < self::WANTED_MAX) $list[$d] = now()->getTimestamp();

            return $list;
        });
    }

    /** @return array<string, int> petsa => oras ng hiling */
    public function wanted(): array
    {
        $list = Cache::get(self::key(self::WANTED));

        return is_array($list) ? $list : [];
    }

    /** Ang pagbago ng wanted sa ilalim ng maikling lock (sabay ang page at ang warm); kapag hindi makuha, isinusulat pa rin. */
    private function editWanted(callable $edit): void
    {
        $write = fn () => Cache::put(self::key(self::WANTED), $edit($this->wanted()), self::WANTED_MAX_AGE * 2);
        try {
            Cache::lock(self::key(self::WANTED_LOCK), 10)->block(3, $write);
        } catch (\Illuminate\Contracts\Cache\LockTimeoutException) {
            $write();
        }
    }

    /**
     * Spec 306: ang $fn na may hangganang $seconds sa bawat SELECT nito (MySQL: session max_execution_time), ibinabalik sa
     * DEFAULT pagkatapos (sa finally), kaya ang ibang query ng request ay hindi apektado. Ang timeout ay QueryException na
     * isTimeout() ang sumasagot.
     */
    public static function withBudget(float $seconds, \Closure $fn): mixed
    {
        self::setStatementLimit($seconds);
        try {
            return $fn();
        } finally {
            self::resetStatementLimit();
        }
    }

    private static function setStatementLimit(float $seconds): void
    {
        if (DB::getDriverName() === 'mysql') DB::statement('SET SESSION max_execution_time = ' . max(1, (int) ceil($seconds * 1000)));
    }

    private static function resetStatementLimit(): void
    {
        try {
            if (DB::getDriverName() === 'mysql') DB::statement('SET SESSION max_execution_time = DEFAULT');
        } catch (\Illuminate\Database\QueryException) {
            // Ang session ay sa request na ito lang; matatapos din kasama nito.
        }
    }

    /** Ang query na pinutol ng hangganan ng oras ng MySQL. */
    public static function isTimeout(\Throwable $e): bool
    {
        return $e instanceof \Illuminate\Database\QueryException && in_array((int) ($e->errorInfo[1] ?? 0), self::TIMEOUT_CODES, true);
    }

    /**
     * Ang Sequences ng /chatbot/speed, hiwalay sa page (ito ang pinakamabigat): walang $chart, ang araw lang
     * ({filters, sequences, built_at}); may $chart, ang chart nito ({date, prev_date, seq}) mula sa araw at sa naunang
     * araw. Bawat tawag ay hindi lalampas sa isang araw ng Sequences na kinukuwenta (ang araw ay naka-cache na mula sa
     * unang tawag). $fromWarm (ang endpoint): ang default na view ng ngayon at kahapon ay galing lang sa warm; kapag wala
     * pa ang entry, ang tala na "building" agad (hindi kinukuwenta rito), at ang warm ang gagawa nito sa susunod na takbo.
     */
    public function sequencesOutput(array $q, bool $chart = false, bool $fromWarm = false): array
    {
        $f = self::filters($q);
        $today = now()->toDateString();
        $entry = $this->sequencesDay($f, $today, $fromWarm);
        if (!$chart) return ['filters' => $f, 'sequences' => $entry['sequences'], 'built_at' => $entry['built_at']];
        $pf = ['date' => CarbonImmutable::parse($f['date'])->subDay()->toDateString()] + $f;

        return self::charts(['filters' => $f, 'sequences' => $entry['sequences']], ['filters' => $pf, 'sequences' => $this->sequencesDay($pf, $today, $fromWarm)['sequences']], ['seq']);
    }

    private static function ttl(array $f, string $today): int
    {
        return $f['date'] === $today ? self::TODAY_CACHE_SECONDS : self::PAST_CACHE_SECONDS;
    }

    /** Ang default na view: walang page at walang bot (ang pinapainit ng warm). */
    private static function isDefault(array $f): bool
    {
        return $f['page_id'] === null && $f['bot'] === null;
    }

    /** Ang default na view ng ngayon o kahapon: ang mga araw na kinukuwenta ng warm. */
    private static function warmed(array $f, string $today): bool
    {
        return self::isDefault($f) && in_array($f['date'], [$today, CarbonImmutable::parse($today)->subDay()->toDateString()], true);
    }

    /**
     * Tapos na ang araw kapag lampas na ang palugit nito ($window segundo mula sa dulo ng araw: MAX_WAIT_SECONDS para sa
     * mga sagot, STEP_LATE_SECONDS para sa Sequences): wala nang darating na mabibilang dito.
     */
    public static function isFinal(string $date, int $window): bool
    {
        return now()->getTimestamp() >= strtotime(CarbonImmutable::parse($date)->addDay()->toDateString() . ' 00:00:00') + $window;
    }

    /** Ang tala ng init (Unix time). Ang Redis ay nagbabalik ng numero bilang string ("1794733156"), kaya pareho ang dalawa. */
    private static function stamp(mixed $v): ?int
    {
        if (is_int($v)) return $v;

        return is_string($v) && $v !== '' && strlen($v) <= 12 && ctype_digit($v) ? (int) $v : null;
    }

    /**
     * Spec 306: binubuo ang isang buong araw para sa bawat filter (buildAll) at isinusulat: ang mga listahan ng "Not sent"
     * at ang mga entry kada page muna, ang tala ng araw (DAY_KEY) sa huli, kaya kapag may tala ay may entry. $ttl: ngayon
     * at kahapon ayon sa warm; ang tapos nang araw ay FINAL_KEEP_SECONDS. Bawat numero ay may built_at at final.
     * @return array{pages: int}
     */
    public function buildDay(string $date, ?int $ttl = null): array
    {
        $at = now()->getTimestamp();
        $final = self::isFinal($date, self::MAX_WAIT_SECONDS);
        $ttl ??= $final ? self::FINAL_KEEP_SECONDS : self::YESTERDAY_WARM_SECONDS + self::WARM_GRACE_SECONDS;
        [$entries, $lists, $blank] = $this->buildAll($date, now()->toDateString());
        $stamp = ['built_at' => $at, 'final' => $final];
        foreach ($entries as $scope => $byBot) {
            Cache::put(self::key(self::NOT_SENT_KEY) . $date . ':' . $scope, self::squeeze($lists[$scope]), $ttl);
            Cache::put(self::key(self::PAGE_KEY) . $date . ':' . $scope, self::squeeze(array_map(fn (array $o) => $o + $stamp, $byBot)), $ttl);
        }
        Cache::put(self::key(self::DAY_KEY) . $date, $stamp + ['pages' => array_fill_keys(array_map('strval', array_keys($entries)), true), 'blank' => $blank + $stamp], $ttl);

        return ['pages' => count($entries) - 1];
    }

    /**
     * Ang listahan ng "Not sent" ng /chatbot/speed (pinakabago muna), ng buong araw o ng isang oras ($q['hour'], 0–23;
     * iba = buong araw), mula sa nabuo ng warm. Kapag wala pa ang araw: computing (at nasa wanted), hindi kinukuwenta rito.
     * @return array{filters: array, hour: ?int, total: int, items: array, computing?: bool}
     */
    public function notSentOutput(array $q): array
    {
        $f = self::filters($q);
        $h = $q['hour'] ?? null;
        $hour = is_string($h) && ctype_digit($h) && strlen($h) <= 2 && (int) $h <= 23 ? (int) $h : null;
        $day = Cache::get(self::key(self::DAY_KEY) . $f['date']);
        $scope = $f['page_id'] ?? '';
        $lists = !is_array($day) ? null : (isset($day['pages'][$scope]) ? self::unsqueeze(Cache::get(self::key(self::NOT_SENT_KEY) . $f['date'] . ':' . $scope)) : []);
        if (!is_array($lists)) {
            $this->want([$f['date']]);

            return ['filters' => $f, 'hour' => $hour, 'total' => 0, 'items' => [], 'computing' => true];
        }
        $list = $lists[$f['bot'] ?? ''] ?? self::noList();
        $items = $list['items'];
        if ($hour !== null) $items = array_values(array_filter($items, fn ($r) => (int) substr($r['at'], 11, 2) === $hour));

        return ['filters' => $f, 'hour' => $hour, 'total' => $hour === null ? array_sum($list['counts']) : (int) ($list['counts'][$hour] ?? 0),
            'items' => array_slice($items, 0, self::NOT_SENT_SHOWN)];
    }

    /**
     * Ang entry ng isang page at ang mga listahan nito ay siksik sa cache (gzcompress, base64 para pati ang database store na
     * text ang column): ang buong araw ng lahat ng filter ay mga 17 MB kapag hindi, mga 1.5 MB kapag siksik.
     */
    private static function squeeze(array $v): string
    {
        return base64_encode(gzcompress(serialize($v), 6));
    }

    /** Ang laman ng squeeze(), o null kapag wala o hindi mabasa. */
    private static function unsqueeze(mixed $v): ?array
    {
        if (!is_string($v) || $v === '') return null;
        $raw = base64_decode($v, true);
        $raw = $raw === false ? false : @gzuncompress($raw);
        $out = $raw === false ? false : @unserialize($raw, ['allowed_classes' => false]);

        return is_array($out) ? $out : null;
    }

    /** Ang walang lamang listahan ng "Not sent": walang bilang kada oras, walang row. */
    private static function noList(): array
    {
        return ['counts' => array_fill(0, 24, 0), 'items' => []];
    }

    /**
     * Ang Sequences ng isang araw at filter, sariling cache: ang entry ay {built_at, final, sequences}. Ang hindi nakuwenta
     * (too_large) ay sinusubukan ulit pagkalipas ng 2 minuto, hindi ng 30; ang tapos nang araw ng default na view ay 7
     * araw. $fromWarm: ang default na view ng ngayon at kahapon ay hindi kinukuwenta rito; kapag wala pa, ang tala na
     * "building" (hindi isinusulat).
     * @return array{built_at: ?int, final: bool, sequences: array}
     */
    private function sequencesDay(array $f, string $today, bool $fromWarm = false): array
    {
        $key = self::key(self::SEQUENCES_KEY) . md5(json_encode($f));
        $hit = Cache::get($key);
        if (is_array($hit)) return $hit;
        if ($fromWarm && self::warmed($f, $today)) {
            return ['built_at' => null, 'final' => false, 'sequences' => ['building' => true, 'hours' => array_fill(0, 24, null), 'total' => null, 'slowest' => []]];
        }
        $entry = $this->sequencesEntry($f, $today);
        $ttl = !empty($entry['sequences']['too_large']) ? self::TODAY_CACHE_SECONDS
            : ($entry['final'] && self::isDefault($f) ? self::FINAL_KEEP_SECONDS : self::ttl($f, $today));
        Cache::put($key, $entry, $ttl);

        return $entry;
    }

    /** Ang bagong entry ng Sequences: final kapag lampas na ang huling step ng araw (STEP_LATE_SECONDS) bago pa ang basa. */
    private function sequencesEntry(array $f, string $today): array
    {
        $at = now()->getTimestamp();
        $final = self::isFinal($f['date'], self::STEP_LATE_SECONDS);
        $start = $f['date'] . ' 00:00:00';
        $end = CarbonImmutable::parse($f['date'])->addDay()->toDateString() . ' 00:00:00';

        return ['built_at' => $at, 'final' => $final, 'sequences' => $this->sequencesSection($f, $start, $end, $f['date'] === $today ? (int) now()->format('G') : 23)];
    }

    /**
     * Ang takbo ng warm. Ang mga araw ng page muna (buildDay: lahat ng filter sa isang basa): ang kahapon kapag oras na
     * (walang tala, o YESTERDAY_WARM_SECONDS na ang tala; ang tapos nang araw ay hindi na), saka ang ngayon (bawat takbo,
     * TODAY_WARM_SECONDS ang buhay), ang araw bago kahapon kapag wala pa o hindi pa tapos ang tala (isang beses, 7 araw), at hanggang
     * WANTED_PER_RUN na araw na hiniling ng page (warmWanted). Saka ang Sequences ng kahapon at ng ngayon (warmSequences).
     * Hindi binabasa ang cache ng page. Bawat bahagi ay sariling try: ang pumalya ay ini-report at hindi isinusulat. Ang
     * kahapon muna: ito ang reference ng mga chart ng ngayon. Pagkalipas ng hatinggabi ay walang tala ang bagong kahapon,
     * kaya agad itong kinukuwenta ulit bilang buong araw.
     * Spec 368c: two or more companies share WARM_RUN_SECONDS (see there); the parts left for the next run are `pending`
     * (a key that is only there when something was left, so with one company the result is as before).
     * @return array{warmed: string[], failed: string[], too_large: string[], secs: array<string, float>, pending?: string[]}
     */
    public function warmDefault(): array
    {
        return $this->warmWithin(self::WARM_RUN_SECONDS);
    }

    /** warmDefault() with another shared run time in seconds (tests). Same signature of warmDefault() as before 368c. */
    public function warmWithin(float $budget): array
    {
        $out = ['warmed' => [], 'failed' => [], 'too_large' => [], 'secs' => []];
        $order = WarmTurns::order(self::WARM_TURN_KEY);
        $t0 = microtime(true);
        // One company: no limit (null). Two or more: the shared run time.
        $within = count($order) < 2 ? null : fn () => microtime(true) - $t0 < $budget;
        $cut = [];
        foreach ($order as $co) {
            $r = Company::as($co, fn () => $this->warmCompany($within));
            // Spec 368b: the default company's labels are today's; another company's carry its slug.
            $tag = Company::isDefault($co) ? '' : $co . ' ';
            foreach (['warmed', 'failed', 'too_large', 'pending'] as $k) foreach ($r[$k] ?? [] as $v) $out[$k][] = $tag . $v;
            foreach ($r['secs'] as $k => $v) $out['secs'][$tag . $k] = $v;
            if (!empty($r['pending'])) $cut[] = $co;
        }
        WarmTurns::next(self::WARM_TURN_KEY, $order, $cut);

        return $out;
    }

    /**
     * One company's warm (warmDefault runs it as each company on this server). $within (two or more companies): false once
     * the shared run time is used; then the parts after the today (and the due yesterday) are left `pending`.
     */
    private function warmCompany(?\Closure $within = null): array
    {
        $today = now()->toDateString();
        $yesterday = CarbonImmutable::parse($today)->subDay()->toDateString();
        $out = ['warmed' => [], 'failed' => [], 'too_large' => [], 'secs' => []];
        $day = Cache::get(self::key(self::DAY_KEY) . $yesterday);
        $at = self::stamp(Cache::get(self::key(self::WARM_STAMP_KEY) . $yesterday));
        if (!is_array($day) || (empty($day['final']) && ($at === null || now()->getTimestamp() - $at >= self::YESTERDAY_WARM_SECONDS))) {
            $ttl = self::isFinal($yesterday, self::MAX_WAIT_SECONDS) ? self::FINAL_KEEP_SECONDS : self::YESTERDAY_WARM_SECONDS + self::WARM_GRACE_SECONDS;
            if ($this->warmPage($yesterday, $ttl, $out)) Cache::put(self::key(self::WARM_STAMP_KEY) . $yesterday, now()->getTimestamp(), self::YESTERDAY_WARM_SECONDS + self::WARM_GRACE_SECONDS);
        }
        $this->warmPage($today, self::TODAY_WARM_SECONDS, $out);
        // Spec 368c: the rest only while the shared run time lasts (always with one company).
        $more = function (string $part) use ($within, &$out): bool {
            if ($within === null || $within()) return true;
            $out['pending'][] = $part;

            return false;
        };
        // Ang reference ng mga chart ng kahapon: tapos na ito, kaya isang beses (pati pagkalipas ng hatinggabi, kapag ang
        // tala nito ay mula pa noong kahapon pa ito at hindi pa tapos).
        $before = CarbonImmutable::parse($yesterday)->subDay()->toDateString();
        $day = Cache::get(self::key(self::DAY_KEY) . $before);
        if ((!is_array($day) || empty($day['final'])) && $more($before)) $this->warmPage($before, null, $out);
        if ($more('wanted days')) $this->warmWanted($out);
        if ($more($yesterday . ' sequences')) $this->warmSequences(self::filters(['date' => $yesterday]), $today, $out);
        if ($more($today . ' sequences')) $this->warmSequences(self::filters(['date' => $today]), $today, $out);

        return $out;
    }

    /** Ang lahat ng filter ng isang araw, binubuo ulit. true kapag naisulat. */
    private function warmPage(string $date, ?int $ttl, array &$out): bool
    {
        $t = microtime(true);
        try {
            $this->buildDay($date, $ttl);
            $out['warmed'][] = $date;

            return true;
        } catch (\Throwable $e) {
            report($e);
            $out['failed'][] = $date;

            return false;
        } finally {
            $out['secs'][$date] = round(microtime(true) - $t, 1);
        }
    }

    /**
     * Ang mga araw na hiniling ng page: ang lampas WANTED_MAX_AGE, ang may tala na at ang hindi na araw (bukas, sira) ay
     * inaalis; ang natitira ay pinakamatanda muna, hanggang WANTED_PER_RUN. Ang nabuo o pumalya ay inaalis sa listahan
     * (idadagdag ulit ng page kapag may tumitingin pa).
     */
    private function warmWanted(array &$out): void
    {
        $oldest = now()->getTimestamp() - self::WANTED_MAX_AGE;
        $today = now()->toDateString();
        $due = [];
        $this->editWanted(function (array $list) use ($oldest, $today, &$due) {
            foreach ($list as $date => $at) {
                $d = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $date);
                if (!$d || $d->format('Y-m-d') !== (string) $date || (string) $date > $today || (int) $at < $oldest || is_array(Cache::get(self::key(self::DAY_KEY) . $date))) unset($list[$date]);
            }
            asort($list);
            $due = array_slice(array_map('strval', array_keys($list)), 0, self::WANTED_PER_RUN);

            return $list;
        });
        foreach ($due as $date) {
            $this->warmPage($date, null, $out);
            $this->editWanted(function (array $list) use ($date) {
                unset($list[$date]);

                return $list;
            });
        }
    }

    /**
     * Ang Sequences ng isang araw ng default na view, ang pinakamabigat na basa ng page: kinukuwenta kapag wala pa ang
     * entry (ang endpoint ay "building" hanggang dito), o kapag SEQUENCES_WARM_SECONDS na ang tala nito, kahit too_large
     * ang huli (bawat 2 minuto ay hawak nito ang database ng mga padala). Ang tapos nang araw na may buong kopya ay hindi na
     * kinukuwenta. Ang too_large ay hindi pumapalit sa naunang buong sagot; kapag wala pa, ito ang isinusulat (para ang
     * endpoint ay "too large" at hindi "building" habang naghihintay ng susunod na subok).
     */
    private function warmSequences(array $f, string $today, array &$out): void
    {
        $key = self::key(self::SEQUENCES_KEY) . md5(json_encode($f));
        $entry = Cache::get($key);
        $complete = is_array($entry) && empty($entry['sequences']['too_large']);
        if ($complete && !empty($entry['final'])) return;
        $stamp = self::key(self::SEQUENCES_WARM_STAMP_KEY) . $f['date'];
        $at = self::stamp(Cache::get($stamp));
        if (is_array($entry) && $at !== null && now()->getTimestamp() - $at < self::SEQUENCES_WARM_SECONDS) return;
        Cache::put($stamp, now()->getTimestamp(), self::SEQUENCES_WARM_SECONDS + self::WARM_GRACE_SECONDS);
        $label = $f['date'] . ' sequences';
        $t = microtime(true);
        // Ang error sa loob ng Sequences ay nagiging too_large; ang try ay para sa pagsulat sa cache.
        try {
            $new = $this->sequencesEntry($f, $today);
            if (empty($new['sequences']['too_large'])) {
                Cache::put($key, $new, $new['final'] ? self::FINAL_KEEP_SECONDS : self::SEQUENCES_WARM_SECONDS + self::WARM_GRACE_SECONDS);
                $out['warmed'][] = $label;
            } else {
                if (!$complete) Cache::put($key, $new, self::SEQUENCES_WARM_SECONDS + self::WARM_GRACE_SECONDS);
                $out['too_large'][] = $label;
            }
        } catch (\Throwable $e) {
            report($e);
            $out['failed'][] = $label;
        }
        $out['secs'][$label] = round(microtime(true) - $t, 1);
    }

    /**
     * Ang data ng mga chart, galing mismo sa mga table (kaya pareho ang numero): kada chart ang serye ng araw (24 na
     * value, null = puwang: walang numero o hindi pa naaabot ang oras), ang parehong serye ng naunang araw (prev) bilang
     * reference, at ang bilang sa likod ng bawat punto (counts, prev_counts) para sa tooltip. $only: ang mga chart na ito
     * lang (null = lahat).
     */
    public static function charts(array $day, array $prev, ?array $only = null): array
    {
        $col = fn (array $rows, callable $get) => array_map(fn ($r) => $r === null ? null : $get($r), $rows);
        $defs = [
            'reply' => [fn ($o) => $o['hours'], [
                'avg' => fn ($r) => $r['avg'], 'median' => fn ($r) => $r['median'], 'p90' => fn ($r) => $r['p90'],
            ], ['answered' => fn ($r) => $r['answered']]],
            'ai' => [fn ($o) => $o['hours'], [
                'with_ai_avg' => fn ($r) => $r['with_ai']['avg'], 'no_ai_avg' => fn ($r) => $r['no_ai']['avg'],
                'with_ai_median' => fn ($r) => $r['with_ai']['median'], 'no_ai_median' => fn ($r) => $r['no_ai']['median'],
                'ai_time_avg' => fn ($r) => $r['ai_time']['avg'],
            ], ['with AI' => fn ($r) => $r['with_ai']['n'], 'no AI' => fn ($r) => $r['no_ai']['n']]],
            'push' => [fn ($o) => $o['push']['hours'], [
                'avg' => fn ($r) => $r['avg'], 'p90' => fn ($r) => $r['p90'], 'max' => fn ($r) => $r['max'],
            ], ['measured' => fn ($r) => $r['measured'], 'not confirmed' => fn ($r) => $r['unconfirmed']]],
            'seq' => [fn ($o) => $o['sequences']['hours'], [
                // Spec 301: ang pangunahing linya ay due → sent (ang tunay na delay); ang pushed → sent at Meta ay nasa legend.
                'avg' => fn ($r) => $r['due_to_sent']['avg'] ?? null, 'p90' => fn ($r) => $r['due_to_sent']['p90'] ?? null,
                'meta_avg' => fn ($r) => $r['pushed_to_meta']['avg'], 'meta_p90' => fn ($r) => $r['pushed_to_meta']['p90'],
            ], ['steps' => fn ($r) => $r['due_to_sent']['n'] ?? null, 'at Meta' => fn ($r) => $r['pushed_to_meta']['n']]],
        ];
        if ($only !== null) $defs = array_intersect_key($defs, array_flip($only));
        $out = ['date' => $day['filters']['date'], 'prev_date' => $prev['filters']['date']];
        // Ang bilang ng "Not sent" kada oras (hindi naipadala + naipadala pagkatapos ng pumalya), sariling axis sa chart ng
        // reply time para makita ang biglang dami; ang naunang araw ay walang ganito.
        if (isset($defs['reply'])) $out['reply']['not_sent'] = $col($day['hours'], fn ($r) => $r['not_sent']['never'] + $r['not_sent']['late']);
        foreach ($defs as $key => [$rows, $series, $counts]) {
            foreach (['series' => $day, 'prev' => $prev] as $part => $o) {
                foreach ($series as $k => $get) $out[$key][$part][$k] = $col($rows($o), $get);
            }
            foreach (['counts' => $day, 'prev_counts' => $prev] as $part => $o) {
                foreach ($counts as $k => $get) $out[$key][$part][$k] = $col($rows($o), $get);
            }
            // Spec 188-1: ang average lang ang nakikita sa simula (ang iba ay nasa legend, nakatago), at ang taas ng axis
            // ay mula sa average para hindi mapatag ng isang biglang taas ang ibang oras.
            $shown = $key === 'ai' ? ['with_ai_avg', 'no_ai_avg'] : ['avg'];
            $out[$key]['shown'] = $shown;
            $out[$key]['top'] = self::axisTop(array_merge(...array_map(fn ($k) => $out[$key]['series'][$k], $shown)),
                array_merge(...array_map(fn ($k) => $out[$key]['prev'][$k], $shown)));
        }

        return $out;
    }

    /**
     * Ang taas ng y-axis ng isang chart: mga 3 × ang karaniwang average kada oras (ang median ng mga average ng mga oras na
     * may numero; ang sa naunang araw kapag wala pang 3 oras ngayon), hindi bababa sa 10 s, pataas sa malinis na numero
     * (1, 1.5, 2, 2.5, 3, 4, 5, 6, 8 × 10ⁿ). Ang value na lampas dito ay iginuguhit sa taas ng chart na may sariling label.
     */
    public static function axisTop(array $values, array $prevValues): int
    {
        $values = array_values(array_filter($values, fn ($v) => $v !== null));
        $prevValues = array_values(array_filter($prevValues, fn ($v) => $v !== null));
        if (count($values) < 3 && count($prevValues) > count($values)) $values = $prevValues;
        $want = 3 * (BotHealth::median($values) ?? 0);
        if ($want <= 10) return 10;
        $mag = 10 ** (int) floor(log10($want));
        foreach ([1, 1.5, 2, 2.5, 3, 4, 5, 6, 8, 10] as $step) {
            if ($step * $mag >= $want - 1e-9) return (int) round($step * $mag);
        }

        return (int) (10 * $mag);
    }

    /**
     * Ang chat na hindi iniimbak dahil naka-Off ang bot ng page (bilang lang, walang page, mga huling 3 araw lang): ang
     * dumating sa Botcake at sa Forbeast. null kapag walang bilang.
     */
    private function refusedOff(string $date): ?int
    {
        // Spec 368c #21: the current company's counts (HandleGatewayEvent and BotcakeChatGuard count per company).
        $n = (app(BotcakeChatGuard::class)->counts($date)['bot_off'] ?? 0) + (int) Cache::get('gateway-events:' . $date . ':bot_off' . Company::cacheSuffix(), 0);

        return $n > 0 ? $n : null;
    }

    /**
     * Spec 306: ang buong araw para sa bawat filter, sa isang basa ng mga chat at padala (walang page sa query), pareho ang
     * kuwenta ng dating build ng isang filter: bawat chat ay idinadagdag sa lahat ('') at sa page nito, bawat isa sa lahat
     * ng bot ('') at sa bot nito; bawat padala sa parehong paraan ayon sa via nito. Ang page na nasa listahan ng mga page o
     * may data sa araw ay may sariling numero para sa '' at bawat bot ng bots(); ang ibang page ay ang blank.
     * @return array{0: array<string, array<string, array>>, 1: array<string, array<string, array>>, 2: array}
     *   [page o '' => [bot o '' => numero]], [page o '' => [bot o '' => listahan ng Not sent]], ang blank
     */
    private function buildAll(string $date, string $today): array
    {
        $start = $date . ' 00:00:00';
        $end = CarbonImmutable::parse($date)->addDay()->toDateString() . ' 00:00:00';
        $spans = BotHealth::flowSpans();
        $bots = ChatbotConnections::bots();

        // Ang mga mensahe muna (para ang sagot lang ng mga customer na ito ang babasahin), sa magkakahiwalay na listahan ng
        // scalar para magaan ang buong araw: page:PSID, oras, oras sa araw, bot (Botcake, o ang gateway ng page), nasa bot.
        // Spec 370: $ids, the highest botcake_chats.id of the message (its doubles included), for ownReply().
        [$keys, $ats, $hrs, $fbs, $ons, $ids] = [[], [], [], [], [], []];
        $co = Company::current();
        $names = array_filter(\App\Models\BotcakeChat::pageMap(), fn ($n, $id) => Company::ofPageId((string) $id) === $co, ARRAY_FILTER_USE_BOTH);
        $gwOf = [];
        foreach (self::windows($start, $end) as [$a, $b]) {
            // Ang dobleng tala ng parehong mensahe ay parehong oras, kaya nasa iisang window: sapat ang tanda kada window.
            $seen = [];
            foreach (Company::scope(DB::table('botcake_chats'), 'page_id', null, 'id')->where('received_at', '>=', $a)->where('received_at', '<', $b)->select(['id', 'page_id', 'psid', 'received_at', 'payload'])->cursor() as $c) {
                $payload = json_decode((string) $c->payload, true) ?: [];
                // Ang attachment lang ay sadyang hindi sinasagot; ang standby ay kopya ng Botcake sa page na nasa Forbeast; ang
                // pagbukas ng ad ay hindi mensahe (ang mensahe kasunod nito ang sinasagot). Bago ang tanda ng doble: ang pagbukas
                // at ang mensahe sa parehong segundo ay hindi doble.
                if (!empty($payload['_ignored']) || !empty($payload['_standby']) || !empty($payload[ChatbotInbound::AD_OPEN]) || self::seenTwice($seen, $c, $ids)) continue;
                $ids[] = (int) $c->id;
                $keys[] = $c->page_id . ':' . $c->psid;
                $ats[] = strtotime($c->received_at);
                $hrs[] = (int) substr($c->received_at, 11, 2);
                // Ang chat mula sa gateway: ang aktibong gateway ng page (ang sumasagot).
                $fbs[] = ($payload['source'] ?? null) === 'gateway'
                    ? ($gwOf[(string) $c->page_id] ??= Gateways::label(isset($names[(string) $c->page_id]) ? Gateways::active($names[(string) $c->page_id]) : Gateways::default()))
                    : ChatbotConnections::BOTS[0];
                $ons[] = self::hadFlow($spans, (string) $c->page_id, $c->received_at);
            }
        }
        unset($seen);
        $want = [];
        foreach ($keys as $i => $k) if ($ons[$i]) $want[$k] = true;
        $until = date('Y-m-d H:i:s', strtotime($end) + self::MAX_WAIT_SECONDS);
        // Habang binabasa ang mga padala: ang pushed → sent sa Meta ng mga sagot ng araw (parehong query, walang bago), kada
        // page ('' = lahat) at bot ('' = lahat; ang bot ng padala ay ang via nito).
        $pushBlank = ['pushed' => 0, 'unconfirmed' => 0, 'botcake' => 0, 'secs' => []];
        $push = [];
        $replies = $this->replies($start, $until, null, $want, function (object $r) use (&$push, $end, $pushBlank): void {
            if ($r->sent_at >= $end) return;
            $forbeast = Gateways::valid($r->via ?? null); // alinmang gateway: may oras ng Meta (send_status)
            $confirmed = in_array($r->confirmed_status ?? null, SendStatus::DELIVERED, true) && ($r->confirmed_at ?? null) !== null;
            $secs = $forbeast && $confirmed ? max(0, strtotime($r->confirmed_at) - strtotime($r->sent_at)) : null;
            $h = (int) substr($r->sent_at, 11, 2);
            foreach (['', (string) $r->page_id] as $scope) {
                foreach (['', ChatbotProvider::viaLabel((string) ($r->via ?? ''))] as $bot) {
                    $p = &$push[$scope][$bot];
                    $p ??= ['hours' => array_fill(0, 24, $pushBlank), 'total' => $pushBlank];
                    foreach ([&$p['hours'][$h], &$p['total']] as &$b) {
                        // Ang Botcake ay walang oras ng Meta (sabay ang padala): bilang lang, hiwalay.
                        if (!$forbeast) {
                            $b['botcake']++;
                            continue;
                        }
                        $b['pushed']++;
                        if ($secs !== null) $b['secs'][] = $secs;
                        else $b['unconfirmed']++;
                    }
                    unset($b, $p);
                }
            }
        }, true);
        unset($want);
        $ai = $this->aiTimes($start, $until, null);

        $blank = ['n' => 0, 'off' => 0, 'unconfirmed' => 0, 'secs' => [], 'ai' => [], 'flow' => [], 'ai_time' => [], 'never' => 0, 'attempts' => 0, 'late' => []];
        // $tries: ilang pumalyang padala bago ang sagot (o ng walang sagot); kasama pa rin sa average gaya ng ibang mensahe.
        $add = function (array &$b, bool $on, ?int $secs, bool $confirmed, ?int $chat, int $tries) use ($ai): void {
            if (!$on) {
                $b['off']++;
                return;
            }
            $b['n']++;
            if ($tries > 0) {
                $b['attempts'] += $tries;
                if ($secs === null) $b['never']++;
                else $b['late'][] = $secs;
            }
            if ($secs === null) return;
            $b['secs'][] = $secs;
            if (!$confirmed) $b['unconfirmed']++;
            // May AI ang sagot kapag tumawag sa AI ang takbo ng chat nito; ang oras ng AI ay ang kabuuan ng mga sinagot na tawag.
            if ($chat !== null && array_key_exists($chat, $ai)) {
                $b['ai'][] = $secs;
                if ($ai[$chat] !== null) $b['ai_time'][] = $ai[$chat];
            } else {
                $b['flow'][] = $secs;
            }
        };
        // Kada page ('' = lahat) at bot ('' = lahat): ang bilang kada oras at ng araw, at ang listahan ng Not sent.
        [$acc, $lists] = [[], []];
        foreach ($keys as $i => $key) {
            [$secs, $confirmed, $chat, $own] = $ons[$i] ? self::firstReply($replies, $key, $ats[$i]) : [null, true, null, null];
            [$tries, $err] = $ons[$i] ? self::failedBefore($replies, $key, $ats[$i], $secs !== null) : [0, null];
            if (!self::ownReply($tries, $own, $ids[$i])) [$secs, $confirmed, $chat] = [null, true, null];
            [$page, $psid] = explode(':', $key, 2);
            $item = $tries === 0 ? null : ['at' => date('Y-m-d H:i:s', $ats[$i]), 'page' => $names[$page] ?? 'Page ' . $page, 'bot' => $fbs[$i], 'kind' => $secs === null ? 'never' : 'late',
                'attempts' => $tries, 'wait' => $secs, 'code' => $err[0] ?? null, 'subcode' => $err[1] ?? null,
                'inbox' => route('chatbot.inbox', ['page_id' => $page, 'psid' => $psid], false)];
            foreach (['', $page] as $scope) {
                foreach (['', $fbs[$i]] as $bot) {
                    $a = &$acc[$scope][$bot];
                    $a ??= ['hours' => array_fill(0, 24, $blank), 'total' => $blank];
                    $add($a['hours'][$hrs[$i]], $ons[$i], $secs, $confirmed, $chat, $tries);
                    $add($a['total'], $ons[$i], $secs, $confirmed, $chat, $tries);
                    unset($a);
                    if ($item !== null) $lists[$scope][$bot][] = $item;
                }
            }
        }
        unset($keys, $ats, $hrs, $fbs, $ons, $ids, $replies, $ai);

        $nowHour = $date === $today ? (int) now()->format('G') : 23;
        $seqs = $this->sequenceCounts($start, $end);
        $blast = $this->chatblastCounts($start, $end);
        [$seqAll, $blastAll] = [[], []];
        foreach ($seqs as $byHour) foreach ($byHour as $h => $n) $seqAll[$h] = ($seqAll[$h] ?? 0) + $n;
        foreach ($blast as $byKind) foreach ($byKind as $k => $byHour) foreach ($byHour as $h => $n) $blastAll[$k][$h] = ($blastAll[$k][$h] ?? 0) + $n;

        $scopes = [''];
        foreach ([$names, $acc, $push, $seqs] as $m) foreach (array_keys($m) as $p) $scopes[] = (string) $p;
        $entries = $outLists = [];
        foreach (array_unique($scopes) as $scope) {
            // Ang Forbeast at Botcake ay para sa buong araw ng page, anuman ang bot filter (gaya ng dati).
            $byBot = array_fill_keys($bots, $blank);
            foreach ($acc[$scope] ?? [] as $bot => $a) if ($bot !== '') $byBot[$bot] = $a['total'];
            $seq = $scope === '' ? $seqAll : ($seqs[$scope] ?? []);
            $bl = $scope === '' ? $blastAll : ($blast[$names[$scope] ?? ''] ?? []);
            foreach (array_merge([''], $bots) as $bot) {
                $entries[$scope][$bot] = self::assemble($acc[$scope][$bot] ?? null, $push[$scope][$bot] ?? null, $byBot, $seq, $bl, $nowHour, $blank, $pushBlank);
                $outLists[$scope][$bot] = self::notSentList($lists[$scope][$bot] ?? []);
            }
        }
        // Ang page na walang data sa araw (at wala sa listahan ng mga page): walang pangalan, kaya ang chatblast na walang page.
        $none = self::assemble(null, null, array_fill_keys($bots, $blank), [], $blast[''] ?? [], $nowHour, $blank, $pushBlank);

        return [$entries, $outLists, $none];
    }

    /** Ang numero ng isang filter mula sa bilang nito ($a: kada oras at araw; $p: ang mga padala), gaya ng dating build. */
    private static function assemble(?array $a, ?array $p, array $byBot, array $sequences, array $blast, int $nowHour, array $blank, array $pushBlank): array
    {
        $hours = $a['hours'] ?? array_fill(0, 24, $blank);
        $push = $p ?? ['hours' => array_fill(0, 24, $pushBlank), 'total' => $pushBlank];

        return [
            'hours' => array_map(fn ($h) => $h > $nowHour ? null : ['hour' => $h] + self::row($hours[$h]), range(0, 23)),
            'total' => self::row($a['total'] ?? $blank),
            'by_bot' => array_map(fn ($x) => self::row($x), $byBot),
            'push' => ['hours' => array_map(fn ($h) => $h > $nowHour ? null : ['hour' => $h] + self::pushRow($push['hours'][$h]), range(0, 23)),
                'total' => self::pushRow($push['total'])],
            'volume' => self::volume($nowHour, $hours, $push, $sequences, $blast),
        ];
    }

    /**
     * Ang listahan ng Not sent ng isang filter: pinakabago muna; ang tabla ay ayon sa page at link, para pareho ang ayos
     * anuman ang pagkabasa ng mga row. Kada oras ay ang NOT_SENT_SHOWN na pinakabago lang ang itinatabi (ang bilang ay ang
     * lahat), para maliit ang cache sa araw ng malawakang pagpalya; ang pinakabagong NOT_SENT_SHOWN ng buong araw ay nasa
     * mga ito rin.
     */
    private static function notSentList(array $list): array
    {
        usort($list, fn ($x, $y) => [$y['at'], $x['page'], $x['inbox']] <=> [$x['at'], $y['page'], $y['inbox']]);
        $counts = array_fill(0, 24, 0);
        $list = array_values(array_filter($list, function ($r) use (&$counts) {
            return ++$counts[(int) substr($r['at'], 11, 2)] <= self::NOT_SENT_SHOWN;
        }));

        return ['counts' => $counts, 'items' => $list];
    }

    /**
     * Spec 306: ang sequence steps na naipadala kada page at oras ([page => [oras => bilang]]), bawat padala ng step (sent o
     * hindi), ng mga sequence na nasa chatbot_sequences. Kada oras ang basa sa index na (sequence_id, sent_at); ang page ay
     * nasa row, kaya ang oras na sarado na nang SEQ_HOUR_SETTLE ay isang beses lang binabasa (itinatago FINAL_KEEP_SECONDS).
     * Ang kasalukuyang oras hanggang sa dulo ng araw ay isang basa, hindi itinatago.
     * @return array<string, array<int, int>>
     */
    private function sequenceCounts(string $start, string $end): array
    {
        $out = [];
        if (!Schema::hasColumn('chatbot_replies', 'sequence_id') || !Schema::hasTable('chatbot_sequences')) return $out;
        $ids = DB::table('chatbot_sequences')->pluck('id')->all();
        if (!$ids) return $out;
        $now = now()->format('Y-m-d H:i:s');
        foreach (self::windows($start, $end) as [$a, $b]) {
            if ($b > $now) $b = $end;
            $settled = strtotime($b) + self::SEQ_HOUR_SETTLE <= now()->getTimestamp();
            $key = self::key(self::SEQ_HOUR_KEY) . $a . '|' . $b;
            $rows = $settled ? Cache::get($key) : null;
            if (!is_array($rows)) {
                $rows = [];
                foreach (array_chunk($ids, 1000) as $chunk) {
                    foreach (Company::scope(DB::table('chatbot_replies'), 'page_id', null, 'id')->whereIn('sequence_id', $chunk)->where('sent_at', '>=', $a)->where('sent_at', '<', $b)
                        ->selectRaw('page_id, substr(sent_at, 12, 2) as h, count(*) as n')->groupByRaw('page_id, substr(sent_at, 12, 2)')->get() as $r) $rows[] = [(string) $r->page_id, (int) $r->h, (int) $r->n];
                }
                if ($settled) Cache::put($key, $rows, self::FINAL_KEEP_SECONDS);
            }
            foreach ($rows as [$page, $h, $n]) $out[$page][$h] = ($out[$page][$h] ?? 0) + $n;
            if ($b === $end) break;
        }

        return $out;
    }

    /**
     * Ang chatblast na naipadala (hindi test) kada pangalan ng page, kind at oras ([page_name => [kind => [oras => bilang]]]),
     * isang basa ng araw gaya ng dati, kasama ang page_name sa GROUP BY.
     * @return array<string, array<string, array<int, int>>>
     */
    private function chatblastCounts(string $start, string $end): array
    {
        $out = [];
        if (!Schema::hasTable('botcake_messages')) return $out;
        foreach (Company::scope(DB::table('botcake_messages'), 'page_name')->where('is_test', false)->where('status', 'sent')->where('sent_at', '>=', $start)->where('sent_at', '<', $end)
            ->selectRaw('page_name, substr(sent_at, 12, 2) as h, kind, count(*) as n')->groupByRaw('page_name, substr(sent_at, 12, 2), kind')->get() as $r) {
            $out[(string) $r->page_name][(string) $r->kind][(int) $r->h] = ($out[(string) $r->page_name][(string) $r->kind][(int) $r->h] ?? 0) + (int) $r->n;
        }

        return $out;
    }

    /**
     * Volume by hour: what came in and what went out, so a slow hour can be read against how busy it was. Chats received
     * (the same chats the speed table counts, on the bot or not), the bot's replies sent (Botcake and Forbeast, from the
     * same read as "pushed"), the sequence steps sent, and the chatblast messages sent per kind. Chats and replies follow
     * the bot filter like the rest of the page; sequences and chatblast count every bot (they share the page's Botcake
     * rate either way). The page filter applies to all. Spec 306: from the day's counts per page (sequenceCounts,
     * chatblastCounts), not a query per filter.
     * @return array{hours: array<int, ?array>, total: array, kinds: string[]}
     */
    private static function volume(int $nowHour, array $hours, array $push, array $sequences, array $blast): array
    {
        $kinds = array_keys($blast);
        sort($kinds);
        $row = function (?int $h) use ($hours, $push, $sequences, $blast, $kinds): array {
            $pick = fn (array $byHour) => $h === null ? array_sum($byHour) : ($byHour[$h] ?? 0);
            $b = $h === null ? null : $hours[$h];
            $received = $h === null ? array_sum(array_map(fn ($x) => $x['n'] + $x['off'], $hours)) : $b['n'] + $b['off'];
            $p = $h === null ? $push['total'] : $push['hours'][$h];
            $chatblast = [];
            foreach ($kinds as $k) $chatblast[$k] = $pick($blast[$k]);
            $replies = $p['pushed'] + $p['botcake'];
            $seq = $pick($sequences);

            return ['received' => $received, 'replies' => $replies, 'sequences' => $seq, 'chatblast' => $chatblast,
                'sent' => $replies + $seq + array_sum($chatblast)];
        };

        return ['kinds' => $kinds, 'hours' => array_map(fn ($h) => $h > $nowHour ? null : ['hour' => $h] + $row($h), range(0, 23)), 'total' => $row(null)];
    }

    /**
     * Ang Sequences, o ang tala na hindi ito nakuwenta (too_large) kapag lumampas sa badyet ng memory o nagka-error: ang
     * ibang section ng screen ay buo pa rin, hindi 500.
     */
    private function sequencesSection(array $f, string $start, string $end, int $nowHour): array
    {
        try {
            return $this->sequences($f, $start, $end, $nowHour);
        } catch (\Throwable $e) {
            report($e);

            return ['too_large' => true, 'hours' => array_fill(0, 24, null), 'total' => null, 'slowest' => []];
        } finally {
            // Spec 306: ang hangganan ng bawat SELECT (web request lang) ay hindi lumalampas sa kuwentang ito.
            if ($this->sequenceDeadline !== null) self::resetStatementLimit();
            $this->sequenceDeadline = null;
        }
    }

    /**
     * Ang [$from, $to) na hinati kada oras. Ang MySQL driver ay hawak ang buong resulta ng isang query sa memory kahit
     * cursor, kaya ang buong araw ay binabasa nang paisa-isang oras; ang pagkakasunod (kapag may orderBy) ay pareho.
     * @return \Generator<int, array{0: string, 1: string}>
     */
    private static function windows(string $from, string $to): \Generator
    {
        for ($a = $from, $t = strtotime($from); $a < $to; $a = $b) {
            $t += 3600;
            $b = min(date('Y-m-d H:i:s', $t), $to);
            yield [$a, $b];
        }
    }

    /** Ang memory na puwedeng abutin ng request habang kinukuwenta ang Sequences: 3/4 ng memory_limit (walang hangganan kapag -1). */
    protected function sequenceBudget(): int
    {
        $limit = ini_parse_quantity((string) ini_get('memory_limit'));

        return $limit > 0 ? intdiv($limit * 3, 4) : PHP_INT_MAX;
    }

    /**
     * Ang hangganang oras ng Sequences sa isang web request (segundo): bago ang 30 s ng php-fpm, para ang sagot ay ang tala
     * na too_large at hindi ang timeout ng server. Ang console (ang warm ng default na view) ay walang hangganan.
     */
    public const SEQUENCE_SECONDS = 20;

    /** Ang segundo na puwedeng gamitin ng Sequences sa request na ito; null = walang hangganan (console). */
    protected function sequenceSeconds(): ?float
    {
        return app()->runningInConsole() ? null : (float) self::SEQUENCE_SECONDS;
    }

    /** Ang oras (microtime) na hindi na dapat lampasan ng kuwenta ng Sequences na tumatakbo; null = walang hangganan. */
    private ?float $sequenceDeadline = null;

    private function checkBudget(int $budget): void
    {
        if (memory_get_usage(true) > $budget) throw new \OverflowException('Speed: the sequences section is over its memory budget.');
        if ($this->sequenceDeadline !== null && microtime(true) > $this->sequenceDeadline) throw new \OverflowException('Speed: the sequences section is over its time budget.');
        // Spec 306: ang susunod na SELECT ay may hangganan din ng natitirang oras (MySQL), kaya ang isang mabagal na basa ay
        // hindi lumalampas sa badyet; ang timeout ay nagiging too_large gaya ng ibang pagpalya.
        if ($this->sequenceDeadline !== null) self::setStatementLimit($this->sequenceDeadline - microtime(true));
    }

    /** Ang isang oras o ang araw ng pushed → sent sa Meta: pushed (Forbeast), measured, average, median, p90, max, unconfirmed, botcake. */
    private static function pushRow(array $b): array
    {
        $s = self::stats($b['secs']);

        return ['pushed' => $b['pushed'], 'measured' => $s['n'], 'avg' => $s['avg'], 'median' => $s['median'], 'p90' => $s['p90'], 'max' => $s['max'],
            'unconfirmed' => $b['unconfirmed'], 'botcake' => $b['botcake']];
    }

    /**
     * Ang segundo ng unang sagot kada page, para sa mga mensaheng dumating sa [$from, $to), parehong tuntunin ng screen
     * (nasa bot lang; hindi ang attachment na sadyang hindi sinasagot o ang kopya ng Botcake). Ang sagot ay hanggang $until
     * lang; ang hindi pa nasasagot ay wala sa listahan. Para sa banner ng mga problema ("mabagal").
     * @return array<string, int[]>
     */
    public function pageSeconds(string $from, string $to, string $until): array
    {
        $spans = BotHealth::flowSpans();
        [$keys, $ats, $ids] = [[], [], []];
        $chats = Company::scope(DB::table('botcake_chats'), 'page_id', null, 'id')->where('received_at', '>=', $from)->where('received_at', '<', $to)->select(['id', 'page_id', 'psid', 'received_at', 'payload'])->cursor();
        $seen = [];
        foreach ($chats as $c) {
            $payload = json_decode((string) $c->payload, true) ?: [];
            if (!empty($payload['_ignored']) || !empty($payload['_standby']) || !empty($payload[ChatbotInbound::AD_OPEN]) || !self::hadFlow($spans, (string) $c->page_id, $c->received_at) || self::seenTwice($seen, $c, $ids)) continue;
            $ids[] = (int) $c->id;
            $keys[] = [(string) $c->page_id, $c->page_id . ':' . $c->psid];
            $ats[] = strtotime($c->received_at);
        }
        // Spec 370: the failed sends too (same query), so a failed message answered only for a later one is left out, as on the screen.
        $replies = $this->replies($from, $until, null, array_fill_keys(array_column($keys, 1), true), null, true);
        $out = [];
        foreach ($keys as $i => [$page, $key]) {
            [$secs, , , $own] = self::firstReply($replies, $key, $ats[$i]);
            if ($secs === null || !self::ownReply(self::failedBefore($replies, $key, $ats[$i], true)[0], $own, $ids[$i])) continue;
            $out[$page][] = $secs;
        }

        return $out;
    }

    /**
     * Ang parehong mensahe na naitala nang dalawang beses (parehong page, PSID at oras ng dating, karaniwang magkasunod na
     * ID) ay isang mensahe lang: ang doble ay dodoble rin ang bigat ng sagot nito sa average. true kapag nakita na.
     * Spec 370: $ids (the kept messages' IDs, in order; the caller adds this message's next) keeps the highest ID of the
     * message and its doubles, so a reply to a double is the message's own reply.
     */
    private static function seenTwice(array &$seen, object $c, array &$ids): bool
    {
        $k = $c->page_id . ':' . $c->psid . ':' . $c->received_at;
        if (isset($seen[$k])) {
            $ids[$seen[$k]] = max($ids[$seen[$k]], (int) $c->id);

            return true;
        }
        $seen[$k] = count($ids);

        return false;
    }

    /**
     * Spec 370: false when a message had a failed send ($tries) and the first reply sent after it answers a later message
     * of the same customer ($own, that reply's chat_id, is above the message's ID $id): the message was never answered,
     * so it is "never sent", not a slow reply. A reply with no chat_id, or for an earlier message, keeps today's timing.
     */
    private static function ownReply(int $tries, ?int $own, int $id): bool
    {
        return $tries === 0 || $own === null || $own <= $id;
    }

    /**
     * Ang mga pumalyang padala ng Main Flow o AI (hindi sequence) sa customer mula sa mensahe ($at): bago ang unang
     * naipadalang sagot kapag may sagot ($answered; ayon sa pagkakasunod ng pagbasa, sent_at at ID, kaya pati ang pumalya
     * sa parehong segundo ng sagot), o sa loob ng MAX_WAIT_SECONDS kapag wala. [bilang, [code, subcode] ng Meta ng huli];
     * [0, null] kapag wala.
     */
    private static function failedBefore(array $replies, string $key, int $at, bool $answered): array
    {
        $fails = $replies['failed_at'][$key] ?? [];
        if (!$fails) return [0, null];
        $lo = 0;
        if ($answered) {
            $times = $replies['at'][$key];
            $hi = count($times);
            while ($lo < $hi) {
                $mid = intdiv($lo + $hi, 2);
                $times[$mid] >= $at ? $hi = $mid : $lo = $mid + 1;
            }
        }
        [$n, $last] = [0, null];
        foreach ($fails as $i => $t) {
            if ($t < $at) continue;
            // failed_pos: ilang naipadala ng customer ang nabasa bago ang pumalyang ito; lampas sa unang sagot = pagkatapos na nito.
            if ($answered ? $replies['failed_pos'][$key][$i] > $lo : $t > $at + self::MAX_WAIT_SECONDS) break;
            $n++;
            $last = $i;
        }

        return [$n, $last === null ? null : $replies['failed_err'][$key][$last]];
    }

    /** Ang code at subcode ng Meta mula sa error ng padala ("… (#551) subcode 1545041"); ang ibang teksto ay hindi kinukuha. */
    private static function metaError(?string $error): array
    {
        $error = (string) $error;

        return [preg_match('/\(#(\d{1,9})\)/', $error, $m) ? (int) $m[1] : null, preg_match('/\bsubcode (\d{1,12})\b/', $error, $m) ? (int) $m[1] : null];
    }

    private static function hadFlow(array $spans, string $page, string $at): bool
    {
        return isset($spans[$page]) && BotHealth::hadFlow($spans[$page], $at);
    }

    /**
     * Ang mga padala ng bot na naipadala (sent o partial; hindi ang test, pumalya, skipped o ang sequence step na hindi
     * sagot) sa mga customer na $want, kada page + PSID, ayon sa sent_at: ang sent_at (at), ang totoong oras (real), kung
     * kumpirmado (confirmed) at ang chat ng takbo (chat). Ang real, confirmed at chat ng bawat isa ay ang sa pinakamaagang
     * totoong oras mula rito pababa (sunod-sunod ang padala kada PSID, pero hindi umaasa rito). Mga scalar lang, para
     * magaan ang isang buong araw. $each: tinatawag sa bawat row ng query (lahat ng customer), para sa ibang bilang mula
     * sa parehong pagbasa (ang naipadala lang). $failed: pati ang pumalyang padala, sa parehong query, bilang failed_at
     * (sent_at), failed_err ([code, subcode] ng Meta) at failed_pos (ilang naipadala ang nauna rito) kada customer na $want.
     * @return array{at: array<string, int[]>, real: array<string, int[]>, confirmed: array<string, bool[]>, chat: array<string, array<int, ?int>>, failed_at: array<string, int[]>, failed_err: array<string, array>}
     */
    private function replies(string $startAt, string $endAt, ?string $page, array $want, ?\Closure $each = null, bool $failed = false): array
    {
        $out = ['at' => [], 'real' => [], 'confirmed' => [], 'chat' => [], 'own' => [], 'failed_at' => [], 'failed_err' => [], 'failed_pos' => []];
        if (!$want && $each === null) return $out;
        $confirm = ChatbotReply::hasConfirm();
        $cols = array_merge(['page_id', 'psid', 'chat_id', 'sent_at'], $confirm ? ['confirmed_at', 'confirmed_status'] : [], ChatbotReply::hasVia() ? ['via'] : [], $failed ? ['status', 'error'] : []);
        $seqCol = Schema::hasColumn('chatbot_replies', 'sequence_id');
        foreach (self::windows($startAt, $endAt) as [$a, $b]) foreach (Company::scope(DB::table('chatbot_replies'), 'page_id', null, 'id')->where('kind', 'send')->whereIn('status', $failed ? [...SendStatus::DELIVERED, 'failed'] : SendStatus::DELIVERED)
            ->where('sent_at', '>=', $a)->where('sent_at', '<', $b)
            ->when($page !== null, fn ($q) => $q->where('page_id', (int) $page))
            ->when($seqCol, fn ($q) => $q->whereNull('sequence_id'))
            ->orderBy('sent_at')->orderBy('id')->select($cols)->cursor() as $r) {
            if ($failed && $r->status === 'failed') {
                $k = $r->page_id . ':' . $r->psid;
                if (isset($want[$k])) {
                    $out['failed_at'][$k][] = strtotime($r->sent_at);
                    $out['failed_pos'][$k][] = count($out['at'][$k] ?? []);
                    $out['failed_err'][$k][] = self::metaError($r->error);
                }
                continue;
            }
            if ($each !== null) $each($r);
            $k = $r->page_id . ':' . $r->psid;
            if (!isset($want[$k])) continue;
            $real = $confirm && in_array($r->confirmed_status, SendStatus::DELIVERED, true) && $r->confirmed_at !== null;
            $out['at'][$k][] = strtotime($r->sent_at);
            $out['real'][$k][] = strtotime($real ? $r->confirmed_at : $r->sent_at);
            $out['confirmed'][$k][] = $real;
            $out['chat'][$k][] = $r->chat_id === null ? null : (int) $r->chat_id;
        }
        foreach ($out['real'] as $k => $real) {
            for ($i = count($real) - 2; $i >= 0; $i--) {
                if ($real[$i + 1] < $real[$i]) {
                    $real[$i] = $real[$i + 1];
                    $out['confirmed'][$k][$i] = $out['confirmed'][$k][$i + 1];
                    // Spec 370: the reply's own chat_id, kept only where it is replaced (few rows), for ownReply().
                    if ($out['chat'][$k][$i] !== $out['chat'][$k][$i + 1]) $out['own'][$k][$i] = $out['chat'][$k][$i];
                    $out['chat'][$k][$i] = $out['chat'][$k][$i + 1];
                }
            }
            $out['real'][$k] = $real;
        }

        return $out;
    }

    /**
     * Ang mga chat na tumawag sa AI ang takbo (chat ID => kabuuang segundo ng mga sinagot na tawag, created → answered;
     * null kapag walang sinagot). Gaya ng Bot Health: hindi kasama ang hinihintay ng Encode order at ang sync na record.
     * @return array<int, ?int>
     */
    private function aiTimes(string $startAt, string $endAt, ?string $page): array
    {
        if (!Schema::hasTable('chatbot_ai_requests')) return [];
        $out = [];
        $rows = Company::scope(DB::table('chatbot_ai_requests'), 'page_id', null, 'id')->where('created_at', '>=', $startAt)->where('created_at', '<', $endAt)->whereNotNull('chat_id')
            ->where('model', '<>', \App\Services\OrderEncode\FlowEncode::MODEL)->where('status', '<>', 'sync')
            ->when($page !== null, fn ($q) => $q->where('page_id', (int) $page))->select(['chat_id', 'created_at', 'answered_at'])->cursor();
        foreach ($rows as $r) {
            $id = (int) $r->chat_id;
            $out[$id] ??= null;
            if ($r->answered_at !== null) $out[$id] = ($out[$id] ?? 0) + max(0, strtotime($r->answered_at) - strtotime($r->created_at));
        }

        return $out;
    }

    /**
     * Ang segundo hanggang sa unang naipadalang sagot pagkatapos ng $at, kung kumpirmado ang oras, at ang chat ng takbo nito.
     * Spec 370: and the chat_id of that reply itself (the first sent after $at, by sent_at), for ownReply().
     */
    private static function firstReply(array $replies, string $key, int $at): array
    {
        $times = $replies['at'][$key] ?? [];
        [$lo, $hi] = [0, count($times)];
        while ($lo < $hi) {
            $mid = intdiv($lo + $hi, 2);
            $times[$mid] >= $at ? $hi = $mid : $lo = $mid + 1;
        }
        if ($lo === count($times)) return [null, true, null, null];
        $secs = max(0, $replies['real'][$key][$lo] - $at);
        $chat = $replies['chat'][$key][$lo];

        return $secs > self::MAX_WAIT_SECONDS ? [null, true, null, null]
            : [$secs, $replies['confirmed'][$key][$lo], $chat, array_key_exists($lo, $replies['own'][$key] ?? []) ? $replies['own'][$key][$lo] : $chat];
    }

    /** Bilang, average, median, p90 at max ng mga segundo. */
    private static function stats(array $v): array
    {
        return ['n' => count($v), 'avg' => $v ? round(array_sum($v) / count($v), 1) : null, 'median' => BotHealth::median($v),
            'p90' => BotHealth::percentile($v, 90), 'max' => $v ? max($v) : null];
    }

    /** Ang mga numero ng isang oras, araw o bot, mula sa bilang nito (n: nasa bot, off: wala sa bot) at sa mga segundo ng nasagot. */
    private static function row(array $b): array
    {
        $secs = $b['secs'];
        $n = $b['n'];
        $out = ['messages' => $n, 'answered' => count($secs), 'unanswered' => $n - count($secs)]
            + array_intersect_key(self::stats($secs), ['avg' => 1, 'median' => 1, 'p90' => 1, 'max' => 1]);
        foreach (self::WITHIN as $s) {
            $out["within_$s"] = count(array_filter($secs, fn ($v) => $v <= $s));
            $out["pct_$s"] = $n > 0 ? round(100 * $out["within_$s"] / $n, 1) : null;
        }
        $t = self::stats($b['ai_time']);

        return $out + ['not_on_bot' => $b['off'], 'unconfirmed' => $b['unconfirmed'], 'with_ai' => self::stats($b['ai']), 'no_ai' => self::stats($b['flow']),
            'ai_time' => ['avg' => $t['avg'], 'p90' => $t['p90'], 'max' => $t['max']],
            // Not sent: hindi kailanman naipadala (never), naipadala pagkatapos ng pumalya (late, at ang average na hintay nito),
            // at ang bilang ng mga pumalyang padala (attempts).
            'not_sent' => ['never' => $b['never'], 'late' => count($b['late']), 'attempts' => $b['attempts'], 'late_avg' => self::stats($b['late'])['avg']]];
    }

    // ── mga sequence ──────────────────────────────────────────────────────────────────────────────────────────────

    /** Ang padala ng step ay bago ang event ng takbo nito, sa loob nito (ang event ay isinusulat pagkatapos ng takbo). */
    public const STEP_PUSH_SECONDS = 600;
    /** Ang step na due bago maghatinggabi pero tumakbo pagkatapos (naantala o held) ay sa araw pa rin ng due. */
    public const STEP_LATE_SECONDS = 21600;
    public const SLOWEST = 20;

    /**
     * Ang mga step ng sequence ayon sa oras na due: ang due ay ang sequence event (ran, skipped, failed) na may "due" (ang
     * next_send_at noong tumakbo; ang lumang event na wala nito ay sa oras ng event, at walang scheduled → pushed). Ang
     * pushed ay ang sent_at ng unang padala ng step sa Botcake o Forbeast; ang sent ay ang oras ng Meta mula sa send_status
     * (Forbeast). Ang Botcake ay sabay, kaya ang sent nito ay ang pushed (minarkahan, at wala sa pushed → Meta).
     */
    private function sequences(array $f, string $start, string $end, int $nowHour): array
    {
        $budget = $this->sequenceBudget();
        $secs = $this->sequenceSeconds();
        $this->sequenceDeadline = $secs === null ? null : microtime(true) + $secs;
        if ($secs !== null) self::setStatementLimit($secs);
        $blank = ['due' => 0, 'sent' => 0, 'failed' => 0, 'skipped' => 0, 'none' => 0, 'botcake' => 0, 'push' => [], 'meta' => [], 'sent_d' => []];
        $hours = array_fill(0, 24, $blank);
        $total = $blank;
        $late = date('Y-m-d H:i:s', strtotime($end) + self::STEP_LATE_SECONDS);
        // Dalawang basa ng mga event ng araw, walang hawak na row: una ang unang takbo ng bawat customer + sequence ($first)
        // at kung may naunang event nila sa araw bago iyon ($early); pangalawa ang bilang. Ang pangalawa ay ang mga event
        // lang na nakita ng una (hanggang sa ID nito): ang padala ay isinusulat bago ang event, kaya bawat bilang na event ay
        // may padala na nang basahin ang mga padala, gaya ng dati.
        // Iisang listahan kada customer + sequence ($cur): ang oras ng unang event nila sa araw habang wala pang takbo
        // (string), saka 1 sa unang takbo, o 2 kapag may naunang event sa araw bago ang takbong iyon.
        [$names, $cur] = [[], []];
        $maxId = $this->stepEvents($f['page_id'], $start, $late, $budget, function (object $e, array $d, bool $run) use (&$names, &$cur): void {
            $at = (string) $e->created_at;
            if ($run) {
                $name = (string) ($d['name'] ?? '');
                $names[$name] = true;
                $k = $e->page_id . ':' . $e->psid . ':' . $name;
                // Ayon sa oras ang basa, kaya ang unang nakita ang pinakamaaga.
                if (!is_int($cur[$k] ?? null)) $cur[$k] = isset($cur[$k]) && $cur[$k] < $at ? 2 : 1;
            }
            if (is_string($d['name'] ?? null)) $cur[$e->page_id . ':' . $e->psid . ':' . $d['name']] ??= $at;
        });
        // Ang kasaysayan bago ang araw: ang huling event lang ng bawat customer + sequence na walang naunang event sa araw
        // bago ang unang takbo nito (ang iba ay may mas bagong event na sa araw mismo).
        $want = [];
        foreach ($cur as $k => $v) {
            if ($v !== 1) continue;
            [$page, $psid, $name] = explode(':', $k, 3);
            $want[$page . ':' . $psid][$name] = true;
        }
        $last = $this->lastBefore($want, $start, $budget);
        unset($want);
        // Habang binabasa ang araw, kada customer + sequence na may takbo: ang oras ng huling event at ng nauna rito na mas
        // maaga ("huli\nnauna", isang string para magaan), para sa naunang event ng bawat step (originalDue). Simula: ang
        // huling event bago ang araw ('' = wala, o mas bago na ang nasa araw mismo).
        foreach ($cur as $k => $v) {
            if (is_int($v)) $cur[$k] = $last[$k] ?? '';
            else unset($cur[$k]);
        }
        unset($last);
        $delays = $this->stepDelays(array_map('strval', array_keys($names)));
        unset($names);
        $sends = $this->stepSends(date('Y-m-d H:i:s', strtotime($start) - self::STEP_PUSH_SECONDS), $late, $f['page_id'], $budget);
        $botOf = $f['bot'] !== null ? BotHealth::botOfPages() : [];
        // Ang 20 pinakamabagal lang ang hawak: min-heap ng [delay, pushed, -bilang], ang pinakamahina ang nasa itaas. Ang
        // tabla ay ayon sa pagkakabasa (oras ng takbo, ID), gaya ng dati.
        $slow = new \SplMinHeap();
        $n = 0;

        $this->stepEvents($f['page_id'], $start, $late, $budget, function (object $e, array $d, bool $run) use ($f, $start, $end, $delays, $sends, $botOf, $slow, &$cur, &$n, &$hours, &$total): void {
            $created = (string) $e->created_at;
            $prev = null;
            if ($run) {
                // Ang naunang event: ang pinakahuli na mas maaga sa takbong ito (ang parehong segundo ay hindi).
                [$c, $p] = explode("\n", $cur[$e->page_id . ':' . $e->psid . ':' . (string) ($d['name'] ?? '')] ?? '', 2) + [1 => null];
                if ($c !== '') $prev = $c < $created ? $c : $p;
            }
            // Ang event na ito ay kasaysayan din ng mga susunod (pagkatapos kuwentahin ang naunang event nito).
            if (is_string($d['name'] ?? null)) {
                $h = $e->page_id . ':' . $e->psid . ':' . $d['name'];
                if (isset($cur[$h])) {
                    $c = strstr($cur[$h], "\n", true);
                    if ($c === false) $c = $cur[$h];
                    if ($created > $c) $cur[$h] = $c === '' ? $created : $created . "\n" . $c;
                }
            }
            if (!$run) return;
            $n++;
            $due = self::originalDue($d, $prev, $delays);
            $at = $due ?? (string) $e->created_at;
            if ($at < $start || $at >= $end) return;
            if ($f['bot'] !== null && ($botOf[(string) $e->page_id] ?? ChatbotConnections::BOTS[0]) !== $f['bot']) return;

            $op = $d['op'];
            $row = null;
            if ($op === 'ran') {
                $row = self::stepSend($sends[$e->page_id . ':' . $e->psid . ':' . (int) ($d['step'] ?? 0)] ?? '', $d['sequence_id'] ?? null, strtotime((string) $e->created_at));
                $op = $row === null ? 'none' : ($row['delivered'] ? 'sent' : 'failed');
            }
            $h = &$hours[(int) substr($at, 11, 2)];
            foreach ([&$h, &$total] as &$b) {
                $b['due']++;
                if (isset($b[$op])) $b[$op]++;
                if ($op !== 'sent') continue;
                if ($due !== null) $b['push'][] = max(0, $row['pushed'] - strtotime($due));
                if ($row['meta'] !== null) $b['meta'][] = max(0, $row['meta'] - $row['pushed']);
                if ($row['botcake']) $b['botcake']++;
                // Spec 301: due → sent, ang delay na nararamdaman ng customer (Meta kapag kumpirmado, kung hindi ay ang pushed; ang Botcake ay sabay).
                if ($due !== null) $b['sent_d'][] = max(0, ($row['meta'] ?? $row['pushed']) - strtotime($due));
            }
            unset($b, $h);
            if ($op !== 'sent') return;
            $sent = $row['meta'] ?? ($row['botcake'] ? $row['pushed'] : null);
            $item = [max(0, ($sent ?? $row['pushed']) - strtotime($due ?? date('Y-m-d H:i:s', $row['pushed']))), $row['pushed'], -$n,
                [$e->page_id, (string) ($d['name'] ?? ''), (int) ($d['step'] ?? 0), $due, $row, $sent]];
            if ($slow->count() < self::SLOWEST) {
                $slow->insert($item);
            } elseif ($item > $slow->top()) {
                $slow->extract();
                $slow->insert($item);
            }
        }, $maxId);

        $top = [];
        foreach ($slow as $item) $top[] = $item;
        usort($top, fn ($a, $b) => [$b[0], $b[1], $b[2]] <=> [$a[0], $a[1], $a[2]]);
        $pageNames = \App\Models\BotcakeChat::pageMap();
        $slowest = array_map(function (array $item) use ($pageNames): array {
            [$delay, , , [$page, $name, $step, $due, $row, $sent]] = $item;

            return ['page' => $pageNames[(string) $page] ?? 'Page ' . $page, 'sequence' => mb_substr($name, 0, 120), 'step' => $step,
                'scheduled' => $due, 'pushed' => date('Y-m-d H:i:s', $row['pushed']), 'sent' => $sent === null ? null : date('Y-m-d H:i:s', $sent),
                'scheduled_to_pushed' => $due === null ? null : max(0, $row['pushed'] - strtotime($due)),
                'pushed_to_meta' => $row['meta'] === null ? null : max(0, $row['meta'] - $row['pushed']),
                'delay' => $delay, 'sent_is_pushed' => $row['botcake']];
        }, $top);

        $out = fn ($b) => ['due' => $b['due'], 'sent' => $b['sent'], 'failed' => $b['failed'], 'skipped' => $b['skipped'], 'no_message' => $b['none'], 'botcake' => $b['botcake'],
            'scheduled_to_pushed' => self::delayStats($b['push']), 'pushed_to_meta' => self::delayStats($b['meta']), 'due_to_sent' => self::delayStats($b['sent_d'])];

        return ['hours' => array_map(fn ($h) => $h > $nowHour ? null : ['hour' => $h] + $out($hours[$h]), range(0, 23)), 'total' => $out($total),
            'slowest' => $slowest];
    }

    /** Ang mga op ng sequence event na kasaysayan ng step (ang mga sandaling itinakda ng subscribe at ng advance ang next_send_at). */
    private const HISTORY_OPS = ['subscribed', 'ran', 'skipped', 'failed'];

    /**
     * Ang mga sequence event (subscribed, ran, skipped, failed) sa [$from, $to), ayon sa oras at ID, isa-isang ibinibigay
     * sa $each kasama ang detail at kung takbo ito ($run: ran, skipped, failed); kada oras ang query at walang row na
     * itinatago. $upTo: ang mga event hanggang sa ID na ito lang. Ibinabalik ang pinakamataas na ID na nabasa (0 kapag wala).
     */
    private function stepEvents(?string $page, string $from, string $to, int $budget, \Closure $each, ?int $upTo = null): int
    {
        $maxId = 0;
        foreach (self::windows($from, $to) as [$a, $b]) {
            $rows = Company::scope(DB::table('chatbot_events'), 'page_id', null, 'id')->where('type', 'sequence')->where('created_at', '>=', $a)->where('created_at', '<', $b)
                ->when($page !== null, fn ($q) => $q->where('page_id', (int) $page))->when($upTo !== null, fn ($q) => $q->where('id', '<=', $upTo))
                ->orderBy('created_at')->orderBy('id')->select(['id', 'page_id', 'psid', 'detail', 'created_at'])->cursor();
            foreach ($rows as $e) {
                $maxId = max($maxId, (int) $e->id);
                $d = json_decode((string) $e->detail, true);
                if (is_array($d) && in_array($d['op'] ?? null, self::HISTORY_OPS, true)) $each($e, $d, $d['op'] !== 'subscribed');
            }
            $this->checkBudget($budget);
        }

        return $maxId;
    }

    /** Ilang customer ang binabasa sa isang query ng lastBefore(), at ilang event ng bawat isa (ang pinakabago) kada basa. */
    private const HISTORY_CUSTOMERS = 250;
    private const HISTORY_ROWS = 10;

    /**
     * Ang huling sequence event (subscribed, ran, skipped, failed) bago ang $before ng bawat customer + sequence sa $want
     * (page:PSID => [pangalan => true]), kada page:PSID:pangalan. Hindi ang buong kasaysayan: kada customer ang
     * HISTORY_ROWS na pinakabagong sequence event sa index nito (page_id, psid, created_at), pababa; ang customer na wala
     * pa ang lahat ng sequence nito sa mga iyon ay binabasa ulit mula sa pinakaluma na nabasa. HISTORY_CUSTOMERS na customer
     * sa isang query (UNION ALL ng tig-isang maikling basa).
     * @return array<string, string>
     */
    private function lastBefore(array $want, string $before, int $budget): array
    {
        $out = [];
        if (!$want) return $out;
        // Ang index ng customer ang ginagamit: sa (type, created_at) ay pinili ng planner (nakita sa SQLite) ang lahat ng
        // sequence event bago ang araw, kada customer. Kapag wala ang index (ibang pangalan), walang hint.
        $index = 'chatbot_events_page_id_psid_created_at_index';
        if (!Schema::hasIndex('chatbot_events', $index)) $index = null;
        // Ang SQL ng isang customer (unang basa, at ang kasunod mula sa pinakaluma na nabasa), isang beses binubuo; ang query
        // ay ang mga ito na pinagdugtong (UNION ALL), bawat isa ay derived table para pareho sa MySQL at SQLite.
        $one = fn (\Closure $range) => DB::table('chatbot_events')->when($index !== null, fn ($q) => $q->forceIndex($index))->where('page_id', 0)->where('psid', 0)->where('type', 'sequence')
            ->where($range)->orderByDesc('created_at')->orderByDesc('id')->limit(self::HISTORY_ROWS)->select(['id', 'page_id', 'psid', 'detail', 'created_at'])->toSql();
        $sql = [$one(fn ($w) => $w->where('created_at', '<', '')), $one(fn ($w) => $w->where('created_at', '<', '')->orWhere(fn ($x) => $x->where('created_at', '')->where('id', '<', 0)))];
        $from = array_fill_keys(array_keys($want), null);
        while ($from) {
            $next = [];
            foreach (array_chunk($from, self::HISTORY_CUSTOMERS, true) as $chunk) {
                [$parts, $bindings] = [[], []];
                foreach ($chunk as $pair => $after) {
                    [$page, $psid] = explode(':', (string) $pair, 2);
                    $parts[] = 'select * from (' . $sql[$after === null ? 0 : 1] . ') as h' . count($parts);
                    array_push($bindings, (int) $page, (int) $psid, 'sequence', ...($after === null ? [$before] : [$after[0], $after[0], $after[1]]));
                }
                // Kada customer: ilang row ang dumating, ang pinakaluma (created_at, ID), at ang mga sequence na nakita.
                [$rows, $oldest, $found] = [[], [], []];
                foreach (DB::cursor(implode(' union all ', $parts), $bindings) as $r) {
                    $pair = $r->page_id . ':' . $r->psid;
                    $rows[$pair] = ($rows[$pair] ?? 0) + 1;
                    $t = (string) $r->created_at;
                    if (!isset($oldest[$pair]) || [$t, (int) $r->id] < $oldest[$pair]) $oldest[$pair] = [$t, (int) $r->id];
                    $d = json_decode((string) $r->detail, true);
                    if (!is_array($d) || !is_string($d['name'] ?? null) || !in_array($d['op'] ?? null, self::HISTORY_OPS, true) || !isset($want[$pair][$d['name']])) continue;
                    $k = $pair . ':' . $d['name'];
                    if (!isset($out[$k]) || $t > $out[$k]) $out[$k] = $t;
                    $found[$pair][$d['name']] = true;
                }
                foreach ($chunk as $pair => $_) {
                    $want[$pair] = array_diff_key($want[$pair], $found[$pair] ?? []);
                    // Wala nang hinahanap, o naubos na ang kasaysayan ng customer (kulang sa HISTORY_ROWS ang dumating).
                    if (!$want[$pair] || ($rows[$pair] ?? 0) < self::HISTORY_ROWS) unset($want[$pair]);
                    else $next[$pair] = $oldest[$pair];
                }
                $this->checkBudget($budget);
            }
            $from = $next;
        }

        return $out;
    }

    /**
     * Ang delay ng bawat step ng mga sequence na may pangalang $names (sequence ID:position => [amount, unit]) at ang ID
     * ng bawat pangalan (name:pangalan => ID).
     * @return array<string, array{0: int, 1: string}|int>
     */
    private function stepDelays(array $names): array
    {
        $delays = [];
        if ($names && Schema::hasTable('chatbot_sequence_steps')) {
            $ids = DB::table('chatbot_sequences')->whereIn('name', $names)->pluck('id', 'name');
            foreach (DB::table('chatbot_sequence_steps')->whereIn('sequence_id', $ids->values()->all())->get(['sequence_id', 'position', 'delay_amount', 'delay_unit']) as $s) {
                $delays[$s->sequence_id . ':' . $s->position] = [(int) $s->delay_amount, (string) $s->delay_unit];
            }
            foreach ($ids as $name => $id) $delays['name:' . $name] = (int) $id;
        }

        return $delays;
    }

    /**
     * Ang orihinal na due ng step: ang delay nito mula sa naunang event ng customer sa sequence ($prev: subscribe o naunang
     * step, gaya ng kinuwenta ng subscribe at advance), dahil ang next_send_at ay inuusog ng retry (lock, AI na hinihintay,
     * bot paused). Kapag walang naunang event o step (luma o binura), ang "due" ng event; kung wala rin, null.
     */
    private static function originalDue(array $d, ?string $prev, array $delays): ?string
    {
        $recorded = is_string($d['due'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $d['due']) ? $d['due'] : null;
        $name = (string) ($d['name'] ?? '');
        $id = is_int($d['sequence_id'] ?? null) ? $d['sequence_id'] : ($delays['name:' . $name] ?? null);
        $delay = $id !== null ? ($delays[$id . ':' . (int) ($d['step'] ?? 0)] ?? null) : null;
        if ($delay === null || $prev === null) return $recorded;

        return ChatbotSequences::dueAt(\Carbon\Carbon::parse($prev), $delay[0], $delay[1])->format('Y-m-d H:i:s');
    }

    /** Ang laki ng isang padala sa stepSends(): pack('JJJC') = sent_at, sequence ID, oras ng Meta, flags. */
    private const SEND_BYTES = 25;
    private const SEND_DELIVERED = 1;
    private const SEND_BOTCAKE = 2;
    private const SEND_META = 4;

    /**
     * Ang mga padala ng sequence step (kind send), kada page:PSID:step, ayon sa sent_at. Siksik para magaan ang buong
     * araw: bawat padala ay SEND_BYTES sa isang string (sent_at, sequence ID, oras ng Meta kapag Forbeast at kumpirmado,
     * flags), binabasa ng stepSend().
     * @return array<string, string>
     */
    private function stepSends(string $startAt, string $endAt, ?string $page, int $budget): array
    {
        if (!Schema::hasColumn('chatbot_replies', 'sequence_id')) return [];
        $confirm = ChatbotReply::hasConfirm();
        $via = ChatbotReply::hasVia();
        $cols = array_merge(['page_id', 'psid', 'sequence_id', 'sequence_step', 'status', 'sent_at'], $confirm ? ['confirmed_at', 'confirmed_status'] : [], $via ? ['via'] : []);
        $out = [];
        foreach (self::windows($startAt, $endAt) as [$a, $b]) {
            $rows = Company::scope(DB::table('chatbot_replies'), 'page_id', null, 'id')->where('kind', 'send')->whereNotNull('sequence_id')->where('sent_at', '>=', $a)->where('sent_at', '<', $b)
                ->when($page !== null, fn ($q) => $q->where('page_id', (int) $page))->orderBy('sent_at')->orderBy('id')->select($cols)->cursor();
            foreach ($rows as $r) {
                $real = $confirm && in_array($r->confirmed_status, SendStatus::DELIVERED, true) && $r->confirmed_at !== null;
                $botcake = !Gateways::valid($via ? $r->via : null);
                $meta = $real && !$botcake;
                $k = $r->page_id . ':' . $r->psid . ':' . (int) $r->sequence_step;
                $out[$k] ??= '';
                $out[$k] .= pack('JJJC', strtotime($r->sent_at), (int) $r->sequence_id, $meta ? strtotime($r->confirmed_at) : 0,
                    (in_array($r->status, SendStatus::DELIVERED, true) ? self::SEND_DELIVERED : 0) | ($botcake ? self::SEND_BOTCAKE : 0) | ($meta ? self::SEND_META : 0));
            }
            $this->checkBudget($budget);
        }

        return $out;
    }

    /**
     * Ang padala ng isang takbo ng step: ang mga padala ng step sa loob ng STEP_PUSH_SECONDS bago ang event. pushed = ang
     * unang padala; ang sent sa Meta ay ang sa unang naipadala. null kapag walang padala.
     * @return array{pushed: int, delivered: bool, meta: ?int, botcake: bool}|null
     */
    private static function stepSend(string $sends, mixed $sequenceId, int $ranAt): ?array
    {
        $pushed = $first = null;
        for ($o = 0, $len = strlen($sends); $o < $len; $o += self::SEND_BYTES) {
            $s = unpack('Jat/Jseq/Jmeta/Cflags', $sends, $o);
            if ($s['at'] > $ranAt || $s['at'] < $ranAt - self::STEP_PUSH_SECONDS || (is_int($sequenceId) && $s['seq'] !== $sequenceId)) continue;
            $pushed ??= $s;
            if ($s['flags'] & self::SEND_DELIVERED) {
                $first = $s;
                break;
            }
        }
        if ($pushed === null) return null;

        return ['pushed' => $pushed['at'], 'delivered' => $first !== null, 'meta' => $first !== null && ($first['flags'] & self::SEND_META) ? $first['meta'] : null,
            'botcake' => (bool) (($first ?? $pushed)['flags'] & self::SEND_BOTCAKE)];
    }

    /** Bilang, average, p90 at max ng mga delay (segundo). */
    private static function delayStats(array $v): array
    {
        $s = self::stats($v);

        return ['n' => $s['n'], 'avg' => $s['avg'], 'p90' => $s['p90'], 'max' => $s['max']];
    }
}
