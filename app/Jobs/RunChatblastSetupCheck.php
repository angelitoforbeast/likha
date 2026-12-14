<?php

namespace App\Jobs;

use App\Jobs\Concerns\RestoresMissingDefaults;
use App\Services\BotcakePageSetup;
use App\Services\PageSettings;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * "Check all" ng /chatblast/page-settings (queue "default"): ang token test at ang setup check ng bawat page na may Botcake
 * ID at token, isa-isa. Ang takbo ay nasa cache (PROGRESS) para sa page: ilan na, ilan ang pumalya, kailan natapos.
 */
class RunChatblastSetupCheck implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, RestoresMissingDefaults; // SerializesModels, at ang payload na mas luma sa klase

    public const PROGRESS = 'chatblast:setup-check:progress';
    public const AGAIN = 'chatblast:setup-check:again'; // may bagong pangalan habang tumatakbo: isa pang takbo pagkatapos
    public int $timeout = 1800; // mas maikli sa retry_after ng database queue (1900); ~60 page × ~2-25 s
    public int $tries = 1;

    public function __construct(public ?int $by = null)
    {
        $this->onQueue('default');
    }

    /** Spec 368d B2: each company's run has its own progress (the server's company keeps today's key). */
    public static function progressKey(): string
    {
        return self::PROGRESS . \App\Support\Company::cacheSuffix();
    }

    /** Spec 368d merge: "names changed, run again" is per company too (the server's company keeps today's key). */
    public static function againKey(): string
    {
        return self::AGAIN . \App\Support\Company::cacheSuffix();
    }

    /** Spec 368d merge: the lock around queueing a Check all, per company (the server's company keeps today's name). */
    public static function queueLockName(): string
    {
        return 'chatblast:setup-check:queue' . \App\Support\Company::cacheSuffix();
    }

    /** Itala na naka-queue (bago pa tumakbo), para makita agad sa page. */
    public static function queued(?int $by): void
    {
        Cache::put(self::progressKey(), ['status' => 'queued', 'total' => null, 'done' => 0, 'x' => 0, 'failed' => 0, 'by' => $by,
            'queued_at' => now()->toIso8601String(), 'finished_at' => null], now()->addDay());
    }

    public static function progress(): ?array
    {
        $p = Cache::get(self::progressKey());

        return is_array($p) ? $p : null;
    }

    public function handle(PageSettings $settings, BotcakePageSetup $setup): void
    {
        // Spec 368d B2: the pages of the company that pressed "Check all" (the job runs as it), with its setup names.
        $co = \App\Support\Company::current();
        $pages = array_values(array_filter($settings->pagesWith('botcake', ['page_id', 'token'], $co), fn ($p) => \App\Support\Company::ofPage((string) $p) === $co));
        $p = ['status' => 'running', 'total' => count($pages), 'done' => 0, 'x' => 0, 'failed' => 0, 'by' => $this->by,
            'started_at' => now()->toIso8601String(), 'finished_at' => null];
        Cache::put(self::progressKey(), $p, now()->addDay());
        foreach ($pages as $page) {
            try {
                $res = $setup->check($page);
                $check = $res['check'] ?? null;
                if ($res['status'] !== 'ok' || ($check['status'] ?? '') === 'error') $p['failed']++;
                elseif ($check && !$check['ok']) $p['x']++;
            } catch (Throwable $e) {
                report($e);
                $p['failed']++;
            }
            $p['done']++;
            Cache::put(self::progressKey(), $p, now()->addDay());
        }
        Cache::put(self::progressKey(), ['status' => 'done', 'finished_at' => now()->toIso8601String()] + $p, now()->addDays(7));
        // Nagbago ang mga pangalan habang tumatakbo: ang mga naunang page ay sinuri sa lumang pangalan, kaya isa pang takbo.
        if (Cache::pull(self::againKey())) {
            self::queued($this->by);
            self::dispatch($this->by);
        }
    }

    public function failed(Throwable $e): void
    {
        $p = self::progress() ?? [];
        Cache::put(self::progressKey(), ['status' => 'failed', 'finished_at' => now()->toIso8601String()] + $p, now()->addDays(7));
    }
}
