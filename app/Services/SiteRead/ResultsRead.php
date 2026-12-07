<?php

namespace App\Services\SiteRead;

use App\Services\Chatbot\ChatbotResults;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Spec 357 section 5: Results for the read API come only from the stored copy the warm run builds. A request never
 * builds a report (no report(), output(), buildCopy(), warm() or compare()), so reads can't pile up work.
 *
 * Queueing a missing or old copy goes through ChatbotResults::wantIfRoom() (option a), plus two limits of this API kept
 * in the shared cache with atomic add(): one want per filter set per 60 s, and at most 5 new sets per rolling hour for
 * the whole site. A full wanted list is never pushed: wantIfRoom() adds only when there is room, under the same lock.
 *
 * The answer is rebuilt from a written list of allowed fields, nested ones included. Staff free text (by_message
 * value, version notes), staff names (by), ids (ad_id and every other id), compare and the filters echo never leave.
 *
 * Spec 360: a read with a Page list is its own filter set (`page_ids` is part of the key), so it never gets the
 * whole-site copy; if the list didn't survive ChatbotResults::filters(), the read is refused instead. Scoped sets have
 * their own queue limits, apart from the 5 whole-site sets an hour: SCOPED_NEW_PER_ACTOR new sets per actor per rolling
 * hour, SCOPED_DAYS_PER_HOUR days of data per hour for the site (a new set costs its number of days), and only while
 * the wanted list has fewer than SCOPED_ROOM entries, so staff keep room. A scoped set with an old copy is re-queued
 * without a slot: its rebuild only redoes the stale recent days of the listed Pages.
 */
class ResultsRead
{
    public const WANT_SECONDS = 60;
    public const NEW_SETS_PER_HOUR = 5;
    /** Every lock wait of one request together. */
    public const WAIT_SECONDS = 3.0;
    /** Spec 360, approved caps for sets with a Page list. */
    public const SCOPED_NEW_PER_ACTOR = 2;
    public const SCOPED_DAYS_PER_HOUR = 200;
    public const SCOPED_ROOM = 40;

    private const VIAS = ['botcake', 'forbeast', 'incepxionbot'];

    /** Field => type. int, num (int or float), str; a leading "?" allows null. */
    public const FUNNEL = ['chats' => 'int', 'sent' => 'int', 'customers_sent' => 'int', 'replied' => 'int', 'orders' => 'int', 'delivered' => 'int',
        'rts' => 'int', 'in_transit' => 'int', 'other' => 'int', 'unmatched' => 'int',
        'replied_pct' => '?num', 'orders_pct' => '?num', 'delivered_pct' => '?num', 'rts_pct' => '?num'];
    public const PAGE_TOTAL = ['sent' => 'int', 'customers_sent' => 'int', 'replied' => 'int', 'orders' => 'int', 'main_flow' => 'int', 'after_sequence' => 'int',
        'delivered' => 'int', 'replied_pct' => '?num', 'orders_pct' => '?num', 'main_flow_pct' => '?num', 'after_sequence_pct' => '?num', 'delivered_pct' => '?num'];
    public const PAGE_ROW = ['page' => 'str'] + self::PAGE_TOTAL;
    public const MESSAGE = ['flow' => '?str', 'label' => '?str', 'changed_on' => '?str', 'sent' => 'int', 'replied' => 'int', 'orders' => 'int', 'delivered' => 'int',
        'replied_pct' => '?num', 'median_reply_seconds' => '?int'];
    public const STEP = ['sequence' => 'str', 'step' => 'int', 'sent' => 'int', 'replied' => 'int', 'unsubscribed' => 'int', 'orders' => 'int', 'delivered' => 'int',
        'replied_pct' => '?num'];
    public const AD = ['name' => '?str', 'chats' => 'int', 'orders' => 'int', 'delivered' => 'int'];
    public const VERSION = ['id' => 'int', 'at' => '?str'];
    public const MAX_ROWS = 300;
    public const MAX_VERSIONS = 50;

    public function __construct(private ChatbotResults $results)
    {
    }

    /**
     * $in: [] for the default view (the staff screen's own key), or ['from' => …, 'to' => …]. Whole-site reads only;
     * a set with a Page list goes through readScoped() (here it is refused).
     * @return array{0: int, 1: array} HTTP status and data
     * @throws ResultsUnavailable
     */
    public function read(array $in): array
    {
        if (array_key_exists('page_ids', $in)) throw new ResultsUnavailable('list_lost', 'page_ids');

        return $this->answer($in, null);
    }

