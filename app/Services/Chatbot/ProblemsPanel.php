<?php

namespace App\Services\Chatbot;

use App\Models\BotcakeChat;
use App\Models\PageSetting;
use App\Services\BotcakeChatGuard;
use App\Services\BotcakeMock;
use App\Services\Chatblast;
use App\Services\ChatblastSetupCheck;
use App\Services\ChatbotFields;
use App\Services\OrderEncode\FlowEncode;
use App\Services\PageSettings;
use App\Support\Company;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Ang banner ng mga problema sa itaas ng bawat screen ng Chatbot at Chatblast: kada page, lahat ng mali ngayon, bawat isa
 * may kulay at link kung saan ito inaayos o tinitingnan. Galing sa mga dati nang sukat (mga pumalyang padala, ang hindi
 * nasagot at dobleng sagot ng echo, ang setup check, ang mga lipat ng ForbeastWatch) at sa dalawang bago: mabagal at walang
 * chat. Spec 317: ang lahat ng pinagmulan ay kinukuwenta sa background (warm, ang chatbot:problems-warm kada minuto) at
 * iniimbak; ang screen ay nagbabasa lang ng naimbak (panel) at ng mga ack, kaya ang mabagal na query ay hindi nagpapahintay
 * ng page. Ang pumalyang pinagmulan ay hindi nagtatago ng iba, at ang huling mabuti nito ay nananatili (may oras).
 *
 * Spec 368b: the warm builds one stored panel per company on this server (Company::served), each as that company: its
 * own pages' rows (Company::scope) and only lines of its own pages (or the site-wide lines); a screen reads the stored
 * panel of the user's company. The default company keeps today's cache keys (Company::cacheSuffix is empty).
 */
class ProblemsPanel
{
    /** Ang naimbak ng warm: ang mga linya kada pinagmulan, bawat isa may oras ng pagkuwenta. */
    public const STORE = 'chatbot:problems-panel:store:v1';
    /**
     * Mas mahaba sa pagitan ng takbo (kada minuto): ang ilang pumalyang takbo ay hindi nag-aalis ng banner. Ang pinagmulang
     * mas luma rito ay hindi na ipinapakita (mas mabuting wala kaysa lumang problema).
     */
    public const STORE_SECONDS = 900;
    /** Ang naimbak na mas luma rito (lampas dalawang hindi natuloy na takbo) ay may "as of HH:MM" sa banner. */
    public const STALE_SECONDS = 180;
    /** Isang warning kada STORE_SECONDS kapag walang naimbak (hal. hindi tumatakbo ang scheduler). */
    public const MISSING_WARNED = 'chatbot:problems-panel:missing-warned';
    /** Ang mga pinagmulan, sa pagkakasunod ng mga linya (ang ayos sa loob ng isang kulay ay ito, gaya ng dati). */
    public const PARTS = ['sends', 'meta', 'echoes', 'events', 'slow', 'quiet', 'ai', 'setup', 'same_ids', 'steal'];
    /** Ang karaniwan ng page sa oras na ito (huling USUAL_DAYS araw): hindi gaanong gumagalaw, kaya mas matagal ang cache. */
    public const USUAL_CACHE_SECONDS = 900;
    public const USUAL_DAYS = 7;
    public const EVENT_HOURS = 6;
    /** Ang page na "nagbebenta": may order (macro_output, ayon sa ts_date) sa huling ORDER_DAYS araw ng Manila, ngayon kasama. */
    public const ORDER_DAYS = 14;
    /** Ang page na "nag-a-ads": may amount_spent_php > 0 sa ads_manager_reports sa huling AD_DAYS araw (day), ngayon kasama. */
    public const AD_DAYS = 2;
    /** Ang mga kulay, pinakamabigat muna; ang puti ay hindi urgent. */
    public const LEVELS = ['red' => '🔴', 'orange' => '🟠', 'yellow' => '🟡', 'white' => '⚪'];
    /** Ang "page" ng linyang para sa buong site (hal. pumapalya ang AI sa karamihan ng page): may sariling Acknowledge/Done. */
    public const SITE = 'All pages';
    /** Ilang chat ang naka-link sa linya ng AI, at ilang palyang row ang binabasa para sa mga link at sa failed port. */
    public const AI_CHATS = 3;
    public const AI_ROWS = 500;

    public function __construct(private PageSettings $settings)
    {
    }

    /**
     * Ang mga page na may problema (pinaka-urgent muna) at ilan ang urgent; null kapag wala.
     * Spec 317: galing lang sa naimbak ng warm (walang kuwenta rito). Wala pang naimbak: checking (walang page), at isang
     * warning kada STORE_SECONDS. at: ang oras ng pinakalumang pinagmulan; stale: lampas STALE_SECONDS na.
     * @return array{pages: array<int, array{page: string, level: string, lines: array<int, array{level: string, text: string, links: array<int, array{0: string, 1: string}>}>}>, urgent: int, doubles: bool, checking: bool, at: ?int, stale: bool}|null
     */
    public function panel(): ?array
    {
        // Ang banner ay hindi dapat makasira ng screen.
        return $this->safely(fn () => $this->build(), null);
    }

