<?php

namespace App\Services\Chatbot;

use App\Jobs\GatewayAfterSend;
use App\Jobs\RunChatbotFlow;
use App\Models\BotcakeChat;
use App\Models\BotcakeMessage;
use App\Services\BotcakeClient;
use App\Services\BotcakeMock;
use App\Services\ChatblastSender;
use App\Services\PageSettings;
use App\Support\BotcakeClock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/**
 * Ang pool ng padala sa Botcake (botcake:send-pool): hanggang services.botcake.send_concurrency na ticket nang sabay (ang
 * sagot ng bot at ang chatblast ay may tig-isang ganito), sa iisang proseso (TicketPool). Bawat page (token) ay may sariling "lane": isang request lang kada 1 / rate_per_page na
 * segundo, eksakto dahil iisang proseso ang nagpapasya (kahati ang cache key ng BotcakeClient, kaya iginagalang din ang
 * naghihintay na padala sa ibang lugar). Sa 429 ay ang page lang na iyon ang humihinto. Ang ulit ay ang patakaran ng
 * BotcakeClient::call. Ang send_content ng chatbot ay isang request; ang chatblast ay ang stepper ng ChatblastSender
 * (sulat, basa, send_flow), kaya pareho ang mga hakbang at status. Ang test page (BotcakeMock) ay sumasagot sa timer.
 */
class BotcakeSendPool extends TicketPool
{
    public const BEAT = 'botcake-send-pool:beat';
    public const TIMEOUT = 15;          // gaya ng BotcakeClient::shared()
    public const MAX_RETRY_AFTER = 10;  // gaya ng BotcakeClient::shared()
    public const LATE = 0.02;           // segundo: ang reserbang lampas dito ay hindi na ginagamit
    public const BLAST_RETRY = [15, 60]; // ang hintay bago ang ika-2 at ika-3 subok ng sulat o basa ng chatblast (5xx, walang sagot)
    public const COUNTS = 'botcake-send-pool:counts';

    /** @var array{queued: int, sent: int, retried: array<string, int>, failed: array<string, int>} */
    private array $counts = ['queued' => 0, 'sent' => 0, 'retried' => [], 'failed' => []];
    /** @var array<string, true> request_id ng chatblast na nabilang na (ang ibinalik sa pila ay hindi binibilang ulit) */
    private array $seen = [];

    private BotcakeClock $clock;
    /** @var array<string, array{row: object, gen: ?\Generator, req: array, attempt: int, blastTry: int, lane: string, token: string, notBefore: float}> */
    private array $jobs = [];
    /** @var array<string, array{next: float, last: float, paused: float, queue: array<int, string>}> lane (sha1 ng token) */
    private array $lanes = [];
    /** @var array<string, array{0: string, 1: float}> page => [token, nabasa noong] */
    private array $tokens = [];
    /** @var array<string, array<int, float>> lane => oras ng bawat request (para sa test at sa sukat) */
    public array $sentAt = [];

    public function __construct(mixed $handler = null, ?BotcakeClock $clock = null)
    {
        parent::__construct($handler);
        $this->clock = $clock ?? app(BotcakeClock::class);
    }

    public function max(): int
    {
        return max(1, (int) config('services.botcake.send_concurrency', 100));
    }

    /**
     * Chatblast tickets at once (services.botcake.chatblast_in_flight, default 60, never above max()). An hourly Delivering
     * run hands the pool thousands of three-call sends at once; with 100 of them in flight the bot's replies slowed on
     * every page, so the rest of the pool stays for the replies.
     */
    public function blastMax(): int
    {
        return max(1, min($this->max(), (int) config('services.botcake.chatblast_in_flight', 30)));
    }

    protected function nowMs(): int
    {
        return (int) round($this->clock->now() * 1000);
    }

    /**
     * Bot replies in flight at most: max() in one pool. Spec 384: a reply share holds its part (BotcakeReplyPool), and
     * botcake:send-pool, taking the replies of dead shares only, the parts of those shares; all together never above max().
     */
    public function replyMax(): int
    {
        return $this->replyShare($this->max());
    }

    /** Gateway replies in flight at most: gatewayMax() in one pool; split as replyMax() (spec 384). */
    public function gatewayCap(): int
    {
        return $this->replyShare(self::gatewayMax());
    }

    /**
     * The part of a pool-wide reply limit this process holds. botcake:send-pool with N reply pools of which d are dead (0 < d
     * < N): d × ceil(total / N), never above the total. One reply pool, or all dead: the whole of it, as before.
     */
    protected function replyShare(int $total): int
    {
        $pools = BotcakeReplyPool::pools();
        if ($pools === 1) return $total;
        $dead = count($this->deadReplyShards());

        return $dead >= $pools ? $total : min($total, $dead * (int) ceil($total / $pools));
    }

    protected function recover(): void
    {
        // Spec 384: with N reply pools, never what a live reply share holds (one pool: every other "sending" ticket, as before).
        // Spec 387: the same with the auto scale on, whatever N is.
        BotcakeSendQueue::recover(BotcakeReplyPool::scoped() ? array_values(array_unique(array_merge([$this->owner], BotcakeReplyPool::liveOwners(BotcakeSendQueue::DEAD_POOL_SECONDS)))) : $this->owner);
    }

    /** [owner] of botcake:send-pool when its beat is in the last $seconds, else []. */
    public static function liveOwner(int $seconds): array
    {
        $beat = Cache::get(self::BEAT);
        $owner = is_array($beat) && (int) ($beat['at'] ?? 0) > now()->getTimestamp() - $seconds ? ($beat['owner'] ?? null) : null;

        return is_string($owner) && $owner !== '' ? [$owner] : [];
    }

    protected function sweep(): void
    {
        BotcakeSendQueue::sweep();
    }

    public function tick(bool $claim = true): int
    {
        $started = 0;
        $this->handled = 0;
        $t0 = microtime(true);
        // Spec 387: botcake:send-pool with the auto scale on says when it takes no reply at all (a hand-over, or stopping).
        if (!$this->onlyReplies() && ReplyPoolScale::auto()) $this->quiet(!$claim || ReplyPoolScale::handingOver());
        // Spec 383: after each claimed row the in-flight transfers are driven (TicketPool::drive), never an answer handled.
        $take = function (object $row) {
            $this->take($row);
            $this->drive();
        };
        if ($claim && $this->onlyReplies()) {
            // botcake:reply-pool: the bot's replies only, in a loop that chatblast never weighs down. Spec 384: of this
            // share's pages only (part(): null for one pool, every page).
            $gw = $this->gatewayJobs();
            $n = max(0, $this->replyMax() - (count($this->jobs) - $gw)) + max(0, $this->gatewayCap() - $gw);
            // Spec 387: never a page another process still holds (claimExclusions: none with the auto scale off).
            $started = count(BotcakeSendQueue::claim($this->owner, min($n, self::claimPerTick()), fn (object $c) => $this->room($c), $take, [], array_merge($this->fullPages(true), $this->claimExclusions()), true, false, false, $this->part()));
        } elseif ($claim) {
            // Ang sagot ng bot at ang chatblast ay may kanya-kanyang max() na puwesto: ang chatblast na puno ang pool ay hindi
            // humaharang sa pagkuha ng sagot (nauuna sila sa claim ayon sa priority). While botcake:reply-pool is alive it
            // takes the replies and this pool only the chatblast; without it this pool takes both, as before. Spec 384: with
            // N reply pools, the replies of the dead shares' pages only ($replyParts), in those shares' places.
            [$replyPool, $replyParts] = $this->replyFallback();
            $bots = count(array_filter($this->jobs, fn (array $job) => self::bot($job['row'])));
            $blasts = max(0, $this->blastMax() - (count($this->jobs) - $bots));
            $gw = $this->gatewayJobs(); // spec 361: their own places (gatewayMax), never the Botcake replies'
            $n = ($replyPool ? 0 : max(0, $this->replyMax() - ($bots - $gw)) + max(0, $this->gatewayCap() - $gw)) + $blasts;
            $started = count(BotcakeSendQueue::claim($this->owner, min($n, self::claimPerTick()), fn (object $c) => $this->room($c), $take, $this->fullPages(false), $this->fullPages(true), !$replyPool && $blasts === 0, false, $replyPool, null, $replyParts));
        }
        $t1 = microtime(true);
        $this->lanes();
        $t2 = microtime(true);
        $this->pump();
        $t3 = microtime(true);
        $this->lanes();
        $t4 = microtime(true);
        $this->clock($t1 - $t0, ($t2 - $t1) + ($t4 - $t3), $t3 - $t2);
        $this->work[0] += ($t4 - $t0) * 1000;
        $this->work[1] += $this->handled;
        $this->slowTick($t4 - $t0, $t1 - $t0, ($t2 - $t1) + ($t4 - $t3), $t3 - $t2, $started);

        return $started;
    }

