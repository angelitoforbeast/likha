<?php

namespace App\Services\Chatbot;

use App\Models\AppSetting;
use App\Models\BotcakeChat;
use App\Support\Company;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;

/**
 * /chatbot/health: gaano kabilis sumagot ang bot, ilang padala ang pumalya at bakit, at ang AI calls: ngayon laban sa
 * kahapon, bawat araw sa range, at ngayon kada oras. Ang mga kahulugan ay nasa spec 134 (inbound, unang sagot, reasons).
 * Isang query kada pamilya ng metric; ang kinukuwenta (walang ilaw at queue) ay naka-cache 5 minuto kada (page, range),
 * kaya ang ilaw ay sumusunod agad sa binago na threshold at ang queue ay laging bago.
 *
 * Spec 368b: every count and list keeps the current company's pages (Company::scope on page_id; no clause with one
 * company), and the cached copies are per company (Company::cacheSuffix: today's keys for the default company).
 */
class BotHealth
{
    public const SETTING = 'bot_health_thresholds';
    public const CACHE_SECONDS = 300;
    public const DEFAULT_DAYS = 7;
    public const MAX_DAYS = 31;
    public const LIST_LIMIT = 20;
    public const BURST_SECONDS = 10;
    /** Ang mensaheng nauna sa referral nang hanggang ganito ay sagot pa rin sa pagbukas ng ad (magkasabay na dating). */
    public const AD_OPEN_LEAD_SECONDS = 60;

    /** Ang mga dahilan ng pumalyang padala, sa pagkakasunod na sinusuri (ang una na tumama ang panalo). */
    public const REASONS = [
        'restricted' => 'Page restricted by Facebook',
        'unreachable' => 'Customer not reachable (#551 / isn\'t available)',
        'permission' => 'Permission error (#2022 / code 10 / #200)',
        'botcake' => 'Botcake error (HTTP 5xx)',
        'window' => 'Outside 24-hour window (#10)',
        'timeout' => 'No answer from Botcake (HTTP 0 / timeout)',
        'other' => 'Other',
    ];

    /**
     * Ang parehong pagbilang ng reason sa lahat ng query (grouped, listahan, kada oras, mga page na may problema). Ang
     * restricted at permission ay sinusuri bago ang window: code 10 ng Meta ang dalawa, kaya ang text ang nagpapasya, at
     * ang code 10 sa raw na hindi tungkol sa window ay permission. Wala pang raw column (bago ma-migrate): ang error lang.
     */
    private static function reasonSql(): string
    {
        $raw = \App\Models\ChatbotReply::hasRaw();

        return "CASE WHEN status = 'sent' THEN 'sent'
        WHEN LOWER(error) LIKE '%temporarily restricted%' OR error LIKE '%1893063%'" . ($raw ? " OR raw LIKE '%1893063%'" : '') . " THEN 'restricted'
        WHEN LOWER(error) LIKE '%#551%' OR LOWER(error) LIKE '%isn''t available%' THEN 'unreachable'
        WHEN error LIKE '%(#2022)%' OR error LIKE '%(#200)%' OR LOWER(error) LIKE '%does not have permission%' THEN 'permission'
        WHEN LOWER(error) LIKE '%(#10)%' THEN 'window'"
            . ($raw ? " WHEN (raw LIKE '%\"code\":10,%' OR raw LIKE '%\"code\":10}%') AND LOWER(raw) NOT LIKE '%window%' THEN 'permission'" : '') . "
        WHEN http >= 500 THEN 'botcake'
        WHEN http = 0 OR LOWER(error) LIKE '%no answer from botcake%' OR LOWER(error) LIKE '%timed out%' THEN 'timeout'
        ELSE 'other' END";
    }

    /**
     * Ang mga ilaw: key => [label, metric ng tile ngayon, unit, "high" (mas mataas ay masama) o "low", amber, red (null: walang red)].
     * Ang failed % ay ang walang "Customer not reachable".
     */
    public const LIGHTS = [
        'reply_p90' => ['First reply p90', 'reply_p90', 's', 'high', 15, 60],
        'reply_max' => ['First reply max', 'reply_max', 's', 'high', 120, null],
        'failed_pct' => ['Failed replies (without customer not reachable)', 'failed_pct_excl', '%', 'high', 3, 10],
        'ai_failed_pct' => ['AI calls failed', 'ai_failed_pct', '%', 'high', 2, 10],
        'ai_p90' => ['AI time p90', 'ai_p90', 's', 'high', 10, null],
        'answered_pct' => ['Answered', 'answered_pct', '%', 'low', 98, 90],
        'sheet_failed' => ['Sheet writes failed', 'sheet_failed', '', 'high', 0, null],
        'queue' => ['Queue now', 'queue', '', 'high', 200, null],
    ];

    /**
     * Ang mga ilaw kada page sa "Pages with problems" (huling PROBLEM_MINUTES): key => [label, unit, amber, red (null:
     * walang red)]. Dito ang hangganan ay "≥". Ang failed % ay ang walang "Customer not reachable", at binibilang lang
     * kapag may page_min_sends na padala ang page; ang blocked ay ang restricted at permission na pumalya. Ang blocked % ay
     * para sa pula lang (ang amber ay ayon sa bilang): kaunting restricted sa maraming padala ay hindi pula.
     */
    public const PAGE_LIGHTS = [
        'page_blocked' => ['Page: restricted or permission failures', '', 1, 10],
        'page_blocked_pct' => ['Page: restricted or permission failures, % of sends', '%', 0, 5],
        'page_failed_pct' => ['Page: failed (without customer not reachable)', '%', 10, 30],
        'page_min_sends' => ['Page: sends needed before its failed % counts', '', 10, null],
    ];
    public const PROBLEM_MINUTES = 60;
    public const PROBLEM_CACHE = 'bot-health:page-problems';
    public const PROBLEM_CACHE_SECONDS = 60;
    public const BANNER_PAGES = 3;

    /** @return array<string, array{amber: int|float, red: int|float|null}> */
    public static function defaultThresholds(): array
    {
        return array_map(fn ($l) => ['amber' => $l[4], 'red' => $l[5]], self::LIGHTS)
            + array_map(fn ($l) => ['amber' => $l[2], 'red' => $l[3]], self::PAGE_LIGHTS);
    }

    /** Ang naka-save na thresholds sa ibabaw ng default; ang sira o kulang na key ay default. */
    public static function thresholds(): array
    {
        $out = self::defaultThresholds();
        $stored = json_decode((string) AppSetting::get(self::SETTING, ''), true);
        if (!is_array($stored)) return $out;
        foreach ($out as $key => $_) {
            $t = $stored[$key] ?? null;
            if (!is_array($t) || !isset($t['amber']) || !is_numeric($t['amber'])) continue;
            $out[$key] = ['amber' => $t['amber'] + 0, 'red' => isset($t['red']) && is_numeric($t['red']) ? $t['red'] + 0 : null];
        }

        return $out;
    }

