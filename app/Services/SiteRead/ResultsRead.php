<?php

namespace App\Services\SiteRead;

use App\Services\Chatbot\ChatbotResults;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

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
 */
class ResultsRead
{
    public const WANT_SECONDS = 60;
    public const NEW_SETS_PER_HOUR = 5;
    /** Every lock wait of one request together. */
    public const WAIT_SECONDS = 3.0;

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
     * $in: [] for the default view (the staff screen's own key), or ['from' => …, 'to' => …].
     * @return array{0: int, 1: array} HTTP status and data
     * @throws ResultsUnavailable
     */
    public function read(array $in): array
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
                    $this->queue($in);
                } catch (ResultsUnavailable) {
                }
            }

            return [200, $data];
        }

        return [202, ['status' => in_array($this->queue($in), ['added', 'listed'], true) ? 'building' : 'try_later']];
    }

    /**
     * @return string added | listed | limited | full | capped
     * @throws ResultsUnavailable on a busy lock or a cache failure (never reported as queued)
     */
    private function queue(array $in): string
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
            $result = $this->results->wantIfRoom($in, fn () => self::claimNewSet(), self::WAIT_SECONDS);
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
