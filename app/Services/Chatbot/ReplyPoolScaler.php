<?php

namespace App\Services\Chatbot;

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Spec 387: botcake:reply-pool-scale, every minute with the auto scale on. It reads how long the bot's replies wait to be
 * claimed (the last window_seconds of priority-0 tickets: the p90 of created → claimed, and how many wait unclaimed for over
 * wait_seconds) and the reply shares' busy time per reply (their beats), decides, and writes the new number
 * (ReplyPoolScale::write); the shards follow it by themselves. It never starts or stops a process.
 *
 * Its reads are bounded: an index range (created_at, or status + priority + id from a floor id), a LIMIT, and the time hint
 * of SweepLimit (MAX_EXECUTION_TIME, QUERY_MS for the whole run, on MySQL).
 */
final class ReplyPoolScaler
{
    /** The whole run's reads at most this long (ms): every query carries the time left. */
    public const QUERY_MS = 15000;
    /** The tickets of the window read at most (newest first). */
    public const ROWS = 20000;
    /** Waiting tickets counted at most (more is "over WAITING_MAX"). */
    public const WAITING_MAX = 1000;
    /** A run more than this after the previous one starts its streaks again (the scheduler stopped for a while). */
    public const GAP_SECONDS = 180;

    /** The rules (services.botcake.reply_pools_scale), with the spec's defaults. */
    public static function settings(): array
    {
        $c = (array) config('services.botcake.reply_pools_scale', []);
        $int = fn (string $k, int $d, int $min = 0) => max($min, is_numeric($c[$k] ?? null) ? (int) $c[$k] : $d);
        $float = fn (string $k, float $d) => max(0.0, is_numeric($c[$k] ?? null) ? (float) $c[$k] : $d);

        return ['step' => $int('step', 4, 1), 'min_change_seconds' => $int('min_change_seconds', 600), 'window_seconds' => $int('window_seconds', 300, 60),
            'wait_seconds' => $int('wait_seconds', 5, 1), 'up_p90' => $float('up_p90', 2.0), 'up_waiting' => $int('up_waiting', 50),
            'up_runs' => $int('up_runs', 2, 1), 'down_p90' => $float('down_p90', 0.5), 'quiet_seconds' => $int('quiet_seconds', 1800),
            'check_after_seconds' => $int('check_after_seconds', 600), 'hold_seconds' => $int('hold_seconds', 3600),
            'worse_ratio' => max(1.0, $float('worse_ratio', 1.1))];
    }

    // ---- The signals ----

    /** The newest priority-0 bot replies created since $since (the created_at index, newest first, ROWS at most). */
    public static function recentQuery(Carbon $since, Carbon $now, ?Connection $db = null): Builder
    {
        return SweepLimit::useIndex(($db ?? DB::connection())->table(BotcakeSendQueue::TABLE), BotcakeSendQueue::TABLE, BotcakeSendQueue::CREATED_INDEX)
            ->where('created_at', '>=', $since)->where('created_at', '<=', $now)->where('priority', 0)->where('kind', 'chatbot')
            ->orderByDesc('created_at')->orderByDesc('id')->limit(self::ROWS);
    }

    /** The first id created since $since (the created_at index, one row): the id floor of the waiting count. */
    public static function floorIdQuery(Carbon $since, ?Connection $db = null): Builder
    {
        return SweepLimit::useIndex(($db ?? DB::connection())->table(BotcakeSendQueue::TABLE), BotcakeSendQueue::TABLE, BotcakeSendQueue::CREATED_INDEX)
            ->where('created_at', '>=', $since)->orderBy('created_at')->orderBy('id')->limit(1);
    }

    /** The bot replies still pending from id $fromId on, created before $before and still in time (the status + priority + id index, WAITING_MAX + 1 at most). */
    public static function waitingQuery(int $fromId, Carbon $before, Carbon $now, ?Connection $db = null): Builder
    {
        return SweepLimit::useIndex(($db ?? DB::connection())->table(BotcakeSendQueue::TABLE), BotcakeSendQueue::TABLE, BotcakeSendQueue::STATUS_PRIORITY_INDEX)
            ->where('status', 'pending')->where('priority', 0)->where('id', '>=', $fromId)
            ->where('created_at', '<=', $before)->where('deadline_at', '>', $now)->orderBy('id')->limit(self::WAITING_MAX + 1);
    }