    /**
     * Spec 317: kinukuwenta ang bawat pinagmulan ng banner at iniimbak (STORE). Ang Bot Health ng echo (ChatEchoes) at ang
     * mga pumapalyang padala (BotHealth) ay binubuo muna rito, para pareho ang numero ng banner at ng /chatbot/health. Ang
     * pumalyang pinagmulan ay ang huling mabuti nito (hanggang STORE_SECONDS ang tanda); ang echo na hindi nabuo ay
     * pumalya rin ang echoes, para hindi lumabas na bago ang lumang sukat.
     * @return array{failed: array<string, string>, secs: array<string, float>}
     */
    public function warm(): array
    {
        $out = ['failed' => [], 'secs' => []];
        $echoFail = null; // ChatEchoes::warm() builds every company's echo health at once: run it with the first company only
        foreach (Company::served() as $i => $co) {
            $r = Company::as($co, function () use ($co, $i, &$echoFail) {
                return $this->warmCompany($co, $i === 0, $echoFail);
            });
            // The default company's names are today's; another company's carry its slug.
            $tag = Company::isDefault($co) ? '' : $co . ':';
            foreach ($r['failed'] as $k => $v) $out['failed'][$tag . $k] = $v;
            foreach ($r['secs'] as $k => $v) $out['secs'][$tag . $k] = $v;
        }

        return $out;
    }

    /** One company's panel (warm() runs it as that company): its sources, kept to its own pages and the site lines. */
    private function warmCompany(string $co, bool $echo, ?string &$echoFail): array
    {
        $now = now()->getTimestamp();
        $store = self::STORE . Company::cacheSuffix($co);
        $stored = Cache::get($store);
        $previous = is_array($stored) ? (array) ($stored['parts'] ?? []) : [];
        $failed = $secs = $parts = [];
        $run = function (string $name, callable $fn) use (&$failed, &$secs): mixed {
            $t = microtime(true);
            try {
                return $fn();
            } catch (Throwable $e) {
                $failed[$name] = mb_substr($e->getMessage(), 0, 200);
                return null;
            } finally {
                $secs[$name] = round(microtime(true) - $t, 2);
            }
        };
        $part = function (string $name, callable $fn) use ($run, &$parts, &$failed, $previous, $now, $co): void {
            $lines = isset($failed[$name]) ? null : $run($name, $fn);
            if (is_array($lines)) $lines = array_values(array_filter($lines, fn ($l) => $l['page'] === self::SITE || Company::ofPage($l['page']) === $co));
            if (!isset($failed[$name])) {
                $parts[$name] = ['lines' => (array) $lines, 'at' => $now];
            } elseif (isset($previous[$name]['at']) && $now - (int) $previous[$name]['at'] <= self::STORE_SECONDS) {
                $parts[$name] = $previous[$name];
            }
        };

        // Ang echo muna: ang sends (BotHealth::problems) at ang echoes ay parehong bumabasa ng naimbak nito.
        if ($echo) {
            $run('echo_health', fn () => app(ChatEchoes::class)->warm());
            $echoFail = $failed['echo_health'] ?? null;
        } elseif ($echoFail !== null) {
            $failed['echo_health'] = $echoFail;
        }
        if (isset($failed['echo_health'])) $failed['echoes'] = $failed['echo_health'];
        Cache::forget(BotHealth::PROBLEM_CACHE . Company::cacheSuffix($co));
        // Ang mga sukat na gamit ng setup lang (hindi linya): ang dating fallback kapag hindi nabasa.
        $sending = $run('sending', fn () => array_map(fn ($p) => $this->settings->pageKey($p), app(Chatblast::class)->sendingPages())) ?? [];
        $selling = $run('selling', fn () => $this->selling());
        $advertising = $run('advertising', fn () => $this->advertising());

        $sources = [
            'sends' => fn () => $this->sends(),
            'meta' => fn () => $this->metaCodes(),
            'echoes' => fn () => $this->echoes(),
            'events' => fn () => $this->events(),
            'slow' => fn () => $this->slow(),
            'quiet' => fn () => $this->quiet(),
            'ai' => fn () => $this->ai(),
            'setup' => fn () => $this->setup($sending, $selling, $advertising),
            'same_ids' => fn () => $this->sameIds(),
            'steal' => fn () => $this->steal(),
        ];
        foreach (self::PARTS as $name) $part($name, $sources[$name]);
        // Lahat ng pinagmulan ay pumalya at walang nauna: walang isinusulat (checking pa rin, hindi "walang problema").
        if ($parts) Cache::put($store, ['parts' => $parts, 'at' => $now], self::STORE_SECONDS);

        return ['failed' => $failed, 'secs' => $secs];
    }

