<?php

namespace App\Services\OwnerPrivate;

use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Spec 334: the server's own record of each answer of item-summary that a user can save as a snapshot, for SECONDS
 * after it was sent: a complete one that is fresh, or whose changed days are all of one finished update ($note says
 * so). A snapshot is kept for good, so what the browser says about its rows doesn't count: the saved ones must be the
 * rows, range and filters of a record of the same user. It can be saved during that time also when newer orders come,
 * and it keeps the time of its numbers.
 *
 * A record is small: the rows themselves are only a hash. A lost one only means that the numbers are loaded again.
 */
class SnapshotRecords
{
    public const SECONDS = 600;
    /** The records a user has at the same time; the oldest goes first. */
    private const MAX = 5;

    private const TZ = 'Asia/Manila';

    /**
     * Keeps a record; returns what the page needs to save it: its id, until when (time in Manila) and for how many
     * seconds. Null when it can't be kept: the numbers show, but can't be saved.
     *
     * @param array{start: string, end: string, partial: ?string, view_as: string} $view the exact range and filters
     * @param array<string, array<string, array{0: int, 1: ?int}>> $reads each day's ticket and time (SummaryDays::load)
     * @param array $rows the rows as they are sent
     * @param string|null $note what the snapshot says about its numbers
     * @return array{id: string, until: string, seconds: int}|null
     */
    public static function add(int $user, array $view, array $reads, ?string $updatedAt, array $rows, ?string $note = null): ?array
    {
        $now = Carbon::now(self::TZ);
        $id = Str::random(40);
        $record = [
            'ends' => $now->timestamp + self::SECONDS, 'view' => $view, 'days' => $reads,
            'updated_at' => $updatedAt, 'note' => $note, 'sent_at' => $now->format('Y-m-d H:i'), 'rows' => self::hash($rows),
        ];
        try {
            $lock = Cache::lock(self::key($user) . ':lock', 10);
            if (!$lock->get()) {
                usleep(200_000);
                if (!$lock->get()) throw new \RuntimeException('another answer is being recorded');
            }
            try {
                $records = array_slice(self::all($user), -(self::MAX - 1), null, true) + [$id => $record];
                if (!Cache::put(self::key($user), $records, self::SECONDS)) throw new \RuntimeException('the cache refused it');
            } finally {
                $lock->release();
            }
        } catch (\Throwable $e) {
            Log::warning('owner_private snapshot record not kept: ' . $e->getMessage());

            return null;
        }

        return ['id' => $id, 'until' => Carbon::createFromTimestamp($record['ends'], self::TZ)->format('H:i'), 'seconds' => self::SECONDS];
    }

    /** The user's record with this id, while it can be saved. */
    public static function find(int $user, mixed $id): ?array
    {
        return is_string($id) ? (self::all($user)[$id] ?? null) : null;
    }

    /** The user's records that can be saved, oldest first: id => record. */
    private static function all(int $user): array
    {
        $now = Carbon::now(self::TZ)->timestamp;

        return array_filter((array) Cache::get(self::key($user)), fn ($r) => is_array($r) && ($r['ends'] ?? 0) >= $now);
    }

    /**
     * A hash of the rows that stays the same on their way through the browser. PHP's JSON writes 1500.0 as 1500, so the
     * rows are hashed as they are after it, and JavaScript can change the order of an object's keys, so these are
     * sorted. Every other difference gives another hash.
     */
    public static function hash(array $rows): string
    {
        $same = function (mixed $v) use (&$same) {
            if (!is_array($v)) return $v;
            if (!array_is_list($v)) ksort($v, SORT_STRING);

            return array_map($same, $v);
        };

        return hash('sha256', serialize($same(json_decode(json_encode($rows, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR))));
    }

    private static function key(int $user): string
    {
        return 'owner_private:snapshot:' . $user;
    }
}