    /**
     * The signals: p90 created → claimed (s; a reply not claimed yet counts its wait so far), the replies waiting unclaimed
     * for over wait_seconds, the replies in the window, the shards' busy time per reply (ms, since the last run's sample)
     * and the per-reply call time (claimed → done, ms) as the fallback. ok = false: a read hit its time limit (no decision).
     * @return array{ok: bool, p90: ?float, waiting: int, replies: int, db: ?float, call: ?float, work: array}
     */
    public function measure(array $previousWork = []): array
    {
        $cfg = self::settings();
        $now = now()->copy();
        $out = ['ok' => false, 'p90' => null, 'waiting' => 0, 'replies' => 0, 'db' => null, 'call' => null, 'work' => []];
        (new SweepLimit('reply pool scale', self::QUERY_MS))->run(function (SweepLimit $limit) use (&$out, $now, $cfg) {
            $rows = $limit->cap(self::recentQuery($now->copy()->subSeconds($cfg['window_seconds']), $now), ['id', 'created_at', 'claimed_at', 'done_at'])->get();
            $waits = [];
            $calls = [];
            foreach ($rows as $r) {
                $created = Carbon::parse($r->created_at)->getTimestamp();
                $end = $r->claimed_at ?? $r->done_at;
                $waits[] = max(0, ($end !== null ? Carbon::parse($end)->getTimestamp() : $now->getTimestamp()) - $created);
                if ($r->claimed_at !== null && $r->done_at !== null) $calls[] = max(0, Carbon::parse($r->done_at)->getTimestamp() - Carbon::parse($r->claimed_at)->getTimestamp());
            }
            sort($waits);
            $out['replies'] = count($waits);
            $out['p90'] = $waits ? (float) $waits[(int) ceil(0.9 * count($waits)) - 1] : null;
            $out['call'] = $calls ? round(array_sum($calls) / count($calls) * 1000, 1) : null;

            // Waiting: pending replies are at most CHATBOT_SECONDS old (then the sweep fails them), so from the first id of that time on.
            $from = $limit->cap(self::floorIdQuery($now->copy()->subSeconds(BotcakeSendQueue::CHATBOT_SECONDS + 60)), ['id'])->value('id');
            $out['waiting'] = $from === null ? 0 : $limit->cap(self::waitingQuery((int) $from, $now->copy()->subSeconds($cfg['wait_seconds']), $now), ['id'])->get()->count();
            $out['ok'] = true;
        });
        [$out['db'], $out['work']] = self::work($previousWork);

        return $out;
    }

    /**
     * The reply shares' busy time per reply (ms): what their beats counted since $previous (owner => [ms, answers]); a
     * share that restarted counts from its start. @return array{0: ?float, 1: array<string, array{0: int, 1: int}>}
     */
    public static function work(array $previous): array
    {
        $now = [];
        $ms = 0;
        $n = 0;
        foreach (ReplyPoolScale::beats()['shards'] as $b) {
            $owner = (string) ($b['owner'] ?? '');
            $w = $b['work'] ?? null;
            if ($owner === '' || !is_array($w) || count($w) < 2) continue;
            $now[$owner] = [(int) $w[0], (int) $w[1]];
            $p = isset($previous[$owner]) && is_array($previous[$owner]) ? $previous[$owner] : [0, 0];
            if ((int) $w[1] < (int) ($p[1] ?? 0)) $p = [0, 0];
            $ms += max(0, (int) $w[0] - (int) ($p[0] ?? 0));
            $n += max(0, (int) $w[1] - (int) ($p[1] ?? 0));
        }

        return [$n > 0 && $previous ? round($ms / $n, 1) : null, $now];
    }

    // ---- The decision ----