    private function build(): ?array
    {
        $stored = Cache::get(self::STORE . Company::cacheSuffix());
        if (!is_array($stored) || !is_array($stored['parts'] ?? null)) {
            if (Cache::add(self::MISSING_WARNED, 1, self::STORE_SECONDS)) {
                Log::warning('Problems banner: nothing stored yet; chatbot:problems-warm has not run (is the scheduler running?)');
            }

            return ['pages' => [], 'urgent' => 0, 'doubles' => false, 'acked' => [], 'checking' => true, 'at' => null, 'stale' => false];
        }
        // Ang pinagmulang lampas STORE_SECONDS na ang tanda (pumapalya mula noon) ay hindi na ipinapakita, kahit buhay pa ang store.
        $parts = array_filter(array_intersect_key($stored['parts'], array_flip(self::PARTS)),
            fn ($p) => is_array($p) && now()->getTimestamp() - (int) ($p['at'] ?? 0) <= self::STORE_SECONDS);
        $lines = array_merge(...array_map(fn ($name) => (array) ($parts[$name]['lines'] ?? []), self::PARTS));
        $echoes = (array) ($parts['echoes']['lines'] ?? []);
        $at = $parts ? min(array_map(fn ($p) => (int) ($p['at'] ?? 0), $parts)) : null;
        $stale = $at !== null && now()->getTimestamp() - $at > self::STALE_SECONDS;
        if (!$lines) return null;

        $rank = array_flip(array_keys(self::LEVELS));
        $pages = [];
        $acked = [];
        $acks = app(ProblemAcks::class);
        foreach ($lines as $l) {
            $key = $this->settings->pageKey($l['page']);
            $kind = ProblemAcks::kind($l['text']);
            $line = ['level' => $l['level'], 'text' => $l['text'], 'links' => $l['links'], 'kind' => $kind];
            // Acknowledged o Done: wala sa listahan ng problema (nasa "Acknowledged"), hanggang bumalik ayon sa ProblemAcks.
            $ack = $this->safely(fn () => $acks->state($l['page'], $kind, $l['level'], $l['since'] ?? null, $l['window'] ?? null), null);
            if ($ack !== null && $ack['hidden']) {
                $acked[$key] ??= ['page' => $l['page'], 'lines' => []];
                $acked[$key]['lines'][] = $line + ['ack' => $ack];
                continue;
            }
            if ($ack !== null) $line['ack'] = $ack; // bumalik: ipinapakita kung sino ang nag-ack, kailan at bakit bumalik
            $pages[$key] ??= ['page' => $l['page'], 'level' => 'white', 'lines' => []];
            $pages[$key]['lines'][] = $line;
            if ($rank[$l['level']] < $rank[$pages[$key]['level']]) $pages[$key]['level'] = $l['level'];
        }
        if (!$pages && !$acked) return null;
        $count = fn ($p, $level) => count(array_filter($p['lines'], fn ($l) => $l['level'] === $level));
        foreach ($pages as &$p) usort($p['lines'], fn ($a, $b) => $rank[$a['level']] <=> $rank[$b['level']]);
        unset($p);
        $pages = array_values($pages);
        usort($pages, fn ($a, $b) => [$rank[$a['level']], -$count($a, 'red'), -$count($a, 'orange'), -count($a['lines']), mb_strtolower($a['page'])]
            <=> [$rank[$b['level']], -$count($b, 'red'), -$count($b, 'orange'), -count($b['lines']), mb_strtolower($b['page'])]);

        // doubles: may linya ng dobleng sagot (ang hindi pula sa echo), para lumabas lang ang paliwanag ng "bago" kapag kailangan.
        // Yellow (spec 273) is a warning about the server, not something to act on now: not urgent, like white.
        return ['pages' => $pages, 'urgent' => count(array_filter($pages, fn ($p) => !in_array($p['level'], ['white', 'yellow'], true))),
            'doubles' => (bool) array_filter($echoes, fn ($l) => $l['level'] !== 'red'), 'acked' => array_values($acked),
            'checking' => false, 'at' => $at, 'stale' => $stale];
    }

    /**
     * Spec 273: one yellow site line when the server's average CPU steal in the last hour (CpuSteal, from the cache) is
     * above steal_alert_percent; nothing when there are no samples (e.g. /proc/stat unreadable).
     */
    private function steal(): array
    {
        $avg = CpuSteal::hourAverage();
        $limit = (float) config('services.gateway.auto_switch.steal_alert_percent');
        if ($avg === null || $limit <= 0 || $avg <= $limit) return [];

        return [self::line(self::SITE, 'yellow', 'Server CPU steal ' . number_format($avg, 1) . "% in the last hour (the hosting provider's machine is overloaded; replies and sends may slow down)", [])];
    }

    private function safely(callable $fn, mixed $fallback): mixed
    {
        try {
            return $fn();
        } catch (Throwable $e) {
            report($e);
            return $fallback;
        }
    }

    /**
     * $since: kailan nagsimula ang bilang ng linya (ang unang pumalyang padala, ang oras ng lipat); $window: ilang minuto ang
     * sinusukat nito (hal. ang huling 60). Para sa Done (ProblemAcks): ang bilang ay nagsisimula sa zero mula sa Done.
     */
    private static function line(string $page, string $level, string $text, array $links, ?string $since = null, ?int $window = null): array
    {
        return ['page' => $page, 'level' => $level, 'text' => $text, 'links' => $links, 'since' => $since, 'window' => $window];
    }

    private static function name(string $pageId): string
    {
        return BotcakeChat::pageMap()[$pageId] ?? 'Page ' . $pageId;
    }

    private static function health(string $pageId, string $anchor): array
    {
        return ['Health', '/chatbot/health?page_id=' . $pageId . '#' . $anchor];
    }

    private static function inbox(string $pageId): array
    {
        return ['Inbox', '/chatbot/inbox?page_id=' . $pageId];
    }

    private static function speed(string $pageId): array
    {
        return ['Speed', '/chatbot/speed?page_id=' . $pageId];
    }

    private static function hhmm(?string $at): string
    {
        return substr((string) $at, 11, 5);
    }

    /** Ang mga pumalyang padala (Pages with problems ng Health): pula o amber ayon sa sarili nitong ilaw. */
    private function sends(): array
    {
        $out = [];
        foreach (app(BotHealth::class)->problems() as $p) {
            if (($p['send_light'] ?? null) === null) continue;
            $out[] = self::line($p['page'], $p['send_light'] === 'red' ? 'red' : 'orange',
                $p['send_reason'] . ': ' . ($p['failed'] - $p['unreachable']) . ' of ' . $p['sends'] . ' sends failed since ' . self::hhmm($p['send_since']),
                [self::health($p['page_id'], 'page-problems'), self::inbox($p['page_id'])], (string) $p['send_since']);
        }

        return $out;
    }

