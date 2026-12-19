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
 *
 * Spec 444: the one checker of the chat and the desk, at listing and at booking (Bookings runs it inside its lock). It
 * also leaves out a page's closed date, its daily breaks (no visit overlaps one), a staff member's blocked time (an
 * appointments row of source block), the buffer after each service (a visit keeps out of the buffer of the booking
 * before it, and its own buffer keeps out of the next booking) and a time when the page's chair limit is reached
 * (bookings at the same moment on the page; blocks take no chair). A visit always ends by the end of the range (its
 * buffer may run past it). The desk (desk()) starts every 15 minutes, takes any duration it is given and has no
 * minimum notice; never a past time for anyone.
 */
class OpenTimes
{
    public const TZ = 'Asia/Manila';
    /** Spec 444: the desk's start step (minutes). */
    public const DESK_STEP = 15;

    public function __construct(private BookingSettings $settings)
    {
    }

    /** Spec 444: the options of the desk's open times (15-minute starts, no minimum notice), with the visit's own length. */
    public static function desk(?int $duration = null): array
    {
        return ['desk' => true, 'step' => self::DESK_STEP, 'duration' => $duration];
    }

    /**
     * $opt (spec 444): duration (minutes, else the service's), step (minutes, else the page's slot step), desk (no
     * minimum notice).
     * @return list<array{at: CarbonImmutable, staff_id: int}> in time order
     */
    public function times(string $co, string $page, string $date, BookingService $service, ?BookingStaff $only = null, ?int $ignore = null, ?CarbonInterface $now = null, array $opt = []): array
    {
        $day = self::day($date);
        if ($day === null) return [];
        $now = CarbonImmutable::instance($now ?? now())->setTimezone(self::TZ);
        $cfg = $this->settings->of($page);
        $today = $now->startOfDay();
        if ($day->lt($today) || $day->gt($today->addDays($cfg['horizon_days']))) return [];
        if (in_array($day->toDateString(), $cfg['closed_dates'], true)) return [];
        $earliest = empty($opt['desk']) ? $now->addMinutes($cfg['min_notice_min']) : $now;
        $duration = max(1, (int) ($opt['duration'] ?? 0) ?: (int) $service->duration_min);
        $step = max(1, (int) ($opt['step'] ?? 0) ?: $cfg['slot_step']);
        $buffer = max(0, (int) ($service->buffer_min ?? 0));
        $pageKey = Company::pageKey($page);

        $staff = $this->eligible($co, $pageKey, (int) $service->id, $only);
        if ($staff->isEmpty()) return [];
        $ranges = $this->ranges($staff->pluck('id')->all(), $day);
        $busy = $this->busy($co, $pageKey, $staff->pluck('id')->all(), $day, $ignore);
        $breaks = self::breaks($day, $cfg['breaks']);
        $visits = $cfg['chairs'] !== null ? $this->visits($co, $pageKey, $day, $ignore) : [];

        $out = [];
        $chairFull = [];
        foreach ($staff as $s) {
            foreach ($ranges[$s->id] ?? [] as [$from, $to]) {
                for ($t = $from; $t->addMinutes($duration)->lte($to); $t = $t->addMinutes($step)) {
                    if ($t->lt($earliest)) continue;
                    $key = $t->format('H:i');
                    if (isset($out[$key])) continue; // staff in sort order: the first free one keeps it
                    $end = $t->addMinutes($duration);
                    if (!self::clear($breaks, $t, $end) || !self::free($busy[$s->id] ?? [], $t, $end, $buffer)) continue;
                    if ($cfg['chairs'] !== null && ($chairFull[$key] ??= self::concurrent($visits, $t, $end) >= $cfg['chairs'])) continue;
                    $out[$key] = ['at' => $t, 'staff_id' => (int) $s->id];
                }
            }
        }
        ksort($out);

        return array_values($out);
    }

    /** Spec 444: the page's daily breaks on $day. @return list<array{0: CarbonImmutable, 1: CarbonImmutable}> */
    public static function breaks(CarbonImmutable $day, array $breaks): array
    {
        $out = [];
        foreach ($breaks as $b) {
            $from = self::at($day, (string) $b['start']);
            $to = self::at($day, (string) $b['end']);
            if ($from !== null && $to !== null && $to->gt($from)) $out[] = [$from, $to];
        }

        return $out;
    }

    /** No range of $list overlaps [$t, $end). */
    public static function clear(array $list, CarbonImmutable $t, CarbonImmutable $end): bool
    {
        foreach ($list as [$from, $to]) if ($from->lt($end) && $to->gt($t)) return false;

        return true;
    }