    /** Spec 383: tickets claimed per tick at most (services.botcake.claim_per_tick, default 20). */
    public static function claimPerTick(): int
    {
        return self::perTick('services.botcake.claim_per_tick');
    }

    /** Spec 383: answers handled per pump at most (services.botcake.answers_per_pump, default 20). */
    public static function answersPerPump(): int
    {
        return self::perTick('services.botcake.answers_per_pump');
    }

    private static function perTick(string $key): int
    {
        $v = config($key);

        return is_numeric($v) && (int) $v >= 1 ? (int) $v : 20;
    }

    /** Spec 383: a tick over this many ms writes "send pool: slow tick", at most once per SLOW_TICK_EVERY seconds. */
    public const SLOW_TICK_MS = 1000;
    public const SLOW_TICK_EVERY = 10;
    private float $slowLoggedAt = -INF;

    private function slowTick(float $total, float $claim, float $lanes, float $pump, int $claimed): void
    {
        if ($total * 1000 <= self::SLOW_TICK_MS) return;
        $now = $this->clock->now();
        if ($now - $this->slowLoggedAt < self::SLOW_TICK_EVERY) return;
        $this->slowLoggedAt = $now;
        Log::warning('send pool: slow tick', ['pool' => $this->onlyReplies() ? 'botcake:reply-pool' : 'botcake:send-pool',
            'ms' => (int) round($total * 1000), 'claim_ms' => (int) round($claim * 1000), 'lanes_ms' => (int) round($lanes * 1000), 'pump_ms' => (int) round($pump * 1000),
            'claimed' => $claimed, 'answers' => $this->handled, 'answers_waiting' => count($this->answers), 'jobs' => count($this->jobs), 'gateway_jobs' => $this->gatewayJobs()]
            + (($part = $this->part()) !== null ? ['shard' => $part[1], 'pools' => $part[0]] : []));
    }

    /**
     * Spec 383: the answers that arrived (promise callbacks and the mock's timers only file them here), handled in pump() in
     * arrival order, answersPerPump() at most; the rest in the next pump, milliseconds later. No answer is handled inside
     * a claim, a lane or another answer, wherever Guzzle's task queue runs.
     * @var array<int, array{0: string, 1: int, 2: mixed, 3: ?string, 4: ?Throwable}>
     */
    private array $answers = [];
    /** Answers handled in this tick (for the slow tick line). */
    private int $handled = 0;

    private function arrived(string $id, int $status, mixed $body, ?string $retryAfter, ?Throwable $error = null): void
    {
        $this->answers[] = [$id, $status, $body, $retryAfter, $error];
    }

    /** HTTP, promises and timers (TicketPool::pump), then the answers that arrived, answersPerPump() at most. */
    protected function pump(): void
    {
        parent::pump();
        $max = self::answersPerPump();
        for ($n = 0; $n < $max && $this->answers; $n++) {
            [$id, $status, $body, $retryAfter, $error] = array_shift($this->answers);
            try {
                $this->respond($id, $status, $body, $retryAfter, $error);
            } catch (Throwable $e) {
                report($e); // as inside the promise callback before: one answer never stops the pool
            }
            $this->handled++;
            $this->drive();
        }
    }

    /** Spec 387: the pool's busy time (ms, claim + lanes + answers) and the answers it handled, since it started. */
    private array $work = [0.0, 0];

    /** Spec 387: [busy ms, answers handled] since the start (botcake:reply-pool-scale reads the time per reply from it). */
    protected function work(): array
    {
        return [(int) round($this->work[0]), $this->work[1]];
    }

    /** Spec 387: the pages a reply share never claims now (pages other processes still hold); none here. */
    protected function claimExclusions(): array
    {
        return [];
    }

    /** Spec 387: the request ids this process holds now. */
    protected function heldIds(): array
    {
        return array_map('strval', array_keys($this->jobs));
    }

    /** Spec 387: the page names of the bot replies held now (of $ids only, when given). */
    protected function heldReplyPages(?array $ids = null): array
    {
        $pages = [];
        foreach ($ids === null ? $this->jobs : array_intersect_key($this->jobs, array_flip($ids)) as $job) {
            if (self::bot($job['row'])) $pages[(string) $job['row']->page_name] = true;
        }

        return array_keys($pages);
    }

    /**
     * Spec 387: gives back every bot reply this process holds that was not called yet (pending again, its holder cleared;
     * the condition is the row's own: sending, ours, called_at empty), so another process may claim it; never one already
     * called (it stays until its answer). @return int how many
     */
    protected function handBack(): int
    {
        $n = 0;
        foreach ($this->jobs as $id => $job) {
            $row = $job['row'];
            if (!self::bot($row)) continue;
            $back = DB::table(BotcakeSendQueue::TABLE)->where('id', $row->id)->where('status', 'sending')->where('claimed_by', $this->owner)->whereNull('called_at')
                ->update(['status' => 'pending', 'claimed_by' => null, 'updated_at' => now()]);
            if ($back !== 1) continue;
            $lane = $job['lane'];
            if (isset($this->lanes[$lane])) $this->lanes[$lane]['queue'] = array_values(array_diff($this->lanes[$lane]['queue'], [(string) $id]));
            $this->forget((string) $id);
            $n++;
        }

        return $n;
    }

    /** true in botcake:reply-pool (BotcakeReplyPool): it claims the bot's replies only. */
    protected function onlyReplies(): bool
    {
        return false;
    }

    /** Spec 384: the pages this process claims replies of ([N, k] for share k of N reply pools); null = every page. */
    public function part(): ?array
    {
        return null;
    }

    private ?array $replyPoolSeen = null;

    /** Is botcake:reply-pool alive (its heartbeat, read at most once a second)? */
    private function replyPoolAlive(): bool
    {
        $now = now()->getPreciseTimestamp(3) / 1000;
        if ($this->replyPoolSeen === null || abs($now - $this->replyPoolSeen[0]) >= 1) $this->replyPoolSeen = [$now, BotcakeReplyPool::alive()];

        return $this->replyPoolSeen[1];
    }

    private ?array $deadSharesSeen = null;

    /** Spec 384: the reply shares whose heartbeat is stale (every share's beat, read at most once a second). */
    private function deadReplyShards(): array
    {
        $now = now()->getPreciseTimestamp(3) / 1000;
        $pools = BotcakeReplyPool::pools();
        if ($this->deadSharesSeen === null || abs($now - $this->deadSharesSeen[0]) >= 1 || $this->deadSharesSeen[1] !== $pools) {
            $this->deadSharesSeen = [$now, $pools, BotcakeReplyPool::deadShards($pools)];
        }

        return $this->deadSharesSeen[2];
    }