    /**
     * Ang hindi kilalang error ng Meta sa padala ng gateway (ForbeastWatch, mula sa cache, walang query): orange ang UPDATE na
     * karamihan ay pumapalya (walang lipat), orange na isang linya (SITE) ang code na pumapalya sa maraming page nang sabay
     * (walang nailipat), at puti ang unang kita ng code ngayong araw, para makita ang bagong uri ng palya kahit kaunti pa.
     */
    private function metaCodes(): array
    {
        $out = [];
        foreach (ForbeastWatch::unknownUpdates() as $a) {
            $id = trim((string) $this->settings->get($a['page'], 'botcake', 'page_id'));
            $out[] = self::line($a['page'], 'orange', 'New Meta error ' . $a['code'] . ' on ' . $a['page'] . ': ' . $a['failed'] . ' of ' . $a['total'] . ' updates failed in 10 min',
                $id !== '' ? [self::health($id, 'page-problems'), self::inbox($id)] : [], null, 10);
        }
        foreach (ForbeastWatch::unknownSite() as $s) {
            $out[] = self::line(self::SITE, 'orange', 'Meta error ' . $s['code'] . ' on ' . $s['pages'] . ' pages: replies failing; no more pages switched (Botcake goes through the same Meta)',
                [['Health', '/chatbot/health']], null, 10);
        }
        foreach (ForbeastWatch::unknownToday() as $d) {
            $at = now()->setTimestamp((int) $d['at'])->timezone('Asia/Manila');
            $id = trim((string) $this->settings->get($d['page'], 'botcake', 'page_id'));
            $out[] = self::line(self::SITE, 'white', 'New Meta error ' . $d['code'] . ' first seen today on ' . $d['page'] . ' at ' . $at->format('H:i'),
                $id !== '' ? [self::health($id, 'page-problems')] : [['Health', '/chatbot/health']], $at->format('Y-m-d H:i:s'));
        }

        return $out;
    }

    /**
     * Ang hindi nasagot (pula, kapag sapat ang dami gaya ng Health) at ang dobleng sagot mula sa echo: orange lang ang
     * main-flow double (bagong customer na sinagot ng CBB at ng main flow ng Likha bot, kaya parehong naka-On ang dalawang
     * main flow); puti ang leftover (lumang customer na nasa sequence o loop pa ng CBB, mauubos din). Ang bilang ng bagong
     * customer at ng sinagot ng CBB ay nasa unang linya ng doble.
     */
    private function echoes(): array
    {
        $out = [];
        foreach (app(ChatEchoes::class)->health()['pages'] as $e) {
            if ($e['unanswered'] >= ChatEchoes::limit('unanswered_customers')) {
                $out[] = self::line($e['page'], 'red', $e['unanswered'] . ' customers not answered in ' . ChatEchoes::limit('unanswered_minutes') . ' min',
                    [['Inbox', $e['examples'][0]['inbox'] ?? self::inbox($e['page_id'])[1]], self::health($e['page_id'], 'who-answered')], null, (int) ChatEchoes::limit('unanswered_minutes'));
            }
            $numbers = ' (new customers: ' . $e['new_customers'] . ', answered by CBB: ' . $e['cbb_new'] . ')';
            $window = ' in the last ' . ChatEchoes::HEALTH_MINUTES . ' min';
            if ($e['main_doubles'] > 0) {
                $links = [];
                foreach ($e['main_examples'] as $i => $x) $links[] = ['Example ' . ($i + 1), $x['inbox']];
                $out[] = self::line($e['page'], 'orange', 'Main flow double: ' . $e['main_doubles'] . ' new ' . ($e['main_doubles'] === 1 ? 'customer' : 'customers')
                    . ' answered by both CBB and the Likha bot' . $window . $numbers, [...$links, self::health($e['page_id'], 'who-answered')], null, ChatEchoes::HEALTH_MINUTES);
            }
            if ($e['leftovers'] > 0) {
                $out[] = self::line($e['page'], 'white', $e['leftovers'] . ' leftover CBB ' . ($e['leftovers'] === 1 ? 'reply' : 'replies')
                    . ' to old customers (sequence/loop)' . $window . ($e['main_doubles'] > 0 ? '' : $numbers),
                    [['Inbox', $e['leftover_examples'][0]['inbox'] ?? self::inbox($e['page_id'])[1]], self::health($e['page_id'], 'who-answered')], null, ChatEchoes::HEALTH_MINUTES);
            }
        }

        return $out;
    }

    /** Ang mga lipat, held at balik ng ForbeastWatch sa huling EVENT_HOURS: ang pinakabago ng bawat uri kada page. */
    private function events(): array
    {
        $rows = PageSetting::where('provider', ChatbotFields::PROVIDER)->whereIn('key', [ForbeastWatch::KEY, GatewayFailover::ALERT_KEY])
            ->where('created_at', '>=', now()->subHours(self::EVENT_HOURS))->orderByDesc('id')->get(['page_name', 'key', 'value', 'is_secret', 'created_at']);
        $seen = $out = [];
        foreach ($rows as $s) {
            $e = json_decode((string) $s->plainValue(), true);
            // Spec 324: a failover alert (Botcake fallback, known block, no working bot, …) is its own line, the newest per kind.
            if ($s->key === GatewayFailover::ALERT_KEY) {
                $kind = is_array($e) ? (string) ($e['alert'] ?? '') : '';
                $page = (string) $s->page_name;
                if ($kind === '' || isset($seen[$this->settings->pageKey($page)]['alert:' . $kind])) continue;
                $seen[$this->settings->pageKey($page)]['alert:' . $kind] = true;
                $out[] = self::line($page, 'orange', 'Failover at ' . $s->created_at->timezone('Asia/Manila')->format('H:i') . ': ' . (string) ($e['error'] ?? $kind),
                    [['Rules', '/chatbot/failover'], ['History', '/chatbot/pages?changes=' . urlencode($page) . '&field=' . GatewayFailover::ALERT_KEY]], $s->created_at->format('Y-m-d H:i:s'));
                continue;
            }
            $result = is_array($e) ? ($e['result'] ?? null) : null;
            $label = match (true) {
                $result === ForbeastWatch::SWITCHED && ($e['to'] ?? null) === ChatbotProvider::BOTCAKE => 'Moved to Botcake',
                $result === ForbeastWatch::HELD => 'Held on Forbeast',
                $result === ForbeastWatch::SWITCHED_BACK => 'Back on Forbeast',
                default => null,
            };
            $page = (string) $s->page_name;
            if ($label === null || isset($seen[$this->settings->pageKey($page)][$result])) continue;
            $seen[$this->settings->pageKey($page)][$result] = true;
            $why = preg_replace('/^held:\s*/i', '', ForbeastWatch::reason($e));
            $out[] = self::line($page, 'orange', $label . ' at ' . $s->created_at->timezone('Asia/Manila')->format('H:i') . ($why !== '' ? ': ' . $why : ''),
                [['History', '/chatbot/pages?changes=' . urlencode($page) . '&field=' . ForbeastWatch::KEY]], $s->created_at->format('Y-m-d H:i:s'));
        }

        return $out;
    }

