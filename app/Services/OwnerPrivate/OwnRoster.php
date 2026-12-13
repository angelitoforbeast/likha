<?php

namespace App\Services\OwnerPrivate;

use App\Support\Company;
use Illuminate\Support\Collection;

/**
 * Spec 368k, moved here in 368l (ii): a company's own roster (the primary item of each page and day, resolved from its own
 * orders by order id; SummaryDays part 'roster'), read for one request. With two or more companies every screen that shows
 * a primary item reads it instead of daily_page_primary_item: owner private, the ads daily output, CPP "Days running" and
 * the J&T supply profit. With one company there is none (current() is null) and the screens read the stored table.
 *
 * A day is read (cache or orders) and its rows built once per request, whatever number of pages or screens read it: the
 * index is kept on the request, never on a controller or across requests.
 */
final class OwnRoster
{
    private const ATTRIBUTE = 'own_roster.index';

    /** @var array<string, array<string, object>> day => page_key => row (daily_page_primary_item's columns) */
    public array $days = [];

    private function __construct(public readonly string $co)
    {
    }

    /** The roster of $co for this request. */
    public static function of(string $co): self
    {
        $r = request();
        $all = $r->attributes->get(self::ATTRIBUTE, []);
        if (!isset($all[$co])) {
            $all[$co] = new self($co);
            $r->attributes->set(self::ATTRIBUTE, $all);
        }

        return $all[$co];
    }

    /**
     * The roster of the company the signed-in viewer sees (CompanyView::of, the one place that decides it), or null with
     * one company on the server (nothing read: the callers read the stored table, as before).
     */
    public static function forViewer(): ?self
    {
        if (Company::single()) return null;

        return self::of(\App\Support\CompanyView::of(\Illuminate\Support\Facades\Auth::user()));
    }

    /** Indexes roster days (day => SummaryDays rows) read with other day parts or by load(). */
    public function keep(array $byDay): void
    {
        foreach ($byDay as $d => $rows) {
            $d = (string) $d;
            if (isset($this->days[$d])) continue;
            $this->days[$d] = [];
            foreach ($rows as $row) {
                $r = SummaryDays::rosterRow($d, $row);
                $this->days[$d][$r->page_key] = $r;
            }
        }
    }

    /**
     * Reads the days not yet indexed, computing the missing past ones while $budget seconds last (null: all of them).
     * Returns the days still missing (the budget ran out).
     */
    public function load(array $days, ?float $budget): array
    {
        $todo = array_values(array_filter($days, fn ($d) => !isset($this->days[$d])));
        if (!$todo) return [];
        $loaded = (new SummaryDays($this->co))->load(['roster' => $todo], $budget);
        $this->keep($loaded['parts']['roster'] ?? []);

        return array_values($loaded['missing']['roster'] ?? []);
    }

    /** True when $day is read (a day with no row too). */
    public function has(string $day): bool
    {
        return isset($this->days[$day]);
    }

    /**
     * The rows from $from to $to (every day computed now), ordered by page_label then ts_date, as the screens read
     * daily_page_primary_item.
     */
    public function rows(string $from, string $to): Collection
    {
        $days = SummaryDays::span($from, $to);
        $this->load($days, null);
        $out = [];
        foreach ($days as $d) foreach ($this->days[$d] ?? [] as $r) $out[] = $r;
        usort($out, fn ($a, $b) => [$a->page_label, $a->ts_date] <=> [$b->page_label, $b->ts_date]);

        return collect($out);
    }

    /**
     * The streak start of every anchor page (page_key => [anchor item key, anchor price as int or null]):
     * resolveAnchorStreakStart()'s rule ($endDate's primary must be the anchor; a day with no row is passed over; another
     * item, or another rounded price (spec 376b; was more than 1 off), ends the streak; at most $maxDaysBack days). All pages walk together, back from
     * $endDate in 31-day chunks, each chunk read once and only while a page still walks. The days outside what is kept are
     * computed while $budget seconds last (null: all, for the callers that wait for one answer).
     *
     * Spec 368k re-review: when the budget runs out the walk still goes through every day already read (the range's days
     * are always read before), back to the first day not computed, and stops there: the pages still walking keep the
     * start reached so far and are listed in 'computing'; 'missing' holds the days still to compute from there back to the
     * earliest day (for the warm).
     *
     * @return array{starts: array<string, ?string>, missing: list<string>, computing: list<string>}
     */
    public function streakStarts(array $anchors, string $endDate, ?float $budget, int $maxDaysBack = 400): array
    {
        if (!$anchors) return ['starts' => [], 'missing' => [], 'computing' => []];
        $deadline = $budget === null ? null : microtime(true) + $budget;
        $earliest = date('Y-m-d', strtotime($endDate . " -{$maxDaysBack} days"));
        $starts = [];
        $walking = [];
        $chunkTo = $endDate;
        $first = true;
        $blockedAt = null; // the first day (walking back) not computed, where the walk stopped
        while ($chunkTo >= $earliest && ($first || $walking)) {
            $chunkFrom = max($earliest, date('Y-m-d', strtotime($chunkTo . ' -30 days')));
            $this->load(SummaryDays::span($chunkFrom, $chunkTo), $deadline === null ? null : max(0.0, $deadline - microtime(true)));
            if ($first) {
                // $endDate's primary must be the anchor.
                if (!isset($this->days[$endDate])) {
                    $blockedAt = $endDate;
                    foreach (array_keys($anchors) as $pk) {
                        $starts[(string) $pk] = null;
                        $walking[(string) $pk] = true;
                    }
                    break;
                }
                foreach ($anchors as $pk => [$key]) {
                    $r = $this->days[$endDate][(string) $pk] ?? null;
                    $starts[(string) $pk] = ($r !== null && (string) $r->primary_item_key === (string) $key) ? $endDate : null;
                    if ($starts[(string) $pk] !== null) $walking[(string) $pk] = true;
                }
                $first = false;
            }
            for ($d = $chunkTo; $d >= $chunkFrom && $walking; $d = date('Y-m-d', strtotime($d . ' -1 day'))) {
                if ($d === $endDate) continue;
                if (!isset($this->days[$d])) {
                    $blockedAt = $d;
                    break 2;
                }
                foreach (array_keys($walking) as $pk) {
                    $r = $this->days[$d][$pk] ?? null;
                    if ($r === null) continue;
                    [$key, $codInt] = $anchors[$pk];
                    $match = (string) $r->primary_item_key === (string) $key
                        && ($codInt === null || $r->primary_mode_cod === null || (int) round((float) $r->primary_mode_cod) === $codInt); // spec 376b: exact rounded price
                    if ($match) $starts[$pk] = $d;
                    else unset($walking[$pk]);
                }
            }
            $chunkTo = date('Y-m-d', strtotime($chunkFrom . ' -1 day'));
        }
        if ($blockedAt === null) return ['starts' => $starts, 'missing' => [], 'computing' => []];

        // The rest of the walk (every day not computed from where it stopped back to $earliest) goes to the warm at once,
        // so a long streak is not taken one chunk per open.
        $missing = array_values(array_filter(SummaryDays::span($earliest, $blockedAt), fn ($d) => !isset($this->days[$d])));

        return ['starts' => $starts, 'missing' => $missing, 'computing' => array_map('strval', array_keys($walking))];
    }
}
