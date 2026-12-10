<?php

namespace App\Services;

use App\Models\BotcakeMessage;
use App\Support\Company;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Throwable;

/**
 * "Needs setup": ang mga page na hindi napapadalhan ng chatblast, mula sa mga row na mayroon na (botcake_messages, hindi
 * test, ginawa sa huling 3 araw; kasama ang broadcast). Dalawa ang gamit ng iisang pagbuo:
 * - list() at unreachable() para sa needs-setup.json: ayon sa page at sa dahilan sa simpleng English.
 * - screen() para sa box ng dalawang screen (spec 330): ang sent, failed at porsiyento ng bawat page sa 24 oras at 3 araw,
 *   ang status na nagsasabi kung alin ang aayusin ngayon, at ang pangunahing error.
 * Ang no_psid ay hindi kasama (pagtutugma iyon, hindi setup). Ang bawat query ay sa created_at (index) ng huling 3 araw;
 * iisang request lang ang bumubuo at naka-cache ang resulta nang 60 s.
 */
class ChatblastNeedsSetup
{
    public const DAYS = 3;
    public const STATUSES = ['no_config', 'failed', 'field_mismatch'];
    /** Bagong susi at may bersyon: hindi nababasa rito ang lumang anyo (susi na chatblast:needs-setup), at hindi rin ito nababasa ng lumang code. */
    public const CACHE = 'chatblast:problems';
    public const VERSION = 2;
    public const TTL = 60;
    /** Hanggang kailan puwedeng ipakita ang huling resulta habang may ibang bumubuo, o kapag pumalya ang pagbuo. */
    public const KEEP = 600;
    public const LOCK = 'chatblast:problems:lock';
    private const LOCK_SECONDS = 120;
    /** Pumalya ang pagbuo: walang susubok ulit nang TTL, para hindi dumagdag sa database na hirap na. */
    private const FAILED = 'chatblast:problems:failed';
    /** Ang hintay kapag walang huling resulta: 10 × 200 ms. Bilang at hindi orasan, kaya laging natatapos. */
    private const WAIT_TIMES = 10;
    private const WAIT_MS = 200;
    /** Ilang bumagsak na row (may steps) kada query. */
    public const CHUNK = 1000;

    public const NOT_SET_UP = 'Not set up in page-settings';
    public const MISSING_FLOW = 'Missing flow or message field';
    public const NEEDS_TEST = 'Needs a test send';
    public const SEND_FAILED = 'Send failed';
    public const MESSAGE_DATA = 'Message details missing (order data)';

    public const FIX = 'Fix now';
    public const NO_DATA = 'Not enough data';
    public const WATCH = 'Watch';
    public const RECOVERED = 'Recovered';

    public function __construct(private PageSettings $settings)
    {
    }

    /** Ang simula ng mga dahilan ng failed na maaaring sagot ng Facebook na hindi maabot ang customer (hindi setup). */
    private const CANDIDATE_REASONS = ['The flow was not sent (HTTP', 'The custom field was not written'];
    /** Ang bahagi ng mga subok ng page na bagsak (hindi kasama ang hindi maabot): sa 3 araw para sa listahan, sa 24 oras para sa Fix now. */
    public const FAIL_RATE = 0.10;
    /** Ang pinakakaunting subok (24 oras, o huling oras) para masabing aayusin ngayon ang page. */
    public const MIN_TRIES = 5;

    /**
     * Pinakamaraming hindi naipadala muna. Ang page na bagsak lang dahil hindi maabot ang customer ay wala dito (nasa
     * unreachable()); ang "Send failed" ay nakalista lang kapag ≥10% ng subok ng page ay setup-side ang bagsak sa 3 araw, o
     * bagsak lahat ng subok sa huling oras.
     * @return array<int, array{page: string, group: string, count: int, latest: string}>
     */
    public function list(): array
    {
        return $this->dataOrFail()['list'];
    }

    /**
     * Ang mga page na may failed na sagot ng Facebook na hindi maabot ang customer (#551, #100): impormasyon lang.
     * @return array<int, array{page: string, count: int}> pinakamarami muna
     */
    public function unreachable(): array
    {
        return $this->dataOrFail()['unreachable'];
    }