    /**
     * Mabagal: ang median ng unang sagot sa huling oras (slow_min_replies man lang) ay slow_seconds pataas, o slow_factor
     * beses ng karaniwan ng page sa parehong oras ng huling USUAL_DAYS araw. Ang sukat ay ang sa Speed screen.
     */
    private function slow(): array
    {
        if (!Schema::hasTable('botcake_chats') || !Schema::hasTable('chatbot_replies')) return [];
        $c = config('services.chatbot.problems');
        $now = now()->format('Y-m-d H:i:s');
        $usual = $this->usual()['median'];
        $out = [];
        foreach (app(ResponseSpeed::class)->pageSeconds(now()->subHour()->format('Y-m-d H:i:s'), $now, $now) as $id => $secs) {
            if (count($secs) < max(1, (int) $c['slow_min_replies']) || BotcakeMock::isTestId((string) $id) || Company::ofPageId((string) $id) !== Company::current()) continue;
            $m = (int) round(BotHealth::median($secs));
            $u = $usual[$id] ?? null;
            if ($m < (int) $c['slow_seconds'] && !($u > 0 && $m >= (float) $c['slow_factor'] * $u)) continue;
            $out[] = self::line(self::name((string) $id), 'orange', 'Slow: median first reply ' . $m . ' s in the last hour'
                . ($u !== null ? ' (usual ' . $u . ' s at this hour)' : ''), [self::speed((string) $id)], null, 60);
        }

        return $out;
    }

    /**
     * Walang chat: ang page na naka-On ang bot (hindi test page) na karaniwang no_chats_per_hour pataas ang chat sa oras na
     * ito, pero walang dumating sa huling no_chats_minutes.
     */
    private function quiet(): array
    {
        if (!Schema::hasTable('botcake_chats')) return [];
        $c = config('services.chatbot.problems');
        $minutes = max(1, (int) $c['no_chats_minutes']);
        // Ang pagbukas ng ad (ChatbotInbound::AD_OPEN) ay hindi chat ng customer: dito at sa karaniwang bilang sa ibaba.
        $recent = Company::scope(BotcakeChat::active(), 'page_id', null, 'id')->whereNull('payload->' . ChatbotInbound::AD_OPEN)->where('received_at', '>=', now()->subMinutes($minutes))->pluck('page_id')->map(fn ($id) => (string) $id)->flip();
        $guard = app(BotcakeChatGuard::class);
        $out = [];
        foreach ($this->usual()['chats'] as $id => $perHour) {
            $id = (string) $id;
            if ($perHour < (int) $c['no_chats_per_hour'] || isset($recent[$id]) || BotcakeMock::isTestId($id) || Company::ofPageId($id) !== Company::current()) continue;
            $name = BotcakeChat::pageMap()[$id] ?? null;
            if ($name === null || $guard->botOff($name)) continue;
            $out[] = self::line($name, 'white', 'No chats in the last ' . $minutes . ' min (usually ' . $perHour . ' an hour)', [self::inbox($id), self::speed($id)], null, $minutes);
        }

        return $out;
    }

    /**
     * Ang karaniwan ng bawat page sa parehong oras (ang 60 minutong natatapos sa ngayon) ng huling USUAL_DAYS araw: ang
     * median ng unang sagot (slow_min_replies man lang) at ang chat kada oras. Naka-cache kada 10 minuto.
     * @return array{median: array<string, int>, chats: array<string, int>}
     */
    private function usual(): array
    {
        $key = 'chatbot:problems-usual:' . now()->format('Y-m-d H:') . intdiv((int) now()->format('i'), 10) . Company::cacheSuffix();

        return Cache::remember($key, self::USUAL_CACHE_SECONDS, function () {
            $speed = app(ResponseSpeed::class);
            $secs = $chats = [];
            for ($d = 1; $d <= self::USUAL_DAYS; $d++) {
                $to = now()->subDays($d);
                $from = $to->copy()->subHour();
                [$f, $t] = [$from->format('Y-m-d H:i:s'), $to->format('Y-m-d H:i:s')];
                foreach ($speed->pageSeconds($f, $t, $t) as $id => $list) $secs[$id] = array_merge($secs[$id] ?? [], $list);
                // Binibilang sa PHP (isang oras lang ng page_id): walang COUNT o GROUP BY sa botcake_chats.
                foreach (Company::scope(BotcakeChat::active(), 'page_id', null, 'id')->whereNull('payload->' . ChatbotInbound::AD_OPEN)->where('received_at', '>=', $f)->where('received_at', '<', $t)->pluck('page_id') as $id) {
                    $chats[(string) $id] = ($chats[(string) $id] ?? 0) + 1;
                }
            }
            $min = max(1, (int) config('services.chatbot.problems.slow_min_replies'));

            return ['median' => array_map(fn ($l) => (int) round(BotHealth::median($l)), array_filter($secs, fn ($l) => count($l) >= $min)),
                'chats' => array_map(fn ($n) => (int) round($n / self::USUAL_DAYS), $chats)];
        });
    }

