<?php

namespace Tests\Feature\OwnerPrivate;

use App\Services\OwnerPrivate\SummaryDays;
use Carbon\Carbon;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/**
 * Spec 334: what its tests share, on the spec 326 dataset. The order of two reads is controlled with hooks on the
 * queries (before() and after()), never with sleeps.
 */
abstract class SavedDaysTestCase extends SummaryDaysTestCase
{
    protected const HEAVY = ['macro_output', 'ads_manager_reports', 'from_jnts'];
    protected const DEFAULT_LABEL = self::START . '|' . self::END;

    /** The queries $fn makes on the heavy tables: [[sql, bindings], ...]. */
    protected function heavy(callable $fn): array
    {
        $seen = [];
        $on = true;
        DB::listen(function ($q) use (&$seen, &$on) {
            if ($on && self::names($q->sql, self::HEAVY)) $seen[] = [$q->sql, $q->bindings];
        });
        $fn();
        $on = false;

        return $seen;
    }

    /** Whether the query reads one of these tables. */
    protected static function names(string $sql, array $tables): bool
    {
        return (bool) preg_match('/["`\s](' . implode('|', $tables) . ')["`\s]/', ' ' . $sql . ' ');
    }

    /** Runs $fn once, right after the first data query on $table (a query with a date, so not a look at its columns). */
    protected function after(string $table, callable $fn): void
    {
        $done = false;
        DB::listen(function ($q) use ($table, $fn, &$done) {
            if ($done || !$q->bindings || !self::names($q->sql, [$table]) || str_contains($q->sql, 'sqlite_master')) return;
            $done = true;
            $fn();
        });
    }

    /** While $down is true, every data query on $table fails. $down can be changed by the test. */
    protected function failing(string $table, bool &$down): void
    {
        DB::connection()->beforeExecuting(function ($sql, $bindings) use ($table, &$down) {
            if ($down && $bindings && self::names($sql, [$table]) && !str_contains($sql, 'sqlite_master')) {
                throw new \RuntimeException("$table is not answering");
            }
        });
    }

    /** Runs the warm; returns its log lines. */
    protected function warm(int $exit = 0): array
    {
        $lines = [];
        $on = true;
        Event::listen(MessageLogged::class, function ($e) use (&$lines, &$on) {
            if ($on && str_starts_with($e->message, 'owner-private:warm')) $lines[] = $e->message;
        });
        $this->assertSame($exit, Artisan::call('owner-private:warm'));
        $on = false;

        return $lines;
    }

    /** The warnings $fn writes to the log. */
    protected function warnings(callable $fn): array
    {
        $out = [];
        $on = true;
        Event::listen(MessageLogged::class, function ($e) use (&$out, &$on) {
            if ($on && in_array($e->level, ['warning', 'error'], true)) $out[] = $e->message;
        });
        $fn();
        $on = false;

        return $out;
    }

    protected function later(int $minutes, int $seconds = 0): void
    {
        Carbon::setTestNow(Carbon::now()->addMinutes($minutes)->addSeconds($seconds));
    }

    /** The request of /owner/private. saved=1: the page can say how old its numbers are (a tab from before spec 334 can't). */
    protected function open(array $query, string $role = 'CEO'): \Illuminate\Testing\TestResponse
    {
        return $this->summary($role, $query + ['async' => 1, 'saved' => 1]);
    }

    /** The page's own asking while its numbers are updating. */
    protected function poll(array $query, string $since): \Illuminate\Testing\TestResponse
    {
        return $this->open($query + ['since' => $since]);
    }

    /** Every day the view needs is saved and fresh, and nothing is asked for; returns the view's query. */
    protected function ready(string $view = 'ceo-30'): array
    {
        $this->seedDataset();
        $query = self::views()[$view][1];
        $this->summary('CEO', $query)->assertOk();
        Cache::forget('owner_private:days:wanted');
        $this->assertSame([], SummaryDays::wanted());

        return $query;
    }

    protected static function entryKey(string $part, string $day): string
    {
        return 'owner_private:day:v2:' . $part . ':' . $day;
    }

    /** What a full new computation gives now, in one request with enough time, without touching what is saved. */
    protected function fullCompute(array $query, string $role = 'CEO'): array
    {
        $old = ['cache.default' => config('cache.default'), 'owner_private.files' => config('owner_private.files'), 'owner_private.inline_seconds' => config('owner_private.inline_seconds')];
        config(['cache.stores.full_compute' => ['driver' => 'array'], 'cache.default' => 'full_compute', 'owner_private.files' => false, 'owner_private.inline_seconds' => 600]);
        try {
            Cache::store('full_compute')->flush();

            return self::normal($this->summary($role, $query)->assertOk()->json());
        } finally {
            config($old);
        }
    }

    /** Every date string among the queries' bindings. */
    protected static function dates(array $queries): array
    {
        $out = [];
        foreach ($queries as [, $bindings]) {
            foreach ($bindings as $b) if (is_string($b) && preg_match('/^\d{4}-\d{2}-\d{2}/', $b)) $out[substr($b, 0, 10)] = true;
        }
        ksort($out);

        return array_keys($out);
    }
}