    /**
     * Ang box (null kapag walang ipapakita) at ang unreachable() ng dalawang screen, mula sa iisang pagbuo. Walang box kapag
     * walang resulta: hindi kailanman nasisira ang page dahil dito.
     * @return array{box: ?array, unreachable: array}
     */
    public function screen(): array
    {
        try {
            $data = $this->data();
        } catch (Throwable $e) {
            report($e);
            $data = null;
        }

        return ['box' => $data['box'] ?? null, 'unreachable' => $data['unreachable'] ?? []];
    }

    /** Hindi maabot ang customer ang sagot ng Botcake sa flow o field step (#551 "isn't available", #100 "No matching user")? */
    public static function isUnreachable(?array $steps): bool
    {
        foreach ((array) $steps as $s) {
            if (!is_array($s) || !in_array($s['step'] ?? '', ['flow', 'write'], true)) continue;
            $resp = is_string($s['response'] ?? null) ? $s['response'] : (string) json_encode($s['response'] ?? '');
            if (preg_match('/\(#(551|100)\)/', $resp)) return true;
        }

        return false;
    }

    /** Para sa JSON: 503 kapag wala pang resulta. Ang walang laman na listahan ay magsasabing walang problema ang mga page. */
    private function dataOrFail(): array
    {
        return $this->data() ?? throw new ServiceUnavailableHttpException(self::TTL, 'The chatblast problems are not ready. Try again in a minute.');
    }

    /**
     * Ang resulta: sariwa (TTL) mula sa cache, o binuo ng isang request lang. Ang iba ay gumagamit ng huling resulta (KEEP);
     * kapag wala, naghihintay sila nang maikli. Null kapag wala pa rin, o pumalya ang pagbuo at walang huling resulta.
     */
    private function data(): ?array
    {
        $last = $this->cached();
        if ($this->fresh($last)) return $last['data'];
        if (Cache::has(self::FAILED . Company::cacheSuffix())) return $last['data'] ?? null;

        $lock = Cache::lock(self::LOCK . Company::cacheSuffix(), self::LOCK_SECONDS);
        if ($lock->get()) {
            try {
                // Maaaring natapos ng iba ang pagbuo bago nakuha ang lock na ito.
                $now = $this->cached();
                if ($this->fresh($now)) return $now['data'];
                $data = $this->build();
                Cache::put(self::CACHE . Company::cacheSuffix(), ['v' => self::VERSION, 'at' => now()->getTimestamp(), 'data' => $data], self::KEEP);

                return $data;
            } catch (Throwable $e) {
                report($e);
                Cache::put(self::FAILED . Company::cacheSuffix(), 1, self::TTL);

                return $last['data'] ?? null;
            } finally {
                $lock->release();
            }
        }
        if ($last !== null) return $last['data'];

        for ($i = 0; $i < self::WAIT_TIMES; $i++) {
            Sleep::for(self::WAIT_MS)->milliseconds();
            if (($built = $this->cached()) !== null) return $built['data'];
        }

        return null;
    }

    /** @return array{v: int, at: int, data: array}|null ang nasa cache, kung ganito ang anyo */
    private function cached(): ?array
    {
        $c = Cache::get(self::CACHE . Company::cacheSuffix()); // spec 368b: per company (today's key for the default)

        return is_array($c) && ($c['v'] ?? null) === self::VERSION && is_int($c['at'] ?? null)
            && is_array($c['data'] ?? null) && array_key_exists('box', $c['data']) ? $c : null;
    }

    private function fresh(?array $cached): bool
    {
        return $cached !== null && $cached['at'] + self::TTL > now()->getTimestamp();
    }