    /**
     * Which replies botcake:send-pool leaves to the reply pools: [all of them (true: it takes only the chatblast), the shares
     * whose pages' replies it takes ([N, [k, ...]]; null = every page)]. One reply pool: alive or not, as before. N reply
     * pools: none dead → only the chatblast; all dead → every reply, as with the one pool dead; some dead → their pages' only.
     * @return array{0: bool, 1: ?array}
     */
    private function replyFallback(): array
    {
        // Spec 387: while the reply shares hand their pages over, no reply (the pages are changing hands).
        if (ReplyPoolScale::auto() && ReplyPoolScale::handingOver()) return [true, null];
        $pools = BotcakeReplyPool::pools();
        if ($pools === 1) return [$this->replyPoolAlive(), null];
        $dead = $this->deadReplyShards();
        if (!$dead) return [true, null];

        return [false, count($dead) >= $pools ? null : [$pools, $dead]];
    }

    /** Loop timings since the last heartbeat (ms): where a slow round goes, read from the heartbeat (Cache BEAT). */
    private array $timing = ['ticks' => 0, 'claim' => 0.0, 'claim_max' => 0.0, 'lanes' => 0.0, 'lanes_max' => 0.0, 'pump' => 0.0, 'pump_max' => 0.0];

    private function clock(float $claim, float $lanes, float $pump): void
    {
        $t = &$this->timing;
        $t['ticks']++;
        foreach (['claim' => $claim, 'lanes' => $lanes, 'pump' => $pump] as $k => $s) {
            $ms = $s * 1000;
            $t[$k] += $ms;
            if ($ms > $t[$k . '_max']) $t[$k . '_max'] = $ms;
        }
    }

    /** Sagot ng bot (priority 0), hindi chatblast. */
    private static function bot(object $row): bool
    {
        return (int) ($row->priority ?? 2) === 0;
    }

    /**
     * May puwang pa ba ang page ng ticket: hanggang perPage() na hawak kada lane, para hindi maubos ng isang page (hal.
     * isang chatblast campaign) ang lahat ng puwesto ng pool. Ang sagot ng bot (priority 0) at ang chatblast ay may
     * kanya-kanyang perPage() kada lane at max() sa pool, kaya nakukuha ang mga sagot kahit puno ng chatblast ang page o
     * ang pool. Ang hawak na (ulit na kuha) ay hindi.
     */
    private function room(object $c): bool
    {
        if (isset($this->jobs[(string) $c->request_id])) return false;
        $bot = self::bot($c);
        if ($bot && self::onGateway((string) $c->page_name)) {
            $lane = self::gatewayLane((string) $c->page_name);
        } else {
            $token = $this->token((string) $c->page_name);
            $lane = $token === '' ? '' : sha1($token);
        }
        $gwLane = self::isGatewayLane($lane);
        $held = 0;
        $all = 0;
        foreach ($this->jobs as $job) {
            if (self::bot($job['row']) !== $bot || self::isGatewayLane($job['lane']) !== $gwLane) continue;
            $all++;
            if ($job['lane'] === $lane) $held++;
        }

        return $all < ($gwLane ? $this->gatewayCap() : ($bot ? $this->replyMax() : $this->blastMax())) && $held < $this->laneCap($lane);
    }

    /** @return array<int, string> ang mga page na puno na ang lane para sa sagot ng bot ($bots) o sa chatblast */
    private function fullPages(bool $bots): array
    {
        $held = [];
        $pages = [];
        foreach ($this->jobs as $job) {
            if (self::bot($job['row']) !== $bots) continue;
            $held[$job['lane']] = ($held[$job['lane']] ?? 0) + 1;
            $pages[$job['lane']][(string) $job['row']->page_name] = true;
        }
        $full = [];
        foreach ($held as $lane => $n) if ($n >= $this->laneCap((string) $lane)) $full = array_merge($full, array_keys($pages[$lane]));

        return $full;
    }

    /**
     * Ilang ticket kada page ang hawak: ang kayang ipadala sa services.botcake.lane_seconds (default 10) sa rate ng page.
     * Ang ticket ay hawak hanggang sumagot ang Botcake, kaya ito ang hangganan kada page: ticket ÷ bilis ng sagot. Sa 3 s
     * (ang dati) at Botcake na 5–7 s, 4–6 tawag kada segundo lang ang kaya ng isang page at pumipila ang mga sagot ng bot.
     */
    public function perPage(): int
    {
        return self::laneTickets();
    }

    /** Ang ticket kada page ng Botcake lane (kahati ng send pool at sequence pool ang paraan ng pagbilang). */
    public static function laneTickets(): int
    {
        return max(2, (int) ceil(max(1.0, (float) config('services.botcake.lane_seconds', 10)) / BotcakeClient::interval()));
    }

    /** Ang bahagi ng rate ng page na puwedeng gamitin ng chatblast habang may ginagawa ang bot (0.5 = 1 sa 2 request). */
    private function share(): float
    {
        return min(1.0, max(0.05, (float) config('services.botcake.chatblast_share', 0.5)));
    }

    /**
     * May ginagawa ang bot sa lane: may hawak na sagot (naghihintay o hinihintay ang sagot), o may padala sa huling dalawang
     * interval (ang kasunod na sagot ng usapan ay may puwesto agad). Pagkatapos nito ay buong rate na ulit ang chatblast.
     */
    private function botBusy(string $lane, float $now): bool
    {
        if ($now - ($this->lanes[$lane]['lastBot'] ?? -INF) < 2 * BotcakeClient::interval()) return true;
        foreach ($this->jobs as $job) if ($job['lane'] === $lane && self::bot($job['row'])) return true;

        return false;
    }

    /** Ang token ng page (page settings), nasa memory nang 10 s. */
    private function token(string $page): string
    {
        $t = $this->tokens[$page] ?? null;
        if ($t === null || $this->clock->now() - $t[1] > 10) {
            $t = $this->tokens[$page] = [trim((string) app(PageSettings::class)->get($page, 'botcake', 'token')), $this->clock->now()];
        }

        return $t[0];
    }

    private function take(object $row): void
    {
        $id = (string) $row->request_id;
        $this->inflight[$id] = true;
        // Spec 368c #21: as the page's company (TicketPool::takeCompany); a page with no company here is never sent from.
        if ($this->takeCompany($id, (string) $row->page_name) === null) {
            $this->noCompany($row);
            return;
        }
        $this->asTicket($id, fn () => $this->takeNow($row));
    }

    /** Spec 368c D9/D6: the ticket's page has no company on this site, or its company is not active: nothing is sent. */
    private function noCompany(object $row): void
    {
        $this->forget((string) $row->request_id);
        try {
            if ($row->kind === 'chatbot') {
                BotcakeSendQueue::finishChatbot($row, $this->owner, ['status' => 'skipped', 'error' => self::NO_COMPANY, 'http' => null]);
                return;
            }
            BotcakeMessage::whereKey($row->message_id)->where('status', 'sending')->update(['status' => 'failed', 'reason' => self::NO_COMPANY]);
            $this->finishBlast($row);
        } catch (Throwable $e) {
            report($e); // sending pa: ang sweep ang magtatapos
        }
    }