    /**
     * Ang AI step na walang sagot. Palya = may error, maliban sa "No AI load" (ipinapakita sa Forbeast); ang walang lamang
     * sagot ay may error na rin. Ilang naka-group na query sa huling ai_fail_minutes ng AI queue (index sa created_at), hindi
     * isa kada page:
     * - pula: ai_fail_count palya pataas ng page sa window, o may naghihintay nang lampas ai_stuck_seconds;
     * - pula, isang linya (SITE): ai_site_min_pages page pataas, at lampas kalahati ng humingi ng AI, ang pumalya sa huling
     *   ai_site_minutes: ang OpenAI o ang key ang malamang na sira, kaya walang linya ng palya kada page (ang naipit ay meron);
     * - orange: 1 hanggang ai_fail_count - 1 palya na hindi naka-wire ang failed port sa flow version na tumakbo, kaya walang
     *   sagot ang customer. Ang naka-wire (lumabas ang fallback) ay hindi ipinapakita.
     */
    private function ai(): array
    {
        if (!Schema::hasTable(ChatbotAiQueue::TABLE)) return [];
        $c = config('services.chatbot.problems');
        $count = max(1, (int) ($c['ai_fail_count'] ?? 3));
        $minutes = max(1, (int) ($c['ai_fail_minutes'] ?? 15));
        // Ang window ng site ay nasa loob ng window ng page: iisang query ang bumibilang sa dalawa.
        $siteMinutes = max(1, min($minutes, (int) ($c['ai_site_minutes'] ?? 10)));
        $from = now()->subMinutes($minutes)->format('Y-m-d H:i:s');
        $pages = [];
        // Ang hinihintay ng Encode order ay hindi tawag sa AI (gaya ng BotHealth); ang "No AI load" ay hindi rin humingi ng AI.
        foreach (Company::scope(DB::table(ChatbotAiQueue::TABLE), 'page_id', null, 'id')->where('created_at', '>=', $from)->where('model', '<>', FlowEncode::MODEL)->groupBy('page_id', 'error')
            ->selectRaw('page_id, error, COUNT(*) AS n, SUM(CASE WHEN created_at >= ? THEN 1 ELSE 0 END) AS recent', [now()->subMinutes($siteMinutes)->format('Y-m-d H:i:s')])
            ->get() as $r) {
            $id = (string) $r->page_id;
            if ($r->error === ChatbotAiLoad::ERROR || BotcakeMock::isTestId($id)) continue;
            $p = &$pages[$id];
            $p ??= ['asked' => 0, 'asked_recent' => 0, 'failed' => 0, 'failed_recent' => 0, 'errors' => []];
            $p['asked'] += (int) $r->n;
            $p['asked_recent'] += (int) $r->recent;
            if ($r->error !== null) {
                $p['failed'] += (int) $r->n;
                $p['failed_recent'] += (int) $r->recent;
                $p['errors'][(string) $r->error] = (int) $r->n;
            }
            unset($p);
        }

        $out = $this->aiStuck($c);
        $asked = count(array_filter($pages, fn ($p) => $p['asked_recent'] > 0));
        $failing = count(array_filter($pages, fn ($p) => $p['failed_recent'] > 0));
        if ($failing >= max(1, (int) ($c['ai_site_min_pages'] ?? 5)) && $failing * 2 > $asked) {
            $out[] = self::line(self::SITE, 'red', 'AI is failing on ' . $failing . ' of ' . $asked . ' pages: OpenAI or the key may be down',
                [['Health', '/chatbot/health']], null, $siteMinutes);
            return $out;
        }
        $failed = array_filter($pages, fn ($p) => $p['failed'] > 0);
        if (!$failed) return $out;

        // Ang mga palyang row (pinakabago muna): ang mga chat na ili-link at ang failed port ng flow version na tumakbo.
        $rows = [];
        foreach (Company::scope(DB::table(ChatbotAiQueue::TABLE), 'page_id', null, 'id')->where('created_at', '>=', $from)->whereNotNull('error')->where('error', '<>', ChatbotAiLoad::ERROR)
            ->where('model', '<>', FlowEncode::MODEL)->orderByDesc('created_at')->orderByDesc('id')->limit(self::AI_ROWS)
            ->get(['id', 'page_id', 'psid', 'flow_id', 'node_id', 'error', 'created_at']) as $r) {
            $rows[(string) $r->page_id][] = $r;
        }
        $wired = $this->aiWired(array_merge(...array_values(array_intersect_key($rows, array_filter($failed, fn ($p) => $p['failed'] < $count)))));
        foreach ($failed as $id => $p) {
            $id = (string) $id;
            $list = $rows[$id] ?? [];
            if ($p['failed'] >= $count) {
                ksort($p['errors']);
                arsort($p['errors']);
                $out[] = self::line(self::name($id), 'red', 'AI not answering: ' . $p['failed'] . ' of ' . $p['asked'] . ' AI replies failed in ' . $minutes . ' min'
                    . self::why((string) array_key_first($p['errors'])), self::aiLinks($id, $list), null, $minutes);
                continue;
            }
            $missed = array_values(array_filter($list, fn ($r) => !($wired[$r->id] ?? false)));
            if (!$missed) continue;
            $customers = count(array_unique(array_map(fn ($r) => (string) $r->psid, $missed)));
            // Ang pinakamadalas na error ng mga walang sagot; kapag pareho ang bilang, ang pinakabago.
            $errors = array_count_values(array_map(fn ($r) => (string) $r->error, $missed));
            arsort($errors);
            $out[] = self::line(self::name($id), 'orange', 'AI failed with no fallback: ' . $customers . ' ' . ($customers === 1 ? 'customer' : 'customers')
                . ' got no reply in ' . $minutes . ' min' . self::why((string) array_key_first($errors)), self::aiLinks($id, $missed), null, $minutes);
        }

        return $out;
    }