    /** @return array{list: array, unreachable: array, box: ?array} */
    private function build(): array
    {
        if (!Schema::hasTable('botcake_messages')) return ['list' => [], 'unreachable' => [], 'box' => null];
        // Buong segundo, gaya ng mga petsa sa database: pareho ang hangganan sa SQL at sa PHP.
        $now = now()->startOfSecond();
        $from = ['d3' => $now->copy()->subDays(self::DAYS), 'd1' => $now->copy()->subDay(), 'h1' => $now->copy()->subHour()];
        $candidate = function ($q) {
            foreach (self::CANDIDATE_REASONS as $i => $start) $i ? $q->orWhere('reason', 'like', $start . '%') : $q->where('reason', 'like', $start . '%');
        };

        $rows = [];
        // Spec 368b: the rows of the current company's pages (no clause with one company); the cache is per company (data()).
        $own = fn ($q) => Company::scope($q, 'page_name');
        foreach ($own(BotcakeMessage::where('created_at', '>=', $from['d3']))->whereIn('status', self::STATUSES)->where('is_test', false)
            ->where(fn ($q) => $q->where('status', '!=', 'failed')->orWhereNull('reason')->orWhereNot($candidate))
            ->selectRaw('page_name, status, reason, COUNT(*) AS n, MAX(created_at) AS latest')->groupBy('page_name', 'status', 'reason')->get() as $r) {
            $rows[] = ['page_name' => (string) $r->page_name, 'status' => (string) $r->status, 'reason' => (string) $r->reason, 'n' => (int) $r->n, 'latest' => $r->latest];
        }

        // Ang bawat bumagsak: hindi maabot ang customer (ayon sa steps), o bagsak na may label ng error. Bilang at label lang
        // ang naiiwan sa memory. $n[page][saklaw]: ilang failed, unreachable, sent at unknown.
        $n = $errors = $lastFailed = $tokenFailed = $spelling = [];
        $unreachNames = $flowRows = [];
        foreach (['failed', 'field_mismatch'] as $status) {
            foreach ($this->failures($status, $from['d3']) as $m) {
                $pk = $this->settings->pageKey((string) $m->page_name);
                $name = $this->settings->normPage((string) $m->page_name);
                $reason = (string) $m->reason;
                $steps = $m->steps;
                if (!is_array($steps)) $steps = null;
                $ranges = array_keys(array_filter($from, fn ($start) => $m->created_at >= $start));

                // Gaya ng LIKE sa itaas (hindi mahalaga ang laki ng titik): ang row ay nasa isa lang sa dalawa.
                $isCandidate = $status === 'failed' && array_filter(self::CANDIDATE_REASONS, fn ($start) => stripos($reason, $start) === 0);
                if ($isCandidate && self::isUnreachable($steps)) {
                    foreach ($ranges as $range) $n[$pk][$range]['unreachable'] = ($n[$pk][$range]['unreachable'] ?? 0) + 1;
                    $unreachNames[$pk][$name] = ($unreachNames[$pk][$name] ?? 0) + 1;
                    continue;
                }
                if ($isCandidate) {
                    $k = $m->page_name . "\0" . $reason;
                    $flowRows[$k] = ['page_name' => (string) $m->page_name, 'status' => 'failed', 'reason' => $reason,
                        'n' => ($flowRows[$k]['n'] ?? 0) + 1, 'latest' => $m->created_at]; // ayon sa created_at ang basa: ang huli ang pinakabago
                }

                $failedAt = (string) ($m->getRawOriginal('updated_at') ?? $m->getRawOriginal('created_at'));
                $lastFailed[$pk] = max($lastFailed[$pk] ?? '', $failedAt);
                $spelling[$pk] = $name;
                if (preg_match(ChatblastSendError::TOKEN_INVALID, $reason)) $tokenFailed[$pk] = max($tokenFailed[$pk] ?? '', $failedAt);
                $label = ChatblastSendError::label($status, $reason, $steps);
                foreach ($ranges as $range) {
                    $n[$pk][$range]['failed'] = ($n[$pk][$range]['failed'] ?? 0) + 1;
                    $e = $errors[$pk][$range][$label] ?? [0, ['', 0]];
                    $errors[$pk][$range][$label] = [$e[0] + 1, max($e[1], [$failedAt, $m->id])];
                }
            }
        }
        array_push($rows, ...array_values($flowRows));

        // Ang naipadala at ang hindi tiyak: isang query para sa tatlong saklaw.
        $lastSent = [];
        $sum = 'SUM(CASE WHEN created_at >= ? THEN 1 ELSE 0 END)';
        foreach ($own(BotcakeMessage::where('created_at', '>=', $from['d3']))->where('is_test', false)->whereIn('status', ['sent', 'unknown'])
            ->selectRaw("page_name, status, COUNT(*) AS d3, $sum AS d1, $sum AS h1, MAX(sent_at) AS last_sent", [$from['d1'], $from['h1']])
            ->groupBy('page_name', 'status')->get() as $r) {
            $pk = $this->settings->pageKey((string) $r->page_name);
            foreach (array_keys($from) as $range) $n[$pk][$range][$r->status] = ($n[$pk][$range][$r->status] ?? 0) + (int) $r->$range;
            if ($r->status === 'sent') $lastSent[$pk] = max($lastSent[$pk] ?? '', (string) $r->last_sent);
        }

        // Ilan ang subok ng page at ilan ang bagsak na setup-side (hindi kasama ang hindi maabot ang customer).
        $tries = fn ($pk, string $range) => array_sum($n[$pk][$range] ?? []);
        $bad = fn ($pk, string $range) => $n[$pk][$range]['failed'] ?? 0;
        $failing = fn ($pk) => ($tries($pk, 'd3') > 0 && $bad($pk, 'd3') / $tries($pk, 'd3') >= self::FAIL_RATE)
            || ($tries($pk, 'h1') > 0 && $bad($pk, 'h1') >= $tries($pk, 'h1'));

        // Ang baybay ng page na ipinapakita: ang may pinakamaraming row (iba-iba ang baybay ng PAGE sa mga order).
        $names = $unreachNames;
        foreach ($rows as $r) {
            $pk = $this->settings->pageKey($r['page_name']);
            $name = $this->settings->normPage($r['page_name']);
            $names[$pk][$name] = ($names[$pk][$name] ?? 0) + $r['n'];
        }
        $names = array_map(function ($spellings) { arsort($spellings); return array_key_first($spellings); }, $names);

        $out = $listed = $notSetUp = [];
        foreach ($rows as $r) {
            $pk = $this->settings->pageKey($r['page_name']);
            $group = self::group($r['status'], $r['reason']);
            // Ang invalid na token ay laging setup; ang ibang "Send failed" ay kapag ang setup-side na ang bagsak ng page.
            if ($group === self::SEND_FAILED && !preg_match(ChatblastSendError::TOKEN_INVALID, $r['reason']) && !$failing($pk)) continue;
            if ($group === self::SEND_FAILED) $listed[$pk] = true; else $notSetUp[$pk] = true;
            $k = $pk . '|' . $group;
            $out[$k] ??= ['page' => $names[$pk], 'group' => $group, 'count' => 0, 'latest' => ''];
            $out[$k]['count'] += $r['n'];
            $out[$k]['latest'] = max($out[$k]['latest'], self::manila($r['latest']));
        }
        $out = array_values($out);
        usort($out, fn ($a, $b) => [$b['count'], $a['page'], $a['group']] <=> [$a['count'], $b['page'], $b['group']]);

        $info = [];
        foreach ($unreachNames as $pk => $spellings) $info[] = ['page' => $names[$pk], 'count' => array_sum($spellings)];
        usort($info, fn ($a, $b) => [$b['count'], $a['page']] <=> [$a['count'], $b['page']]);

        // Ang "Send failed" ng box: ang mga nakalista, at ang Fix now na wala sa listahan.
        $pages = [];
        foreach (array_keys($listed + $lastFailed) as $pk) {
            [$day, $hour] = [$n[$pk]['d1'] ?? [], $n[$pk]['h1'] ?? []];
            $failedAt = $lastFailed[$pk] ?? '';
            $sentAt = $lastSent[$pk] ?? '';
            // Ang invalid na token ay dahilan lang habang walang naipadala pagkatapos ng pinakabagong bagsak nito (ang parehong segundo
            // ay hindi "pagkatapos"). Habang dahilan ito, ito ang error na ipinapakita: ito ang dapat unahing ayusin.
            $tokenInvalid = isset($tokenFailed[$pk]) && $sentAt <= $tokenFailed[$pk];
            $status = self::status($tokenInvalid, $day, $hour, $sentAt > $failedAt);
            if (!isset($listed[$pk]) && $status !== self::FIX) continue;
            $error = $tokenInvalid ? ChatblastSendError::TOKEN : self::mainError($errors[$pk]['d1'] ?? $errors[$pk]['d3'] ?? []);
            $pages[] = [
                'page' => $names[$pk] ?? $spelling[$pk], 'status' => $status,
                'lines' => [self::line('24 h', $day), self::line(self::DAYS . ' days', $n[$pk]['d3'] ?? [])],
                'error' => $error, 'action' => $error === null || $status === self::RECOVERED ? null : ChatblastSendError::action($error),
                'last_failed' => self::timeOrNone($failedAt), 'last_sent' => self::timeOrNone($sentAt),
                // Ayos sa loob ng status: pinakamataas na % ng 24 oras (huli ang walang subok), bagsak sa 24 oras, sa 3 araw, pangalan.
                'sort' => [array_search($status, [self::FIX, self::NO_DATA, self::WATCH, self::RECOVERED], true),
                    $tries($pk, 'd1') ? -$bad($pk, 'd1') / $tries($pk, 'd1') : 1, -$bad($pk, 'd1'), -$bad($pk, 'd3'), (string) $pk],
            ];
        }
        usort($pages, fn ($a, $b) => $a['sort'] <=> $b['sort']);
        foreach ($pages as &$p) unset($p['sort']);
        unset($p);

        return ['list' => $out, 'unreachable' => $info,
            'box' => self::box($pages, array_values(array_filter($out, fn ($r) => $r['group'] !== self::SEND_FAILED)), count($notSetUp))];
    }