    private function takeNow(object $row): void
    {
        $id = (string) $row->request_id;
        try {
            if ($row->kind === 'chatbot') {
                // Spec 454: a meta page's ticket (one queued before the page moved to meta) goes straight to Meta.
                if (ChatbotProvider::name((string) $row->page_name) === ChatbotProvider::META) {
                    $this->takeMeta($id, $row);
                    return;
                }
                if (($why = $this->mismatch($row)) !== null) {
                    $this->refuse($row, $why);
                    return;
                }
                if (self::onGateway((string) $row->page_name)) {
                    $this->takeGateway($id, $row);
                    return;
                }
                $token = $this->token((string) $row->page_name);
                if ($token === '') {
                    $this->forget($id);
                    BotcakeSendQueue::finishChatbot($row, $this->owner, ['status' => 'failed', 'error' => BotcakeOutbox::NO_TOKEN, 'http' => null]);
                    return;
                }
                $messages = (array) (json_decode((string) $row->payload, true)['messages'] ?? []);
                // Images on a page whose SEND IMAGE check is OK: the steps of ImageFlow (text by send_content, each image by
                // field write and send_flow). Anything else: one send_content, as before.
                $gen = ($cfg = ImageFlow::forSend((string) $row->page_name, $messages)) !== null
                    ? ImageFlow::steps((string) $row->page_id, (string) $row->psid, $messages, $cfg, $token) : null;
                $req = $gen?->current() ?? ['step' => 'send', 'method' => 'POST', 'path' => '/pages/' . rawurlencode((string) $row->page_id) . '/flows/send_content',
                    'data' => ['psid' => (string) $row->psid, 'data' => ['version' => 'v2', 'content' => ['messages' => BotcakeOutbox::wire($messages)]]], 'onlyRateLimit' => true];
                $this->queue($id, ['row' => $row, 'gen' => $gen, 'req' => $req, 'attempt' => 0, 'blastTry' => 0, 'lane' => sha1($token), 'token' => $token, 'notBefore' => 0.0]);
                return;
            }

            $sender = app(ChatblastSender::class);
            if (!isset($this->seen[$id])) {
                $this->seen[$id] = true;
                $this->counts['queued']++;
            }
            $m = BotcakeMessage::find($row->message_id);
            $cfg = $m ? $sender->config((string) $m->page_name) : null;
            if (!$m || $m->status !== 'sending' || $cfg === null) {
                if ($m && $m->status === 'sending') {
                    BotcakeMessage::whereKey($m->id)->where('status', 'sending')->update(['status' => 'failed', 'reason' => 'The page settings changed before sending; safe to send again']);
                }
                $this->forget($id);
                $this->finishBlast($row);
                return;
            }
            // Ang token na naging invalid habang naghihintay (401 sa ibang mensahe): hindi na tinatawagan, gaya ng job.
            if (str_starts_with((string) app(PageSettings::class)->get((string) $m->page_name, 'botcake', 'token_status'), 'invalid')) {
                BotcakeMessage::whereKey($m->id)->where('status', 'sending')->update(['status' => 'failed', 'reason' => 'Token invalid: fix it on /page-settings (Test token) before sending']);
                $this->forget($id);
                $this->finishBlast($row);
                return;
            }
            // Ngayon lang kinukuha ang lock ng customer (hindi noong pumila). May hawak o nasa gap pa: balik sa pila, walang bigo.
            $lockOwner = $sender->poolStart($m, (string) $row->customer);
            if ($lockOwner === null) {
                $this->forget($id);
                BotcakeSendQueue::later($row, $this->owner, $sender->gap() + 1);
                return;
            }
            if ($lockOwner === '' || !BotcakeSendQueue::started($row, $this->owner, $lockOwner)) {
                if ($lockOwner !== '') Cache::restoreLock((string) $row->customer, $lockOwner)->release(); // hindi na hawak ang ticket
                $this->forget($id);
                if ($lockOwner === '') $this->finishBlast($row);
                return;
            }
            $gen = $sender->stepper($m, $cfg);
            $this->queue($id, ['row' => $row, 'gen' => $gen, 'req' => $gen->current(), 'attempt' => 0, 'blastTry' => 0, 'lane' => sha1($cfg['token']), 'token' => $cfg['token'], 'notBefore' => 0.0]);
        } catch (Throwable $e) {
            $this->failed($row, $e);
        }
    }

    /**
     * Bago tumawag: ang page ID ng ticket ay ang page ID ng page sa settings, at ang chat (kapag mayroon) ay sa page at PSID
     * ng ticket (botcake_chats). Null kapag tugma.
     */
    private function mismatch(object $row): ?string
    {
        $pageId = trim((string) app(PageSettings::class)->get((string) $row->page_name, 'botcake', 'page_id'));
        if ($pageId !== (string) $row->page_id) return 'page';
        if ($row->chat_id !== null) {
            $chat = BotcakeChat::find($row->chat_id);
            if (!$chat || (string) $chat->page_id !== (string) $row->page_id || (string) $chat->psid !== (string) $row->psid) return 'chat';
        }

        return null;
    }

    /** Hindi tugma ang ticket: walang padala, hindi itinutuloy ang takbo, event send_mismatch at ERROR log (mga id lang). */
    private function refuse(object $row, string $why): void
    {
        $this->forget((string) $row->request_id);
        DB::table(BotcakeSendQueue::TABLE)->where('id', $row->id)->where('status', 'sending')->where('claimed_by', $this->owner)
            ->update(['status' => 'resumed', 'error' => 'Ticket mismatch (' . $why . '); nothing sent', 'done_at' => now(), 'resumed_at' => now(), 'updated_at' => now()]);
        $ids = ['request' => (string) $row->request_id, 'check' => $why, 'page' => (string) $row->page_id, 'psid' => (string) $row->psid, 'chat' => (string) ($row->chat_id ?? '')];
        Log::error('botcake send: ticket mismatch, nothing sent', $ids);
        ChatbotEvents::write((int) $row->page_id, (int) $row->psid, 'send_mismatch', $ids, $row->flow_id === null ? null : (int) $row->flow_id, $row->node_id);
    }

    private function queue(string $id, array $job): void
    {
        $job['since'] = $this->clock->now();
        $this->jobs[$id] = $job;
        $this->lanes[$job['lane']] ??= ['next' => 0.0, 'last' => 0.0, 'paused' => 0.0, 'queue' => []];
        $this->lanes[$job['lane']]['queue'][] = $id;
    }

    /** Bawat lane na puwede na: ang unang job na handa, isang request, saka ang susunod na puwede ay pagkalipas ng interval. */
    private function lanes(): void
    {
        $interval = BotcakeClient::interval();
        foreach ($this->lanes as $key => $lane) {
            // Ang oras ay binabasa sa bawat lane: ang naunang padala sa loop na ito ay may mga query (owns, called), kaya ang
            // lumang "ngayon" ay magpapalapit sa dalawang padala ng iisang page nang mas maikli sa interval.
            $now = $this->clock->now();
            if (str_starts_with($key, 'gw:') || str_starts_with($key, 'meta:')) { // spec 454: a meta lane as a gateway lane
                foreach ($lane['queue'] as $id) {
                    if (($this->jobs[$id]['notBefore'] ?? 0.0) > $now) continue;
                    $this->lanes[$key]['queue'] = array_values(array_diff($this->lanes[$key]['queue'], [$id]));
                    $this->issue($id);
                    $this->drive(); // spec 383: between issued tickets
                }
                continue;
            }
            if (!$lane['queue'] || $now < $lane['paused'] || $now < $lane['next'] - 0.000001) continue;
            // Ang handa na may pinakamataas na priority (chatbot, saka Delivering, saka ang ibang chatblast), ang pinakauna sa
            // mga kapareho; sa chatblast, ang naghintay nang lampas 10 s sa lane ay nauuna (hawak nito ang lock ng customer).
            // Ang sagot ng bot (priority 0) ay laging una: hindi ito naiiwan sa likod ng malaking chatblast.
            // Habang may ginagawa ang bot sa lane, ang chatblast ay hanggang chatblast_share lang ng rate, kaya ang sagot na
            // dumating sa pagitan ng dalawang hakbang ng chatblast ay may libreng puwesto agad.
            $blastWait = $this->botBusy($key, $now) ? $interval / $this->share() : $interval;
            $blastOk = $now >= ($lane['lastBlast'] ?? 0.0) + $blastWait - 0.000001;
            $pick = null;
            $best = null;
            foreach ($lane['queue'] as $i => $id) {
                $job = $this->jobs[$id];
                if ($job['notBefore'] > $now) continue;
                $priority = (int) ($job['row']->priority ?? 2);
                if ($priority !== 0 && !$blastOk) continue;
                $rank = $priority === 0 ? -2 : ($now - ($job['since'] ?? $now) > 10 ? -1 : $priority);
                if ($best === null || $rank < $best) { $best = $rank; $pick = $i; }
                if ($rank === -2) break;
            }
            if ($pick === null) continue;
            // Iisang rate ng page kasama ang ibang proseso (sequence, Inbox, setup check): ang puwesto ay kinukuha nang atomic,
            // at gaya nila ay nakareserba ang susunod na libre (kahit mamaya pa), para hindi maagaw ng tuloy-tuloy na padala nila.
            $free = $lane['booked'] ?? null;
            // Ang reserbang nalampasan (hal. bago ang pause ng 429, o walang handang job noon): ang kasunod na reserba ng iba ay
            // binilang mula rito, kaya ang huling padala ay lalapit dito; kumuha ng bago. Ang loop ay kada 5 ms habang may hawak.
            if ($free !== null && $now > $free + self::LATE) $free = null;
            if ($free === null) {
                [, $free] = BotcakeClient::slot($key, $now, true);
                if ($free > $now + 0.000001) {
                    $this->lanes[$key]['booked'] = $free;
                    $this->lanes[$key]['next'] = $free;
                    continue;
                }
            }
            $this->lanes[$key]['booked'] = null;
            $id = $lane['queue'][$pick];
            array_splice($this->lanes[$key]['queue'], $pick, 1);
            // Ang susunod na puwede ay mula sa oras na talagang lumabas ang tawag (hindi sa oras ng pasya): eksaktong interval.
            $bot = self::bot($this->jobs[$id]['row']);
            $at = $this->issue($id);
            $this->drive(); // spec 383: between issued tickets
            if ($at === null) continue;
            $this->lanes[$key]['next'] = $at + $interval;
            $this->lanes[$key]['last'] = $at;
            $this->lanes[$key][$bot ? 'lastBot' : 'lastBlast'] = $at;
            if ($at > $free + 0.000001) BotcakeClient::sentAt($key, $at);
            $this->sentAt[$key][] = $at;
            if (count($this->sentAt[$key]) > 100) array_shift($this->sentAt[$key]);
        }
    }