    /**
     * Spec 360: $in as read() plus 'page_ids' (PageList's canonical form); $actor is "gateway:actor", for the per-actor
     * limit. Fail closed: a list that filters() would drop gives the whole-site key, so it is refused, never read.
     * @return array{0: int, 1: array} HTTP status and data
     * @throws ResultsUnavailable
     */
    public function readScoped(array $in, string $actor): array
    {
        if (!is_string($in['page_ids'] ?? null) || (ChatbotResults::filters($in)['page_ids'] ?? null) !== $in['page_ids'] || $actor === '') {
            Log::warning('site read results list refused', ['reason' => 'list_lost']);
            throw new ResultsUnavailable('list_lost', 'page_ids');
        }

        return $this->answer($in, $actor);
    }

    /** @return array{0: int, 1: array} */
    private function answer(array $in, ?string $actor): array
    {
        $copy = $this->results->stored($in);
        if ($copy !== null) {
            try {
                $data = self::allowed($copy);
            } catch (ResultsUnavailable $e) {
                // One line per rejected copy: the reason and the field path or cap from this code, never a stored value.
                Log::warning('site read results copy rejected', ['reason' => $e->reason, 'field' => $e->field]);
                throw $e;
            }
            // An old copy is still shown (200); asking for a newer one must not hide it, even if the queue is busy.
            if (ChatbotResults::isStale($copy)) {
                try {
                    $this->queue($in, true, $actor);
                } catch (ResultsUnavailable) {
                }
            }

            return [200, $data];
        }

        return [202, ['status' => in_array($this->queue($in, false, $actor), ['added', 'listed'], true) ? 'building' : 'try_later']];
    }

    /**
     * @return string added | listed | limited | full | capped
     * @throws ResultsUnavailable on a busy lock or a cache failure (never reported as queued)
     */
    private function queue(array $in, bool $hasCopy, ?string $actor): string
    {
        try {
            $slot = 'site-read:results:want:' . ChatbotResults::requestId($in);
            if (!Cache::add($slot, 1, self::WANT_SECONDS)) {
                return isset($this->results->wanted()[ChatbotResults::requestId($in)]) ? 'listed' : 'limited';
            }
        } catch (\Throwable) {
            throw new ResultsUnavailable();
        }
        try {
            if (isset($in['page_ids'])) {
                // Spec 360: a refresh of an existing copy takes no slot; a new set takes the viewer's slot and its days.
                $f = ChatbotResults::filters($in);
                $days = count(\App\Services\Chatbot\ResultsPieces::days($f['from'], $f['to']));
                $claim = $hasCopy ? fn () => true : fn () => self::claimScoped((string) $actor, $days);
                $result = $this->results->wantIfRoom($in, $claim, self::WAIT_SECONDS, self::SCOPED_ROOM);
            } else {
                $result = $this->results->wantIfRoom($in, fn () => self::claimNewSet(), self::WAIT_SECONDS);
            }
        } catch (\Throwable) {
            $result = 'busy';
        }
        if ($result === 'busy') {
            // Nothing was queued, so the minute's slot is given back: the next request for this set tries again instead
            // of being told "try later" by an attempt that never happened.
            try {
                Cache::forget($slot);
            } catch (\Throwable) {
            }
            throw new ResultsUnavailable();
        }
        if ($result === 'capped' && isset($in['page_ids'])) {
            // Spec 360: a scoped set refused by one viewer's own limit was not queued, so its minute is given back too:
            // another viewer of the same Pages, or a refresh of its copy, isn't blocked by that viewer's limit.
            try {
                Cache::forget($slot);
            } catch (\Throwable) {
            }
        }

        return $result;
    }

    /**
     * One of 5 hour-long slots, each taken with an atomic add(). A slot frees exactly an hour after it was taken, so at
     * most 5 new sets are queued in any 60 minutes, without a read-modify-write that two servers could race.
     */
    public static function claimNewSet(): bool
    {
        for ($i = 0; $i < self::NEW_SETS_PER_HOUR; $i++) {
            if (Cache::add('site-read:results:new:' . $i, 1, 3600)) return true;
        }

        return false;
    }