    /**
     * What to do now, from the signals, the current number and the controller's state (pure: writes nothing).
     * @return array{pools: ?int, reason: string, warning: ?string, state: array}
     */
    public static function decide(array $sig, array $cur, array $state, int $now, array $live): array
    {
        $cfg = self::settings();
        $floor = ReplyPoolScale::floor();
        $ceiling = ReplyPoolScale::ceiling();
        $st = $state + ['last_run' => null, 'hot_runs' => 0, 'quiet_since' => null, 'check' => null, 'hold_until' => null, 'blocked_at' => null];
        if ($st['last_run'] !== null && $now - (int) $st['last_run'] > self::GAP_SECONDS) [$st['hot_runs'], $st['quiet_since']] = [0, null];
        $st['last_run'] = $now;
        // By reference: the state as it is when the decision is made (the streaks below).
        $none = function (string $why) use (&$st) {
            return ['pools' => null, 'reason' => $why, 'warning' => null, 'state' => $st];
        };
        if (!$sig['ok']) return $none('the signals were not read in time; no change');

        $hot = ($sig['p90'] !== null && $sig['p90'] > $cfg['up_p90']) || $sig['waiting'] > $cfg['up_waiting'];
        $quiet = ($sig['p90'] === null || $sig['p90'] < $cfg['down_p90']) && $sig['waiting'] === 0;
        $st['hot_runs'] = $hot ? (int) $st['hot_runs'] + 1 : 0;
        $st['quiet_since'] = $quiet ? ($st['quiet_since'] ?? $now) : null;
        $n = $cur['pools'];

        // An increase 10 minutes ago: not better while the time per reply rose → one step back, no increase for an hour.
        $c = $st['check'];
        if (is_array($c) && $now - (int) $c['at'] >= $cfg['check_after_seconds']) {
            $st['check'] = null;
            $better = ($sig['p90'] !== null && $c['p90'] !== null && $sig['p90'] < $c['p90']) || $sig['waiting'] < (int) $c['waiting'];
            $kind = $c['db'] !== null && $sig['db'] !== null ? 'db' : ($c['call'] !== null && $sig['call'] !== null ? 'call' : null);
            $rose = $kind !== null && $sig[$kind] > $c[$kind] * $cfg['worse_ratio'];
            if (!$better && $rose && $n > $floor) {
                $to = max($floor, $n - $cfg['step']);
                $st['hold_until'] = $now + $cfg['hold_seconds'];
                [$st['hot_runs'], $st['quiet_since']] = [0, null];
                $warning = 'reply pools: ' . $n . ' -> ' . $to . ', the increase did not help (' . self::numbers($sig) . '; at the increase ' . self::numbers($c)
                    . '); no increase until ' . Carbon::createFromTimestamp($st['hold_until'], config('app.timezone'))->format('H:i');

                return ['pools' => $to, 'reason' => 'the increase did not help', 'warning' => $warning, 'state' => $st];
            }
        }
        if ($cur['at'] !== null && $now - (int) $cur['at'] < $cfg['min_change_seconds']) {
            return $none('changed ' . (int) round(($now - (int) $cur['at']) / 60) . ' min ago; at most one change per ' . (int) round($cfg['min_change_seconds'] / 60) . ' min');
        }
        if ($st['hot_runs'] >= $cfg['up_runs']) {
            if ($n >= $ceiling) return $none('replies wait, but ' . $n . ' is the ceiling');
            if ($st['hold_until'] !== null && $now < (int) $st['hold_until']) {
                return $none('replies wait, but increases are held until ' . Carbon::createFromTimestamp((int) $st['hold_until'], config('app.timezone'))->format('H:i') . ' (the last one did not help)');
            }
            $to = min($ceiling, $n + $cfg['step']);
            $missing = array_values(array_diff(range(0, $to - 1), array_keys($live)));
            if ($missing) {
                $why = 'replies wait, but shares ' . implode(', ', $missing) . ' are not running (supervisor numprocs below the ceiling?)';
                $out = $none($why);
                if ($out['state']['blocked_at'] === null || $now - (int) $out['state']['blocked_at'] >= 600) {
                    $out['state']['blocked_at'] = $now;
                    $out['warning'] = 'reply pools: ' . $n . ' -> ' . $to . ' wanted, but shares ' . implode(', ', $missing) . ' are not running';
                }

                return $out;
            }
            $st['check'] = ['at' => $now, 'from' => $n, 'to' => $to, 'p90' => $sig['p90'], 'waiting' => $sig['waiting'], 'db' => $sig['db'], 'call' => $sig['call']];
            [$st['hot_runs'], $st['quiet_since']] = [0, null];

            return ['pools' => $to, 'reason' => 'replies wait', 'warning' => null, 'state' => $st];
        }
        if ($st['quiet_since'] !== null && $now - (int) $st['quiet_since'] >= $cfg['quiet_seconds'] && $n > $floor) {
            $to = max($floor, $n - $cfg['step']);
            $st['quiet_since'] = $now; // the next step down after another quiet window

            return ['pools' => $to, 'reason' => 'quiet ' . (int) round($cfg['quiet_seconds'] / 60) . ' min', 'warning' => null, 'state' => $st];
        }
        if ($hot) return $none('replies wait (' . $st['hot_runs'] . ' of ' . $cfg['up_runs'] . ' runs in a row)');
        if ($st['quiet_since'] !== null && $n > $floor) return $none('quiet for ' . (int) floor(($now - (int) $st['quiet_since']) / 60) . ' of ' . (int) round($cfg['quiet_seconds'] / 60) . ' min');

        return $none('no change');
    }

