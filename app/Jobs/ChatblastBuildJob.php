<?php

namespace App\Jobs;

use App\Services\Chatblast;
use App\Support\Company;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Ang "Refresh now" (dating "Fetch new") ng /chatblast, sa queue: ang pagbuo sa lahat ng page ay maaaring lumampas sa 55 s ng web request, at
 * ang pinatay na request ay nag-iiwan ng build lock. Isang build lang ang naka-queue o tumatakbo (SLOT); ang
 * lagay nito (RUN) ay nakikita sa list ng page. Ang lock ay laging nabibitawan: sa finally ng build, o sa failed() kapag
 * pinatay ng worker (timeout), at ang sarili lang nitong lock (token).
 */
class ChatblastBuildJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const SLOT = 'chatblast-build-slot';
    public const RUN  = 'chatblast-build-run';
    private const SLOT_TTL = 600; // ang naka-queue na hindi kinuha ng worker sa loob nito ay itinuturing na tumigil

    public int $timeout = 280; // mas maikli sa build lock (Chatblast::BUILD_LOCK_SECONDS)
    public int $tries = 1;
    public bool $failOnTimeout = true;

    /** Spec 368c #16: the company whose build this is (its own lock, slot and run keys); null = the server's company. */
    public ?string $company = null;

    public function __construct(public ?string $kind, public ?int $userId, public string $token)
    {
        $this->company = Company::current();
    }

    /** Spec 368c #16: the slot and run keys of $co (default: the current company); today's names for the server's own company. */
    public static function slotKey(?string $co = null): string
    {
        return self::SLOT . Company::cacheSuffix($co);
    }

    public static function runKey(?string $co = null): string
    {
        return self::RUN . Company::cacheSuffix($co);
    }

    /** Kunin ang slot at i-queue; null kapag may naka-queue o tumatakbo na. */
    public static function start(?string $kind, ?int $userId): ?array
    {
        $token = Str::random(32);
        if (!Cache::add(self::slotKey(), $token, self::SLOT_TTL)) return null;

        Cache::put(self::runKey(), ['status' => 'queued', 'token' => $token, 'kind' => $kind, 'queued_at' => time()], 86400);
        self::dispatch($kind, $userId, $token);

        return self::run();
    }

    /** Ang lagay ng huling build para sa page (walang token); "stopped" kapag nawala ang slot habang hindi pa tapos. */
    public static function run(): ?array
    {
        $run = Cache::get(self::runKey());
        if (!is_array($run)) return null;
        if (in_array($run['status'], ['queued', 'running'], true) && Cache::get(self::slotKey()) !== $run['token']) {
            $run['error'] = $run['status'] === 'queued' ? 'The fetch waited too long for the worker; press Refresh now again.'
                : 'The fetch stopped before it finished; press Refresh now again.';
            $run['status'] = 'stopped';
        }
        $since = $run['started_at'] ?? $run['queued_at'];
        $run['seconds'] = max(0, (($run['finished_at'] ?? null) ?: time()) - $since);
        unset($run['token']);

        return $run;
    }

    public function handle(Chatblast $chatblast): void
    {
        // Ang slot ay binibilang mula sa pagpila; ang job na matagal naghintay (hal. sa likod ng "Sync lahat") ay kumukuha
        // ulit ng buong oras pagsimula, para hindi ito lumabas na "stopped" habang tumatakbo. Hindi inaagaw ang slot ng iba.
        $slot = self::slotKey($this->company);
        if (Cache::get($slot) === $this->token) Cache::put($slot, $this->token, self::SLOT_TTL);
        else Cache::add($slot, $this->token, self::SLOT_TTL);

        try {
            $this->update(['status' => 'running', 'started_at' => time()]);
            $result = $chatblast->build($this->kind, $this->userId, null, $this->token);
            $this->update(!empty($result['busy'])
                ? ['status' => 'busy', 'error' => 'A fetch is already running; try again after it.', 'finished_at' => time()]
                : ['status' => 'done', 'result' => $result, 'finished_at' => time()]);
        } finally {
            $this->freeSlot();
        }
    }

    /** Pumalya o pinatay (timeout): bitawan ang sariling lock at slot, at ipakitang failed. */
    public function failed(?\Throwable $e): void
    {
        Cache::restoreLock(Chatblast::buildLock($this->company), $this->token)->release();
        $this->update(['status' => 'failed', 'error' => 'The fetch stopped before it finished; press Refresh now again.', 'finished_at' => time()]);
        $this->freeSlot();
    }

    private function update(array $values): void
    {
        $key = self::runKey($this->company);
        $run = Cache::get($key);
        if (is_array($run) && ($run['token'] ?? null) === $this->token) Cache::put($key, $values + $run, 86400);
    }

    private function freeSlot(): void
    {
        $slot = self::slotKey($this->company);
        if (Cache::get($slot) === $this->token) Cache::forget($slot);
    }
}