    // ── mga filter ────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array{page_id: ?string, from: string, to: string} */
    public static function filters(array $q): array
    {
        $today = now()->startOfDay();
        $date = function ($v) {
            if (!is_string($v)) return null;
            $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $v);

            return $d && $d->format('Y-m-d') === $v ? CarbonImmutable::instance($d) : null;
        };
        $to = $date($q['to'] ?? null) ?? CarbonImmutable::instance($today);
        if ($to->gt($today)) $to = CarbonImmutable::instance($today);
        $from = $date($q['from'] ?? null) ?? $to->subDays(self::DEFAULT_DAYS - 1);
        if ($from->gt($to)) $from = $to;
        if ($from->diffInDays($to) > self::MAX_DAYS - 1) $from = $to->subDays(self::MAX_DAYS - 1);
        $page = $q['page_id'] ?? null;
        $bot = $q['bot'] ?? null;

        return ['page_id' => is_string($page) && ctype_digit($page) && strlen($page) <= 30 ? $page : null,
            'from' => $from->toDateString(), 'to' => $to->toDateString(),
            'bot' => is_string($bot) && in_array($bot, ChatbotConnections::bots(), true) ? $bot : null];
    }

    /**
     * Ang bot ng bawat page ngayon (page ID => Botcake, Forbeast o Incepxionbot): chatbot.provider = gateway ay ang aktibong
     * gateway ng page (chatbot.gateway, o ang default), ang iba at ang walang setting ay Botcake. Ngayon lang: ang page na
     * lumipat sa araw ay buong araw sa bot nito ngayon.
     */
    public static function botOfPages(): array
    {
        $settings = app(\App\Services\PageSettings::class);
        // Spec 381: the viewer's pages, and on a shared channel the viewer's own rows (visibleRows), not a name match.
        $gateway = \App\Services\PageSettings::visibleRows(\App\Support\Company::scope(\App\Models\PageSetting::where('provider', \App\Services\ChatbotFields::PROVIDER)->where('key', 'provider')->where('active', true), 'page_name')
            ->get())->filter(fn ($s) => $s->plainValue() === ChatbotProvider::GATEWAY)
            ->map(fn ($s) => $settings->pageKey((string) $s->page_name))->flip();
        $chosen = \App\Services\PageSettings::visibleRows(\App\Support\Company::scope(\App\Models\PageSetting::where('provider', \App\Services\ChatbotFields::PROVIDER)->where('key', Gateways::KEY)->where('active', true), 'page_name')->orderBy('id')
            ->get())->mapWithKeys(fn ($s) => [$settings->pageKey((string) $s->page_name) => (string) $s->plainValue()]);
        $out = [];
        foreach (BotcakeChat::pageMap() as $id => $name) {
            $key = $settings->pageKey((string) $name);
            $out[(string) $id] = isset($gateway[$key]) ? Gateways::label(Gateways::valid($chosen[$key] ?? null) && Gateways::setUp($chosen[$key]) ? $chosen[$key] : Gateways::default()) : ChatbotConnections::BOTS[0];
        }

        return $out;
    }

    /** Ang mga page ID na saklaw ng page at bot na pinili (null = lahat). */
    private static function scope(?string $page, ?string $bot, array $botOf): ?array
    {
        $pages = $page !== null ? [(int) $page] : null;
        if ($bot === null) return $pages;
        $ids = array_map('intval', array_keys(array_filter($botOf, fn ($b) => $b === $bot)));

        return $pages === null ? $ids : array_values(array_intersect($pages, $ids));
    }

    // ── labas ─────────────────────────────────────────────────────────────────────────────────────────────────────

    public function output(array $query): array
    {
        $f = self::filters($query);
        $today = now()->toDateString();
        $payload = Cache::remember('bot-health:' . md5(json_encode([$f, $today])) . Company::cacheSuffix(), self::CACHE_SECONDS, fn () => $this->build($f, $today));
        $queue = $this->queue();
        $payload['queue'] = $queue;
        $payload['thresholds'] = self::thresholds();
        $payload['lights'] = $this->lights($payload['tiles']['today'] + ['queue' => $queue['total']], $payload['thresholds']);
        $payload['real'] = $this->pendingNow($payload['real'] ?? null, $f);

        return $payload;
    }

    /**
     * Ang pending ngayon (laging bago, hindi naka-cache): ang buod at ang bilang kada page sa table. Wala pang send_status
     * (not available): walang pending, para walang maling bilang.
     */
    private function pendingNow(?array $real, array $f): ?array
    {
        if ($real === null) return null;
        $real['pending'] = null;
        if (!$real['available']) return $real;

        $botOf = self::botOfPages();
        $pending = app(RealSendTime::class)->pending(self::scope($f['page_id'], $f['bot'], $botOf));
        $real['pending'] = RealSendTime::summary($pending);
        $rows = array_column($real['pages'], null, 'page_id');
        $names = BotcakeChat::pageMap();
        foreach (array_keys($pending) as $id) $rows[$id] ??= self::realRow((string) $id, $names, $botOf, [], 0);
        foreach ($rows as $id => &$r) {
            $r['pending'] = $pending[$id]['count'] ?? 0;
            $r['oldest'] = $pending[$id]['oldest'] ?? null;
        }
        unset($r);
        // Ang pinakamatagal na pending muna, saka ang pinakamabagal na totoong sagot.
        usort($rows, fn ($a, $b) => [$b['oldest'] ?? -1, $b['real_p90'] ?? -1, $a['page']] <=> [$a['oldest'] ?? -1, $a['real_p90'] ?? -1, $b['page']]);
        $real['pages'] = $rows;

        return $real;
    }

    /** Isang row ng table kada page: ang totoong unang sagot ngayon at ang unconfirmed. */
    private static function realRow(string $id, array $names, array $botOf, array $secs, int $unconfirmed): array
    {
        return ['page_id' => $id, 'page' => $names[$id] ?? 'Page ' . $id, 'bot' => $botOf[$id] ?? ChatbotConnections::BOTS[0],
            'real_median' => self::median($secs), 'real_p90' => self::percentile($secs, 90), 'real_max' => $secs ? max($secs) : null, 'unconfirmed' => $unconfirmed];
    }

    /** @return array{queues: array<string, ?int>, total: ?int, note: ?string} */
    protected function queue(): array
    {
        $bot = (string) config('queue.chatbot_connection');
        $sizes = [];
        foreach ([['chatbot-high', $bot], ['chatbot', $bot], ['encode', (string) config('queue.default')]] as [$name, $connection]) {
            try {
                $sizes[$name] = $this->queueSize($connection, $name);
            } catch (\Throwable) {
                $sizes[$name] = null;
            }
        }
        $unreadable = array_keys(array_filter($sizes, fn ($n) => $n === null));

        return ['queues' => $sizes, 'total' => $unreadable ? null : array_sum($sizes),
            'note' => $unreadable ? 'Cannot read the queue size of ' . implode(', ', $unreadable) . '.' : null];
    }

    protected function queueSize(string $connection, string $queue): int
    {
        return (int) Queue::connection($connection)->size($queue);
    }

    // ── mga page na may problema ──────────────────────────────────────────────────────────────────────────────────

    /**
     * Ang mga page na amber o red sa huling PROBLEM_MINUTES (ang pula muna), bawat isa may pinakabagong 20 pumalya. Ang
     * padala lang (kind send); ang skipped (naka-pause, emergency stop) ay hindi padala ng page kaya wala rito, at ang
     * partial ay may naipadala. Naka-cache PROBLEM_CACHE_SECONDS, kasama ang ilaw (ang pag-save ng thresholds ay
     * nagbubura ng cache), kaya mura ito sa banner ng bawat screen.
     * @return array<int, array<string, mixed>>
     */
    public function problems(): array
    {
        // Ang tingin sa table ay nasa loob ng cache: walang query ang banner habang naka-cache.
        return Cache::remember(self::PROBLEM_CACHE . Company::cacheSuffix(), self::PROBLEM_CACHE_SECONDS,
            fn () => \Illuminate\Support\Facades\Schema::hasTable('chatbot_replies') ? $this->buildProblems(self::thresholds()) : []);
    }

    /**
     * Ang banner sa itaas ng Chatbot at Chatblast: ang mga pulang page (hanggang BANNER_PAGES) at ilan pa. null kapag
     * walang pula o hindi mabasa (ang banner ay hindi dapat makasira ng screen).
     * @return array{pages: array<int, array{page: string, reason: string, since: string}>, more: int}|null
     */
    public function banner(): ?array
    {
        try {
            $red = array_values(array_filter($this->problems(), fn ($p) => $p['light'] === 'red'));
        } catch (\Throwable $e) {
            report($e);
            return null;
        }
        if (!$red) return null;

        return ['pages' => array_map(fn ($p) => ['page' => $p['page'], 'reason' => $p['reason'], 'since' => substr((string) $p['first_at'], 11, 5)],
            array_slice($red, 0, self::BANNER_PAGES)), 'more' => max(0, count($red) - self::BANNER_PAGES)];
    }

    private function buildProblems(array $t): array
    {
        $rows = Company::scope(DB::table('chatbot_replies'), 'page_id', null, 'id')->where('kind', 'send')->whereIn('status', ['sent', 'partial', 'failed'])
            ->where('sent_at', '>=', now()->subMinutes(self::PROBLEM_MINUTES)->format('Y-m-d H:i:s'))
            ->selectRaw('page_id, status, ' . self::reasonSql() . ' as reason, COUNT(*) as n, MIN(sent_at) as first_at, MAX(sent_at) as last_at')
            ->groupBy('page_id', 'status', 'reason')->get();
        $pages = [];
        foreach ($rows as $r) {
            $p = &$pages[(string) $r->page_id];
            $p ??= ['sends' => 0, 'failed' => 0, 'unreachable' => 0, 'reasons' => array_fill_keys(array_keys(self::REASONS), 0), 'first_at' => null, 'last_at' => null];
            $p['sends'] += (int) $r->n;
            if ($r->status === 'failed') {
                $p['failed'] += (int) $r->n;
                if ($r->reason === 'unreachable') {
                    $p['unreachable'] += (int) $r->n;
                } else {
                    $p['reasons'][$r->reason] += (int) $r->n;
                    $p['first_at'] = $p['first_at'] === null ? $r->first_at : min($p['first_at'], $r->first_at);
                    $p['last_at'] = $p['last_at'] === null ? $r->last_at : max($p['last_at'], $r->last_at);
                }
            }
            unset($p);
        }

        $names = BotcakeChat::pageMap();
        $at = fn ($key, $level, $v) => $t[$key][$level] !== null && $v >= $t[$key][$level];
        $out = [];
        foreach ($pages as $id => $p) {
            $counted = $p['failed'] - $p['unreachable'];
            if ($counted <= 0) continue;
            $blocked = $p['reasons']['restricted'] + $p['reasons']['permission'];
            $pct = round($counted / $p['sends'] * 100, 1);
            $enough = $p['sends'] >= $t['page_min_sends']['amber'];
            $blockedPct = round($blocked / $p['sends'] * 100, 1);
            $light = $at('page_blocked', 'red', $blocked) || ($enough && ($at('page_blocked_pct', 'red', $blockedPct) || $at('page_failed_pct', 'red', $pct))) ? 'red'
                : ($at('page_blocked', 'amber', $blocked) || ($enough && $at('page_failed_pct', 'amber', $pct)) ? 'amber' : null);
            if ($light === null) continue;
            $reasons = array_filter($p['reasons']);
            arsort($reasons); // stable: sa tabla, ang nauuna sa REASONS
            // Ang send_*: ang ilaw, dahilan at simula ng mga padala lang (hindi napapalitan ng hindi nasagot sa ibaba).
            $out[(string) $id] = ['page_id' => (string) $id, 'page' => $names[$id] ?? 'Page ' . $id, 'light' => $light, 'sends' => $p['sends'], 'failed' => $p['failed'],
                'unreachable' => $p['unreachable'], 'failed_pct' => $pct, 'blocked' => $blocked, 'reason' => self::REASONS[array_key_first($reasons)],
                'first_at' => $p['first_at'], 'last_at' => $p['last_at'], 'failures' => $this->pageFailures($id), 'unanswered' => 0, 'send_light' => $light, 'send_since' => $p['first_at'],
                'send_reason' => self::REASONS[array_key_first($reasons)]];
        }
        // Ang mga customer na walang sagot mula sa anumang app (echo) sa loob ng ilang minuto: pula ang page kapag sapat ang dami.
        $wait = ChatEchoes::limit('unanswered_minutes');
        foreach (app(ChatEchoes::class)->health()['pages'] as $e) {
            if ($e['unanswered'] < ChatEchoes::limit('unanswered_customers') || Company::ofPageId((string) $e['page_id']) !== Company::current()) continue;
            $text = $e['unanswered'] . ' customers not answered in ' . $wait . ' min';
            $row = $out[$e['page_id']] ?? ['page_id' => $e['page_id'], 'page' => $e['page'], 'light' => null, 'sends' => 0, 'failed' => 0, 'unreachable' => 0,
                'failed_pct' => 0.0, 'blocked' => 0, 'reason' => $text, 'first_at' => $e['first_at'], 'last_at' => '', 'failures' => [], 'send_light' => null];
            if ($row['light'] !== 'red') [$row['reason'], $row['first_at']] = [$text, $e['first_at']];
            $out[$e['page_id']] = ['light' => 'red', 'unanswered' => $e['unanswered']] + $row;
        }
        $out = array_values($out);
        usort($out, fn ($a, $b) => [$a['light'] !== 'red', -$a['blocked'], -$a['failed_pct'], $a['page']] <=> [$b['light'] !== 'red', -$b['blocked'], -$b['failed_pct'], $b['page']]);

        return $out;
    }

    /** Ang pinakabagong 20 pumalyang padala ng page (huling 24 oras), may link sa usapan sa Inbox. Walang text ng customer. */
    private function pageFailures(string $pageId): array
    {
        return DB::table('chatbot_replies')->where('kind', 'send')->where('status', 'failed')->where('page_id', (int) $pageId)
            ->where('sent_at', '>=', now()->subDay()->format('Y-m-d H:i:s'))->orderByDesc('sent_at')->orderByDesc('id')->limit(self::LIST_LIMIT)
            ->selectRaw('id, psid, error, sent_at, ' . self::reasonSql() . ' as reason')->get()
            ->map(fn ($r) => ['at' => $r->sent_at, 'reason' => self::REASONS[$r->reason], 'error' => mb_substr((string) $r->error, 0, 150),
                'inbox' => $r->psid ? route('chatbot.inbox', ['page_id' => $pageId, 'psid' => (string) $r->psid], false) : null])->all();
    }

    // ── mga ilaw ──────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string, array{label: string, value: mixed, light: string, rule: string}> */
    public function lights(array $today, array $thresholds): array
    {
        $out = [];
        $rank = ['none' => 0, 'green' => 1, 'amber' => 2, 'red' => 3];
        $worst = 'none';
        foreach (self::LIGHTS as $key => [$label, $metric, $unit, $dir]) {
            $t = $thresholds[$key];
            $v = $today[$metric] ?? null;
            $sign = $dir === 'high' ? '>' : '<';
            $u = $unit === '' ? '' : ' ' . $unit;
            $light = 'none';
            if ($v !== null) {
                $past = fn ($limit) => $limit !== null && ($dir === 'high' ? $v > $limit : $v < $limit);
                $light = $past($t['red']) ? 'red' : ($past($t['amber']) ? 'amber' : 'green');
            }
            if ($rank[$light] > $rank[$worst]) $worst = $light;
            $out[$key] = ['label' => $label, 'value' => $v, 'light' => $light,
                'rule' => "$sign {$t['amber']}$u amber" . ($t['red'] !== null ? ", $sign {$t['red']}$u red" : '')];
        }
        $out['overall'] = ['label' => 'Overall', 'value' => null, 'light' => $worst, 'rule' => 'The worst light of the rules above'];

        return $out;
    }

    // ── pagkuwenta ────────────────────────────────────────────────────────────────────────────────────────────────

    private function build(array $f, string $today): array
    {
        $yesterday = CarbonImmutable::parse($today)->subDay()->toDateString();
        // Laging kasama ang ngayon at kahapon para sa mga tile, kahit ibang range ang pinili.
        $start = min($f['from'], $yesterday);
        $end = max($f['to'], $today);
        $botOf = self::botOfPages();
        $pages = self::scope($f['page_id'], $f['bot'], $botOf);

        [$metrics, $inbound] = $this->metrics($start, $end, $pages);
        $days = [];
        for ($d = CarbonImmutable::parse($f['from']); $d->toDateString() <= $f['to']; $d = $d->addDay()) {
            $days[] = ['date' => $d->toDateString()] + $metrics[$d->toDateString()];
        }
        $t = $metrics[$today];
        $y = $metrics[$yesterday];

        $names = BotcakeChat::pageMap();
        $slow = $this->slow($inbound['rows'], $f, $names);
        $real = RealSendTime::ready() ? $this->real($inbound['rows'], $f, $today, $pages, $botOf, $names) : null;

        return [
            'filters' => $f,
            'tiles' => ['dates' => ['today' => $today, 'yesterday' => $yesterday], 'today' => $t, 'yesterday' => $y]
                + $this->deltas($t, $y),
            'days' => $days,
            'hourly' => $this->hourly($inbound['rows'], $today, $pages, $real['available'] ?? false),
            'real' => $real,
            'slow' => $slow,
            'failures' => $this->failures($f, $pages, $names),
            'unreachable_skips' => $this->unreachableSkips($today, $pages, $names),
            'compare' => $this->compare($f['page_id'], $botOf, $yesterday, $today),
        ];
    }

    /**
     * Ang totoong padala (ang pending ay idinadagdag sa output, laging bago): kung may send_status na, ang unconfirmed sa
     * range, ang lag ng Forbeast mula pagtanggap hanggang padala ngayon, at ang totoong unang sagot ngayon kada page.
     */
    private function real(array $rows, array $f, string $today, ?array $pages, array $botOf, array $names): array
    {
        $rst = app(RealSendTime::class);
        $todayAt = $today . ' 00:00:00';
        $tomorrowAt = CarbonImmutable::parse($today)->addDay()->toDateString() . ' 00:00:00';
        $unconfirmed = $rst->unconfirmed($f['from'] . ' 00:00:00', CarbonImmutable::parse($f['to'])->addDay()->toDateString() . ' 00:00:00', $pages);
        $lags = $rst->lags($todayAt, $tomorrowAt, $pages);

        $secs = [];
        foreach ($rows as $r) {
            if ($r['real'] !== null && str_starts_with($r['at'], $today)) $secs[$r['page']][] = $r['real'];
        }
        $out = [];
        foreach (array_unique(array_merge(array_keys($secs), array_keys($unconfirmed))) as $id) {
            $out[] = self::realRow((string) $id, $names, $botOf, $secs[$id] ?? [], $unconfirmed[$id] ?? 0);
        }

        return ['available' => $rst->available(), 'unconfirmed' => array_sum($unconfirmed),
            'lag' => ['n' => count($lags), 'median' => self::median($lags), 'p90' => self::percentile($lags, 90), 'max' => $lags ? max($lags) : null],
            'pages' => $out];
    }

    /**
     * Ang mga metric kada araw mula $start hanggang $end ng mga page na saklaw (null = lahat).
     * @return array{0: array<string, array<string, mixed>>, 1: array} ang metrics kada araw at ang inbound (para sa listahan at oras)
     */
    private function metrics(string $start, string $end, ?array $pages): array
    {
        $startAt = $start . ' 00:00:00';
        $endAt = CarbonImmutable::parse($end)->addDay()->toDateString() . ' 00:00:00';
        $inbound = $this->inbound($startAt, $endAt, $pages);
        $replies = $this->replies($startAt, $endAt, $pages);
        $ai = $this->aiCalls($startAt, $endAt, $pages);
        $orders = $this->orders($startAt, $endAt, $pages);
        $comments = $this->comments($startAt, $endAt, $pages);
        // Ang mensaheng attachment lang na hindi sinagot (ChatAttachments): ang "ignored" event.
        $ignored = Company::scope(DB::table('chatbot_events'), 'page_id', null, 'id')->where('type', 'ignored')->where('created_at', '>=', $startAt)->where('created_at', '<', $endAt)
            ->when($pages !== null, fn ($q) => $q->whereIn('page_id', $pages))
            ->selectRaw('DATE(created_at) as d, COUNT(*) as n')->groupBy('d')->pluck('n', 'd')->map(fn ($n) => (int) $n)->all();
        $adOpens = $this->adOpensWithoutMessage($startAt, $endAt, $pages);

        $metrics = [];
        for ($d = CarbonImmutable::parse($start); $d->toDateString() <= $end; $d = $d->addDay()) {
            $k = $d->toDateString();
            $metrics[$k] = $this->dayMetrics($inbound['days'][$k] ?? [], $replies[$k] ?? [], $ai[$k] ?? [], $orders[$k] ?? 0)
                + ['comments_in' => $comments[$k]['in'] ?? 0, 'comments_replied' => $comments[$k]['sent'] ?? 0, 'comments_failed' => $comments[$k]['failed'] ?? 0,
                    'ignored' => $ignored[$k] ?? 0, 'ad_opens' => $adOpens[$k] ?? 0];
        }

        return [$metrics, $inbound];
    }

    /**
     * Kada araw: ang mga customer (page + PSID) na nagbukas ng ad (ChatbotInbound::AD_OPEN) at hindi sumulat, kaya walang
     * sagot ang bot. "Sumulat" = may chat siya sa page mula AD_OPEN_LEAD_SECONDS bago ang unang pagbukas niya sa araw na
     * iyon hanggang ngayon (minsan nauuna ang mensahe sa referral).
     * @return array<string, int>
     */
    private function adOpensWithoutMessage(string $startAt, string $endAt, ?array $pages): array
    {
        $opens = [];
        foreach (Company::scope(DB::table('botcake_chats'), 'page_id', null, 'id')->whereNotNull('payload->' . ChatbotInbound::AD_OPEN)->where('received_at', '>=', $startAt)->where('received_at', '<', $endAt)
            ->when($pages !== null, fn ($q) => $q->whereIn('page_id', $pages))
            ->selectRaw('page_id, psid, DATE(received_at) as d, MIN(received_at) as first_at')->groupBy('page_id', 'psid', 'd')->get() as $r) {
            $opens[$r->page_id . '|' . $r->psid][] = [(string) $r->d, strtotime((string) $r->first_at)];
        }
        if (!$opens) return [];

        $since = date('Y-m-d H:i:s', strtotime($startAt) - self::AD_OPEN_LEAD_SECONDS);
        $wrote = $byPage = [];
        foreach (array_keys($opens) as $key) {
            [$pageId, $psid] = explode('|', $key, 2);
            $byPage[$pageId][] = $psid;
        }
        // Kada page: ang page_id muna sa query, para magamit ang index ng page + PSID (hindi ang buong table).
        foreach ($byPage as $pageId => $psids) {
            foreach (array_chunk($psids, 1000) as $chunk) {
                foreach (DB::table('botcake_chats')->where('page_id', (string) $pageId)->whereIn('psid', $chunk)->where('received_at', '>=', $since)
                    ->whereNull('payload->' . ChatbotInbound::AD_OPEN)->whereNull('payload->_standby')
                    ->selectRaw('psid, MAX(received_at) as last_at')->groupBy('psid')->get() as $r) {
                    $wrote[$pageId . '|' . $r->psid] = strtotime((string) $r->last_at);
                }
            }
        }
        $out = [];
        foreach ($opens as $key => $days) {
            foreach ($days as [$day, $at]) {
                if (($wrote[$key] ?? 0) < $at - self::AD_OPEN_LEAD_SECONDS) $out[$day] = ($out[$day] ?? 0) + 1;
            }
        }

        return $out;
    }

    /**
     * Ang paghahambing kada bot (ngayon at kahapon), sa page na pinili kung mayroon; hindi sakop ng Bot filter. Ang kusang
     * lipat sa Botcake ay nasa row ng bot na nilipatan (Forbeast), ayon sa "from" ng talaan.
     * @return array<int, array{bot: string, today: array, yesterday: array}>
     */
    private function compare(?string $page, array $botOf, string $yesterday, string $today): array
    {
        $switches = $this->switches($yesterday, $today, $page);
        $out = [];
        foreach (ChatbotConnections::bots() as $bot) {
            [$m] = $this->metrics($yesterday, $today, self::scope($page, $bot, $botOf));
            $row = ['bot' => $bot];
            foreach (['today' => $today, 'yesterday' => $yesterday] as $label => $d) {
                $x = $m[$d];
                $reasons = array_filter($x['reasons']);
                arsort($reasons);
                $row[$label] = [
                    'inbound' => $x['inbound'], 'answered_pct' => $x['answered_pct'], 'reply_median' => $x['reply_median'], 'reply_p90' => $x['reply_p90'],
                    'failed_pct_excl' => $x['failed_pct_excl'],
                    'top_reasons' => array_map(fn ($k) => [self::REASONS[$k], $reasons[$k]], array_slice(array_keys($reasons), 0, 3)),
                    'ai_failed_pct' => $x['ai_failed_pct'], 'comments_in' => $x['comments_in'], 'comments_replied' => $x['comments_replied'],
                    'auto_switches' => $switches[$d][$bot] ?? 0,
                ] + (RealSendTime::ready() ? ['real_median' => $x['real_median'], 'real_p90' => $x['real_p90'], 'real_max' => $x['real_max']] : []);
            }
            $out[] = $row;
        }

        return $out;
    }

    /** Ang mga kusang lipat (chatbot.auto_switch na switched) kada araw at bot na nilipatan. @return array<string, array<string, int>> */
    private function switches(string $start, string $end, ?string $page): array
    {
        $settings = app(\App\Services\PageSettings::class);
        $only = $page !== null ? $settings->pageKey((string) (BotcakeChat::pageMap()[$page] ?? '')) : null;
        $rows = Company::scope(\App\Models\PageSetting::query(), 'page_name')->where('provider', \App\Services\ChatbotFields::PROVIDER)->where('key', ForbeastWatch::KEY)
            ->where('created_at', '>=', $start . ' 00:00:00')->where('created_at', '<', CarbonImmutable::parse($end)->addDay()->toDateString() . ' 00:00:00')
            ->get(['page_name', 'value', 'is_secret', 'created_at']);
        $out = [];
        foreach ($rows as $s) {
            if ($only !== null && $settings->pageKey((string) $s->page_name) !== $only) continue;
            $j = json_decode((string) $s->plainValue(), true);
            if (!is_array($j) || ($j['result'] ?? null) !== ForbeastWatch::SWITCHED) continue;
            // Ang lipat sa kabilang gateway ay hindi "switched to Botcake".
            if (Gateways::valid($j['to'] ?? null)) continue;
            $bot = ($j['from'] ?? null) === ChatbotProvider::GATEWAY ? Gateways::label($j['gateway'] ?? null) : ChatbotConnections::BOTS[0];
            $day = $s->created_at->toDateString();
            $out[$day][$bot] = ($out[$day][$bot] ?? 0) + 1;
        }

        return $out;
    }

    /**
     * Ang mga mensahe ng customer sa mga page na sinagot ng bot sa range, kasama ang una nitong sagot (send/sent). Ang
     * chat lang na dumating habang may flow ang page (flowSpans): bago ang flow, ang sariling bot ng Botcake ang sumasagot,
     * na hindi namin nakikita, kaya hindi ito "not answered".
     * @return array{days: array<string, array{secs: float[], n: int}>, rows: array<int, array{id: int, at: string, first: ?string, secs: ?int}>}
     */
    private function inbound(string $startAt, string $endAt, ?array $pages): array
    {
        $spans = self::flowSpans();
        // Ang page na may flow (at nasa $pages) na may sent na sagot sa range: isang EXISTS kada page sa index (page_id,
        // sent_at), na humihinto sa unang tugma. Ang "distinct page_id" sa buong linggo ay binabasa ang lahat ng sagot nito.
        $answered = [];
        foreach (array_keys($spans) as $page) {
            if ($pages !== null && !in_array((string) $page, array_map('strval', $pages), true)) continue;
            if (Company::ofPageId((string) $page) !== Company::current()) continue; // spec 368b: the company's pages only
            if (DB::table('chatbot_replies')->where('page_id', (int) $page)->where('sent_at', '>=', $startAt)->where('sent_at', '<', $endAt)
                ->where('kind', 'send')->where('status', 'sent')->exists()) $answered[] = (string) $page;
        }
        if (!$answered) return ['days' => [], 'rows' => []];

        $out = ['days' => [], 'rows' => []];
        // Ang totoong unang sagot: ang kumpirmadong padala (ang partial ay may naipadala rin); ang Forbeast na hindi pa
        // kumpirmado ay wala (pending, hindi "mabilis"); ang Botcake (pati ang lumang walang via) ay ang sent_at nito.
        $real = RealSendTime::ready();
        $rows = DB::table('botcake_chats as c')
            ->leftJoin('chatbot_replies as r', fn ($j) => $j->on('r.chat_id', '=', 'c.id')->where('r.kind', 'send')
                ->when($real, fn ($j) => $j->whereIn('r.status', SendStatus::DELIVERED), fn ($j) => $j->where('r.status', 'sent')))
            ->whereIn('c.page_id', $answered)->where('c.received_at', '>=', $startAt)->where('c.received_at', '<', $endAt)
            ->whereNull('c.payload->_ignored') // ang attachment lang ay sadyang hindi sinasagot: hindi "not answered"
            ->whereNull('c.payload->' . ChatbotInbound::AD_OPEN) // ang pagbukas ng ad ay hindi mensahe: walang sagot na hinihintay
            ->groupBy('c.id', 'c.page_id', 'c.received_at')->selectRaw('c.id, c.page_id, c.received_at, MIN(r.sent_at) as first_at'
                . ($real ? ", MIN(CASE WHEN r.confirmed_status IN ('" . implode("', '", SendStatus::DELIVERED) . "') THEN r.confirmed_at WHEN r.via IN ('" . implode("', '", Gateways::ALL) . "') THEN NULL ELSE r.sent_at END) as real_at" : ''))->get();
        foreach ($rows as $r) {
            if (!self::hadFlow($spans[(string) $r->page_id], $r->received_at)) continue;
            $secs = $r->first_at === null ? null : max(0, strtotime($r->first_at) - strtotime($r->received_at));
            $realSecs = ($r->real_at ?? null) === null ? null : max(0, strtotime($r->real_at) - strtotime($r->received_at));
            $day = substr($r->received_at, 0, 10);
            $out['days'][$day]['n'] = ($out['days'][$day]['n'] ?? 0) + 1;
            if ($secs !== null) $out['days'][$day]['secs'][] = $secs;
            if ($realSecs !== null) $out['days'][$day]['real'][] = $realSecs;
            $out['rows'][] = ['id' => (int) $r->id, 'page' => (string) $r->page_id, 'at' => $r->received_at, 'first' => $r->first_at, 'secs' => $secs, 'real' => $realSecs];
        }

        return $out;
    }

    /**
     * Kailan may flow ang bawat page (page ID => [[mula, hanggang o null], ...]), mula sa history ng chatbot.flow_id: ang
     * row na may value, mula created_at hanggang replaced_at (ang active ay walang hanggan). Ang page ID ay ayon sa
     * Botcake ID ng page ngayon (BotcakeChat::pageMap), gaya ng listahan ng page dito.
     * @return array<string, array<int, array{0: string, 1: ?string}>>
     */
    public static function flowSpans(): array
    {
        $settings = app(\App\Services\PageSettings::class);
        $ids = [];
        foreach (BotcakeChat::pageMap() as $id => $name) $ids[$settings->pageKey((string) $name)] = (string) $id;
        $out = [];
        // Spec 381: the viewer's pages, and on a shared channel the viewer's own rows (visibleRows), not a name match.
        $rows = \App\Services\PageSettings::visibleRows(\App\Support\Company::scope(\App\Models\PageSetting::where('provider', \App\Services\ChatbotFields::PROVIDER)->where('key', 'flow_id'), 'page_name')
            ->get());
        foreach ($rows as $s) {
            $id = $ids[$settings->pageKey((string) $s->page_name)] ?? null;
            if ($id === null || $s->created_at === null || trim((string) $s->plainValue()) === '') continue;
            $out[$id][] = [$s->created_at->format('Y-m-d H:i:s'), $s->replaced_at?->format('Y-m-d H:i:s')];
        }

        return $out;
    }

    /** May flow ang page sa oras na $at (created_at <= $at, at replaced_at wala o > $at). */
    public static function hadFlow(array $spans, string $at): bool
    {
        foreach ($spans as [$from, $until]) if ($from <= $at && ($until === null || $until > $at)) return true;

        return false;
    }

    /** @return array<string, array{sent: int, failed: int, reasons: array<string, int>, sheet_failed: int}> */
    private function replies(string $startAt, string $endAt, ?array $pages): array
    {
        $out = [];
        $rows = Company::scope(DB::table('chatbot_replies'), 'page_id', null, 'id')->whereIn('kind', ['send', 'sheet'])->where('sent_at', '>=', $startAt)->where('sent_at', '<', $endAt)
            ->when($pages !== null, fn ($q) => $q->whereIn('page_id', $pages))->where(self::notUnreachableSkip(...))
            ->selectRaw('DATE(sent_at) as d, kind, ' . self::reasonSql() . ' as reason, COUNT(*) as n')->groupBy('d', 'kind', 'reason')->get();
        foreach ($rows as $r) {
            $day = &$out[$r->d];
            $day ??= ['sent' => 0, 'failed' => 0, 'reasons' => array_fill_keys(array_keys(self::REASONS), 0), 'sheet_failed' => 0];
            if ($r->kind === 'sheet') {
                if ($r->reason !== 'sent') $day['sheet_failed'] += (int) $r->n;
            } elseif ($r->reason === 'sent') {
                $day['sent'] += (int) $r->n;
            } else {
                $day['failed'] += (int) $r->n;
                $day['reasons'][$r->reason] += (int) $r->n;
            }
            unset($day);
        }

        return $out;
    }

    /** @return array<string, array{calls: int, failed: int, retried: int, secs: int[]}> */
    private function aiCalls(string $startAt, string $endAt, ?array $pages): array
    {
        $out = [];
        $rows = Company::scope(DB::table('chatbot_ai_requests'), 'page_id', null, 'id')->where('created_at', '>=', $startAt)->where('created_at', '<', $endAt)->where('model', '<>', \App\Services\OrderEncode\FlowEncode::MODEL)->where('status', '<>', 'sync') // ang hinihintay ng Encode order ay hindi tawag sa AI; ang sync ay record lang ng naghihintay na tawag
            ->when($pages !== null, fn ($q) => $q->whereIn('page_id', $pages))->get(['created_at', 'answered_at', 'status', 'error', 'attempts']);
        foreach ($rows as $r) {
            $day = &$out[substr($r->created_at, 0, 10)];
            $day ??= ['calls' => 0, 'failed' => 0, 'retried' => 0, 'secs' => []];
            $day['calls']++;
            if ($r->status === 'failed' || trim((string) $r->error) !== '') $day['failed']++;
            if ((int) $r->attempts > 1) $day['retried']++;
            if ($r->answered_at !== null) $day['secs'][] = max(0, strtotime($r->answered_at) - strtotime($r->created_at));
            unset($day);
        }

        return $out;
    }

    /** @return array<string, int> */
    private function orders(string $startAt, string $endAt, ?array $pages): array
    {
        return Company::scope(DB::table('chatbot_events'), 'page_id', null, 'id')->where('type', 'order')->where('created_at', '>=', $startAt)->where('created_at', '<', $endAt)
            ->when($pages !== null, fn ($q) => $q->whereIn('page_id', $pages))
            ->selectRaw('DATE(created_at) as d, COUNT(*) as n')->groupBy('d')->pluck('n', 'd')->map(fn ($n) => (int) $n)->all();
    }

    /**
     * Ang mga comment mula sa Forbeast kada araw: lahat ng dumating, ang nasagot (sent) at ang pumalya.
     * @return array<string, array{in: int, sent: int, failed: int}>
     */
    private function comments(string $startAt, string $endAt, ?array $pages): array
    {
        if (!\Illuminate\Support\Facades\Schema::hasTable('chatbot_comment_events')) return [];
        $out = [];
        $rows = Company::scope(DB::table('chatbot_comment_events'), 'page_id', null, 'id')->where('received_at', '>=', $startAt)->where('received_at', '<', $endAt)
            ->when($pages !== null, fn ($q) => $q->whereIn('page_id', $pages))
            ->selectRaw('DATE(received_at) as d, status, COUNT(*) as n')->groupBy('d', 'status')->get();
        foreach ($rows as $r) {
            $day = &$out[$r->d];
            $day ??= ['in' => 0, 'sent' => 0, 'failed' => 0];
            $day['in'] += (int) $r->n;
            if (isset($day[$r->status])) $day[$r->status] += (int) $r->n;
            unset($day);
        }

        return $out;
    }

    private function dayMetrics(array $in, array $rep, array $ai, int $orders): array
    {
        $inbound = $in['n'] ?? 0;
        $secs = $in['secs'] ?? [];
        $sent = $rep['sent'] ?? 0;
        $failed = $rep['failed'] ?? 0;
        $reasons = $rep['reasons'] ?? array_fill_keys(array_keys(self::REASONS), 0);
        $total = $sent + $failed;
        $pct = fn ($n, $of) => $of > 0 ? round($n / $of * 100, 1) : null;
        $aiSecs = $ai['secs'] ?? [];
        $aiCalls = $ai['calls'] ?? 0;
        $real = $in['real'] ?? [];

        return [
            'inbound' => $inbound, 'answered' => count($secs), 'not_answered' => $inbound - count($secs), 'answered_pct' => $pct(count($secs), $inbound),
            'reply_avg' => $secs ? round(array_sum($secs) / count($secs), 1) : null, 'reply_median' => self::median($secs),
            'reply_p90' => self::percentile($secs, 90), 'reply_max' => $secs ? max($secs) : null,
            'real_median' => self::median($real), 'real_p90' => self::percentile($real, 90), 'real_max' => $real ? max($real) : null,
            'sent' => $sent, 'failed' => $failed, 'reasons' => $reasons, 'failed_pct' => $pct($failed, $total),
            'failed_pct_excl' => $pct($failed - $reasons['unreachable'], $total),
            'ai_calls' => $aiCalls, 'ai_failed' => $ai['failed'] ?? 0, 'ai_failed_pct' => $pct($ai['failed'] ?? 0, $aiCalls), 'ai_retried' => $ai['retried'] ?? 0,
            'ai_avg' => $aiSecs ? round(array_sum($aiSecs) / count($aiSecs), 1) : null, 'ai_p90' => self::percentile($aiSecs, 90), 'ai_max' => $aiSecs ? max($aiSecs) : null,
            'orders' => $orders, 'sheet_failed' => $rep['sheet_failed'] ?? 0,
        ];
    }

    /** Ngayon laban sa kahapon: ang pagkakaiba, at ang % ng kahapon kapag may laman ito. */
    private function deltas(array $t, array $y): array
    {
        $delta = $pct = [];
        foreach ($t as $k => $v) {
            if (is_array($v)) continue;
            $o = $y[$k];
            $delta[$k] = $v === null || $o === null ? null : (is_int($v) && is_int($o) ? $v - $o : round($v - $o, 1));
            $pct[$k] = $delta[$k] === null || (float) $o === 0.0 ? null : round($delta[$k] / $o * 100, 1);
        }

        return ['delta' => $delta, 'delta_pct' => $pct];
    }

    /**
     * Ang padalang nilaktawan dahil hindi maabot ang customer (CustomerReach) ay hindi pumalya: wala ito sa failed, sa mga
     * ilaw at sa listahan; may sariling bilang (unreachableSkips). Ang ibang skipped (hal. switched off) ay gaya ng dati.
     */
    private static function notUnreachableSkip($q): void
    {
        $q->where('status', '<>', 'skipped')->orWhereNull('error')->orWhere('error', 'not like', CustomerReach::REASON . '%');
    }

    /**
     * Ngayon, kada page: ilang padala ng bot (chatbot_replies) at ng Chatblast (botcake_messages) ang nilaktawan dahil hindi
     * maabot ang customer. Ang Chatblast ay kada page sa index (page_name, status, updated_at). Pinakamarami muna.
     * @return array<int, array{page: string, page_id: string, bot: int, chatblast: int}>
     */
    private function unreachableSkips(string $today, ?array $pages, array $names): array
    {
        [$from, $to] = [$today . ' 00:00:00', CarbonImmutable::parse($today)->addDay()->toDateString() . ' 00:00:00'];
        $like = CustomerReach::REASON . '%';
        $bot = Company::scope(DB::table('chatbot_replies'), 'page_id', null, 'id')->where('kind', 'send')->where('status', 'skipped')->where('error', 'like', $like)
            ->where('sent_at', '>=', $from)->where('sent_at', '<', $to)->when($pages !== null, fn ($q) => $q->whereIn('page_id', $pages))
            ->groupBy('page_id')->selectRaw('page_id, COUNT(*) as n')->pluck('n', 'page_id');
        $out = [];
        $blasts = Schema::hasTable('botcake_messages');
        foreach ($names as $id => $name) {
            if (($pages !== null && !in_array((int) $id, $pages, true)) || Company::ofPageId((string) $id) !== Company::current()) continue;
            $blast = $blasts ? DB::table('botcake_messages')->where('page_name', $name)->where('status', 'skipped')
                ->where('updated_at', '>=', $from)->where('updated_at', '<', $to)->where('reason', 'like', $like)->count() : 0;
            $n = (int) ($bot[$id] ?? 0);
            if ($n + $blast > 0) $out[] = ['page' => $name, 'page_id' => (string) $id, 'bot' => $n, 'chatblast' => $blast];
        }
        usort($out, fn ($a, $b) => ($b['bot'] + $b['chatblast']) <=> ($a['bot'] + $a['chatblast']) ?: strcmp($a['page'], $b['page']));

        return $out;
    }

    /**
     * Ngayon kada oras: reply time ayon sa oras ng dating ng mensahe, at ang mga pumalya ayon sa oras ng padala. May
     * send_status na ($real): ang totoong oras (ang hindi pa kumpirmado ay wala); kung wala pa, ang oras ng pagtanggap.
     */
    private function hourly(array $rows, string $today, ?array $pages, bool $real = false): array
    {
        $hours = array_fill(0, 24, ['secs' => [], 'failed' => 0]);
        foreach ($rows as $r) {
            $s = $real ? $r['real'] : $r['secs'];
            if ($s !== null && str_starts_with($r['at'], $today)) $hours[(int) substr($r['at'], 11, 2)]['secs'][] = $s;
        }
        $failed = Company::scope(DB::table('chatbot_replies'), 'page_id', null, 'id')->where('kind', 'send')->where('status', '<>', 'sent')->where(self::notUnreachableSkip(...))
            ->where('sent_at', '>=', $today . ' 00:00:00')->where('sent_at', '<', CarbonImmutable::parse($today)->addDay()->toDateString() . ' 00:00:00')
            ->when($pages !== null, fn ($q) => $q->whereIn('page_id', $pages))->pluck('sent_at');
        foreach ($failed as $at) $hours[(int) substr($at, 11, 2)]['failed']++;

        $out = [];
        foreach ($hours as $h => $x) {
            $out[] = ['hour' => $h, 'answered' => count($x['secs']), 'avg' => $x['secs'] ? round(array_sum($x['secs']) / count($x['secs']), 1) : null,
                'max' => $x['secs'] ? max($x['secs']) : null, 'failed' => $x['failed']];
        }

        return $out;
    }

    /**
     * Ang 20 pinakamabagal na unang sagot sa range. Burst: nagpadala pa ng mensahe ang parehong customer sa loob ng 10 s
     * bago ang sagot (ang kilalang dahilan ng paghihintay). Mga query para sa 20 row lang, hindi kada row.
     */
    private function slow(array $rows, array $f, array $names): array
    {
        $inRange = array_filter($rows, fn ($r) => $r['secs'] !== null && $r['at'] >= $f['from'] . ' 00:00:00' && substr($r['at'], 0, 10) <= $f['to']);
        usort($inRange, fn ($a, $b) => [$b['secs'], $b['id']] <=> [$a['secs'], $a['id']]);
        $top = array_slice($inRange, 0, self::LIST_LIMIT);
        if (!$top) return [];

        $ids = array_column($top, 'id');
        $chats = DB::table('botcake_chats')->whereIn('id', $ids)->get(['id', 'page_id', 'page_name', 'psid', 'received_at'])->keyBy('id');
        $first = [];
        foreach (DB::table('chatbot_replies')->whereIn('chat_id', $ids)->where('kind', 'send')->where('status', 'sent')->orderBy('sent_at')->orderBy('id')->get(['id', 'chat_id', 'node_id']) as $r) {
            $first[$r->chat_id] ??= $r;
        }
        // Ang pagbukas ng ad bago ang mensahe ay hindi sunod-sunod na mensahe (burst).
        $near = Company::scope(DB::table('botcake_chats'), 'page_id', null, 'id')->whereIn('psid', $chats->pluck('psid')->unique()->all())->whereNull('payload->' . ChatbotInbound::AD_OPEN)
            ->where('received_at', '>=', date('Y-m-d H:i:s', strtotime(min(array_column($top, 'at'))) - self::BURST_SECONDS))
            ->where('received_at', '<=', max(array_column($top, 'first')))->get(['id', 'page_id', 'psid', 'received_at']);

        $out = [];
        foreach ($top as $r) {
            $c = $chats[$r['id']];
            $from = strtotime($r['at']) - self::BURST_SECONDS;
            $burst = $near->contains(fn ($n) => $n->id !== $c->id && $n->psid === $c->psid && $n->page_id === $c->page_id
                && strtotime($n->received_at) >= $from && $n->received_at <= $r['first']);
            $reply = $first[$r['id']] ?? null;
            $out[] = ['chat_id' => $r['id'], 'reply_id' => $reply?->id, 'at' => $r['at'], 'seconds' => $r['secs'], 'node' => $reply?->node_id,
                'page' => $c->page_name ?: ($names[$c->page_id] ?? 'Page ' . $c->page_id), 'burst' => $burst,
                'url' => $reply ? route('chatbot.replies.show', $reply->id, false) : null];
        }

        return $out;
    }

    /** Ang pinakabagong 20 pumalyang send sa range, may dahilan. Walang text ng customer: ang error ng Botcake lang. */
    private function failures(array $f, ?array $pages, array $names): array
    {
        $rows = Company::scope(DB::table('chatbot_replies'), 'page_id', null, 'id')->where('kind', 'send')->where('status', '<>', 'sent')->where(self::notUnreachableSkip(...))
            ->where('sent_at', '>=', $f['from'] . ' 00:00:00')->where('sent_at', '<', CarbonImmutable::parse($f['to'])->addDay()->toDateString() . ' 00:00:00')
            ->when($pages !== null, fn ($q) => $q->whereIn('page_id', $pages))->orderByDesc('sent_at')->orderByDesc('id')->limit(self::LIST_LIMIT)
            ->selectRaw('id, page_id, node_id, error, http, sent_at, ' . self::reasonSql() . ' as reason')->get();

        return $rows->map(fn ($r) => ['id' => (int) $r->id, 'at' => $r->sent_at, 'page' => $names[$r->page_id] ?? 'Page ' . $r->page_id, 'node' => $r->node_id,
            'reason' => self::REASONS[$r->reason], 'http' => $r->http === null ? null : (int) $r->http, 'error' => mb_substr((string) $r->error, 0, 200),
            'url' => route('chatbot.replies.show', $r->id, false)])->all();
    }

    // ── istatistika ───────────────────────────────────────────────────────────────────────────────────────────────

    /** Nearest rank: ang ceil(p% × n)-th na pinakamaliit. */
    public static function percentile(array $values, int $p): int|float|null
    {
        if (!$values) return null;
        sort($values);

        return $values[max(1, (int) ceil($p * count($values) / 100)) - 1];
    }

    public static function median(array $values): int|float|null
    {
        if (!$values) return null;
        sort($values);
        $n = count($values);

        return $n % 2 ? $values[intdiv($n, 2)] : ($values[$n / 2 - 1] + $values[$n / 2]) / 2;
    }
}