    /** "p90 3.1 s, waiting 140, db 85 ms/reply" (the call time when the shards' time is not known). */
    public static function numbers(array $s): string
    {
        $time = $s['db'] !== null ? 'db ' . (int) round($s['db']) . ' ms/reply' : ($s['call'] !== null ? 'call ' . (int) round($s['call']) . ' ms/reply' : 'db n/a');

        return 'p90 ' . ($s['p90'] === null ? 'n/a' : number_format((float) $s['p90'], 1) . ' s') . ', waiting ' . ($s['waiting'] > self::WAITING_MAX ? 'over ' . self::WAITING_MAX : $s['waiting']) . ', ' . $time;
    }

    // ---- The run ----

    /**
     * One run: measure, decide, and (not $dry) write the number, the state and the log line.
     * @return array{signals: array, current: array, decision: array, written: bool}
     */
    public function run(bool $dry = false): array
    {
        $state = Cache::get(ReplyPoolScale::STATE);
        $state = is_array($state) ? $state : [];
        $cur = ReplyPoolScale::read();
        $sig = $this->measure((array) ($state['work'] ?? []));
        $live = ReplyPoolScale::beats()['shards'];
        $d = self::decide($sig, $cur, $state, now()->getTimestamp(), $live);
        if ($d['pools'] !== null && $d['pools'] !== $cur['pools'] && ReplyPoolScale::handingOver()) {
            $d = ['pools' => null, 'reason' => 'the shards are still handing over the last change', 'warning' => null, 'state' => $state + ['last_run' => now()->getTimestamp()]];
        }
        if ($dry) return ['signals' => $sig, 'current' => $cur, 'decision' => $d, 'written' => false];

        $d['state']['work'] = $sig['work'];
        if ($d['pools'] !== null && $d['pools'] !== $cur['pools']) {
            ReplyPoolScale::write($d['pools'], $d['reason'] . ' (' . self::numbers($sig) . ')');
            if ($d['warning'] !== null) {
                Log::warning($d['warning']);
            } else {
                Log::info('reply pools: ' . $cur['pools'] . ' -> ' . $d['pools'] . ' (' . self::numbers($sig) . ')');
            }
        } elseif ($d['warning'] !== null) {
            Log::warning($d['warning']);
        }
        Cache::forever(ReplyPoolScale::STATE, $d['state']);

        return ['signals' => $sig, 'current' => $cur, 'decision' => $d, 'written' => true];
    }

    /** The one-line status (current N, floor, ceiling, generation, last change and why, the shards' beats). */
    public static function status(): string
    {
        $beats = ReplyPoolScale::beats()['shards'];
        $standby = count(array_filter($beats, fn ($b) => !empty($b['standby'])));
        $shards = 'shards live ' . (count($beats) - $standby) . ', standby ' . $standby;
        if (!ReplyPoolScale::auto()) return 'reply pools: auto scale off, ' . BotcakeReplyPool::configured() . ' (BOTCAKE_REPLY_POOLS); ' . $shards;
        $c = ReplyPoolScale::read();
        $last = $c['at'] === null ? 'never changed' : 'last change ' . Carbon::createFromTimestamp($c['at'], config('app.timezone'))->format('Y-m-d H:i:s') . ' (' . $c['reason'] . ')';
        $behind = count(array_filter($beats, fn ($b) => ($b['gen'] ?? null) !== $c['gen'] || !empty($b['held'])));

        return 'reply pools: auto scale on, now ' . $c['pools'] . ' (floor ' . ReplyPoolScale::floor() . ', ceiling ' . ReplyPoolScale::ceiling() . '), generation ' . $c['gen']
            . ', ' . $last . '; ' . $shards . ($behind ? ', ' . $behind . ' still handing over' : '');
    }
}