    /**
     * Spec 444: a visit [$t, $end) with $buffer minutes after it is free of a staff member's holding rows: a block by plain
     * overlap; a booking with the buffers (the booking's own after it, this visit's after this one).
     * @param list<array{0: CarbonImmutable, 1: CarbonImmutable, 2: int, 3: bool}> $held
     */
    public static function free(array $held, CarbonImmutable $t, CarbonImmutable $end, int $buffer): bool
    {
        foreach ($held as $h) {
            [$bs, $be] = $h;
            $block = (bool) ($h[3] ?? false);
            if ($block ? $bs->lt($end) && $be->gt($t) : $bs->lt($end->addMinutes($buffer)) && $be->addMinutes((int) ($h[2] ?? 0))->gt($t)) return false;
        }

        return true;
    }

    /**
     * Spec 444: the most bookings at one moment of [$t, $end) (the chair count while the visit runs).
     * @param list<array{0: CarbonImmutable, 1: CarbonImmutable}> $visits
     */
    public static function concurrent(array $visits, CarbonImmutable $t, CarbonImmutable $end): int
    {
        $in = array_values(array_filter($visits, fn ($v) => $v[0]->lt($end) && $v[1]->gt($t)));
        $max = 0;
        foreach (array_merge([$t], array_map(fn ($v) => $v[0], $in)) as $p) {
            if ($p->lt($t) || $p->gte($end)) continue;
            $n = count(array_filter($in, fn ($v) => $v[0]->lte($p) && $v[1]->gt($p)));
            $max = max($max, $n);
        }

        return $max;
    }

    /**
     * Spec 444: the page's bookings that hold their time on the day (any staff member; blocks take no chair), for the
     * chair limit. @return list<array{0: CarbonImmutable, 1: CarbonImmutable}>
     */
    public function visits(string $co, string $pageKey, CarbonImmutable $day, ?int $ignore = null): array
    {
        $q = Appointment::query()->where('page_key', $pageKey)->where('slot_hold', 1)->where('source', '!=', Appointment::BLOCK)
            ->where('starts_at', '<', $day->addDay()->format('Y-m-d H:i:s'))->where('ends_at', '>', $day->format('Y-m-d H:i:s'))
            ->when($ignore !== null, fn ($w) => $w->whereKeyNot($ignore))->limit(5000);
        Company::scopeHost($q, 'host_scope', $co);

        return $q->get(['starts_at', 'ends_at'])->map(fn ($a) => [CarbonImmutable::parse($a->starts_at->format('Y-m-d H:i:s'), self::TZ), CarbonImmutable::parse($a->ends_at->format('Y-m-d H:i:s'), self::TZ)])->all();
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
     * The bookings (and, spec 444, blocked times) that hold time on the day, per staff member: start, end, the buffer
     * after it (its service's; 0 for a block) and whether it is a block. A booking ending up to a day's longest buffer
     * before the day still counts (its buffer may reach into it).
     * @return array<int, list<array{0: CarbonImmutable, 1: CarbonImmutable, 2: int, 3: bool}>>
     */
    public function busy(string $co, string $pageKey, array $staffIds, CarbonImmutable $day, ?int $ignore = null): array
    {
        if ($staffIds === []) return [];
        $q = Appointment::query()->where('page_key', $pageKey)->whereIn('staff_id', $staffIds)->where('slot_hold', 1)
            ->where('starts_at', '<', $day->addDay()->format('Y-m-d H:i:s'))->where('ends_at', '>', $day->subMinutes(BookingSetup::MAX_BUFFER)->format('Y-m-d H:i:s'))
            ->when($ignore !== null, fn ($w) => $w->whereKeyNot($ignore));
        Company::scopeHost($q, 'host_scope', $co);
        $rows = $q->get(['staff_id', 'service_id', 'source', 'starts_at', 'ends_at']);
        $buffers = [];
        $ids = $rows->pluck('service_id')->filter()->unique()->values()->all();
        if ($ids !== []) $buffers = Company::scopeHost(\App\Models\BookingService::query()->whereIn('id', $ids), 'host_scope', $co)->pluck('buffer_min', 'id')->all();
        $out = [];
        foreach ($rows as $a) {
            $block = $a->source === Appointment::BLOCK;
            $out[(int) $a->staff_id][] = [CarbonImmutable::parse($a->starts_at->format('Y-m-d H:i:s'), self::TZ), CarbonImmutable::parse($a->ends_at->format('Y-m-d H:i:s'), self::TZ),
                $block ? 0 : (int) ($buffers[$a->service_id] ?? 0), $block];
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