    /**
     * Ang mga bumagsak na row ng isang status mula $since, CHUNK kada query, ayon sa (created_at, id). Iisang status kada
     * query: ang index na (status, created_at) na ang nasa ganitong ayos, kaya walang sort, at walang dahilan ang database na
     * basahin ang buong table ayon sa id. Ang susunod na chunk ay nagsisimula sa huling row, kahit marami ang kasabay nito.
     * @return \Generator<int, BotcakeMessage>
     */
    private function failures(string $status, Carbon|string $since): \Generator
    {
        $id = 0;
        do {
            $chunk = Company::scope(BotcakeMessage::where('status', $status), 'page_name')->where('is_test', false)->where('created_at', '>=', $since)
                ->when($id > 0, fn ($q) => $q->where(fn ($q) => $q->where('created_at', '>', $since)->orWhere('id', '>', $id)))
                ->orderBy('created_at')->orderBy('id')->limit(self::CHUNK)
                ->get(['id', 'page_name', 'reason', 'steps', 'created_at', 'updated_at']);
            foreach ($chunk as $m) yield $m;
            if ($last = $chunk->last()) [$since, $id] = [$last->getRawOriginal('created_at'), $last->id];
        } while ($chunk->count() === self::CHUNK);
    }

    /** Ang status ng page: ang unang tugma. $day at $hour: ang bilang ng bawat uri ng subok sa 24 oras at sa huling oras. */
    private static function status(bool $tokenInvalid, array $day, array $hour, bool $sentAfterFailure): string
    {
        [$failed, $tries] = [$day['failed'] ?? 0, array_sum($day)];
        $allFailedThisHour = array_sum($hour) >= self::MIN_TRIES && ($hour['failed'] ?? 0) === array_sum($hour);

        return match (true) {
            $tokenInvalid, $tries >= self::MIN_TRIES && $failed / $tries >= self::FAIL_RATE, $allFailedThisHour => self::FIX,
            $tries < self::MIN_TRIES && ($failed > 0 || !$sentAfterFailure) => self::NO_DATA,
            $failed > 0 => self::WATCH,
            $sentAfterFailure => self::RECOVERED,
            default => self::NO_DATA,
        };
    }