    /** Ang naghihintay pa (hindi pa sinagot o pumalya) nang lampas ai_stuck_seconds: iilan lang, dahil ginagawang failed ng sweep sa deadline. */
    private function aiStuck(array $c): array
    {
        $seconds = max(1, (int) ($c['ai_stuck_seconds'] ?? 120));
        $out = [];
        foreach (Company::scope(DB::table(ChatbotAiQueue::TABLE), 'page_id', null, 'id')->whereIn('status', ['pending', 'sending'])->where('created_at', '<=', now()->subSeconds($seconds)->format('Y-m-d H:i:s'))
            ->groupBy('page_id')->selectRaw('page_id, COUNT(*) AS n, MIN(created_at) AS since')->get() as $r) {
            $id = (string) $r->page_id;
            if (BotcakeMock::isTestId($id)) continue;
            $n = (int) $r->n;
            $out[] = self::line(self::name($id), 'red', 'AI stuck: ' . $n . ' ' . ($n === 1 ? 'reply' : 'replies') . ' waiting over '
                . ($seconds % 60 === 0 ? intdiv($seconds, 60) . ' min' : $seconds . ' s'), [self::inbox($id)], (string) $r->since);
        }

        return $out;
    }

    /** Ang error sa loob ng panaklong, walang tuldok sa dulo. */
    private static function why(string $error): string
    {
        $error = mb_substr(rtrim(trim($error), '.'), 0, 80);

        return $error !== '' ? ' (' . $error . ')' : '';
    }

    /** Hanggang AI_CHATS na chat (pinakabago muna) sa Inbox, at ang flow na pinakamadalas sa mga row. */
    private static function aiLinks(string $pageId, array $rows): array
    {
        $links = [];
        foreach (array_slice(array_values(array_unique(array_map(fn ($r) => (string) $r->psid, $rows))), 0, self::AI_CHATS) as $i => $psid) {
            $links[] = ['Chat ' . ($i + 1), route('chatbot.inbox', ['page_id' => $pageId, 'psid' => $psid], false)];
        }
        $flows = array_count_values(array_map(fn ($r) => (string) $r->flow_id, array_filter($rows, fn ($r) => (int) $r->flow_id > 0)));
        arsort($flows);
        if ($flows) $links[] = ['Flow', '/chatbot/flows/' . array_key_first($flows)];

        return $links ?: [self::inbox($pageId)];
    }

    /**
     * Naka-wire ba ang failed port ng AI step sa flow version na tumakbo: ang pinakabagong Publish ng flow
     * (chatbot_flow_versions) na hindi lampas sa oras ng request, dahil ang AI row ay walang version. Walang ganoong version
     * (na-publish bago nagkaroon ng versions, o lampas na sa huling 50): ang live graph kapag na-publish ito bago ang request.
     * Hindi mahanap = hindi naka-wire: mas mabuting maingay kaysa matago ang customer na walang sagot.
     * @param array<int, object> $rows
     * @return array<int, bool> id ng AI row => naka-wire
     */
    private function aiWired(array $rows): array
    {
        if (!$rows) return [];
        $flowIds = array_values(array_unique(array_map(fn ($r) => (int) $r->flow_id, $rows)));
        $versions = Schema::hasTable('chatbot_flow_versions')
            ? DB::table('chatbot_flow_versions')->whereIn('flow_id', $flowIds)->orderBy('id')->get(['id', 'flow_id', 'created_at'])->groupBy('flow_id')->all() : [];
        $ran = [];
        foreach ($rows as $r) {
            $ran[$r->id] = null;
            foreach ($versions[(int) $r->flow_id] ?? [] as $v) {
                if ((string) $v->created_at <= (string) $r->created_at) $ran[$r->id] = (int) $v->id;
            }
        }
        $graphs = [];
        $ids = array_values(array_unique(array_filter($ran)));
        if ($ids) {
            foreach (DB::table('chatbot_flow_versions')->whereIn('id', $ids)->get(['id', 'graph']) as $g) $graphs[(int) $g->id] = json_decode((string) $g->graph, true);
        }
        $live = [];
        $missing = array_values(array_unique(array_map(fn ($r) => (int) $r->flow_id, array_filter($rows, fn ($r) => $ran[$r->id] === null))));
        if ($missing && Schema::hasColumn('chatbot_flows', 'published_at')) {
            foreach (DB::table('chatbot_flows')->whereIn('id', $missing)->get(['id', 'graph', 'published_at']) as $f) $live[(int) $f->id] = $f;
        }
        $out = [];
        foreach ($rows as $r) {
            $f = $live[(int) $r->flow_id] ?? null;
            $graph = $ran[$r->id] !== null ? ($graphs[$ran[$r->id]] ?? null)
                : ($f !== null && $f->published_at !== null && (string) $f->published_at <= (string) $r->created_at ? json_decode((string) $f->graph, true) : null);
            $out[$r->id] = is_array($graph) && self::hasEdge($graph, (string) $r->node_id, 'failed');
        }

        return $out;
    }