    /** Spec 368c #21: the call goes out as the ticket's company (TicketPool::asTicket). */
    private function issue(string $id): ?float
    {
        if (isset($this->jobs[$id]['meta'])) return $this->asTicket($id, fn () => $this->issueMeta($id)); // spec 454

        return $this->asTicket($id, fn () => $this->issueNow($id));
    }

    /** @return float|null ang oras na lumabas ang tawag, o null kapag walang tawag (hindi na hawak, o nilaktawan) */
    private function issueNow(string $id): ?float
    {
        $job = $this->jobs[$id] ?? null;
        if ($job === null) return null;
        $row = $job['row'];
        $q = $job['req'];
        // Bago ang bawat tawag: hawak pa ba ng pool na ito ang ticket (hindi naibalik ng sweep o kinuha ng bagong pool)?
        if (!BotcakeSendQueue::owns($row, $this->owner)) {
            $this->forget($id);
            return null;
        }
        // Ang ulit (429) ng padalang walang chat: ang ibang padala sa customer ay maaaring sinagot ng #551 habang naghihintay ito.
        if ($row->kind === 'chatbot' && $job['attempt'] > 0 && ($why = $this->unreachable($row)) !== null) {
            $this->forget($id);
            BotcakeSendQueue::finishChatbot($row, $this->owner, ['status' => 'skipped', 'error' => $why, 'http' => null] + self::via($job));
            return null;
        }
        // A field write of ImageFlow takes the page+PSID lock first (held until its send_flow answered), so no other send
        // overwrites image_url in between. Not free: back in the lane a moment later, nothing called.
        if ($row->kind === 'chatbot' && ($q['step'] ?? '') === 'image_write' && !isset($job['lock'])) {
            $lock = Cache::lock(ImageFlow::lockKey($row->page_id, $row->psid), ImageFlow::LOCK_SECONDS);
            if (!$lock->get()) {
                $this->jobs[$id]['notBefore'] = $this->clock->now() + 0.5;
                array_unshift($this->lanes[$job['lane']]['queue'], $id);
                return null;
            }
            $this->jobs[$id]['lock'] = $lock->owner();
        }
        if ($row->kind === 'chatbot' && $job['attempt'] === 0 && empty($job['steps'])) {
            // Naghintay sa lane: ang pause ng tao at ang emergency stop ay sinusuri ngayon, bago lumabas ang padala.
            if (($skip = $this->skipNow($row)) !== null) {
                $this->forget($id);
                BotcakeSendQueue::finishChatbot($row, $this->owner, ['status' => 'skipped', 'error' => $skip, 'http' => null] + self::via($job));
                return null;
            }
            // Itinatala bago tumawag: hindi na inuulit pagkatapos ng crash (the gateway's call with its via, client_ref and route).
            $gw = $job['gw'] ?? null;
            if (!BotcakeSendQueue::called($row, $this->owner, $gw !== null ? ['via' => $gw['gateway'], 'client_ref' => $gw['ref']] + ($gw['route'] !== null ? ['route' => $gw['route']] : []) : null)) {
                $this->forget($id);
                return null;
            }
        }
        // Spec 361: the gateway's call, not waited on (the answer comes in respond()).
        if (isset($job['gw']) && !isset($job['fb'])) return $this->callGateway($id);
        // Ang send_flow ng chatblast: ang "natawag na" ay ngayon, kapag talagang lumabas (hindi kapag naitala ang hakbang).
        if ($row->kind === 'chatblast' && ($q['step'] ?? '') === 'flow' && $job['attempt'] === 0) BotcakeSendQueue::called($row, $this->owner);
        $at = $this->clock->now();
        $mock = BotcakeClient::mockAnswer($q['method'], $q['path'], $q['data']);
        if ($mock !== null) {
            $ms = (int) (BotcakeMock::pages()[(string) $row->page_id]['latency'] ?? 0);
            $this->after($id, $ms, fn () => $this->arrived($id, $mock[0], $mock[1], null));
            return $at;
        }
        // Ang send_content ng chatbot ay hinihintay nang mas matagal (BotcakeProvider::timeout()); ang chatblast ay TIMEOUT pa rin.
        $timeout = $row->kind === 'chatbot' ? BotcakeProvider::timeout() : self::TIMEOUT;
        $options = ['headers' => ['access-token' => $job['token'], 'Accept' => 'application/json'], 'timeout' => $timeout, 'connect_timeout' => 10];
        $options[$q['method'] === 'GET' ? 'query' : 'json'] = $q['data'];
        $this->http->requestAsync($q['method'], BotcakeClient::BASE . $q['path'], $options)->then(
            function (ResponseInterface $res) use ($id) {
                $text = (string) $res->getBody();
                $this->arrived($id, $res->getStatusCode(), json_decode($text, true) ?? $text, $res->getHeaderLine('Retry-After'));
            },
            fn ($e) => $this->arrived($id, 0, null, null),
        );

        return $at;
    }

    /** Spec 368c #21: the answer is handled as the ticket's company (TicketPool::asTicket). */
    private function respond(string $id, int $status, mixed $body, ?string $retryAfter, ?Throwable $error = null): void
    {
        $this->asTicket($id, fn () => $this->respondNow($id, $status, $body, $retryAfter, $error));
    }

