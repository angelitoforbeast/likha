<?php

namespace App\Console\Commands;

use App\Services\OwnerPrivate\QuietCheck;
use App\Services\OwnerPrivate\SummaryDays;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Throwable;

/**
 * Spec 334: the days of /owner/private's default range (and the J&T and projection days it needs) that have no saved
 * numbers, so the first open of a day finds them. One small step at a time, with a pause after each. What is done is
 * saved, so the next run goes on from there. It gives way to everything else: before each step it stops when its time
 * is up, when the system isn't quiet (QuietCheck), when a page asked for a range (the warm's work), and when the warm,
 * a page or any other heavy read is busy. The warm's lock is held only during a step, so the warm can always take
 * over. One run at a time, one log line per run. The nightly run is off by default (owner_private.fill_enabled).
 */
class OwnerPrivateFill extends Command
{
    public const LOCK = 'owner-private:fill';
    /** Longer than the time of a run and its last step: a dead run's lock ends well before the next night. */
    private const LOCK_SECONDS = 3600;

    protected $signature = 'owner-private:fill {--seconds= : start no new step after this many seconds (default config owner_private.fill_seconds)}';

    protected $description = 'Compute the days of the /owner/private default range that have no saved numbers, in small steps';

    public function handle(SummaryDays $days, QuietCheck $quiet): int
    {
        $lock = Cache::lock(self::LOCK, self::LOCK_SECONDS);
        if (!$lock->get()) return $this->say('skipped: another fill is running');
        $started = microtime(true);
        $read = $skipped = 0;
        try {
            $seconds = min((float) ($this->option('seconds') ?? config('owner_private.fill_seconds', 1200)), self::LOCK_SECONDS / 2);
            [$start, $end] = SummaryDays::defaultRange();
            $label = SummaryDays::label($start, $end, null);
            $need = SummaryDays::need($start, $end);
            $left = null;
            while (true) {
                $stop = match (true) {
                    microtime(true) - $started >= $seconds => 'the time is up',
                    SummaryDays::wanted() !== []           => 'a page asked for a range',
                    default                                => $quiet->busy(),
                };
                if ($stop === null) {
                    $step = $this->step($days, $label, $need);
                    $read += $step['read'];
                    $left = $step['left'];
                    $skipped = max($skipped, $step['skipped']);
                    $stop = $step['stop'];
                }
                if ($stop !== null || $left === 0) break;
                Sleep::for((int) config('owner_private.fill_pause', 5))->seconds();
            }
            $days->pruneFiles();
        } catch (Throwable $e) {
            Log::warning('owner-private:fill failed: ' . mb_substr($e->getMessage(), 0, 300));
            $this->error('owner-private:fill failed: ' . $e->getMessage());

            return self::FAILURE;
        } finally {
            $lock->release();
        }
        $skips = $skipped > 0 ? ", $skipped skipped after a time limit" : '';
        if ($stop === null && $read === 0) return $this->say($skips === '' ? 'every day has numbers, nothing to do' : "every other day has numbers$skips");
        $line = sprintf('%d read, %s left%s in %.1f s', $read, $left ?? '?', $skips, microtime(true) - $started);

        return $this->say($stop === null ? $line : "stopped ($stop): $line", $stop !== null && str_starts_with($stop, 'failed') ? self::FAILURE : self::SUCCESS);
    }

    /** One step under the warm's lock, so that only one of the two reads. */
    private function step(SummaryDays $days, string $label, array $need): array
    {
        $warm = Cache::lock(OwnerPrivateWarm::LOCK, 900);
        if (!$warm->get()) return ['read' => 0, 'left' => null, 'skipped' => 0, 'stop' => 'owner-private:warm is running'];
        try {
            return $days->fillStep($label, $need);
        } finally {
            $warm->release();
        }
    }

    private function say(string $what, int $exit = self::SUCCESS): int
    {
        Log::info("owner-private:fill $what");
        $this->line("owner-private:fill $what");

        return $exit;
    }
}