    private static function hasEdge(array $graph, string $node, string $port): bool
    {
        foreach ((array) ($graph['edges'] ?? []) as $e) {
            if (is_array($e) && (string) ($e['from'] ?? '') === $node && ($e['port'] ?? null) === $port && (string) ($e['to'] ?? '') !== '') return true;
        }

        return false;
    }

    /**
     * Dalawa o higit pang row na may iisang Botcake page ID (ang chat ay napupunta sa isa lang): isang orange na linya kada
     * grupo, sa unang row ayon sa pangalan, na nagsasabi kung aling row ang tugma sa pangalan sa Facebook (kung alam).
     */
    private function sameIds(): array
    {
        $out = $seen = [];
        $all = app(FacebookName::class)->overview();
        uasort($all, fn ($a, $b) => strnatcasecmp($a['page'], $b['page']));
        foreach ($all as $f) {
            if (!$f['same_id'] || isset($seen[$f['page_id']])) continue;
            $seen[$f['page_id']] = true;
            $which = $f['match'] !== null ? $f['match'] . ' matches the Facebook name'
                : ($f['name'] !== null ? 'no row matches the Facebook name "' . $f['name'] . '"' : 'Facebook name: unknown');
            $out[] = self::line($f['page'], 'orange', 'Same page ID ' . $f['page_id'] . ' as ' . implode(', ', $f['same_id']) . '; ' . $which,
                [['Pages', '/chatbot/pages']]);
        }

        return $out;
    }

    /**
     * Ang X ng setup check: orange kapag pinapadalhan ng chatblast ang page at may order ito sa huling ORDER_DAYS araw;
     * puti (hindi urgent) ang tahimik na page (lumang page na halos walang mapapadalhan) at ang hindi pinapadalhan. Kapag
     * hindi nabasa ang mga order ($selling null), orange pa rin gaya ng dati: mas mabuting maingay kaysa matago ang page
     * na nagbebenta.
     * Spec 271: kulang ang setup mismo (walang flow, field o template) at may ad spend (huling AD_DAYS araw) o order (huling
     * ORDER_DAYS araw): orange na "No shipping status setup", pinapadalhan man o hindi, dahil walang shipping update ang mga
     * customer nito. Ang walang ad at walang order ay ang dating puting linya.
     * @param array<string, true>|null $selling page key => true
     * @param array<string, true>|null $advertising page key => true
     */
    private function setup(array $sending, ?array $selling, ?array $advertising = null): array
    {
        $out = [];
        foreach (app(ChatblastSetupCheck::class)->pages() as $p) {
            $key = $this->settings->pageKey($p['page']);
            if (($p['setup'] ?? false) && (isset($selling[$key]) || isset($advertising[$key]))) {
                $out[] = self::line($p['page'], 'orange', 'No shipping status setup: ' . $p['reason'],
                    [['Page settings', '/chatblast/page-settings?q=' . urlencode($p['page'])]]);
                continue;
            }
            $on = in_array($key, $sending, true);
            $quiet = $on && $selling !== null && !isset($selling[$key]);
            $out[] = self::line($p['page'], $on && !$quiet ? 'orange' : 'white',
                match (true) {
                    !$on => 'Not sending, setup incomplete: ',
                    $quiet => 'Quiet (no order in ' . self::ORDER_DAYS . ' days), setup incomplete: ',
                    default => 'Setup: ',
                } . $p['reason'],
                [['Page settings', '/chatblast/page-settings?q=' . urlencode($p['page'])]]);
        }

        return $out;
    }

    /**
     * Ang mga page na may order sa huling ORDER_DAYS araw (ts_date sa Manila, ngayon kasama): isang naka-group na query
     * (ang index ay ts_date, PAGE), at ang pangalan ay tinutugma sa PHP (pageKey), dahil may dobleng espasyo minsan ang PAGE.
     * @return array<string, true>|null page key => true; null kapag walang macro_output
     */
    private function selling(): ?array
    {
        if (!Schema::hasTable('macro_output')) return null;
        $page = DB::getQueryGrammar()->wrap('PAGE');
        $out = [];
        foreach (\App\Services\OrderEncode\OrderPages::scope(DB::table('macro_output'), 'PAGE')->where('ts_date', '>=', now('Asia/Manila')->subDays(self::ORDER_DAYS - 1)->toDateString())
            ->whereNotNull('PAGE')->selectRaw("$page AS page")->groupBy('PAGE')->pluck('page') as $name) {
            $out[$this->settings->pageKey((string) $name)] = true;
        }

        return $out;
    }

    /**
     * Ang mga page na may ad spend (ads_manager_reports.amount_spent_php > 0) sa huling AD_DAYS araw (day, Manila, ngayon
     * kasama): isang naka-group na query (ang index ay day), at ang pangalan ay tinutugma sa PHP (pageKey), gaya ng selling().
     * @return array<string, true>|null page key => true; null kapag walang ads_manager_reports
     */
    private function advertising(): ?array
    {
        if (!Schema::hasTable('ads_manager_reports')) return null;
        $out = [];
        foreach (Company::scope(DB::table('ads_manager_reports'), 'page_name')->where('day', '>=', now('Asia/Manila')->subDays(self::AD_DAYS - 1)->toDateString())
            ->whereNotNull('page_name')->groupBy('page_name')->havingRaw('SUM(amount_spent_php) > 0')->pluck('page_name') as $name) {
            $out[$this->settings->pageKey((string) $name)] = true;
        }

        return $out;
    }
}