    /** Ang sagot ng isang request: ulit (ayon sa BotcakeClient::retryWait), ang susunod na hakbang, o tapos na. */
    private function respondNow(string $id, int $status, mixed $body, ?string $retryAfter, ?Throwable $error = null): void
    {
        $job = $this->jobs[$id] ?? null;
        if ($job === null) return;
        $row = $job['row'];
        try {
            if (isset($job['gw']) && !isset($job['fb'])) {
                $this->gatewayAnswer($id, $status, $body, $error);
                return;
            }
            // Ang sulat o basa ng chatblast na pumalya (5xx, walang sagot) bago ang send_flow: wala pang naipadala, kaya inuulit
            // nang may mahabang pagitan (para makabawi ang Botcake). Ang send_flow at ang send_content ng chatbot ay gaya ng dati.
            $blast = $row->kind === 'chatblast' && in_array($job['req']['step'] ?? '', ['write', 'read'], true) && ($status === 0 || $status >= 500);
            $wait = $blast ? (self::BLAST_RETRY[$job['blastTry']] ?? null)
                : BotcakeClient::retryWait($job['attempt'], $status, $retryAfter, $job['req']['onlyRateLimit'], BotcakeClient::MAX_RETRIES, self::MAX_RETRY_AFTER);
            if ($wait !== null) {
                if ($row->kind === 'chatblast') $this->counts['retried'][$job['req']['step']] = ($this->counts['retried'][$job['req']['step']] ?? 0) + 1;
                $this->jobs[$id]['attempt']++;
                if ($blast) $this->jobs[$id]['blastTry']++; // hiwalay sa bilang ng 429: bawat hakbang ay may sariling 15 s at 60 s
                $until = $this->clock->now() + $wait;
                // 429: ang page lang na ito ang humihinto; ang iba (5xx, walang sagot) ay ang request lang.
                if ($status === 429) $this->lanes[$job['lane']]['paused'] = max($this->lanes[$job['lane']]['paused'], $until);
                else $this->jobs[$id]['notBefore'] = $until;
                array_unshift($this->lanes[$job['lane']]['queue'], $id);
                return;
            }
            $r = ['http' => $status, 'body' => $body, 'attempts' => $job['attempt'] + 1];
            if ($row->kind === 'chatbot' && $job['gen'] === null) {
                $this->finishBot($id, BotcakeOutbox::outcome($r, $job['token']));
                return;
            }
            if ($row->kind === 'chatbot') {
                // ImageFlow steps: the lock goes once the image's send_flow answered (or its write failed).
                if (isset($this->jobs[$id]['lock']) && !ImageFlow::holds($job['req'], $r)) $this->unlock($id);
                $job['gen']->send($r);
                if ($job['gen']->valid()) {
                    $this->jobs[$id]['req'] = $job['gen']->current();
                    $this->jobs[$id]['attempt'] = 0;
                    $this->jobs[$id]['notBefore'] = 0.0;
                    $this->jobs[$id]['steps'] = ($job['steps'] ?? 0) + 1;
                    $this->jobs[$id]['since'] = $this->clock->now();
                    array_unshift($this->lanes[$job['lane']]['queue'], $id); // a reply's next step before anything else of the lane
                    return;
                }
                $this->finishBot($id, ImageFlow::after((string) $row->page_name, $job['gen']->getReturn()));
                return;
            }
            $job['gen']->send($r);
            if ($job['gen']->valid()) {
                $this->jobs[$id]['req'] = $job['gen']->current();
                $this->jobs[$id]['attempt'] = 0;
                $this->jobs[$id]['blastTry'] = 0;
                $this->jobs[$id]['notBefore'] = 0.0;
                $this->jobs[$id]['since'] = $this->clock->now();
                $this->lanes[$job['lane']]['queue'][] = $id;
                return;
            }
            $this->forget($id);
            $this->finishBlast($row);
        } catch (Throwable $e) {
            $this->failed($row, $e);
        }
    }

    /** Tapos na ang chatblast na mensahe: ang ticket (lock at gap), at ang bilang ayon sa status nito. */
    private function finishBlast(object $row): void
    {
        if (!BotcakeSendQueue::finishChatblast($row, $this->owner)) return;
        $m = BotcakeMessage::find($row->message_id, ['status', 'reason']);
        if ($m?->status === 'sent') {
            $this->counts['sent']++;
        } elseif ($m) {
            // Ang dahilan lang, walang detalye ng error (hal. "Error: …"), para walang datos ng customer sa log.
            $why = $m->status . ': ' . trim(preg_split('/;|: /', (string) $m->reason, 2)[0]);
            $this->counts['failed'][$why] = ($this->counts['failed'][$why] ?? 0) + 1;
        }
    }

    /**
     * Ang bilang ng chatblast sa takbong ito ng pool (walang datos ng customer): kinuha, naipadala, inulit kada hakbang, at
     * hindi naipadala kada dahilan. Nasa cache (para sa screen) at sa log kapag huminto ang pool.
     * @return array{queued: int, sent: int, retried: array<string, int>, failed: array<string, int>}
     */
    public function counts(): array
    {
        return $this->counts;
    }

    /** Ang bersyong ito ay hindi kumukuha ng sequence ticket (chatbot:sequence-pool ang nagpapadala nito). */
    protected function beatInfo(): array
    {
        $t = $this->timing;
        $n = max(1, $t['ticks']);
        $this->timing = ['ticks' => 0, 'claim' => 0.0, 'claim_max' => 0.0, 'lanes' => 0.0, 'lanes_max' => 0.0, 'pump' => 0.0, 'pump_max' => 0.0];

        // Spec 387, auto scale on: the pages of the bot replies botcake:send-pool holds (a dead share's; no share claims them
        // meanwhile), and when it last took no reply at all (quiet_at; a share takes a generation only after it).
        $auto = !$this->onlyReplies() && ReplyPoolScale::auto();
        $held = $auto ? $this->heldReplyPages() : [];

        return ['excludes_sequence' => 1, 'jobs' => count($this->jobs), 'ticks' => $t['ticks'],
            'ms' => ['claim' => round($t['claim'] / $n, 1), 'claim_max' => round($t['claim_max']), 'lanes' => round($t['lanes'] / $n, 1),
                'lanes_max' => round($t['lanes_max']), 'pump' => round($t['pump'] / $n, 1), 'pump_max' => round($t['pump_max'])]]
            + ($auto ? ['auto' => 1] : []) + ($held ? ['held' => $held] : []) + ($auto && $this->quietAt !== null ? ['quiet_at' => $this->quietAt] : []);
    }

    /** Spec 387: when botcake:send-pool last took no reply at all (null: it takes them now). */
    private ?int $quietAt = null;

    /**
     * Spec 387: no reply taken in this tick ($quiet). While quiet it beats at most once a second (not only every 2 s), with
     * the pages it still holds, so a share waiting for it (ReplyPoolScale::sendPoolQuiet) sees it at once.
     */
    private function quiet(bool $quiet): void
    {
        $was = $this->quietAt;
        $this->quietAt = $quiet ? now()->getTimestamp() : null;
        if ($quiet && $this->quietAt !== $was) $this->beat();
    }

    /** Patay ang pool, o buhay at iniiwan ang sequence ticket: ligtas ipasa ang sequence step sa chatbot:sequence-pool. */
    public static function leavesSequences(): bool
    {
        if (!self::alive()) return true;

        return (int) (Cache::get(self::BEAT)['excludes_sequence'] ?? 0) === 1;
    }

    public function beat(): void
    {
        parent::beat();
        if ($this->counts['queued'] > 0) Cache::put(self::COUNTS, ['owner' => $this->owner, 'at' => now()->toIso8601String()] + $this->counts, 86400);
    }

    public function stop(): void
    {
        if ($this->counts['queued'] > 0) Log::info('botcake send pool: chatblast counts', $this->counts);
        parent::stop();
    }

    /** Ang dahilan kung bakit hindi na ipapadala ngayon (naka-off ang mga sagot, tao na ang sumasagot, o hindi maabot ang customer), o null. */
    private function skipNow(object $row): ?string
    {
        if (!BotcakeOutbox::enabled()) return BotcakeOutbox::SWITCHED_OFF;
        $paused = (new CustomerFields((int) $row->page_id, (int) $row->psid))->get(CustomerFields::BOT_PAUSED);

        return $paused === '1' ? 'The bot was paused before the send went out' : $this->unreachable($row);
    }

    /** Ang padalang walang chat (hal. ang wait na lumampas) sa customer na hindi maabot (CustomerReach); ang sagot sa chat ay hindi kailanman. */
    private function unreachable(object $row): ?string
    {
        return $row->chat_id === null ? CustomerReach::skipReason($row->page_id, $row->psid) : null;
    }

