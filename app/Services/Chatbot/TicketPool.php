<?php

namespace App\Services\Chatbot;

use App\Support\Company;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\CurlMultiHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Utils;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

/**
 * Ang balangkas ng isang pool ng ticket (chatbot:ai-pool, botcake:send-pool): iisang proseso na may heartbeat (tumatanggi
 * kapag may ibang buhay na pool, at ibinabalik ang naiwan ng patay na pool sa simula), curl multi na walang paghihintay,
 * mga timer (ang sagot ng mock), at ang loop na may heartbeat kada 2 s, sweep kada 5 s at malinis na paghinto (hinihintay
 * ang mga nasa himpapawid, hanggang 65 s). Ang bawat pool ang nagpapasya kung ano ang kukunin at paano ipapadala.
 */
abstract class TicketPool
{
    public const BEAT = '';
    public const BEAT_FRESH_SECONDS = 10;
    /** Spec 368c D9/D6: the result of a ticket whose page has no company, or an inactive one, on this site. */
    public const NO_COMPANY = 'The page has no active company on this site; nothing sent';

    public readonly string $owner;
    protected Client $http;
    /** @var array<string, true> request_id ng mga hawak pa (nasa himpapawid o naghihintay ng puwesto) */
    protected array $inflight = [];
    /** @var array<string, array{0: int, 1: callable}> id => [oras (ms), gagawin] */
    private array $timers = [];
    /** @var array<string, string> request_id => the company its ticket runs as (spec 368c #21) */
    private array $companies = [];

    /** @param callable|null $handler Guzzle handler (para sa test); null = curl multi */
    public function __construct(protected mixed $handler = null)
    {
        $this->owner = (string) Str::uuid();
        // select_timeout: hindi naghihintay nang 1 s ang tick habang tahimik ang mga koneksyon (may bagong pending na kukunin).
        $this->handler ??= new CurlMultiHandler(['select_timeout' => 0.01]);
        $this->http = new Client(['handler' => HandlerStack::create($this->handler), 'http_errors' => false]);
    }

    /** Isang ikot ng pool: kumuha ng bago (kapag $claim), magpadala, at tapusin ang may sagot. @return int ilang bago */
    abstract public function tick(bool $claim = true): int;

    /** Ang naiwan ng patay na pool (hindi $owner), sa simula. */
    abstract protected function recover(): void;

    /** Ang paglilinis ng mga ticket (deadline, nawalang resume, luma). */
    abstract protected function sweep(): void;

    public function inflight(): int
    {
        return count($this->inflight);
    }

    protected function nowMs(): int
    {
        return (int) now()->getTimestampMs();
    }

    /** Ang cache key ng heartbeat (ang BEAT; ang pool na may kahati sa ibang site ay may sariling key). */
    public static function beatKey(): string
    {
        return static::BEAT;
    }

    /** Ang key ng heartbeat ng pool na ito (ang pool na may ilang proseso ay may key kada bahagi). */
    protected function ownBeatKey(): string
    {
        return static::beatKey();
    }

    /** May buhay na pool (heartbeat sa nakaraang $seconds, BEAT_FRESH_SECONDS kapag wala)? */
    public static function alive(?int $seconds = null): bool
    {
        $beat = Cache::get(static::beatKey());

        return is_array($beat) && (int) ($beat['at'] ?? 0) > now()->getTimestamp() - ($seconds ?? static::BEAT_FRESH_SECONDS);
    }

    /** Simula: tumatanggi kapag may ibang buhay na pool (heartbeat), saka ibinabalik ang naiwan ng patay na pool. */
    public function start(): bool
    {
        $beat = Cache::get($this->ownBeatKey());
        // Ang beat ng pool na huminto nang malinis ("stopped") ay hindi humaharang sa bagong pool.
        if (is_array($beat) && empty($beat['stopped']) && ($beat['owner'] ?? '') !== $this->owner && (int) ($beat['at'] ?? 0) > now()->getTimestamp() - static::BEAT_FRESH_SECONDS) return false;
        $this->beat();
        $this->recover();

        return true;
    }

    public function beat(): void
    {
        Cache::put($this->ownBeatKey(), ['owner' => $this->owner, 'at' => now()->getTimestamp()] + $this->beatInfo(), 60);
    }

    /** Ang dagdag sa heartbeat (hal. ang kaya ng bersyong ito ng pool), para sa ibang proseso na nagpapasya ayon dito. */
    protected function beatInfo(): array
    {
        return [];
    }

    public function stop(): void
    {
        if ((Cache::get($this->ownBeatKey())['owner'] ?? null) === $this->owner) Cache::forget($this->ownBeatKey());
    }

