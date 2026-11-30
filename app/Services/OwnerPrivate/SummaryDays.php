<?php

namespace App\Services\OwnerPrivate;

use App\Models\AppSetting;
use App\Services\ItemAliasResolver;
use App\Services\RtsProjection;
use Carbon\Carbon;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Spec 326: the heavy reads of /owner/private/item-summary, kept per day, so a range is assembled from the days it
 * already has plus today, and a change recomputes only the days it touched.
 *
 * Four parts, each the same query as before with one day (or a run of days) as its range:
 * - orders:     macro_output per (day, page, item): live orders, proceed, max and min COD (also gives the pages seen);
 * - ads:        ads_manager_reports spend per (day, page);
 * - jnt:        from_jnts × page_sender_mappings counts per (submission day, page, item, COD);
 * - projection: RtsProjection's per-order counts per order day.
 * What the page computes from them (windows, as-of RTS/COGS/fees) still runs on every request, so the numbers are the
 * ones a full compute gives on the same inputs.
 *
 * A "newer" answer (see status()) can be kept as a snapshot only when all its numbers belong to one finished update,
 * as the server's own list of its reads says: isOneUpdate(). Each saved J&T day also has the fingerprint of the sender
 * mappings it was counted with, so that an answer can say when they differ.
 *
 * A saved day never meets newer data of the same kind (spec 334). Its orders are kept with its main items
 * (daily_page_primary_item), read in one transaction, and with the groups (aliases) of its item names. The main items
 * give the anchors, the dates of the range and the streak; the streak's days before the range are a fifth, light part:
 * - before:     for each page, the last main item before the range's first day and the days it was that item.
 * Days that were grouped by different aliases are never combined, see judge().
 *
 * The saved numbers of a day show at once, also when they are old or the day was changed; they are only called up to
 * date while two things hold (spec 334). Else the answer says "updating", and the background reads the day again.
 * - Their proof is the current one: the random marks of the day (a writer's touch() replaces it) and of its whole part
 *   (touchAll()), a value in app_settings for a mark that could not be saved, and for J&T the fingerprint of the sender
 *   mappings. A missing mark proves nothing, so a lost cache can only cause another read. Each read takes its marks
 *   right before its data, so a mark set during the read leaves the day marked.
 * - They are not too old: `today_seconds` for today and later, `fresh_minutes` for a past day, which covers the writers
 *   that do not touch (the J&T status tracker, the encoders). Only a day that was read after it had left the last
 *   `recheck_days` is final and has no limit.
 *
 * An answer has the numbers of every day it needs, or no rows at all (spec 334): load() says which days are missing,
 * and its callers build nothing while there are any. It never runs inside a caller's transaction, which could see older
 * data than its marks say.
 *
 * Only a day that never had numbers is read for a request that waits. Changed and old days are read in the background
 * (owner-private:warm), once for each open, Refresh or reload after a save: an update begins at a ticket, reads each
 * day that needed it then once, and is over, also when a day has changed (again). Nothing more is read until the next
 * open. Its ticket and days are one short text (update id), which the page sends back, so nothing has to be kept.
 * A page that can't say how old its numbers are (no saved=1: a tab from before spec 334) never gets changed ones,
 * except days that its own request read and that changed during that.
 *
 * Results stay in order by a ticket that each read takes right before its data. Under a lock, a result is saved only
 * over one with a lower ticket, and never over a current one when its own proof is not current. Each saved day is in
 * the cache and in a file (DayFiles), which is used when the cache does not have it.
 */
class SummaryDays
{
    public const PARTS = ['orders', 'ads', 'jnt', 'projection', 'before'];
    /** The parts with names that were grouped by the aliases of their time. */
    private const GROUPED = ['orders', 'projection', 'before'];
    /** The time (seconds) an update may take; the page waits this long for progress. */
    private const UPDATE_SECONDS = 300;
    /** A streak goes back at most this many days from its anchor day. */
    public const STREAK_DAYS = 400;

    private const TZ = 'Asia/Manila';
    // Bumped when what a part stores changes shape, so old entries are never read as new ones.
    private const VERSION = 'v2';
    private const WANTED = 'owner_private:days:wanted';
    private const TICKET = 'owner_private:days:ticket';
    /** Below every ticket that starts from the clock (microseconds): the counter was lost and the store began at 1. */
    private const FIRST_TICKET = 1_600_000_000_000_000;
    private const READING = 'owner_private:days:reading';
    /** A read that has been going on for this long (seconds) is taken as dead, as its lock is. */
    private const READING_SECONDS = 900;
    private const SAVE = 'owner_private:days:save:';
    private const SAVE_SECONDS = 60;
    /** In app_settings, as it must outlive the cache: part of every proof, and replaced when a mark can't be saved. */
    private const EPOCH = 'owner_private_days_epoch';
    /** The start of a mark that proves nothing, followed by its time: a change of its day is being committed. */
    private const OPEN = 'open:';
    /** After this long (seconds) that commit is over, or its process has ended, and the next read makes a new mark. */
    private const OPEN_SECONDS = 300;
    private const SKIP = 'owner_private:days:skip:';
    /**
     * How long (seconds) owner-private:fill leaves out a day whose read reached its time limit: less than a day, so
     * that the next night's run, at the same time, tries it again.
     */
    private const SKIP_SECONDS = 82_800;
    /** After this many days that reached the limit alone, the database is too slow now, and the run ends. */
    private const SKIPS_PER_RUN = 2;
    private const DONE = 'owner_private:days:done:';
    private const DONE_ONCE = 'owner_private:days:done-once:';
    /** The longest time (seconds) for an update, from its start, and for its list of reads after that (see ran()). */
    private const DONE_SECONDS = 900;
    /** Seconds (one year). Anything that runs out earlier or later only causes another read. */
    private const KEEP = 31_536_000;
    // A failure of these leaves their columns empty instead of failing the page, as before spec 326.
    private const BEST_EFFORT = ['jnt', 'projection'];

    private array $memo = [];
    private ?DayFiles $files = null;
    /** part => day => true: the entries that the last saved() took from the cache. */
    private array $fromCache = [];
    /** While a step of owner-private:fill reads: when it must start no more queries (microtime). */
    private ?float $until = null;
    /** For the fill's later steps: part => true (read one day at a time), and part => day => true (skipped). */
    private array $oneByOne = [];
    private array $skipped = [];
    /** How many days this run has skipped. */
    private int $skips = 0;
    /** The tickets of the reads of the last load(). */
    private array $mine = [];

    // ── Writers ──────────────────────────────────────────────────────────

    /** macro_output rows of these days changed (import, edit, live order). */
    public static function ordersChanged(iterable $dates): void
    {
        self::touch(['orders', 'projection'], $dates);
    }

    /** ads_manager_reports rows of these days changed (upload, Meta sync). */
    public static function adsChanged(iterable $dates): void
    {
        self::touch(['ads'], $dates);
    }

    /** These parts of these days are changed: they are read again after the next open. Never fails the writer. */
    public static function touch(array $parts, iterable $dates): void
    {
        $days = self::cleanDays($dates);
        $put = [];
        foreach (array_intersect($parts, self::PARTS) as $p) {
            foreach ($days as $d) $put[self::tokKey($p, $d)] = self::newToken();
        }
        self::mark($put);
    }

    /** Every day of these parts is changed. */
    public static function touchAll(array $parts): void
    {
        $put = [];
        foreach (array_intersect($parts, self::PARTS) as $p) $put[self::genKey($p)] = self::newToken();
        self::mark($put);
    }

    /**
     * For a writer, inside its transaction and right before the commit: until its touch() after the commit, nothing
     * that was or is read of these days counts as current. So the days are also read again when the process ends
     * between the two. If it ends (or is rolled back) without a touch(), that lasts OPEN_SECONDS, and then the next
     * read makes a new mark: by then it sees what was committed. Also for days whose commit has an unknown result: it
     * may still be going on in the database, so a normal mark could come too early.
     */
    public static function beforeCommit(array $parts, iterable $dates): void
    {
        $put = [];
        foreach (self::cleanDays($dates) as $d) {
            foreach (array_intersect($parts, self::PARTS) as $p) {
                $put[self::tokKey($p, $d)] = self::OPEN . Carbon::now(self::TZ)->timestamp . ':' . self::newToken();
            }
        }
        if ($put) self::saveMarks($put);
    }

    /**
     * Saves marks. If the cache refuses them, the old marks may still be there and would call old numbers current, so
     * a new value in app_settings then makes every saved day be read again.
     */
    private static function mark(array $marks): void
    {
        if (!$marks) return;
        // Before the commit, a read would take the new mark and still get the old rows.
        if (DB::transactionLevel() > 0) {
            DB::afterCommit(fn () => self::saveMarks($marks));
        } else {
            self::saveMarks($marks);
        }
    }

    private static function saveMarks(array $marks): void
    {
        try {
            if (Cache::putMany($marks, self::KEEP)) return;
            $why = 'the cache refused them';
        } catch (\Throwable $e) {
            $why = $e->getMessage();
        }
        self::trustNothing('marks not saved (' . $why . ')', array_keys($marks));
    }

    /** Nothing saved so far counts as current any more: each day is read again after an open. */
    private static function trustNothing(string $why, array $keys): void
    {
        try {
            AppSetting::set(self::EPOCH, self::newToken());
            Log::warning("owner_private days $why, so every saved day will be read again");
        } catch (\Throwable $e) {
            Log::error("owner_private days $why: " . implode(', ', $keys) . '; ' . $e->getMessage());
        }
    }

    // ── What a range needs ───────────────────────────────────────────────

    /**
     * The days of each part item-summary reads for a range, as in itemSummary: orders and ads over the load range
     * (extended to the partial date), the projection over start..end, the J&T counts over end-60..end-1, and the main
     * items before the first day.
     *
     * @return array<string, list<string>>
     */
    public static function need(string $startDate, string $endDate, ?string $partialDate = null): array
    {
        $loadStart = ($partialDate !== null && $partialDate < $startDate) ? $partialDate : $startDate;
        $loadEnd   = ($partialDate !== null && $partialDate > $endDate) ? $partialDate : $endDate;

        return [
            'orders'     => self::span($loadStart, $loadEnd),
            'ads'        => self::span($loadStart, $loadEnd),
            'jnt'        => self::span(date('Y-m-d', strtotime($endDate . ' -60 days')), date('Y-m-d', strtotime($endDate . ' -1 day'))),
            'projection' => self::span($startDate, $endDate),
            'before'     => [$loadStart],
        ];
    }

    /** The range /owner/private opens with: the 30 days to yesterday. [start, end] */
    public static function defaultRange(): array
    {
        $end = Carbon::now(self::TZ)->subDay();

        return [$end->copy()->subDays(29)->toDateString(), $end->toDateString()];
    }

    // ── Reading ──────────────────────────────────────────────────────────

    /**
     * The parts a range needs, from what is saved. With a budget (seconds; null = no limit, 0 = read nothing heavy),
     * the days that never had numbers are read while it lasts, today first. With $update (an update id, or only its
     * ticket: all stale days), so are the days of the update that have not been read since it began, today last, so
     * that it is still fresh at the end. When a read makes other days missing (see judge()), they are read too. The
     * budget is checked between runs of days. The light part, the main items before the range, is read at once when
     * it is missing.
     *
     * With $strict, for a page that can't say how old its numbers are, a changed day and an old today count as
     * missing, unless this call read them: today can change during every read, and the page must still get its
     * numbers. So that it gets them in the end, today is read last, and once begun its reads are not cut by the
     * budget. Returns:
     * - parts:    part => day => rows, for every day that has numbers. When a J&T or projection read failed and a day
     *             of that part never had numbers, all its days are empty: some of them would look like a total;
     * - missing:  part => days without numbers (the numbers can't be shown yet);
     * - stale:    part => days whose numbers are changed or too old (to be read in the background);
     * - cold:     whether a day was missing when the call began, even if it was read (or failed) here; cold_past: the
     *             same for the days before today;
     * - failed:   whether a part is empty because its read failed;
     * - ready / total: counts of part-days with numbers; computed: part-days read from the database on this call;
     * - as_of:    the oldest time of the stale days (timestamp or null); updated: the oldest time of the days that
     *             still have an age limit, or the newest time of all days when all are final; fresh_until: when the
     *             first of those limits is reached (timestamp; null = none has one);
     * - reads:    part => day => [ticket, time] of every day that has numbers; mine: the tickets of this call's reads;
     *             start: missing, tickets and need as they were before these reads (except "before"), for ran();
     * - empty:    the parts (of BEST_EFFORT) that are empty because their read failed. The times don't cover them;
     * - mixed_mappings: whether J&T days were counted with different sender mappings;
     * - failed_at: the ticket of the last failed read of any of the days;
     * - seen:     the highest ticket known: a read that starts later has a higher one; highest: that of the days;
     * - id:       the id of an update that begins now: its ticket, and the days that are missing or stale now or will
     *             be too old within UPDATE_SECONDS (else the update could end with days that just got too old);
     * - tickets:  of each stale day: its ticket, the ticket of its last failed read, part, day (see waiting());
     * - aliases:  the present aliases; regrouped: whether the days were grouped by older ones (see aliases()).
     */
    public function load(array $need, ?float $budget, int|string|null $update = null, bool $strict = false): array
    {
        self::notInTransaction();
        $started = microtime(true);
        $this->mine = [];
        $here = [];   // part => day => true: read by this call
        $marks = $this->marks($need);
        $entries = $this->newerFiles($this->saved($need), $marks);
        $s = self::judge($need, $entries, $marks, $strict);
        if (isset($s['missing']['before'])) {
            $this->read('before', $s['missing']['before'], $entries);
            $here['before'] = array_flip($s['missing']['before']);
            $marks = $this->marks($need);
            $s = self::judge($need, $entries, $marks, $strict, $here);
        }
        $cold = (bool) $s['missing'];
        $start = ['missing' => $s['missing'], 'tickets' => $s['tickets'], 'need' => $need];
        $coldPast = (bool) array_filter($s['missing'], fn ($days) => min($days) < self::dayOf(Carbon::now(self::TZ)->timestamp));
        $computed = 0;
        $failed = [];
        // An update reads each day once, also when it changes again in the meantime.
        $again = [];
        if ($update !== null) {
            [$since, $days] = is_int($update) ? [$update, null] : (self::parseUpdate($update, $need) ?? [0, null]);
            foreach ($days ?? $s['stale'] as $p => $list) {
                $again[$p] = array_values(array_filter($list, fn ($d) => isset($entries[$p][$d]) && $entries[$p][$d]['at'] !== null
                    && $entries[$p][$d]['n'] <= $since && !in_array($d, $s['missing'][$p] ?? [], true)));
            }
        }
        $again = array_filter($again);

        if (($budget === null || $budget > 0) && ($cold || $again)) {
            $today = Carbon::now(self::TZ)->toDateString();
            $past = fn (array $list) => array_map(fn ($days) => array_values(array_filter($days, fn ($d) => $d < $today)), $list);
            $late = fn (array $list) => array_map(fn ($days) => array_values(array_filter($days, fn ($d) => $d >= $today)), $list);
            $isOver = fn () => $budget !== null && microtime(true) - $started >= $budget;
            $reading = self::startReading();
            try {
                $missing = $s['missing'];
                do {
                    $rounds = $strict
                        ? [[$past($missing), true], [$late($missing), false]]
                        : [[$late($missing), true], [$past($missing), true], [$past($again), true], [$late($again), true]];
                    $again = [];
                    foreach ($rounds as [$list, $cut]) {
                        if ($isOver()) break;
                        // Cheap parts first. A part that failed here isn't tried again for its other days.
                        foreach (self::PARTS as $p) {
                            // The projection walks every order of a day in PHP: one day at a time under a budget, so the
                            // check between runs keeps the request near its budget.
                            $size = $budget === null ? 31 : ($p === 'projection' ? 1 : 7);
                            foreach (self::runs($list[$p] ?? [], $size) as $run) {
                                if (isset($failed[$p])) continue 2;
                                if ($cut && $isOver()) break 3;
                                $n = $this->read($p, $run, $entries);
                                if ($n === null) {
                                    $failed[$p] = true;
                                    continue 2;
                                }
                                $computed += $n;
                                $here[$p] = ($here[$p] ?? []) + array_flip($run);
                            }
                        }
                    }
                    // A mark set during the reads counts, and a read can make other days missing. Each is read once.
                    $marks = $this->marks($need);
                    $s = self::judge($need, $entries, $marks, $strict, $here);
                    $missing = array_diff_key($s['missing'], $failed);
                    foreach ($missing as $p => $days) $missing[$p] = array_values(array_filter($days, fn ($d) => !isset($here[$p][$d])));
                } while (array_filter($missing) && !$isOver());
            } finally {
                self::endReading($reading);
            }
        }

        // A failed read with no saved numbers to fall back on: its columns are empty on this answer. Numbers that only
        // have older groups are never replaced by that: their days stay missing.
        $empty = array_filter(
            array_intersect_key($failed, $s['missing']),
            fn ($p) => !array_intersect_key(array_flip($s['missing'][$p]), $s['old_groups'][$p] ?? []),
            ARRAY_FILTER_USE_KEY
        );
        $s['missing'] = array_diff_key($s['missing'], $empty);
        if ($empty) {
            $shown = self::judge(array_diff_key($need, $empty), $entries, $marks, $strict, $here);
            $s = ['as_of' => $shown['as_of'], 'updated' => $shown['updated'], 'fresh_until' => $shown['fresh_until']] + $s;
        }
        $parts = $reads = [];
        foreach ($need as $p => $days) {
            $parts[$p] = [];
            $without = array_flip($s['missing'][$p] ?? []);
            foreach ($days as $d) {
                if (isset($empty[$p])) {
                    $parts[$p][$d] = [];
                } elseif (isset($entries[$p][$d]) && !isset($without[$d])) {
                    $parts[$p][$d] = $entries[$p][$d]['rows'];
                    $reads[$p][$d] = [$entries[$p][$d]['n'], $entries[$p][$d]['at']];
                }
            }
        }
        $total = array_sum(array_map('count', $need));

        return [
            'parts'    => $parts,
            'reads'    => $reads,
            'mine'     => $this->mine,
            'start'    => $start,
            'empty'    => array_values(array_intersect(self::BEST_EFFORT, array_keys($empty))),
            'mixed_mappings' => !isset($empty['jnt']) && count($s['mappings']) > 1,
            'cold'     => $cold,
            'cold_past' => $coldPast,
            'failed'   => (bool) $empty,
            'ready'    => $total - array_sum(array_map('count', $s['missing'])),
            'total'    => $total,
            'computed' => $computed,
            'aliases'  => $marks['aliases'],
            'need'     => $need,
            'id'       => $s['seen'] . '.' . self::packDays($need, $s['due']),
        ] + $s;
    }

    /**
     * What the page is told: how new the numbers are (times as Y-m-d H:i, Manila), and the id of its update ($asked;
     * null = a new one begins now). Fresh numbers have an id of their own: their update is over, and any later one is
     * another. fresh_for is how long (seconds) they can be called up to date, without a limit null. empty and
     * mixed_mappings: see load().
     * - fresh: up to date;
     * - updating: days have no numbers, or changed or old ones are being read again;
     * - newer: that update is over, and some day has changed (or become too old) again since;
     * - failed: a part is empty because its read failed.
     */
    public static function status(array $loaded, ?string $asked = null): array
    {
        $time = fn (?int $at) => $at === null ? null : Carbon::createFromTimestamp($at, self::TZ)->format('Y-m-d H:i');
        $state = match (true) {
            $loaded['failed']      => 'failed',
            $loaded['missing'] !== [] => 'updating',
            $loaded['stale'] === [] => 'fresh',
            default                => $asked !== null && self::waiting($loaded, $asked)['days'] === 0 ? 'newer' : 'updating',
        };

        return [
            'state'      => $state,
            'as_of'      => $state === 'fresh' ? null : $time($loaded['as_of'] ?? $loaded['updated']),
            'updated_at' => $time($loaded['updated']),
            'since'      => $state === 'fresh' ? $loaded['id'] : $asked ?? $loaded['id'],
            'fresh_for'  => $state !== 'fresh' || $loaded['fresh_until'] === null ? null
                : max(0, $loaded['fresh_until'] - Carbon::now(self::TZ)->timestamp),
            'ready'      => $loaded['ready'] - count($loaded['tickets']),
            'total'      => $loaded['total'],
            'empty'      => $loaded['empty'],
            'mixed_mappings' => $loaded['mixed_mappings'],
        ];
    }

    /**
     * Whether all numbers of a "newer" answer belong to one finished update of the range, although some days have
     * changed again since. The page says which update it waited for ($asked), so that proves nothing: an old or
     * made-up one could combine the reads of two updates. The server's own list (see ran()) says which reads the last
     * finished update made and at which ticket it started. Each part-day must
     * - be one of these reads (it may have changed after it), or
     * - have been read before the start and still be current, so it has been current the whole time.
     * So a day that changed and wasn't read by this update, a day that something else read in the meantime or later,
     * and the rows of an update that isn't over are all refused. Nor may anything be missing, have failed since the
     * start, be past its age limit, or have old alias groups or different sender mappings.
     */
    public static function isOneUpdate(string $label, array $loaded, string $asked): bool
    {
        $done = Cache::get(self::DONE . md5($label));
        if (!is_array($done) || $loaded['missing'] || $loaded['failed'] || $loaded['regrouped'] || $loaded['mixed_mappings']) return false;
        if ($loaded['failed_at'] > $done['from']) return false;
        if ($loaded['fresh_until'] !== null && Carbon::now(self::TZ)->timestamp > $loaded['fresh_until']) return false;
        $changed = [];
        foreach ($loaded['tickets'] as [$n, , $p, $d]) {
            if ($n <= self::ticketOf($asked)) return false;
            $changed[$p][$d] = true;
        }
        $reads = array_flip($done['reads']);
        foreach ($loaded['reads'] as $p => $days) {
            foreach ($days as $d => [$n, $at]) {
                if ($at === null || isset($reads[$n])) continue;   // null: the part's tables are not there
                if ($n > $done['from'] || isset($changed[$p][$d])) return false;
            }
        }

        return true;
    }

    /**
     * Whether an update is still going on: how many of its days still need a read and have not been read since it
     * began (days = 0: the new numbers are complete, even if a day has changed in the meantime), and whether the read
     * of one of them failed since.
     *
     * @return array{days: int, failed: bool}
     */
    public static function waiting(array $loaded, string $update): array
    {
        [$since, $days] = self::parseUpdate($update, $loaded['need']) ?? [0, null];
        $in = $days === null ? null : array_map('array_flip', $days);
        $left = array_filter($loaded['tickets'], fn ($t) => $t[0] <= $since && ($in === null || isset($in[$t[2]][$t[3]])));

        return ['days' => count($left), 'failed' => (bool) array_filter($left, fn ($t) => $t[1] > $since)];
    }

    /** Whether a page's text is an update id (or only a ticket). */
    public static function isUpdate(mixed $text): bool
    {
        return is_string($text) && preg_match('/^\d{1,18}(\.[A-Za-z0-9_-]*)?$/D', $text) === 1;
    }

    /** The ticket an update began at. */
    public static function ticketOf(string $update): int
    {
        return (int) explode('.', $update)[0];
    }

    /** The ticket and the days (part => days) of an update id. Days that don't fit $need: null, all that need a read. */
    private static function parseUpdate(string $update, array $need): ?array
    {
        if (!self::isUpdate($update)) return null;
        $bytes = base64_decode(strtr(explode('.', $update)[1] ?? '', '-_', '+/'), true);
        $total = array_sum(array_map('count', $need));
        if ($bytes === false || strlen($bytes) !== intdiv($total + 7, 8)) return [self::ticketOf($update), null];
        $out = [];
        $i = 0;
        foreach ($need as $p => $days) {
            foreach ($days as $d) {
                if (ord($bytes[$i >> 3]) >> ($i & 7) & 1) $out[$p][] = $d;
                $i++;
            }
        }

        return [self::ticketOf($update), $out];
    }

    /** One bit per part-day of $need, in its order, as text that fits in an address. */
    private static function packDays(array $need, array $due): string
    {
        $bytes = array_fill(0, intdiv(array_sum(array_map('count', $need)) + 7, 8), 0);
        $i = 0;
        foreach ($need as $p => $days) {
            $in = array_flip($due[$p] ?? []);
            foreach ($days as $d) {
                if (isset($in[$d])) $bytes[$i >> 3] |= 1 << ($i & 7);
                $i++;
            }
        }

        return rtrim(strtr(base64_encode(implode('', array_map('chr', $bytes))), '+/', '-_'), '=');
    }

    /**
     * The aliases for an answer from these days. While a change of the aliases has not reached any of them, they are
     * the ones of the anchor day: they know every name of its main items, and the answer looks up nothing else. Else
     * they are the present ones, which group the days' names in the same way as they were.
     */
    public static function aliases(array $loaded, string $anchorDate): ItemAliasResolver
    {
        return $loaded['regrouped']
            ? new ItemAliasResolver($loaded['parts']['orders'][$anchorDate]['f'] ?? [])
            : $loaded['aliases'];
    }

    /**
     * The first day of the unbroken run of days up to $anchorDate on which the page's main item was the anchor's, at
     * its price (rounded, at most ₱1 apart; a day without a price counts). Days without a row don't break it. It goes
     * back at most STREAK_DAYS: through the saved days of the range, then through the part "before". Null when the
     * anchor day itself isn't that item.
     *
     * @param array<string, array{item_key: string, cod_int: ?int}> $days the page's main items of the saved days
     * @param array{0: string, 1: list<array{0: ?int, 1: string, 2: string}>}|null $before the page's rows of "before"
     */
    public static function streakStart(array $days, ?array $before, string $anchorKey, ?int $anchorCod, string $anchorDate): ?string
    {
        if (($days[$anchorDate]['item_key'] ?? null) !== $anchorKey) return null;
        $same = fn (?int $cod) => $anchorCod === null || $cod === null || abs($cod - $anchorCod) <= 1;
        $earliest = date('Y-m-d', strtotime($anchorDate . ' -' . self::STREAK_DAYS . ' days'));

        $start = $anchorDate;
        krsort($days, SORT_STRING);
        foreach ($days as $d => $day) {
            if ($d >= $anchorDate) continue;
            if ($d < $earliest) return $start;
            if ($day['item_key'] !== $anchorKey || !$same($day['cod_int'])) return $start;
            $start = $d;
        }
        if ($before === null || $before[0] !== $anchorKey) return $start;
        foreach ($before[1] as [$cod, $from, $to]) {
            if ($to < $earliest || !$same($cod)) break;
            $start = max($from, $earliest);
        }

        return $start;
    }

    /**
     * Which days have no numbers, which need a new read, and what is known of the times and the tickets.
     *
     * Days whose names the present aliases group differently need a new read. They still show together while all days
     * have the same old aliases (regrouped): that is the earlier complete answer. Once some days have other aliases,
     * the days with the old groups can't be used: their keys don't fit the others, and they count as missing
     * (old_groups). A change of the aliases that doesn't touch a day's names changes nothing for it.
     *
     * $here: the days that this call of load() has read (part => day => ...), for $strict.
     */
    private static function judge(array $need, array $entries, array $marks, bool $strict = false, array $here = []): array
    {
        $now = Carbon::now(self::TZ)->timestamp;
        $today = self::dayOf($now);

        $prints = [];
        $old = [];
        foreach (array_intersect_key($need, array_flip(self::GROUPED)) as $p => $days) {
            foreach ($days as $d) {
                $e = $entries[$p][$d] ?? null;
                if ($e === null || $e['at'] === null) continue;
                $prints[$e['rows']['a']] = true;
                if (!self::grouped($p, $e, $marks['aliases'])) $old[$p][$d] = true;
            }
        }
        $mixed = $old && count($prints) > 1;

        $s = ['missing' => [], 'stale' => [], 'as_of' => null, 'updated' => null, 'seen' => $marks['ticket'], 'highest' => 0,
            'tickets' => [], 'due' => [], 'regrouped' => $old && !$mixed, 'old_groups' => $mixed ? $old : [], 'fresh_until' => null,
            'failed_at' => 0, 'mappings' => []];
        $limited = $newest = null;
        foreach ($need as $p => $days) {
            foreach ($days as $d) {
                $e = $entries[$p][$d] ?? null;
                $failedAt = $marks['failed'][$p][$d] ?? 0;
                $s['seen'] = max($s['seen'], $failedAt, $e['n'] ?? 0);
                $s['failed_at'] = max($s['failed_at'], $failedAt);
                $s['highest'] = max($s['highest'], $e['n'] ?? 0);
                if ($e === null || ($mixed && isset($old[$p][$d]))) {
                    $s['missing'][$p][] = $s['due'][$p][] = $d;
                    continue;
                }
                if ($e['at'] === null) continue;   // the part's tables are not there: empty, nothing to read
                $changed = !self::proves($e, $marks['proof'][$p][$d]) || isset($old[$p][$d]);
                $tooOld = self::tooOld($d, $e['at'], $now);
                if ($changed || $tooOld || self::tooOld($d, $e['at'], $now + self::UPDATE_SECONDS)) $s['due'][$p][] = $d;
                if ($strict && !isset($here[$p][$d]) && ($changed || ($tooOld && $d >= $today))) {
                    $s['missing'][$p][] = $d;
                    continue;
                }
                $newest = max($newest ?? 0, $e['at']);
                if ($p === 'jnt') $s['mappings'][$e['mp']] = true;
                $limit = self::ageLimit($d, $e['at'], $today);
                if ($limit !== null) {
                    $limited = min($limited ?? PHP_INT_MAX, $e['at']);
                    $s['fresh_until'] = min($s['fresh_until'] ?? PHP_INT_MAX, $e['at'] + $limit);
                }
                if (!$changed && !$tooOld) continue;
                $s['stale'][$p][] = $d;
                $s['tickets'][] = [$e['n'], $failedAt, $p, $d];
                $s['as_of'] = min($s['as_of'] ?? PHP_INT_MAX, $e['at']);
            }
        }
        $s['updated'] = $limited ?? $newest;

        return $s;
    }

    /** Whether the aliases group the names of a saved day as they were grouped when it was read. */
    private static function grouped(string $part, array $entry, ItemAliasResolver $aliases): bool
    {
        if (!in_array($part, self::GROUPED, true) || $entry['rows']['a'] === $aliases->print()) return true;
        foreach ($entry['rows']['m'] as $name => $key) {
            if ($aliases->keyOf((string) $name) !== $key) return false;
        }

        return true;
    }

    /**
     * How long (seconds) the numbers of a day that were read at $at are up to date; null = for good. A day is final
     * only when it had already left the last recheck_days at that time: until then it could still change unmarked.
     */
    private static function ageLimit(string $day, int $at, string $today): ?int
    {
        if ($day >= $today) return (int) config('owner_private.today_seconds', 120);

        return $day < self::dayOf($at - 86400 * (int) config('owner_private.recheck_days', 60))
            ? null : 60 * (int) config('owner_private.fresh_minutes', 15);
    }

    private static function tooOld(string $day, int $at, int $now): bool
    {
        $limit = self::ageLimit($day, $at, self::dayOf($now));

        return $limit !== null && ($now - $at > $limit || $now - $at < -300);
    }

    /** The date in Manila (always 8 hours ahead of UTC) at this time. */
    private static function dayOf(int $at): string
    {
        return gmdate('Y-m-d', $at + 8 * 3600);
    }

    /** Whether an entry was read under the current proof. No proof (null) proves nothing. */
    private static function proves(array $entry, ?string $proof): bool
    {
        return $proof !== null && $entry['t'] === $proof;
    }

    /** The saved entry of each day, from the cache, else from its file (with $newest, the newer one of the two), or null. */
    private function saved(array $need, bool $newest = false): array
    {
        $keys = [];
        foreach ($need as $p => $days) foreach ($days as $d) $keys[] = self::entryKey($p, $d);
        $got = $keys ? Cache::many($keys) : [];
        $out = [];
        $this->fromCache = [];
        foreach ($need as $p => $days) {
            foreach ($days as $d) {
                $e = $got[self::entryKey($p, $d)] ?? null;
                $ok = is_array($e) && ($e['v'] ?? null) === self::VERSION && is_int($e['n'] ?? null) && is_int($e['at'] ?? null)
                    && is_array($e['rows'] ?? null) && array_key_exists('t', $e) && ($p !== 'jnt' || is_string($e['mp'] ?? null));
                if (!$ok) $e = null;
                else $this->fromCache[$p][$d] = true;
                if ($e === null || $newest) {
                    $f = $this->files()->get(self::VERSION, $p, $d);
                    if ($f !== null && ($e === null || $f['n'] > $e['n'])) $e = $f;
                }
                $out[$p][$d] = $e;
            }
        }

        return $out;
    }

    /**
     * Where a cache entry is not up to date, its file may be newer: the cache write after the file's may have failed,
     * or its process may have ended. The newer of the two is used (first only the file's first line is read).
     */
    private function newerFiles(array $entries, array $marks): array
    {
        $now = Carbon::now(self::TZ)->timestamp;
        foreach ($this->fromCache as $p => $days) {
            foreach (array_keys($days) as $d) {
                $e = $entries[$p][$d];
                if (self::proves($e, $marks['proof'][$p][$d]) && !self::tooOld($d, $e['at'], $now) && self::grouped($p, $e, $marks['aliases'])) continue;
                if ($this->files()->ticket(self::VERSION, $p, $d) <= $e['n']) continue;
                $f = $this->files()->get(self::VERSION, $p, $d);
                if ($f !== null && $f['n'] > $e['n']) $entries[$p][$d] = $f;
            }
        }

        return $entries;
    }

    /**
     * Reads a run of days of a part, saves them and puts them into $entries; a day with a newer saved result gets that
     * one. Returns how many it read, or null when a J&T or projection read failed: nothing is saved and $entries stays
     * as it is. The failure of another part is thrown. Both leave their ticket on their days.
     */
    private function read(string $part, array $run, array &$entries): ?int
    {
        // The order matters: first the marks, then the ticket, then the data (see the class comment).
        [$proof, $mappings] = $this->marksForRead($part, $run);
        $ticket = $this->ticket(max(array_map(fn ($d) => $entries[$part][$d]['n'] ?? 0, $run)));
        $at = Carbon::now(self::TZ)->timestamp;
        try {
            $rows = $this->compute($part, $run);
        } catch (\Throwable $e) {
            if ($this->until !== null && QueryLimit::reached($e)) throw $e;   // not a failure: the fill stops here
            try {
                Cache::putMany(array_fill_keys(array_map(fn ($d) => self::failKey($part, $d), $run), $ticket), 3600);
            } catch (\Throwable) {
                // Without it the page waits until it sees no progress.
            }
            if (!in_array($part, self::BEST_EFFORT, true)) throw $e;
            Log::warning("owner_private {$part} days failed: " . $e->getMessage());

            return null;
        }
        if ($rows === null) {
            foreach ($run as $d) $entries[$part][$d] = ['t' => null, 'n' => 0, 'at' => null, 'rows' => []];   // nothing was read, nothing is kept

            return 0;
        }
        $new = [];
        foreach ($run as $d) $new[$d] = ['v' => self::VERSION, 't' => $proof[$d], 'n' => $ticket, 'at' => $at, 'rows' => $rows[$d] ?? []];
        if ($part === 'jnt') {
            // If the sender mappings changed around the query, it isn't known which ones it saw.
            $sure = $mappings !== null && self::mappingsPrint() === $mappings;
            $mark = $sure ? ['mp' => $mappings] : ['t' => null, 'mp' => '?' . self::newToken()];
            foreach ($run as $d) $new[$d] = array_merge($new[$d], $mark);
        }
        $this->mine[] = $ticket;
        foreach ($this->save($part, $new) as $d => $e) $entries[$part][$d] = $e;

        return count($run);
    }

    /**
     * Saves the results of a run, never over a newer one, and returns the entry that counts for each day. The file
     * comes first: when the cache is lost later, the file is not behind it. Without the lock (or when it was held so
     * long that it may have ended) nothing is saved. A result that isn't saved has no proof, so the answer it is in
     * says "updating" and the day is read again.
     */
    private function save(string $part, array $new): array
    {
        $lock = Cache::lock(self::SAVE . $part, self::SAVE_SECONDS);
        if (!self::waitFor($lock, (float) config('owner_private.save_wait', 10))) {
            Log::warning("owner_private {$part} days not saved: another save takes too long");

            return array_map(fn ($e) => ['t' => null] + $e, $new);
        }
        $locked = microtime(true);
        try {
            $need = [$part => array_keys($new)];
            $proof = $this->marks($need)['proof'][$part];
            $saved = $this->saved($need, true)[$part];
            $out = $new;
            $write = [];
            foreach ($new as $d => $e) {
                $old = $saved[$d];
                if ($old !== null && ($old['n'] >= $e['n'] || (self::proves($old, $proof[$d]) && !self::proves($e, $proof[$d])))) {
                    $out[$d] = $old;
                } else {
                    $write[$d] = $e;
                }
            }
            $put = [];
            $filed = [];
            foreach ($write as $d => $e) {
                if (microtime(true) - $locked > self::SAVE_SECONDS / 3) break;
                if ($this->files()->put(self::VERSION, $part, $d, $e)) $filed[$d] = true;
                $put[self::entryKey($part, $d)] = $e;
            }
            $why = null;
            try {
                if (count($put) < count($write) || microtime(true) - $locked > self::SAVE_SECONDS / 2) $why = 'the save takes too long';
                if ($put && microtime(true) - $locked <= self::SAVE_SECONDS / 2) {
                    if (!Cache::putMany($put, self::KEEP)) [$put, $why] = [[], 'the cache refused them'];
                } else {
                    $put = [];
                }
            } catch (\Throwable $e) {
                [$put, $why] = [[], $e->getMessage()];
            }
            $lost = array_filter($write, fn ($d) => !isset($put[self::entryKey($part, $d)]), ARRAY_FILTER_USE_KEY);
            if ($lost) {
                Log::warning("owner_private {$part} days not all saved: $why");
                foreach ($lost as $d => $e) if (!isset($filed[$d])) $out[$d] = ['t' => null] + $e;
                $this->dropOlder($part, array_keys(array_intersect_key($lost, $filed)));
            }

            return $out;
        } finally {
            $lock->release();
        }
    }

    /**
     * The files of these days are newer than their cache entries, because the cache write failed. The older entries
     * are removed, so they don't come back. When that fails too, nothing saved counts as current any more, and for an
     * entry that isn't current, load() looks at its file first (newerFiles).
     */
    private function dropOlder(string $part, array $days): void
    {
        if (!$days) return;
        $keys = array_map(fn ($d) => self::entryKey($part, $d), $days);
        try {
            foreach ($keys as $k) Cache::forget($k);
            if (!array_filter(Cache::many($keys), fn ($e) => $e !== null)) return;
            $why = 'they are still there';
        } catch (\Throwable $e) {
            $why = $e->getMessage();
        }
        self::trustNothing("older $part entries not removed ($why)", $keys);
    }

    /**
     * The ticket of a read that starts now: higher than every ticket given before and than $above (the saved ones of
     * its days). The counter starts from the clock, so it goes on above its old values when the cache loses it.
     */
    private function ticket(int $above): int
    {
        $clock = (int) (microtime(true) * 1_000_000);
        Cache::add(self::TICKET, $clock, self::KEEP);
        $n = (int) Cache::increment(self::TICKET);
        $least = max($above + 1, self::FIRST_TICKET);
        if ($n < $least) $n = (int) Cache::increment(self::TICKET, max($least, $clock) - $n);

        return max($n, $least);
    }

    /**
     * The rows of a part for a run of consecutive days, by day. Null = the part's tables are not there (the columns
     * stay empty and nothing is kept, as before spec 326).
     */
    private function compute(string $part, array $run): ?array
    {
        $from = $run[0];
        $to = $run[count($run) - 1];
        $read = fn () => match ($part) {
            'orders'     => $this->orders($from, $to),
            'ads'        => $this->ads($from, $to),
            'jnt'        => $this->hasTables(['from_jnts', 'page_sender_mappings']) ? $this->jnt($from, $to) : null,
            'projection' => $this->hasTables(['from_jnts', 'macro_output']) ? $this->projection($run) : null,
            'before'     => array_combine($run, array_map(fn ($d) => $this->before($d), $run)),
        };
        if ($this->until !== null) {
            $ms = 1000 * max(1, (int) config('owner_private.fill_query_seconds', 60));

            return self::oneRead(fn () => app(QueryLimit::class)->run($read, $ms, $this->until));
        }

        return in_array($part, ['orders', 'before'], true) ? self::oneRead($read) : $read();
    }

    /**
     * A caller's open transaction can see the database as it was before the marks of a read: old numbers would then be
     * saved as current ones. Nothing is read, saved or asked for in one.
     */
    private static function notInTransaction(): void
    {
        if (!self::canRead()) throw new \LogicException('owner_private days: not inside an open transaction');
    }

    /** Whether the days can be read here and now (see notInTransaction()). */
    public static function canRead(): bool
    {
        return DB::transactionLevel() === 0;
    }

    /**
     * Runs several queries that all see the database as it was at the first one (MySQL's and Postgres' REPEATABLE
     * READ; asked for, in case the default was changed). Nothing is written in it.
     */
    private static function oneRead(callable $read): mixed
    {
        self::notInTransaction();
        $driver = DB::getDriverName();
        $level = 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ';
        if (in_array($driver, ['mysql', 'mariadb'], true)) DB::statement($level);   // for the next transaction only

        return DB::transaction(function () use ($read, $driver, $level) {
            if ($driver === 'pgsql') DB::statement($level);

            return $read();
        });
    }

    // ── The parts (the queries of itemSummary before spec 326, per day) ──

    /**
     * Each day, all of one time (see compute()):
     * - o: macro_output by (page, item) — itemSummary's statRows: [page_key, item_raw, orders_live, proceed_orders, max_cod, min_cod];
     * - p: the main items (daily_page_primary_item): [page_key, page_label, primary_item, primary_item_key, primary_orders, primary_mode_cod, is_tie];
     * - a, m: the fingerprint of the aliases, and the group (canonical key) of every item name of o and p;
     * - f: the aliases of the families of the main items (ItemAliasResolver::families).
     */
    private function orders(string $from, string $to): array
    {
        $driver = DB::getDriverName();
        $trimFn = $driver === 'pgsql' ? 'BTRIM' : 'TRIM';
        $quote  = fn (string $col) => $driver === 'pgsql' ? '"' . $col . '"' : '`' . $col . '`';
        $pickCol = function (array $candidates) {
            foreach ($candidates as $c) if (Schema::hasColumn('macro_output', $c)) return $c;

            return null;
        };

        $pageCol   = $pickCol(['PAGE', 'page', 'page_name', 'Page']) ?? 'PAGE';
        $itemCol   = $pickCol(['ITEM_NAME', 'item_name', 'ITEM', 'item']) ?? 'ITEM_NAME';
        $statusCol = $pickCol(['STATUS', 'status', 'Status']) ?? 'STATUS';
        $codCol    = $pickCol(['COD', 'cod', 'Cod']) ?? 'COD';
        $hasTsDate = Schema::hasColumn('macro_output', 'ts_date');

        $moStatus   = 'mo.' . $quote($statusCol);
        $statusNorm = "LOWER(REPLACE(REPLACE($trimFn($moStatus),' ',''),'_',''))";
        $pageTrim   = "$trimFn(COALESCE(mo." . $quote($pageCol) . ",''))";
        $pageKey    = "LOWER($pageTrim)";
        $itemTrim   = "$trimFn(COALESCE(mo." . $quote($itemCol) . ",''))";
        $codClean   = self::castMoney('mo.' . $quote($codCol));

        if ($hasTsDate) {
            $dateExpr = 'DATE(mo.ts_date)';
        } else {
            $tsCol = $pickCol(['TIMESTAMP', 'timestamp']) ?? 'created_at';
            $tsRef = 'mo.' . $quote($tsCol);
            $dateExpr = $driver === 'mysql'
                ? "COALESCE(DATE(STR_TO_DATE($tsRef,'%H:%i %d-%m-%Y')),DATE(STR_TO_DATE($tsRef,'%H:%i %m-%d-%Y')),DATE(mo.`created_at`))"
                : "DATE(COALESCE(TO_TIMESTAMP(NULLIF($tsRef,''),'HH24:MI DD-MM-YYYY'),TO_TIMESTAMP(NULLIF($tsRef,''),'HH24:MI MM-DD-YYYY'),mo.\"created_at\"))";
        }

        $rows = DB::table('macro_output as mo')
            ->where(fn ($q) => $hasTsDate
                ? self::whereDayIn($q, 'mo.ts_date', $dateExpr, $from, $to)
                : $q->whereRaw("$dateExpr BETWEEN ? AND ?", [$from, $to]))
            ->whereRaw("$pageTrim != ''")
            ->selectRaw("
                $dateExpr AS d,
                $pageKey AS page_key,
                $itemTrim AS item_raw,
                COUNT(*) AS orders_live,
                SUM(CASE WHEN $statusNorm = 'proceed' THEN 1 ELSE 0 END) AS proceed_orders,
                MAX($codClean) AS max_cod,
                MIN(CASE WHEN $codClean > 0 THEN $codClean ELSE NULL END) AS min_cod
            ")
            ->groupByRaw("$dateExpr, $pageKey, $itemTrim")
            ->get();
        $tie = Schema::hasColumn('daily_page_primary_item', 'is_tie');
        $main = DB::table('daily_page_primary_item')
            ->whereBetween('ts_date', [$from, $to])
            ->get(array_merge(['ts_date', 'page_key', 'page_label', 'primary_item', 'primary_item_key', 'primary_orders', 'primary_mode_cod'], $tie ? ['is_tie'] : []));
        $aliases = new ItemAliasResolver();

        $out = array_fill_keys(self::span($from, $to), ['o' => [], 'p' => []]);
        foreach ($rows as $r) {
            $out[substr((string) $r->d, 0, 10)]['o'][] = [$r->page_key, $r->item_raw, $r->orders_live, $r->proceed_orders, $r->max_cod, $r->min_cod];
        }
        foreach ($main as $r) {
            $out[substr((string) $r->ts_date, 0, 10)]['p'][] = [
                (string) $r->page_key, $r->page_label, (string) $r->primary_item, (string) $r->primary_item_key,
                $r->primary_orders, $r->primary_mode_cod, $tie ? $r->is_tie : 0,
            ];
        }
        foreach ($out as &$day) {
            $day['a'] = $aliases->print();
            $day['m'] = [];
            foreach (array_merge(array_column($day['o'], 1), array_column($day['p'], 2)) as $item) {
                $n = ItemAliasResolver::normalize((string) $item);
                $day['m'][$n] = $aliases->keyOf($n);
            }
            $keys = array_column($day['p'], 3);
            foreach (array_column($day['p'], 2) as $item) $keys[] = $aliases->canonicalKey($item);
            $day['f'] = $aliases->families($keys);
        }
        unset($day);

        return $out;
    }

    /**
     * The main items of the STREAK_DAYS before $day, as much as a streak can need:
     * - h: page_key => [item key of its last row, the days it was that item without a break, newest first, as
     *   [rounded price or null, first day, last day] for each run of days in a row with the same price];
     * - a, m: as in orders(), for the names of these rows.
     */
    private function before(string $day): array
    {
        $date = fn (string $d, int $days) => date('Y-m-d', strtotime("$d $days days"));
        $rows = DB::table('daily_page_primary_item')
            ->whereBetween('ts_date', [$date($day, -self::STREAK_DAYS), $date($day, -1)])
            ->orderByDesc('ts_date')
            ->select(['ts_date', 'page_key', 'primary_item', 'primary_item_key', 'primary_mode_cod']);
        $aliases = new ItemAliasResolver();
        $h = $m = $ended = [];
        foreach ($rows->cursor() as $r) {
            $pk = (string) $r->page_key;
            if (isset($ended[$pk])) continue;
            $h[$pk] ??= [(string) $r->primary_item_key, []];
            if ($h[$pk][0] !== (string) $r->primary_item_key) {
                $ended[$pk] = true;
                continue;
            }
            $n = ItemAliasResolver::normalize((string) $r->primary_item);
            $m[$n] ??= $aliases->keyOf($n);
            $d = substr((string) $r->ts_date, 0, 10);
            $cod = $r->primary_mode_cod === null ? null : (int) round((float) $r->primary_mode_cod);
            $last = count($h[$pk][1]) - 1;
            if ($last >= 0 && $h[$pk][1][$last][0] === $cod && $h[$pk][1][$last][1] === $date($d, 1)) {
                $h[$pk][1][$last][1] = $d;
            } else {
                $h[$pk][1][] = [$cod, $d, $d];
            }
        }

        return ['h' => $h, 'a' => $aliases->print(), 'm' => $m];
    }

    /** ads_manager_reports spend by (day, page) — itemSummary's adsRows. Each day: page_key => adspent. */
    private function ads(string $from, string $to): array
    {
        $trimFn = DB::getDriverName() === 'pgsql' ? 'BTRIM' : 'TRIM';
        $castSpend = self::castMoney('amount_spent_php');
        $rows = DB::table('ads_manager_reports')
            ->where(fn ($q) => self::whereDayIn($q, 'day', 'DATE(day)', $from, $to))
            ->selectRaw("
                DATE(day) AS d,
                LOWER($trimFn(COALESCE(page_name,''))) AS page_key,
                SUM($castSpend) AS adspent
            ")
            ->groupByRaw("DATE(day), LOWER($trimFn(COALESCE(page_name,'')))")
            ->get();

        $out = [];
        foreach ($rows as $r) $out[substr((string) $r->d, 0, 10)][(string) $r->page_key] = $r->adspent;

        return $out;
    }

    /**
     * The J&T stats query of itemSummary with the submission day added to its groups, so a window is the sum of its
     * days. It starts from the dates (spec 332): from_jnts alone is read over the submission_time range (indexed) and
     * grouped by day, normalised sender, item and COD, and only those groups are joined to the sender mappings. A
     * group is repeated by every mapping row of its sender, duplicates included, as each parcel was, so the counts are
     * the ones of the plain join. The sender is from_jnts.sender_norm when the column is there, else the same value
     * LOWER(TRIM(COALESCE(sender,''))). submission_time is a datetime, so the range needs no DATE() check.
     */
    public static function jntQuery(string $from, string $to): Builder
    {
        $sender = Schema::hasColumn('from_jnts', 'sender_norm') ? 'fj.sender_norm' : "LOWER(TRIM(COALESCE(fj.sender,'')))";
        $jntCodClean = "CAST(REPLACE(REPLACE(REPLACE(COALESCE(fj.cod,''), '₱',''), ',', ''), ' ', '') AS DECIMAL(18,2))";

        $parcels = DB::table('from_jnts as fj')
            ->where('fj.submission_time', '>=', $from)
            ->where('fj.submission_time', '<', date('Y-m-d', strtotime($to . ' +1 day')))
            ->whereRaw("TRIM(COALESCE(fj.sender,'')) != ''")
            ->whereRaw("TRIM(COALESCE(fj.item_name,'')) != ''")
            ->whereNotNull('fj.status')
            ->selectRaw("
                DATE(fj.submission_time)                AS d,
                $sender                                 AS sender_key,
                LOWER(TRIM(COALESCE(fj.item_name,'')))  AS item_key,
                ROUND($jntCodClean)                     AS cod_val,
                COUNT(*) AS total,
                SUM(CASE
                    WHEN LOWER(fj.status) LIKE '%return%' OR LOWER(fj.status) LIKE '%rts%' THEN 1
                    WHEN TRIM(COALESCE(fj.rts_reason,'')) <> ''
                         AND LOWER(fj.status) NOT LIKE '%delivered%'
                         AND LOWER(fj.status) NOT LIKE '%returned%' THEN 1
                    ELSE 0 END) AS rts_cnt,
                SUM(CASE WHEN LOWER(fj.status) LIKE '%delivered%' THEN 1 ELSE 0 END) AS del_cnt,
                SUM(CASE WHEN LOWER(fj.status) LIKE '%transit%'   THEN 1 ELSE 0 END) AS transit_cnt
            ")
            ->groupByRaw("DATE(fj.submission_time), $sender, LOWER(TRIM(COALESCE(fj.item_name,''))), ROUND($jntCodClean)");

        return DB::query()->fromSub($parcels, 'j')
            ->join('page_sender_mappings as psm', 'j.sender_key', '=', DB::raw("LOWER(TRIM(COALESCE(psm.`SENDER_NAME`,'')))"))
            ->whereRaw("TRIM(COALESCE(psm.`PAGE`,'')) != ''")
            ->selectRaw("
                j.d                                     AS d,
                LOWER(TRIM(COALESCE(psm.`PAGE`,'')))    AS page_key,
                j.item_key                              AS item_key,
                j.cod_val                               AS cod_val,
                SUM(j.total)       AS total,
                SUM(j.rts_cnt)     AS rts_cnt,
                SUM(j.del_cnt)     AS del_cnt,
                SUM(j.transit_cnt) AS transit_cnt
            ")
            ->groupByRaw("j.d, LOWER(TRIM(COALESCE(psm.`PAGE`,''))), j.item_key, j.cod_val");
    }

    /** Each day: [page_key, item_key, cod_val, total, rts_cnt, del_cnt, transit_cnt]. */
    private function jnt(string $from, string $to): array
    {
        $out = [];
        foreach (self::jntQuery($from, $to)->get() as $r) {
            $out[substr((string) $r->d, 0, 10)][] = [$r->page_key, $r->item_key, $r->cod_val, $r->total, $r->rts_cnt, $r->del_cnt, $r->transit_cnt];
        }

        return $out;
    }

    /** RtsProjection's counts per order day (RtsProjection::dayPart). */
    private function projection(array $run): array
    {
        $p = new RtsProjection();
        $out = [];
        foreach ($run as $d) $out[$d] = $p->dayPart($d);

        return $out;
    }

    // ── Background ───────────────────────────────────────────────────────

    /**
     * A page opened this range and found a day that is missing, changed or old: the warm takes it. $update is the id of
     * this update (null = it begins when the warm takes it). The page's later questions give the same id, so they only
     * keep the range on the list. Of two updates, the newer one stays: it has every day the older one still waits for.
     * Two that began at the same ticket (nothing was read between them) become one with the days of both.
     */
    public static function want(string $label, array $need, ?string $update = null, int $seen = 0): void
    {
        self::changeWanted(function (array $w) use ($label, $need, $update, $seen) {
            $old = $w[$label]['since'] ?? null;
            if ($update !== null && $old !== null && $old !== $update) {
                [$a, $b] = [self::ticketOf($old), self::ticketOf($update)];
                if ($a > $b) {
                    $update = $old;
                } elseif ($a === $b) {
                    [$x, $y] = [self::parseUpdate($old, $need)[1] ?? null, self::parseUpdate($update, $need)[1] ?? null];
                    $update = $x === null || $y === null ? (string) $a : $a . '.' . self::packDays($need, array_merge_recursive($x, $y));
                }
            }

            // The same update goes on, or another one starts now.
            $now = Carbon::now(self::TZ)->timestamp;
            $own = isset($w[$label]['key']) && $update === $old
                ? array_intersect_key($w[$label], ['key' => 1, 'from' => 1, 'on' => 1, 'reads' => 1])
                : ['key' => self::newToken(), 'from' => $seen, 'on' => $now, 'reads' => []];

            return [$label => ['need' => $need, 'at' => $now, 'since' => $update] + $own] + $w;
        });
    }

    /**
     * After a run that worked on the update of this entry of wanted() (as it was when the run began, under the range's
     * lock), with the tickets of its reads: whether the update is over. If it isn't, its entry keeps the tickets for
     * the next run. If this run's reads ended it, its start and all its reads are kept for DONE_SECONDS, see
     * isOneUpdate(). That happens once for each key, also when an old entry comes back, so no later read can join them.
     * When the update was over before this run (the reads of others ended it), something may have changed since: the
     * reads of this run don't count. Nor does a read from before the start (a request reads "before" before it looks for
     * the entry), and an update that took longer than DONE_SECONDS isn't kept. Everything in it is the server's own,
     * also when the page's id is made up.
     */
    public static function ran(string $label, array $entry, array $loaded, array $mine): bool
    {
        $update = (string) ($entry['since'] ?? '');
        $over = !$loaded['missing'] && !$loaded['failed'] && self::waiting($loaded, $update)['days'] === 0;
        $wasOver = !$loaded['start']['missing'] && self::waiting($loaded['start'], $update)['days'] === 0;
        $key = $entry['key'] ?? null;
        $mine = array_filter($mine, fn (int $n) => $n > ($entry['from'] ?? PHP_INT_MAX));
        if (!$mine || $wasOver || !is_string($key)) return $over;
        $add = fn (array $reads) => array_values(array_unique(array_merge($reads, $mine)));
        if (!$over) {
            self::changeWanted(fn (array $w) => ($w[$label]['key'] ?? null) === $key
                ? [$label => ['reads' => $add($w[$label]['reads'])] + $w[$label]] + $w
                : $w);

            return false;
        }
        try {
            if (Carbon::now(self::TZ)->timestamp - $entry['on'] <= self::DONE_SECONDS && Cache::add(self::DONE_ONCE . $key, 1, 4 * self::DONE_SECONDS)) {
                Cache::put(self::DONE . md5($label), ['from' => $entry['from'], 'reads' => $add($entry['reads'])], self::DONE_SECONDS);
            }
        } catch (\Throwable $e) {
            Log::warning('owner_private days: the reads of an update were not kept: ' . $e->getMessage());
        }

        return true;
    }

    /** This update of the range is over. Another one that was asked for meanwhile stays. */
    private static function answered(string $label, string $update): void
    {
        self::changeWanted(function (array $w) use ($label, $update) {
            $now = $w[$label]['since'] ?? null;
            if ($now === null || $now === $update || self::ticketOf($now) < self::ticketOf($update)) unset($w[$label]);

            return $w;
        });
    }

    private static function changeWanted(callable $change): void
    {
        try {
            $lock = Cache::lock(self::WANTED . ':lock', 10);
            $mine = self::waitFor($lock, 2);
            try {
                Cache::forever(self::WANTED, $change(self::wanted()));
            } finally {
                if ($mine) $lock->release();
            }
        } catch (\Throwable $e) {
            Log::warning('owner_private days want failed: ' . $e->getMessage());
        }
    }

    /** The ranges asked for in the last wanted_minutes whose update isn't over, newest first: label => ['need', 'at', 'since']. */
    public static function wanted(): array
    {
        $w = Cache::get(self::WANTED, []);
        if (!is_array($w)) return [];
        $since = Carbon::now(self::TZ)->timestamp - 60 * (int) config('owner_private.wanted_minutes', 10);
        $w = array_filter($w, fn ($e) => is_array($e) && ($e['at'] ?? 0) >= $since);
        uasort($w, fn ($a, $b) => $b['at'] <=> $a['at']);

        return $w;
    }

    /**
     * The scheduled warm: only the ranges a page asked for (wanted()), one range at a time under a lock per range (a
     * range a request is computing is skipped, and the next run takes it), missing days first, then the changed and old
     * ones of its update. When none is left to read, the range leaves the list. While the ranges before it are read, a
     * range's update can end, another one can begin, and requests can add their reads to it. So its entry is taken from
     * the list again once its lock is held: from then on, no other reads can be added.
     *
     * @return array<string, array{computed:int, missing:int}|string>
     */
    public function warm(float $seconds): array
    {
        $deadline = microtime(true) + $seconds;
        $out = [];
        foreach (array_keys(self::wanted()) as $label) {
            $left = $deadline - microtime(true);
            if ($left <= 0) break;
            $lock = self::lock($label);
            if (!$lock->get()) {
                $out[$label] = 'busy';
                continue;
            }
            try {
                $entry = self::wanted()[$label] ?? null;
                if ($entry === null) continue;
                $need = (array) $entry['need'];
                // Without an id (also when the code before this asked), the update begins now.
                $update = $entry['since'] ?? $this->load($need, 0.0)['id'];
                $r = $this->load($need, $left, $update);
                $out[$label] = ['computed' => $r['computed'], 'missing' => $r['total'] - $r['ready']];
                if (self::ran($label, ['since' => $update] + $entry, $r, $r['mine'])) self::answered($label, $update);
            } finally {
                $lock->release();
            }
        }
        if ($out) $this->pruneFiles();

        return $out;
    }

    /** Removes the files no range can use, at most once a day. */
    public function pruneFiles(): void
    {
        if (Cache::add('owner_private:days:pruned', 1, 86400)) $this->files()->prune(self::VERSION, self::PARTS);
    }

    /**
     * One small step of owner-private:fill: the first days of $need without numbers (days that have some, even old or
     * changed ones, are left to an open page), at most fill_days of one part, the projection one day. It reads only
     * while no other heavy read is going on.
     *
     * When a read reaches its time limit, the next steps read that part one day at a time. A day that reaches it alone
     * is skipped, for the rest of the run (this object) and for SKIP_SECONDS, so that it can't block the others. After
     * SKIPS_PER_RUN of them, the run ends.
     *
     * Returns how many days it read, how many are left without the skipped ones, how many are skipped, and why it
     * can't go on (null = it can).
     *
     * @return array{read: int, left: ?int, skipped: int, stop: ?string}
     */
    public function fillStep(string $label, array $need): array
    {
        self::notInTransaction();
        $lock = self::lock($label);
        if (!$lock->get()) return ['read' => 0, 'left' => null, 'skipped' => 0, 'stop' => 'a page is reading this range'];
        try {
            $entries = $this->saved($need);
            $missing = self::judge($need, $entries, $this->marks($need))['missing'];
            $all = array_sum(array_map('count', $missing));
            $missing = $this->withoutSkipped($missing);
            $left = array_sum(array_map('count', $missing));
            $skipped = $all - $left;
            $end = fn (int $read, int $left, ?string $stop = null) => ['read' => $read, 'left' => $left, 'skipped' => $skipped, 'stop' => $stop];
            foreach (self::PARTS as $p) {
                if (empty($missing[$p])) continue;
                $days = $p === 'projection' || isset($this->oneByOne[$p]) ? 1 : max(1, (int) config('owner_private.fill_days', 3));
                $run = self::runs($missing[$p], $days)[0];
                $reading = self::startReading(true);
                if ($reading === null) return $end(0, $left, 'another read is going on');
                try {
                    $this->until = microtime(true) + (int) config('owner_private.fill_step_seconds', 240);
                    $n = $this->read($p, $run, $entries);
                } catch (\Throwable $e) {
                    if (!QueryLimit::reached($e)) throw $e;
                    $this->oneByOne[$p] = true;
                    if (count($run) > 1) return $end(0, $left);
                    $this->skip($p, $run[0]);

                    return ['skipped' => $skipped + 1] + $end(0, $left - 1, ++$this->skips >= self::SKIPS_PER_RUN ? 'two days reached their time limit alone' : null);
                } finally {
                    $this->until = null;
                    self::endReading($reading);
                }
                if ($n === null) return $end(0, $left, "failed: the $p read");
                // Days that were read but not saved would be read again by every next step.
                if ($n > 0 && in_array(null, $this->saved([$p => $run])[$p], true)) {
                    return $end($n, $left, "failed: the $p days could not be saved");
                }
                if ($n > 0) return $end($n, $left - $n);
                $left -= count($missing[$p]);   // the part's tables are not there
            }

            return $end(0, $left);
        } finally {
            $lock->release();
        }
    }

    /** The fill leaves out this day: in this run, and in all others for SKIP_SECONDS. */
    private function skip(string $part, string $day): void
    {
        $this->skipped[$part][$day] = true;
        try {
            Cache::put(self::SKIP . $part . ':' . $day, true, self::SKIP_SECONDS);
        } catch (\Throwable) {
            // Then only this run leaves it out.
        }
        Log::info("owner-private:fill skips $part $day for 23 hours: its read reached its time limit");
    }

    /** The days (part => days) that the fill doesn't skip. */
    private function withoutSkipped(array $missing): array
    {
        $keys = [];
        foreach ($missing as $p => $days) foreach ($days as $d) $keys[] = self::SKIP . $p . ':' . $d;
        $marked = $keys ? Cache::many($keys) : [];
        foreach ($missing as $p => $days) {
            $missing[$p] = array_values(array_filter($days, fn ($d) => !isset($this->skipped[$p][$d]) && ($marked[self::SKIP . $p . ':' . $d] ?? null) === null));
        }

        return $missing;
    }

    /**
     * Adds a heavy read to the list of those going on, so that the fill can keep away. With $alone, only when there
     * is no other. Returns its id, or null when it must not start. A list that can't be kept never stops a page.
     */
    private static function startReading(bool $alone = false): ?string
    {
        $id = self::newToken();
        try {
            $lock = Cache::lock(self::READING . ':lock', 10);
            $mine = self::waitFor($lock, 2);
            if (!$mine && $alone) return null;
            try {
                $list = self::readings();
                if ($alone && $list) return null;
                Cache::put(self::READING, $list + [$id => Carbon::now(self::TZ)->timestamp], self::READING_SECONDS);
            } finally {
                if ($mine) $lock->release();
            }
        } catch (\Throwable $e) {
            Log::warning('owner_private days reading list failed: ' . $e->getMessage());
            if ($alone) return null;
        }

        return $id;
    }

    private static function endReading(?string $id): void
    {
        try {
            $lock = Cache::lock(self::READING . ':lock', 10);
            $mine = self::waitFor($lock, 2);
            try {
                $list = self::readings();
                unset($list[$id]);
                Cache::put(self::READING, $list, self::READING_SECONDS);
            } finally {
                if ($mine) $lock->release();
            }
        } catch (\Throwable $e) {
            Log::warning('owner_private days reading list failed: ' . $e->getMessage());
        }
    }

    /** The heavy reads going on: id => when it started. */
    private static function readings(): array
    {
        $since = Carbon::now(self::TZ)->timestamp - self::READING_SECONDS;

        return array_filter((array) Cache::get(self::READING, []), fn ($at) => is_int($at) && $at >= $since);
    }

    /** Takes the lock, waiting for it at most $seconds of real time. */
    private static function waitFor(Lock $lock, float $seconds): bool
    {
        $until = microtime(true) + $seconds;
        while (!$lock->get()) {
            if (microtime(true) >= $until) return false;
            usleep(100_000);
        }

        return true;
    }

    /** One computation per range at a time (the request's inline part and the warm). */
    public static function lock(string $label): Lock
    {
        return Cache::lock('owner_private:days:lock:' . md5($label), 900);
    }

    public static function label(string $start, string $end, ?string $partial): string
    {
        return $start . '|' . $end . ($partial !== null ? '|' . $partial : '');
    }

    // ── Helpers ──────────────────────────────────────────────────────────

    /**
     * Of every part-day of $need, in one cache call: its current proof (null = nothing can prove it) and the ticket of
     * its last failed read; the ticket counter; the present aliases (one light lookup, read after the marks); and with
     * J&T days the fingerprint of the sender mappings.
     *
     * @return array{proof: array, failed: array, ticket: int, aliases: ItemAliasResolver, mappings: ?string}
     */
    private function marks(array $need): array
    {
        $keys = [self::TICKET => true];
        foreach ($need as $p => $days) {
            foreach ($days as $d) $keys += array_flip(self::markKeys($p, $d)) + [self::failKey($p, $d) => true];
        }
        $got = Cache::many(array_keys($keys));
        $epoch = self::epoch();
        $out = ['proof' => [], 'failed' => [], 'ticket' => (int) ($got[self::TICKET] ?? 0), 'aliases' => new ItemAliasResolver(), 'mappings' => null];
        foreach ($need as $p => $days) {
            if ($p === 'jnt') $out['mappings'] = self::mappingsPrint();
            $base = [$epoch, $p === 'jnt' ? $out['mappings'] : ''];
            foreach ($days as $d) {
                $all = $base;
                foreach (self::markKeys($p, $d) as $k) $all[] = $got[$k] ?? null;
                $none = array_filter($all, fn ($mark) => $mark === null || str_starts_with((string) $mark, self::OPEN));
                $proof = $none ? null : implode('.', $all);
                $out['proof'][$p][$d] = $proof !== null && $p === 'before' ? md5($proof) : $proof;   // it has over 400 marks
                $out['failed'][$p][$d] = (int) ($got[self::failKey($p, $d)] ?? 0);
            }
        }

        return $out;
    }

    /**
     * The marks a part-day depends on: those of its part and its own. "before" holds the main items of the days before
     * it, so it also depends on the marks of their orders, which every change of a main item replaces.
     */
    private static function markKeys(string $part, string $day): array
    {
        $keys = [self::genKey($part), self::tokKey($part, $day)];
        if ($part === 'before') {
            $keys[] = self::genKey('orders');
            for ($i = self::STREAK_DAYS; $i >= 1; $i--) $keys[] = self::tokKey('orders', date('Y-m-d', strtotime("$day -$i days")));
        }

        return $keys;
    }

    /**
     * The proofs to read these days under. Missing marks are made first, in one call, and so are open ones whose time
     * is over. Even if that replaces a mark that a writer has just set, nothing old can look current: the new one is
     * random too, only reads that start after it get it, and the writer's data was already there. An open mark that is
     * not over stays, so nothing proves what is read now. Also returns the fingerprint of the sender mappings (J&T).
     *
     * @return array{0: array, 1: ?string}
     */
    private function marksForRead(string $part, array $run): array
    {
        $keys = array_values(array_unique(array_merge(...array_map(fn ($d) => self::markKeys($part, $d), $run))));
        $got = Cache::many($keys);
        $new = [];
        foreach ($keys as $k) if (($got[$k] ?? null) === null || self::isOver((string) $got[$k])) $new[$k] = self::newToken();
        if ($new) Cache::putMany($new, self::KEEP);

        $marks = $this->marks([$part => $run]);

        return [$marks['proof'][$part], $marks['mappings']];
    }

    /** Whether an open mark is so old that its commit can't be going on any more. */
    private static function isOver(string $mark): bool
    {
        return str_starts_with($mark, self::OPEN)
            && abs(Carbon::now(self::TZ)->timestamp - (int) explode(':', $mark)[1]) > self::OPEN_SECONDS;
    }

    /** The value that mark() replaces when the cache refuses a mark (one light lookup); null when it can't be read. */
    private static function epoch(): ?string
    {
        try {
            return (string) (DB::table('app_settings')->where('key', self::EPOCH)->value('value') ?? '0');
        } catch (\Throwable) {
            try {
                return Schema::hasTable('app_settings') ? null : '0';
            } catch (\Throwable) {
                return null;
            }
        }
    }

    /**
     * A fingerprint of page_sender_mappings (small): a changed mapping changes what every J&T day counts. Null when it
     * can't be read. It is never kept between reads, so each one is compared with the mappings it started from.
     */
    private static function mappingsPrint(): ?string
    {
        try {
            $rows = DB::table('page_sender_mappings')->orderBy('id')->get(['id', 'PAGE', 'SENDER_NAME'])
                ->map(fn ($r) => $r->id . "\x1f" . $r->PAGE . "\x1f" . $r->SENDER_NAME)->all();

            return substr(md5(implode("\x1e", $rows)), 0, 12);
        } catch (\Throwable) {
            return null;
        }
    }

    private function files(): DayFiles
    {
        return $this->files ??= app(DayFiles::class);
    }

    private function hasTables(array $tables): bool
    {
        foreach ($tables as $t) {
            $this->memo['t'][$t] ??= Schema::hasTable($t);
            if (!$this->memo['t'][$t]) return false;
        }

        return true;
    }

    /**
     * Spec 261: "$exactExpr BETWEEN $from AND $to" with a range on $col in front, so the column's index is used. The
     * same filter as OwnerPrivateController::whereDayIn (same rows).
     */
    private static function whereDayIn($q, string $col, string $exactExpr, string $from, string $to)
    {
        return $q->where($col, '>=', $from)
            ->where($col, '<', date('Y-m-d', strtotime($to . ' +1 day')))
            ->whereRaw("$exactExpr BETWEEN ? AND ?", [$from, $to]);
    }

    /** itemSummary's money cast: strips ₱, commas and spaces. */
    private static function castMoney(string $expr): string
    {
        return DB::getDriverName() === 'pgsql'
            ? "COALESCE(NULLIF(REGEXP_REPLACE(COALESCE(($expr)::text, ''), '[^0-9\\.\\-]', '', 'g'), '')::numeric, 0)"
            : "CAST(REPLACE(REPLACE(REPLACE(COALESCE($expr,''), '₱',''), ',', ''), ' ', '') AS DECIMAL(18,2))";
    }

    /** Every day from $from to $to (inclusive). */
    public static function span(string $from, string $to): array
    {
        $out = [];
        for ($t = strtotime($from), $end = strtotime($to); $t <= $end; $t += 86400) $out[] = date('Y-m-d', $t);

        return $out;
    }

    /** Consecutive days grouped into runs of at most $max days (one query per run). */
    private static function runs(array $days, int $max): array
    {
        sort($days);
        $runs = [];
        $cur = [];
        foreach ($days as $d) {
            $prev = $cur ? $cur[count($cur) - 1] : null;
            if ($cur && (count($cur) >= $max || date('Y-m-d', strtotime($prev . ' +1 day')) !== $d)) {
                $runs[] = $cur;
                $cur = [];
            }
            $cur[] = $d;
        }
        if ($cur) $runs[] = $cur;

        return $runs;
    }

    private static function cleanDays(iterable $dates): array
    {
        $out = [];
        foreach ($dates as $d) {
            $d = substr(trim((string) $d), 0, 10);
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) $out[$d] = true;
        }

        return array_keys($out);
    }

    private static function newToken(): string
    {
        return Str::random(16);
    }

    private static function entryKey(string $part, string $day): string
    {
        return 'owner_private:day:' . self::VERSION . ':' . $part . ':' . $day;
    }

    private static function tokKey(string $part, string $day): string
    {
        return 'owner_private:daytok:' . $part . ':' . $day;
    }

    private static function failKey(string $part, string $day): string
    {
        return 'owner_private:dayfail:' . $part . ':' . $day;
    }

    private static function genKey(string $part): string
    {
        return 'owner_private:daygen:' . $part;
    }
}
