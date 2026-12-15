<?php

namespace App\Services\SiteReads\Pages\Checker1;

use App\Models\User;
use App\Services\OrderEncode\OrderPages;
use App\Services\SiteReads\Pages\PageRefused;
use App\Services\SiteReads\Pages\SiteUser;
use App\Support\Company;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Spec 394: the rows a Checker 1 write may touch, and the row check. A row must be the person's company's (the web
 * page's OrderPages scope) and of their team's pages (spec 389), else the whole write is refused `not_found`. A row
 * write carries the updated_at the person's screen read; a row whose updated_at moved since refuses the whole write
 * `conflict`, with the ids. The check and the write run under one lock per row (taken in id order), so two gateway
 * writes of one row never both pass the check.
 */
final class Checker1Rows
{
    public const CONFLICT = 'This row was changed by someone else — reload.';
    public const NOT_FOUND = 'This row is not on your Checker 1.';
    public const BUSY = 'Someone is saving this row — try again.';
    public const LOCK_SECONDS = 30;
    /** How long a write waits for all its row locks together (the bot gives up on the call after 10 s). */
    public const WAIT_SECONDS = 4;

    /**
     * The rows $ids of $user's company and team, by id (id, PAGE, the raw updated_at). Refuses `not_found` unless every
     * id is one.
     *
     * @param  list<int>  $ids
     * @return array<int, object>
     */
    public static function mine(array $ids, User $user): array
    {
        $q = OrderPages::scope(DB::table('macro_output')->whereIn('id', $ids), 'PAGE');
        SiteUser::narrow($q, 'PAGE', SiteUser::teamPages($user, Company::current()));
        $rows = [];
        foreach ($q->get(['id', 'PAGE', 'updated_at']) as $r) $rows[(int) $r->id] = $r;
        if (count($rows) !== count(array_unique($ids))) throw new PageRefused('not_found', self::NOT_FOUND);

        return $rows;
    }

    /**
     * Refuses `conflict` when any row's updated_at is not the one sent ($sent: id => updated_at as read).
     *
     * @param  array<int, object>  $rows
     * @param  array<int, string>  $sent
     */
    public static function unchanged(array $rows, array $sent): void
    {
        $moved = [];
        foreach ($sent as $id => $at) {
            if ((string) ($rows[$id]->updated_at ?? '') !== (string) $at) $moved[] = (int) $id;
        }
        if ($moved !== []) throw new PageRefused('conflict', self::CONFLICT, ['ids' => $moved]);
    }

    /**
     * Runs $work holding a lock for each of $ids (ascending), released after.
     *
     * @param  list<int>  $ids
     */
    public static function locked(array $ids, Closure $work): mixed
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        sort($ids);
        $held = [];
        try {
            $deadline = microtime(true) + self::WAIT_SECONDS;
            foreach ($ids as $id) {
                $lock = Cache::lock('site-write:checker1-row:' . Company::current() . ':' . $id, self::LOCK_SECONDS);
                while (!$lock->get()) {
                    if (microtime(true) >= $deadline) throw new PageRefused('in_progress', self::BUSY);
                    usleep(100000);
                }
                $held[] = $lock;
            }

            return $work();
        } finally {
            foreach (array_reverse($held) as $lock) $lock->release();
        }
    }

    /** The rows' updated_at now (id => value), the tokens of the next write. */
    public static function tokens(array $ids): array
    {
        $out = [];
        foreach (OrderPages::scope(DB::table('macro_output')->whereIn('id', $ids), 'PAGE')->get(['id', 'updated_at']) as $r) {
            $out[(string) $r->id] = $r->updated_at === null ? null : (string) $r->updated_at;
        }

        return $out;
    }
}