    /**
     * Spec 368c #21: one pool process serves every active company. A ticket runs as its page's company (its Botcake, Meta
     * and AI keys and settings), looked up once when the pool takes it and kept for its answers. Null: the page has no
     * company (D9: two or more companies active) or its company is not active on this site; nothing is sent for it.
     * One company: always the current company, nothing changes.
     */
    protected function takeCompany(string $id, ?string $page): ?string
    {
        $co = PageCompany::of($page); // null (counted): no company, or an inactive one
        if ($co === null) return null;

        return $this->companies[$id] = $co;
    }

    /** Runs $fn as the ticket's company (takeCompany); as the current company when none is kept. */
    protected function asTicket(string $id, callable $fn): mixed
    {
        $co = $this->companies[$id] ?? null;

        // Active was checked when the ticket was taken: Company::as, so an answer is never lost to an exception mid-flight.
        return $co === null || $co === Company::current() ? $fn() : Company::as($co, $fn);
    }

    /** The ticket is no longer held: its company is forgotten. */
    protected function dropCompany(string $id): void
    {
        unset($this->companies[$id]);
    }

    /** Gawin ang $then pagkalipas ng $ms (ang sagot ng mock, o ang muling subok). */
    protected function after(string $id, int $ms, callable $then): void
    {
        $this->timers[$id . ':' . count($this->timers) . ':' . mt_rand()] = [$this->nowMs() + max(0, $ms), $then];
    }

    /** Spec 383: the light driver runs at most once per this many ms (a busy tick calls it after every row, ticket and answer). */
    public const DRIVE_MS = 5;
    private float $drivenAt = 0.0;

    /**
     * Spec 383: moves the in-flight transfers on while the tick does other work (claim, lanes, answers), so a TLS handshake
     * or a request body is never left undriven for seconds and timed out with 0 bytes sent. Only curl_multi_exec: it never
     * reads the finished transfers (curl keeps them for pump()), never resolves a promise and never runs a callback, so no
     * claim, lane or answer handler can run inside it. A handler that is not curl multi (a test fake) is driven through its
     * own drive() method when it has one.
     */
    protected function drive(): void
    {
        $now = microtime(true);
        if (($now - $this->drivenAt) * 1000 < static::DRIVE_MS) return;
        $this->drivenAt = $now;
        if (!$this->inflight) return;
        if ($this->handler instanceof CurlMultiHandler) {
            self::driveCurl($this->handler);
        } elseif (is_object($this->handler) && method_exists($this->handler, 'drive')) {
            $this->handler->drive();
        }
    }

    /** curl_multi_exec on the handler's multi handle (none yet: no transfer was ever added, nothing to drive). */
    private static function driveCurl(CurlMultiHandler $handler): void
    {
        static $handle = null;
        // The multi handle is private to Guzzle; read it in its scope. isset() never creates one (that is __get's job).
        $handle ??= \Closure::bind(static fn (CurlMultiHandler $h) => isset($h->_mh) ? $h->_mh : null, null, CurlMultiHandler::class);
        $mh = $handle($handler);
        if ($mh === null) return;
        $active = 0;
        try {
            while (curl_multi_exec($mh, $active) === CURLM_CALL_MULTI_PERFORM);
        } catch (Throwable $e) {
            report($e); // never stops the tick: pump() drives them as before
        }
    }

    /** Paandarin ang HTTP at ang mga promise, saka ang mga timer na due na. */
    protected function pump(): void
    {
        if ($this->handler instanceof CurlMultiHandler) $this->handler->tick();
        Utils::queue()->run();

        $now = $this->nowMs();
        foreach ($this->timers as $id => [$due, $then]) {
            if ($due > $now) continue;
            unset($this->timers[$id]);
            try {
                $then();
            } catch (Throwable $e) {
                report($e);
            }
        }
    }

    /** Ang loop ng command: hanggang $seconds (o hanggang $stop). */
    public function run(int $seconds, callable $stop): void
    {
        $until = microtime(true) + $seconds;
        $beatAt = $sweepAt = 0.0;
        $drainUntil = null;
        while (true) {
            if ($drainUntil === null && ($stop() || microtime(true) >= $until)) $drainUntil = microtime(true) + 65;
            $stopping = $drainUntil !== null;
            if ($stopping && (!$this->inflight || microtime(true) >= $drainUntil)) break;
            $started = $this->tick(!$stopping);
            if (microtime(true) - $beatAt >= 2) {
                $this->beat();
                $beatAt = microtime(true);
            }
            if (microtime(true) - $sweepAt >= 5) {
                $this->beat(); // ang sweep ay maaaring matagal: buhay pa ang pool
                try {
                    $this->sweep();
                } catch (Throwable $e) {
                    report($e);
                }
                $sweepAt = microtime(true);
            }
            usleep(static::pause($started || $this->inflight));
        }
        $this->stop();
    }

    /** Ang tulog kada ikot sa µs (queue.pools): maikli kapag may ginagawa, mas mahaba kapag idle. */
    public static function pause(bool $busy): int
    {
        return max(0, (int) config($busy ? 'queue.pools.busy_ms' : 'queue.pools.idle_ms', $busy ? 5 : 200)) * 1000;
    }
}