    /** Ang pinakamadalas na label; kapag tabla, ang may pinakabagong bagsak. $errors: label => [bilang, [kailan, id]]. */
    private static function mainError(array $errors): ?string
    {
        arsort($errors);

        return array_key_first($errors);
    }

    /** Hal. "24 h: 14 of 16 failed (87.5%) · 2 sent". $n: ang bilang ng bawat uri ng subok. */
    private static function line(string $range, array $n): string
    {
        $count = fn (string $kind) => number_format($n[$kind] ?? 0);
        $tries = array_sum($n);

        return $range . ': ' . $count('failed') . ' of ' . number_format($tries) . ' failed (' . self::percent($n['failed'] ?? 0, $tries) . ') · '
            . $count('sent') . ' sent'
            . (empty($n['unreachable']) ? '' : ' · ' . $count('unreachable') . " can't be reached")
            . (empty($n['unknown']) ? '' : ' · ' . $count('unknown') . ' not confirmed');
    }

    /** Isang decimal. Ang 0% at 100% ay para lang sa eksaktong wala at lahat, at ang 10.0% pataas ay para lang sa umabot sa FAIL_RATE. */
    public static function percent(int $failed, int $tries): string
    {
        if ($tries === 0) return 'no tries';
        if ($failed === 0) return '0%';
        if ($failed === $tries) return '100%';
        $percent = $failed * 100 / $tries;
        $max = $failed / $tries < self::FAIL_RATE ? self::FAIL_RATE * 100 - 0.1 : 99.9;

        return $percent < 0.1 ? '<0.1%' : number_format(min($percent, $max), 1) . '%';
    }