    /**
     * Spec 360: a new scoped set takes one of the viewer's SCOPED_NEW_PER_ACTOR hour-long slots (atomic add, as
     * claimNewSet), then its $days from the site's SCOPED_DAYS_PER_HOUR (one atomic counter for a fixed hour). When the
     * days don't fit, both are given back, so a refused set costs nothing.
     */
    public static function claimScoped(string $actor, int $days): bool
    {
        $slot = null;
        for ($i = 0; $i < self::SCOPED_NEW_PER_ACTOR; $i++) {
            $key = 'site-read:results:scoped-actor:' . $actor . ':' . $i;
            if (Cache::add($key, 1, 3600)) {
                $slot = $key;
                break;
            }
        }
        if ($slot === null) return false;
        if (RateLimiter::increment('site-read:results:scoped-days', 3600, $days) > self::SCOPED_DAYS_PER_HOUR) {
            RateLimiter::decrement('site-read:results:scoped-days', 3600, $days);
            Cache::forget($slot);

            return false;
        }

        return true;
    }

    /** @throws ResultsUnavailable when a field has the wrong type or a list is over its cap (never a partial copy) */
    public static function allowed(array $copy): array
    {
        $out = $copy['out'] ?? null;
        if (!is_array($out)) throw new ResultsUnavailable('not_an_object', 'out');
        $byVia = [];
        foreach ((array) ($out['by_via'] ?? []) as $via => $counts) {
            if (in_array($via, self::VIAS, true)) $byVia[$via] = self::pick($counts, self::FUNNEL, 'by_via.' . $via);
        }
        $byPage = $out['by_page'] ?? null;

        return [
            'funnel' => self::pick($out['funnel'] ?? null, self::FUNNEL, 'funnel'),
            'by_via' => (object) $byVia,
            'by_page' => ['rows' => self::list($byPage['rows'] ?? null, self::PAGE_ROW, self::MAX_ROWS, 'by_page.rows'),
                'total' => self::pick($byPage['total'] ?? null, self::PAGE_TOTAL, 'by_page.total')],
            'by_message' => self::list($out['by_message'] ?? null, self::MESSAGE, self::MAX_ROWS, 'by_message'),
            'by_step' => self::list($out['by_step'] ?? null, self::STEP, self::MAX_ROWS, 'by_step'),
            'by_ad' => self::list($out['by_ad'] ?? null, self::AD, self::MAX_ROWS, 'by_ad'),
            'versions' => self::list($out['versions'] ?? [], self::VERSION, self::MAX_VERSIONS, 'versions'),
            'built_at' => self::time($copy['built_at'] ?? null),
        ];
    }

    private static function list(mixed $rows, array $fields, int $max, string $path): array
    {
        if (!is_array($rows) || !array_is_list($rows)) throw new ResultsUnavailable('not_a_list', $path);
        if (count($rows) > $max) throw new ResultsUnavailable('over_cap', $path . ($max === self::MAX_VERSIONS ? ' (MAX_VERSIONS ' : ' (MAX_ROWS ') . $max . ')');

        return array_map(fn ($r) => self::pick($r, $fields, $path . '[]'), $rows);
    }

    private static function pick(mixed $row, array $fields, string $path): array
    {
        if (!is_array($row)) throw new ResultsUnavailable('not_an_object', $path);
        $out = [];
        foreach ($fields as $name => $type) {
            $v = $row[$name] ?? null;
            $nullable = str_starts_with($type, '?');
            $ok = match (ltrim($type, '?')) {
                'int' => is_int($v),
                'num' => is_int($v) || is_float($v) && is_finite($v),
                'str' => is_string($v) && mb_check_encoding($v, 'UTF-8'),
            };
            if (!$ok && !($nullable && $v === null)) throw new ResultsUnavailable('wrong_type', $path . '.' . $name);
            $out[$name] = $v;
        }

        return $out;
    }

    private static function time(mixed $v): string
    {
        if (!is_string($v) || $v === '') throw new ResultsUnavailable('wrong_type', 'built_at');
        try {
            return Carbon::parse($v)->timezone('Asia/Manila')->format('Y-m-d\TH:i:sP');
        } catch (\Throwable) {
            throw new ResultsUnavailable('wrong_type', 'built_at');
        }
    }
}
