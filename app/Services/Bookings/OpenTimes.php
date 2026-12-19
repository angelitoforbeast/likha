<?php

namespace App\Services\Bookings;

use App\Models\Appointment;
use App\Models\BookingService;
use App\Models\BookingStaff;
use App\Models\StaffHour;
use App\Support\Company;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Spec 412: the open times of a page on a date, computed when asked (no slot rows). For each eligible staff member (active,
 * doing the service; one named staff member only when given): their ranges that day (the date's rows, else the weekday's
 * rows; a date row marked off = no hours), start times stepped by the page's slot step from each range's start, kept when
 * the whole service fits before the range ends, starts at or after now + the minimum notice, the date is within the
 * booking horizon, and no booking that holds its time (slot_hold) overlaps it. Without a staff member: the union, each
 * time with the first free staff member by sort (the one a booking of that time gets). All times are Manila time.
 */
class OpenTimes
{
    public const TZ = 'Asia/Manila';

    public function __construct(private BookingSettings $settings)
    {
    }

    /**
     * @return list<array{at: CarbonImmutable, staff_id: int}> in time order
     */
    public function times(string $co, string $page, string $date, BookingService $service, ?BookingStaff $only = null, ?int $ignore = null, ?CarbonInterface $now = null): array
    {
        $day = self::day($date);
        if ($day === null) return [];
        $now = CarbonImmutable::instance($now ?? now())->setTimezone(self::TZ);
        $cfg = $this->settings->of($page);
        $today = $now->startOfDay();
        if ($day->lt($today) || $day->gt($today->addDays($cfg['horizon_days']))) return [];
        $earliest = $now->addMinutes($cfg['min_notice_min']);
        $duration = max(1, (int) $service->duration_min);
        $step = max(1, $cfg['slot_step']);

        $staff = $this->eligible($co, Company::pageKey($page), (int) $service->id, $only);
        if ($staff->isEmpty()) return [];
        $ranges = $this->ranges($staff->pluck('id')->all(), $day);
        $busy = $this->busy($co, Company::pageKey($page), $staff->pluck('id')->all(), $day, $ignore);

        $out = [];
        foreach ($staff as $s) {
            foreach ($ranges[$s->id] ?? [] as [$from, $to]) {
                for ($t = $from; $t->addMinutes($duration)->lte($to); $t = $t->addMinutes($step)) {
                    if ($t->lt($earliest)) continue;
                    $end = $t->addMinutes($duration);
                    foreach ($busy[$s->id] ?? [] as [$bs, $be]) if ($bs->lt($end) && $be->gt($t)) continue 2;
                    $key = $t->format('H:i');
                    $out[$key] ??= ['at' => $t, 'staff_id' => (int) $s->id]; // staff in sort order: the first free one keeps it
                }
            }
        }
        ksort($out);

        return array_values($out);
    }

    /** The staff a booking of the service can go to, in sort order. @return Collection<int, BookingStaff> */
    public function eligible(string $co, string $pageKey, int $serviceId, ?BookingStaff $only = null): Collection
    {
        $q = BookingStaff::query()->where('page_key', $pageKey)->where('active', true)->orderBy('sort')->orderBy('id');
        Company::scopeHost($q, 'host_scope', $co);
        if ($only !== null) $q->whereKey($only->id);

        return $q->get()->filter(fn (BookingStaff $s) => $s->offers($serviceId))->values();
    }

    /**
     * Each staff member's ranges on the day: the date's rows when there are any (an off row = none), else the weekday's.
     * @param list<int> $staffIds
     * @return array<int, list<array{0: CarbonImmutable, 1: CarbonImmutable}>>
     */
    public function ranges(array $staffIds, CarbonImmutable $day): array
    {
        if ($staffIds === []) return [];
        $rows = StaffHour::query()->whereIn('staff_id', $staffIds)
            ->where(fn ($w) => $w->where('date', $day->toDateString())->orWhere(fn ($x) => $x->whereNull('date')->where('weekday', $day->dayOfWeek)))
            ->orderBy('start_time')->get();
        $out = [];
        foreach ($rows->groupBy('staff_id') as $id => $list) {
            $dated = $list->filter(fn ($r) => $r->date !== null);
            $use = $dated->isNotEmpty() ? $dated : $list;
            if ($use->contains(fn ($r) => $r->off)) {
                $out[$id] = [];
                continue;
            }
            foreach ($use as $r) {
                $from = self::at($day, (string) $r->start_time);
                $to = self::at($day, (string) $r->end_time);
                if ($from !== null && $to !== null && $to->gt($from)) $out[$id][] = [$from, $to];
            }
        }

        return $out;
    }

    /**
     * The bookings that hold time on the day, per staff member. @return array<int, list<array{0: CarbonImmutable, 1: CarbonImmutable}>>
     */
    public function busy(string $co, string $pageKey, array $staffIds, CarbonImmutable $day, ?int $ignore = null): array
    {
        if ($staffIds === []) return [];
        $q = Appointment::query()->where('page_key', $pageKey)->whereIn('staff_id', $staffIds)->where('slot_hold', 1)
            ->where('starts_at', '<', $day->addDay()->format('Y-m-d H:i:s'))->where('ends_at', '>', $day->format('Y-m-d H:i:s'))
            ->when($ignore !== null, fn ($w) => $w->whereKeyNot($ignore));
        Company::scopeHost($q, 'host_scope', $co);
        $out = [];
        foreach ($q->get(['staff_id', 'starts_at', 'ends_at']) as $a) {
            $out[(int) $a->staff_id][] = [CarbonImmutable::parse($a->starts_at->format('Y-m-d H:i:s'), self::TZ), CarbonImmutable::parse($a->ends_at->format('Y-m-d H:i:s'), self::TZ)];
        }

        return $out;
    }