    /** Pumalya ang pool sa ticket (hal. database): chatbot → failed port; chatblast → gaya ng error ng job (unknown o failed). */
    private function failed(object $row, Throwable $e): void
    {
        report($e);
        $via = self::via($this->jobs[(string) $row->request_id] ?? []);
        $this->forget((string) $row->request_id);
        try {
            if ($row->kind === 'chatbot') {
                BotcakeSendQueue::finishChatbot($row, $this->owner, ['status' => 'failed', 'error' => 'Error: ' . mb_substr($e->getMessage(), 0, 150), 'http' => null] + $via);
            } else {
                $flowSent = DB::table(BotcakeSendQueue::TABLE)->where('id', $row->id)->whereNotNull('called_at')->exists();
                app(ChatblastSender::class)->poolError((int) $row->message_id, $e, $flowSent);
                $this->finishBlast($row);
            }
        } catch (Throwable $again) {
            report($again); // ang row ay sending pa: ang pagsisimula ng susunod na pool ang magtatapos
        }
    }

    // ---- Spec 361: a bot reply on a gateway page ----

    private static function onGateway(string $page): bool
    {
        return ChatbotProvider::name($page) === ChatbotProvider::GATEWAY;
    }

    private static function gatewayLane(string $page): string
    {
        return 'gw:' . sha1($page);
    }

    private static function isGatewayLane(string $lane): bool
    {
        return str_starts_with($lane, 'gw:');
    }

    /** Gateway replies at once (services.gateway.pool_in_flight), apart from max(): a hanging gateway never takes Botcake's places. */
    public static function gatewayMax(): int
    {
        return max(1, (int) config('services.gateway.pool_in_flight', 100));
    }

    /** Tickets a lane holds: a gateway page services.gateway.pool_per_page, a Botcake lane perPage(). */
    private function laneCap(string $lane): int
    {
        return self::isGatewayLane($lane) ? max(1, (int) config('services.gateway.pool_per_page', 20)) : $this->perPage();
    }

    /** The gateway jobs held now (gateway lanes; a failover on Botcake is in a Botcake lane). */
    private function gatewayJobs(): int
    {
        return count(array_filter($this->jobs, fn (array $job) => self::isGatewayLane($job['lane'])));
    }

    /** The via, client_ref and route of a gateway job, for its record ([] = a Botcake job). */
    private static function via(array $job): array
    {
        $gw = $job['gw'] ?? null;

        return $gw === null ? [] : ['via' => $gw['gateway'], 'ref' => $gw['ref'], 'route' => $gw['route']];
    }

    /**
     * The ticket of a gateway page, as GatewayProvider::send builds it: the page's gateway, one client_ref for every try,
     * RESPONSE for a reply to a chat (UPDATE without one, as BotcakeOutbox). Not set up: no call, the failure as today.
     */
    private function takeGateway(string $id, object $row): void
    {
        $messages = (array) (json_decode((string) $row->payload, true)['messages'] ?? []);
        $gp = new GatewayProvider();
        $ref = ChatbotProvider::ref();
        $type = $row->chat_id !== null ? MessagingProvider::RESPONSE : MessagingProvider::UPDATE;
        $q = $gp->request((string) $row->page_name, (string) $row->page_id, (string) $row->psid, $messages, $ref, $type);
        $this->queue($id, ['row' => $row, 'gen' => null, 'req' => $q ?? [], 'attempt' => 0, 'blastTry' => 0, 'lane' => self::gatewayLane((string) $row->page_name),
            'token' => (string) ($q['key'] ?? ''), 'notBefore' => 0.0,
            'gw' => ['gateway' => (string) $gp->gateway(), 'ref' => $ref, 'route' => $q === null ? null : ($q['route'] ?? null), 'type' => $type, 'ready' => $q !== null]]);
    }

    /** The gateway's HTTP call, answered in respond(). @return float the time it went out */
    private function callGateway(string $id): ?float
    {
        $job = $this->jobs[$id];
        $at = $this->clock->now();
        try {
            if (!$job['gw']['ready']) {
                $this->gatewayDone($id, ['status' => 'failed', 'error' => GatewayProvider::notSetUp($job['gw']['gateway']), 'http' => null], null);
                return $at;
            }
            $this->requestGateway($id, $job['req']);
        } catch (Throwable $e) {
            // Called from issue() in lanes(): an error here (e.g. the database) fails the ticket, never the pool.
            $this->failed($job['row'], $e);
            return null;
        }

        return $at;
    }

    private function requestGateway(string $id, array $q): void
    {
        $this->http->requestAsync('POST', $q['url'], ['headers' => ['Authorization' => 'Bearer ' . $q['key'], 'Accept' => 'application/json'],
            'json' => $q['body'], 'timeout' => $q['timeout'], 'connect_timeout' => min(5, $q['timeout'])] + Gateways::httpOptions())->then(
            function (ResponseInterface $res) use ($id) {
                $text = (string) $res->getBody();
                $this->arrived($id, $res->getStatusCode(), json_decode($text, true) ?? $text, null);
            },
            fn ($e) => $this->arrived($id, 0, null, null, $e instanceof Throwable ? $e : null),
        );
    }

    /** The gateway's answer, as GatewayProvider::send reads it: one more try when nothing left (spec 273), same client_ref. */
    private function gatewayAnswer(string $id, int $status, mixed $body, ?Throwable $error): void
    {
        $job = $this->jobs[$id];
        $page = (string) $job['row']->page_name;
        if ($status === 0 && $job['attempt'] === 0 && $error !== null && GatewayProvider::connectPhase($d = GatewayProvider::noAnswer($error))) {
            GatewayProvider::logNoAnswer($page, $job['req'], $d + ['retry' => true]);
            $this->jobs[$id]['attempt']++;
            $this->jobs[$id]['notBefore'] = $this->clock->now() + max(0, (int) config('services.gateway.auto_switch.connect_retry_ms')) / 1000;
            array_unshift($this->lanes[$job['lane']]['queue'], $id);
            return;
        }
        $r = ['http' => $status, 'body' => $body];
        if ($status === 0 && $error !== null) {
            $r['no_answer'] = GatewayProvider::noAnswer($error);
            GatewayProvider::logNoAnswer($page, $job['req'], $r['no_answer']);
        }
        $this->gatewayDone($id, GatewayProvider::outcome($r, $job['token'], $job['gw']['route']), $body);
    }

