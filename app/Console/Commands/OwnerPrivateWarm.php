<?php

namespace App\Console\Commands;

use App\Services\OwnerPrivate\SummaryDays;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Spec 326, every minute: the per-day reads of /owner/private/item-summary for every range a page asked for in the
 * last wanted_minutes (missing days first, then the recent days older than fresh_minutes), so a range the page does
 * not have yet is computed here, not on the web request (nginx gives a request 60 s). With nothing asked for, a run
 * reads no data and ends at once: these reads load the database the chatbot also uses (spec 332). One run at a time
 * (lock, besides the schedule's withoutOverlapping, so a manual run counts too); one log line per run.
 */
class OwnerPrivateWarm extends Command
{
    public const LOCK = 'owner-private:warm';
    /** Same as withoutOverlapping(15): a dead run's lock does not block for long. */
    private const LOCK_SECONDS = 900;

    protected $signature = 'owner-private:warm {--seconds= : stop starting new work after this many seconds (default config owner_private.warm_seconds)}';

    protected $description = 'Compute and keep the per-day reads of /owner/private/item-summary (never on a page request)';

    public function handle(SummaryDays $days): int
    {
        if (!SummaryDays::anyWanted()) { // spec 368i: the ranges of every view (one company: the one list, as before)
            $line = 'owner-private:warm: no page asked for a range, nothing to do';
            Log::info($line);
            $this->line($line);

            return self::SUCCESS;
        }
        $lock = Cache::lock(self::LOCK, self::LOCK_SECONDS);
        if (!$lock->get()) {
            Log::info('owner-private:warm skipped: the previous run is still going');

            return self::SUCCESS;
        }
        $t = microtime(true);
        try {
            $seconds = (float) ($this->option('seconds') ?? config('owner_private.warm_seconds', 240));
            $out = $days->warm($seconds);
        } catch (Throwable $e) {
            Log::warning('owner-private:warm failed: ' . mb_substr($e->getMessage(), 0, 300));
            $this->error($e->getMessage());

            return self::FAILURE;
        } finally {
            $lock->release();
        }
        $parts = [];
        foreach ($out as $label => $r) {
            $parts[] = is_array($r) ? sprintf('%s: %d read, %d missing', $label, $r['computed'], $r['missing']) : "$label: $r";
        }
        $line = sprintf('owner-private:warm in %.1f s (%s)', microtime(true) - $t, implode('; ', $parts));
        Log::info($line);
        $this->line($line);
        // Spec 368j: a view that failed (SummaryDays::warm went on to the others) fails the run.
        foreach ($out as $r) {
            if (is_string($r) && str_starts_with($r, 'failed')) return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