    /** Ang box ng screen, o null kapag walang ipapakita. $setup: ang mga row ng list() na hindi "Send failed". */
    private static function box(array $pages, array $setup, int $setupPages): ?array
    {
        if (!$pages && !$setup) return null;
        $counts = array_replace(array_fill_keys([self::FIX, self::NO_DATA, self::WATCH, self::RECOVERED], 0), array_count_values(array_column($pages, 'status')));
        $others = ['not enough data' => $counts[self::NO_DATA], 'to watch' => $counts[self::WATCH], 'recovered' => $counts[self::RECOVERED], 'not set up' => $setupPages];

        return [
            'title' => 'Chatblast problems: ' . match ($counts[self::FIX]) {
                0 => 'no page to fix now',
                1 => '1 page to fix',
                default => number_format($counts[self::FIX]) . ' pages to fix',
            },
            'others' => implode(' · ', array_map(fn ($label, $count) => number_format($count) . ' ' . $label, array_keys(array_filter($others)), array_filter($others))),
            'counts' => $counts, 'pages' => $pages, 'setup' => $setup, 'setup_pages' => $setupPages,
        ];
    }

    private static function manila($time): string
    {
        return Carbon::parse($time)->timezone('Asia/Manila')->format('Y-m-d H:i');
    }

    private static function timeOrNone(string $time): string
    {
        return $time === '' ? 'none in ' . self::DAYS . ' days' : self::manila($time);
    }

    /** Ilang page ang nasa listahan. */
    public static function pageCount(array $list): int
    {
        return count(array_unique(array_map(fn ($r) => mb_strtolower($r['page']), $list)));
    }

    /** Ang dahilan sa simpleng English (pati ang dating Tagalog na "walang …"). */
    public static function group(string $status, string $reason): string
    {
        if ($status !== 'no_config') return self::SEND_FAILED;
        $reason = trim($reason);
        if ($reason === ChatblastReady::NOT_TESTED) return self::NEEDS_TEST;
        // Ang X ng setup check (082) at ang "none delivered": ang dahilan mismo, walang "Page not ready: ".
        if (str_starts_with($reason, 'Page not ready: ')) return mb_substr($reason, strlen('Page not ready: '), 160);
        // Ang kulang sa mensahe (order data o rider info), hindi sa page: English at ang dating Tagalog.
        foreach (['missing {', 'walang {', 'incomplete text', 'hindi buo ang text', 'missing rider info', 'walang rider info'] as $prefix) {
            if (str_starts_with($reason, $prefix)) return self::MESSAGE_DATA;
        }
        if (preg_match('/^(missing|walang) (.+)$/u', $reason, $m)) {
            $keys = array_map('trim', explode(',', $m[2]));
            return array_intersect($keys, ['page_id', 'token']) ? self::NOT_SET_UP : self::MISSING_FLOW;
        }

        return mb_substr($reason !== '' ? $reason : 'Not sent', 0, 160);
    }
}