    /**
     * After the gateway's answer, as BotcakeOutbox::send after GatewayProvider::send: the watcher (GatewayAfterSend, on
     * chatbot-high, never in this loop), the standby copy of the chat, the record, and on a failure the spec 324 failover:
     * the gateway's row, then the same reply on Botcake in this page's Botcake lane (never waited on), and the run goes on
     * with Botcake's result. No Botcake try: the run goes on with the gateway's failure.
     */
    private function gatewayDone(string $id, array $o, mixed $body): void
    {
        $job = $this->jobs[$id];
        $row = $job['row'];
        $gw = $job['gw'];
        $page = (string) $row->page_name;
        $watch = function () use ($page, $o, $body, $gw) {
            try {
                $w = new GatewayAfterSend($page, $o, $body, $gw['gateway']);
                $w->type = $gw['type'];
                dispatch($w->onQueue(RunChatbotFlow::HIGH_QUEUE));
            } catch (Throwable $e) {
                report($e);
            }
        };
        if ($o['status'] === 'sent' && $row->chat_id !== null) {
            try {
                app(ForbeastWatch::class)->answered((int) $row->chat_id);
            } catch (Throwable $e) {
                report($e);
            }
        }
        if ($o['status'] !== 'failed' || !GatewayFailover::on()) {
            $this->forget($id);
            BotcakeSendQueue::finishChatbot($row, $this->owner, $o + self::via($job));
            $watch();
            return;
        }
        if (!BotcakeSendQueue::owns($row, $this->owner)) {
            $this->forget($id);
            return;
        }
        $payload = (array) json_decode((string) $row->payload, true);
        $reply = BotcakeOutbox::recordRow((int) $row->page_id, (int) $row->psid, $row->chat_id === null ? null : (int) $row->chat_id, $row->flow_id === null ? null : (int) $row->flow_id,
            (string) $row->node_id, 'send', (array) ($payload['messages'] ?? []), 'failed', $o['error'], $o['http'], $o['raw'] ?? null,
            is_array($payload['tags'] ?? null) ? $payload['tags'] : null, $gw['gateway'], $gw['ref'], $gw['route']);
        // Read fresh (not the pool's 10 s copy): a claimed attempt is never left unsent for a token that was just set.
        $token = trim((string) app(PageSettings::class)->get($page, 'botcake', 'token'));
        try {
            $http = (int) ($o['http'] ?? 0);
            $b = is_string($o['raw'] ?? null) ? json_decode($o['raw'], true) : null;
            [$code, $sub] = ForbeastWatch::metaCode($b);
            $a = app(GatewayFailover::class)->fallback($reply, GatewayFailover::failureOf($code, $sub, (string) $o['error'], $http, $b, null, $http !== 0));
        } catch (Throwable $e) {
            report($e);
            $a = null;
        }
        $watch();
        if ($a === null || $token === '') {
            $this->forget($id);
            BotcakeSendQueue::finishChatbot($row, $this->owner, $o + self::via($job) + ['recorded' => true]);
            return;
        }
        // The same reply on Botcake: a chatbot job of the page's Botcake lane, first in it (already called: no skip check, no mark).
        $messages = $a['content'];
        $gen = ($cfg = ImageFlow::forSend($page, $messages)) !== null ? ImageFlow::steps((string) $row->page_id, (string) $row->psid, $messages, $cfg, $token) : null;
        $req = $gen?->current() ?? ['step' => 'send', 'method' => 'POST', 'path' => '/pages/' . rawurlencode((string) $row->page_id) . '/flows/send_content',
            'data' => ['psid' => (string) $row->psid, 'data' => ['version' => 'v2', 'content' => ['messages' => BotcakeOutbox::wire($messages)]]], 'onlyRateLimit' => true];
        $lane = sha1($token);
        $this->jobs[$id] = ['row' => $row, 'gen' => $gen, 'req' => $req, 'attempt' => 0, 'blastTry' => 0, 'lane' => $lane, 'token' => $token, 'notBefore' => 0.0,
            'since' => $this->clock->now(), 'steps' => 1, 'gw' => $gw, 'fb' => ['reply' => $reply, 'a' => $a]];
        $this->lanes[$lane] ??= ['next' => 0.0, 'last' => 0.0, 'paused' => 0.0, 'queue' => []];
        array_unshift($this->lanes[$lane]['queue'], $id);
    }

    /**
     * A bot reply's Botcake send is done: the ticket's result and the resume. The failover's Botcake attempt finishes the
     * attempt first (its row and Botcake's verdict, GatewayFailover::finish), and the run goes on with it, as in BotcakeOutbox::send.
     */
    private function finishBot(string $id, array $o): void
    {
        $job = $this->jobs[$id];
        $this->forget($id);
        if (!isset($job['fb'])) {
            BotcakeSendQueue::finishChatbot($job['row'], $this->owner, $o);
            return;
        }
        try {
            $fb = app(GatewayFailover::class)->finish($job['fb']['reply'], $job['fb']['a'], $o);
        } catch (Throwable $e) {
            report($e);
            $fb = $o;
        }
        BotcakeSendQueue::finishChatbot($job['row'], $this->owner, ['status' => $fb['status'], 'error' => $fb['error'], 'http' => $fb['http'] ?? null,
            'fallback' => $job['fb']['a']['ref']] + (!empty($fb['retried']) ? ['retried' => true] : []) + self::via($job) + ['recorded' => true]);
    }

    /**
     * Spec 454: a meta page's bot reply goes straight to Meta, in its own lane (meta:<page>, every ready job at once, as a
     * gateway lane). The client ref is the ticket's, so a ticket taken twice never sends a message Meta already took. The
     * page ID must still be the page's.
     */
    private function takeMeta(string $id, object $row): void
    {
        $page = (string) $row->page_name;
        if (app(\App\Services\Meta\MetaPages::class)->pageId($page) !== (string) $row->page_id) {
            $this->refuse($row, 'page');
            return;
        }
        $this->queue($id, ['row' => $row, 'gen' => null, 'req' => [], 'attempt' => 0, 'blastTry' => 0, 'lane' => 'meta:' . sha1($page), 'token' => '',
            'notBefore' => 0.0, 'meta' => ['ref' => 'meta-pool-' . $row->request_id, 'messages' => (array) (json_decode((string) $row->payload, true)['messages'] ?? [])]]);
    }

    /**
     * Spec 454 review: one try to Meta (MetaProvider::handBack, no wait inside the loop). A send the page's limit or Meta's
     * rate limit stopped goes back in its lane with a delay (the page limit's wait, or services.meta_app.send_backoff by try,
     * at most send_max_attempts tries), so a rate-limited meta page never holds up the other pages of the pool.
     */
    private function issueMeta(string $id): ?float
    {
        $job = $this->jobs[$id] ?? null;
        if ($job === null) return null;
        $row = $job['row'];
        if (!BotcakeSendQueue::owns($row, $this->owner)) {
            $this->forget($id);
            return null;
        }
        $at = $this->clock->now();
        $o = app(\App\Services\Meta\MetaProvider::class)->handBack()->send((string) $row->page_name, (string) $row->page_id, (string) $row->psid,
            $job['meta']['messages'], $job['meta']['ref'], MessagingProvider::RESPONSE);
        if (($delay = self::metaDelay($o, $job['attempt'])) !== null) {
            $this->jobs[$id]['attempt'] += ($o['retry'] ?? null) === 'meta' ? 1 : 0;
            $this->jobs[$id]['notBefore'] = $this->clock->now() + $delay;
            $this->lanes[$job['lane']]['queue'][] = $id;
            return $at;
        }
        unset($o['retry'], $o['wait'], $o['message_ids']);
        $this->forget($id);
        BotcakeSendQueue::finishChatbot($row, $this->owner, $o + ['via' => ChatbotProvider::META, 'ref' => $job['meta']['ref']]);

        return $at;
    }

    /**
     * Spec 454 review: the delay before a meta ticket is tried again (seconds), or null when it is done (sent, failed for
     * good, or out of tries). $attempt: the Meta tries made before this one that Meta asked to wait for.
     */
    public static function metaDelay(array $o, int $attempt): ?float
    {
        $retry = $o['retry'] ?? null;
        if ($retry === 'slot') return max(0.05, (float) ($o['wait'] ?? 0.05));
        if ($retry !== 'meta') return null;
        $tries = $attempt + 1;
        if ($tries >= max(1, (int) config('services.meta_app.send_max_attempts', 5))) return null;
        $backoff = (array) config('services.meta_app.send_backoff', [2, 10, 30, 60]);

        return (float) ($backoff[min($tries - 1, count($backoff) - 1)] ?? 60);
    }

    private function forget(string $id): void
    {
        $this->unlock($id);
        unset($this->jobs[$id], $this->inflight[$id]);
        $this->dropCompany($id);
    }

    /** Let go of the ImageFlow page+PSID lock the job holds, if any. */
    private function unlock(string $id): void
    {
        $job = $this->jobs[$id] ?? null;
        if (!isset($job['lock'])) return;
        unset($this->jobs[$id]['lock']);
        try {
            Cache::restoreLock(ImageFlow::lockKey($job['row']->page_id, $job['row']->psid), $job['lock'])->release();
        } catch (Throwable $e) {
            report($e); // the lock ends by itself after ImageFlow::LOCK_SECONDS
        }
    }
}
