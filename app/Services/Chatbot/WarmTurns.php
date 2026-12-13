<?php

namespace App\Services\Chatbot;

use App\Support\Company;
use Illuminate\Support\Facades\Cache;

/**
 * Spec 368c: the order in which a background warm builds the companies of this server when they share one run time.
 * The company that was cut short last run goes first this run, so every company gets its turn even when the shared
 * time runs out every run. With one company there is no order to keep: no cache key is read or written.
 */
final class WarmTurns
{
    /** How long the turn is remembered: longer than any gap between two runs of a warm. */
    public const KEEP_SECONDS = 86400;

    /** @return array<int, string> the companies to build this run, the one whose turn it is first */
    public static function order(string $key): array
    {
        $all = array_values(Company::served());
        if (count($all) < 2) return $all;
        $first = Cache::get($key);
        $at = is_string($first) ? array_search($first, $all, true) : false;

        return $at === false ? $all : [...array_slice($all, $at), ...array_slice($all, 0, $at)];
    }

    /**
     * Remembers who goes first next run. $order: this run's order(); $cut: the companies that did not get all their parts.
     * The first cut company after this run's first goes first (so the turn moves on even when every company was cut);
     * only the first cut: it again; none cut: the plain order.
     */
    public static function next(string $key, array $order, array $cut): void
    {
        if (count($order) < 2) return;
        $later = array_values(array_filter(array_slice($order, 1), fn ($co) => in_array($co, $cut, true)));
        $first = $later[0] ?? (in_array($order[0], $cut, true) ? $order[0] : null);
        $first === null ? Cache::forget($key) : Cache::put($key, $first, self::KEEP_SECONDS);
    }
}