    /** Does [start, start + minutes) fit in one of the staff member's ranges that day? (the clash rule) */
    public function fits(int $staffId, CarbonImmutable $start, int $minutes): bool
    {
        $end = $start->addMinutes($minutes);
        foreach ($this->ranges([$staffId], $start->startOfDay())[$staffId] ?? [] as [$from, $to]) {
            if ($start->gte($from) && $end->lte($to)) return true;
        }

        return false;
    }

    // ---- reading the customer's words (Manila time) ----

    /**
     * A date as the AI or a person gives it ("2026-12-18", "Dec 18", "December 18, 2026", "tomorrow"), at the start of the
     * day in Manila; a date with no year that already passed this year is next year's. null when it is not a date.
     * Spec 440: a reply with words around one YYYY-MM-DD date ("Petsa: 2026-12-18 po") is that date; two different ones
     * are null (never a pick between two). A plain date or date-time is read as before.
     */
    public static function day(mixed $text, ?CarbonInterface $now = null): ?CarbonImmutable
    {
        $text = is_scalar($text) ? trim((string) $text) : '';
        if ($text !== '' && mb_strlen($text) <= 500 && !preg_match('/^\d{4}-\d{2}-\d{2}([ T][\d:.+\-Z]*)?$/', $text)) {
            preg_match_all('/(?<!\d)((?:19|20)\d{2}-\d{2}-\d{2})(?!\d)/', $text, $iso);
            $dates = array_values(array_unique($iso[1]));
            if (count($dates) > 1) return null;
            if (count($dates) === 1) $text = $dates[0];
        }
        if ($text === '' || mb_strlen($text) > 60) return null;
        $now = CarbonImmutable::instance($now ?? now())->setTimezone(self::TZ);
        try {
            $d = CarbonImmutable::parse($text, self::TZ)->setTimezone(self::TZ)->startOfDay();
        } catch (\Throwable) {
            return null;
        }
        if ($d->year < 2000 || $d->year > 2100) return null;
        if (!preg_match('/\b(19|20)\d{2}\b/', $text) && $d->lt($now->startOfDay()->subDays(1))) $d = $d->addYear();

        return $d;
    }

    /**
     * A time on $day ("9:00 AM", "9am", "13:30", "1:30 pm"), or null. Spec 440: a reply with words around the time ("9:00 AM
     * po", "Oras: 9:00 AM") is that time when it holds exactly one time (with a colon or am/pm); none, or two different
     * times, is null: never a pick between two.
     */
    public static function time(CarbonImmutable $day, mixed $text): ?CarbonImmutable
    {
        $text = is_scalar($text) ? strtolower(trim((string) $text)) : '';
        $text = (string) preg_replace('/\s+/', ' ', str_replace('.', '', $text));
        if (preg_match('/^(\d{1,2})(?::(\d{2}))? ?(am|pm)?$/', $text, $m)) return self::hm($day, (int) $m[1], $m[2] ?? '', $m[3] ?? '');
        if (mb_strlen($text) > 500) return null;
        preg_match_all('/(?<![\d:])(\d{1,2})(?::(\d{2}))? ?(am|pm)\b|(?<![\d:])(\d{1,2}):(\d{2})(?![\d:])/', $text, $all, PREG_SET_ORDER);
        $found = [];
        foreach ($all as $m) {
            $t = ($m[3] ?? '') !== '' ? self::hm($day, (int) $m[1], $m[2], $m[3]) : self::hm($day, (int) $m[4], $m[5], '');
            if ($t === null) return null; // a time that is not a time ("25:00"): not read around it
            $found[$t->format('H:i')] = $t;
        }

        return count($found) === 1 ? reset($found) : null;
    }

    private static function hm(CarbonImmutable $day, int $h, string $minutes, string $ap): ?CarbonImmutable
    {
        $min = $minutes !== '' ? (int) $minutes : 0;
        if ($min > 59) return null;
        if ($ap !== '') {
            if ($h < 1 || $h > 12) return null;
            $h = $h % 12 + ($ap === 'pm' ? 12 : 0);
        } elseif ($h > 23) {
            return null;
        }

        return $day->startOfDay()->setTime($h, $min);
    }

    /** "HH:MM" (or "HH:MM:SS") on $day, or null. */
    public static function at(CarbonImmutable $day, string $hm): ?CarbonImmutable
    {
        if (!preg_match('/^(\d{1,2}):(\d{2})(?::\d{2})?$/', trim($hm), $m) || (int) $m[1] > 24 || (int) $m[2] > 59) return null;

        return $day->startOfDay()->addHours((int) $m[1])->addMinutes((int) $m[2]);
    }

    /** "9:00 AM" */
    public static function label(CarbonInterface $t): string
    {
        return $t->format('g:i A');
    }
}
