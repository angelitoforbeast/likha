<?php

namespace App\Services\Chatbot;

use App\Support\Company;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;

/**
 * Ang executed actions ng bot (chatbot_events): isinusulat nang sabay pagkatapos ng bawat takbo (isang insert), at ang
 * text ng bawat isa para sa /chatbot/inbox. 30 araw lang ang itinatago.
 */
class ChatbotEvents
{
    public const KEEP_DAYS = 30;
    /** Spec 401: the index the prune reads by, and the cache key (+ company) of where the last run stopped. */
    public const CREATED_INDEX = 'chatbot_events_created_at_index';
    public const PRUNE_CURSOR = 'chatbot-events:prune-from:';

    /** Isang insert; ang wala pang table (hindi pa na-migrate) ay hindi pumipigil sa takbo. */
    private static function insert(array $rows): void
    {
        try {
            DB::table('chatbot_events')->insert($rows);
        } catch (\Illuminate\Database\QueryException $e) {
            if (Schema::hasTable('chatbot_events')) report($e);
        }
    }

    /** Ang lahat ng event ng isang takbo, sa isang insert. */
    public static function store(FlowRun $run, int $pageId, int $psid): void
    {
        if (!$run->events) return;
        $now = now();
        self::insert(array_map(fn ($e) => [
            'page_id' => $pageId, 'psid' => $psid, 'chat_id' => $run->chatId, 'flow_id' => $run->flowId, 'node_id' => $e['node'],
            'type' => $e['type'], 'detail' => json_encode($e['detail'], JSON_UNESCAPED_UNICODE), 'created_at' => $e['at'] ?? $now,
        ], $run->events));
    }

    /** Ang chat na hindi pinatakbo (bot paused, chat too old), o ang skip na hindi itinuloy ($node). */
    public static function skipped(int $pageId, int $psid, ?int $chatId, ?int $flowId, string $reason, ?string $node = null): void
    {
        self::insert(['page_id' => $pageId, 'psid' => $psid, 'chat_id' => $chatId, 'flow_id' => $flowId, 'node_id' => $node,
            'type' => 'skipped', 'detail' => json_encode(['reason' => $reason, 'run' => bin2hex(random_bytes(4))]), 'created_at' => now()]);
    }

    /** Isang event na hindi bahagi ng takbo (hal. sequence mula sa inbox o sa tick). */
    public static function write(int $pageId, int $psid, string $type, array $detail, ?int $flowId = null, ?string $node = null): void
    {
        $detail = array_map(fn ($v) => is_string($v) ? mb_substr($v, 0, 200) : $v, $detail);
        self::insert(['page_id' => $pageId, 'psid' => $psid, 'chat_id' => null, 'flow_id' => $flowId, 'node_id' => $node,
            'type' => $type, 'detail' => json_encode($detail + ['run' => bin2hex(random_bytes(4))], JSON_UNESCAPED_UNICODE), 'created_at' => now()]);
    }

    /**
     * Spec 401: the 30-day clean-up walks the table by date, not by id (ids are not in time order: moved-in rows sit above
     * 1e9, so ORDER BY id read ~160M rows per batch). Each batch reads one created_at window through the created_at index
     * (FORCE INDEX): created_at >= $from AND created_at < min($from + window, cutoff), type <> 'order', the company's
     * scope, ORDER BY created_at, id, LIMIT PRUNE_BATCH. A full batch continues the same window from its last created_at
     * (keyset), a short one moves to the next window; empty windows grow (amendment 401-1, see prunePass). So a batch
     * never reads more than one window's rows, a pass reads each row about once, and no statement leaves out the
     * company filter.
     *
     * Same rows as before: created_at < now - KEEP_DAYS, every type but 'order', one pass per served company with
     * Company::scope (no clause with one company), so one company's pass never touches another company's rows.
     *
     * $budget (seconds, default chatbot.events_prune.budget_seconds) stops the run; the companies share it (each gets
     * the time left divided by the companies left). Where a pass stopped is kept per company (PRUNE_CURSOR, the Manila
     * day): the next run the same day goes on from there, and the first run of a day starts again from the start date
     * with the same scoped walk, so a row that becomes the company's later (a page moved, rows moved in) is still deleted within a day, as the
     * daily prune did. $pauseMs between batches lets the app's own queries through.
     */
    public static function prune(?int $budget = null, ?int $pauseMs = null): int
    {
        if (!Schema::hasTable('chatbot_events')) return 0;
        $budget ??= (int) config('chatbot.events_prune.budget_seconds', 600);
        $pauseMs ??= (int) config('chatbot.events_prune.pause_ms', 500);
        $index = Schema::hasIndex('chatbot_events', self::CREATED_INDEX) ? self::CREATED_INDEX : null;
        $deadline = now()->addSeconds(max(0, $budget));
        $companies = Company::served();
        $deleted = 0;
        // Spec 368b: once per company, each over its own pages (one pass and today's filter with one company).
        foreach (array_values($companies) as $i => $co) {
            $left = max(0, $deadline->getTimestamp() - now()->getTimestamp());
            $until = now()->addSeconds(intdiv($left, count($companies) - $i));
            Company::as($co, function () use (&$deleted, $co, $until, $pauseMs, $index) {
                $deleted += self::prunePass($co, $until, $pauseMs, $index);
            });
        }

        return $deleted;
    }

    /**
     * One company's pass (inside Company::as), until $until; the rows it deleted.
     *
     * Amendment 401-1: every statement on chatbot_events carries the company filter (no unscoped lookup). The walk starts
     * at the company's saved position of today, else at chatbot.events_prune.start (default 2025-01-01: the table was
     * created by spec 074 in October 2026 and created_at is always the time of the write, so no row is older). A window
     * with no row of the company, read fast (under grow_below_ms), doubles the next window up to max_window_minutes (60:
     * about an hour of created_at, ~210k rows at most), so the empty months before the first row cost one probe an hour;
     * a window with rows, or a slow one (many rows
     * of another company or kept rows), sets it back to window_minutes. So a batch reads at most one window of created_at,
     * and only a window after a fast empty one is twice as wide.
     */
    private static function prunePass(string $co, \Carbon\CarbonInterface $until, int $pauseMs, ?string $index): int
    {
        $batch = max(1, (int) config('chatbot.events_prune.batch', 5000));
        $base = max(1, (int) config('chatbot.events_prune.window_minutes', 10));
        $max = max($base, (int) config('chatbot.events_prune.max_window_minutes', 60));
        $fastMs = max(0, (int) config('chatbot.events_prune.grow_below_ms', 250));
        $cutoff = now()->subDays(self::KEEP_DAYS)->format('Y-m-d H:i:s');
        $day = now('Asia/Manila')->toDateString();
        $key = self::PRUNE_CURSOR . $co;
        $saved = Cache::get($key);
        $from = is_array($saved) && ($saved['day'] ?? null) === $day ? (string) $saved['at'] : self::start();
        $window = $base;
        $deleted = 0;

        while ($from < $cutoff) {
            if (now()->gte($until)) {
                Cache::put($key, ['day' => $day, 'at' => $from], now()->addDays(2));

                return $deleted;
            }
            $to = min(\Carbon\Carbon::parse($from)->addMinutes($window)->format('Y-m-d H:i:s'), $cutoff);
            $started = hrtime(true);
            // Ang order ay itinatago (kaunti lang; ang Results ay bumabalik nang lampas 30 araw).
            $rows = Company::scope(DB::table('chatbot_events')->when($index !== null, fn ($q) => $q->forceIndex($index)), 'page_id', null, 'id')
                ->where('created_at', '>=', $from)->where('created_at', '<', $to)->where('type', '<>', 'order')
                ->orderBy('created_at')->orderBy('id')->limit($batch)->get(['id', 'created_at']);
            $fast = (hrtime(true) - $started) / 1e6 < $fastMs;
            if ($rows->isNotEmpty()) $deleted += DB::table('chatbot_events')->whereIn('id', $rows->pluck('id')->all())->delete();
            if ($rows->count() === $batch) {
                $from = self::at($rows->last()->created_at); // keyset: the same window goes on
            } else {
                $from = $to;
            }
            $window = $rows->isEmpty() && $fast ? min($window * 2, $max) : $base;
            // The pause follows a delete or a slow read; an empty fast probe goes straight on.
            if ($pauseMs > 0 && ($rows->isNotEmpty() || !$fast) && $from < $cutoff) Sleep::for($pauseMs)->milliseconds();
        }
        Cache::put($key, ['day' => $day, 'at' => $cutoff], now()->addDays(2));

        return $deleted;
    }

    /** Amendment 401-1: where a walk with no saved position starts (chatbot.events_prune.start); no row is older. */
    private static function start(): string
    {
        return self::at((string) config('chatbot.events_prune.start', '2025-01-01 00:00:00'));
    }

    private static function at(mixed $value): string
    {
        return $value instanceof \DateTimeInterface ? $value->format('Y-m-d H:i:s') : substr((string) $value, 0, 19);
    }

    private static function sequenceText(array $d): string
    {
        $name = (string) ($d['name'] ?? '?');
        $step = 'Sequence ' . $name . ' step ' . ($d['step'] ?? '?');

        return match ($d['op'] ?? '') {
            'subscribed' => 'Subscribed to sequence ' . $name,
            'already' => 'Already in sequence ' . $name,
            'refused' => 'Not subscribed to ' . $name . ': ' . ($d['reason'] ?? ''),
            'unsubscribed' => 'Unsubscribed from ' . $name . ' (' . ($d['reason'] ?? '') . ')',
            'ran' => $step . ' ran',
            'skipped' => $step . ' skipped (' . ($d['reason'] ?? '') . ')',
            'held' => $step . ' held (' . ($d['reason'] ?? '') . ')',
            'failed' => $step . ' failed: ' . ($d['error'] ?? ''),
            'paused' => 'Sequence ' . $name . ' paused (' . ($d['reason'] ?? '') . ')',
            'stopped' => 'Sequence ' . $name . ' stopped (' . ($d['reason'] ?? '') . ')',
            'completed' => 'Sequence ' . $name . ' completed',
            'test' => 'Test: would ' . ($d['action'] ?? 'subscribe') . ' ' . $name,
            default => 'Sequence ' . $name,
        };
    }

    /** Ang linya sa usapan (gaya ng CBB). $flows: id => pangalan. */
    public static function text(string $type, ?string $node, array $d, array $flows = []): string
    {
        $field = fn () => mb_strtoupper((string) ($d['field'] ?? ''));

        return match ($type) {
            'run_started' => 'Flow ' . ($flows[(int) ($d['flow'] ?? 0)] ?? '#' . ($d['flow'] ?? '?')) . ' started (' . ($d['reason'] ?? 'new') . ')',
            'condition' => 'Condition ' . $node . ' → ' . (($d['result'] ?? 'no') === 'no' ? 'no match' : $d['result']),
            'field' => match ($d['op'] ?? '') {
                'clear_all' => 'Custom field values changed — all fields cleared',
                'clear' => 'Custom field value changed — ' . $field() . ' cleared',
                'append' => 'Custom field value changed — ' . $field() . ' appended',
                default => 'Custom field value changed — ' . $field() . ' was set to ' . ($d['value'] ?? ''),
            },
            'ai' => 'AI step ' . $node . ' → ' . (($d['result'] ?? '') === 'success'
                ? 'success' . (($d['saved_to'] ?? '') !== '' ? ' (saved to ' . mb_strtoupper($d['saved_to']) . ')' : '')
                : 'failed: ' . ($d['error'] ?? '')),
            'ai_cleared' => 'AI memory cleared' . (($d['fields'] ?? '') !== '' ? ' (also cleared ' . mb_strtoupper($d['fields']) . ')' : ''),
            'ai_pending' => 'AI step ' . $node . ' → waiting for the answer',
            'ai_dropped' => 'AI answer at step ' . $node . ' dropped: ' . ($d['reason'] ?? ''),
            'ai_mismatch' => 'AI answer at step ' . $node . ' stopped: it belongs to another customer (nothing sent)',
            'send_mismatch' => 'Send at step ' . $node . ' stopped: the ticket does not match the customer (nothing sent)',
            'send_retry' => 'Send at step ' . $node . ' retried after ' . ($d['after'] ?? ''),
            'send_dropped' => 'Run after the send at step ' . $node . ' not continued: ' . ($d['reason'] ?? ''),
            'sheet' => 'Sheet row ' . $node . ' → ' . ($d['result'] ?? '') . (($d['error'] ?? '') !== '' ? ': ' . $d['error'] : ''),
            'encode_order' => 'Encode order step ' . $node . ' → ' . ($d['result'] ?? '') . (($d['error'] ?? '') !== '' ? ': ' . $d['error'] : ''),
            'upload_macro' => 'Upload to macro step ' . $node . ' → ' . ($d['result'] ?? '') . (($d['row'] ?? '') !== '' ? ' (row ' . $d['row'] . ')' : '') . (($d['error'] ?? '') !== '' ? ': ' . $d['error'] : '') . (($d['ad_note'] ?? '') !== '' ? '. ' . $d['ad_note'] : ''),
            'encode_wait' => 'Encode order step ' . $node . ' → ' . (($d['result'] ?? '') === 'waiting' ? 'waiting for the result (up to ' . ($d['wait'] ?? '?') . ' s)' : 'not waiting: ' . ($d['reason'] ?? '')),
            'webhook' => 'Webhook step ' . $node . ' → ' . ($d['result'] ?? '') . (($d['destination'] ?? '') !== '' ? ' (' . $d['destination'] . ')' : '') . (($d['row'] ?? '') !== '' ? ', row ' . $d['row'] : '') . (($d['error'] ?? '') !== '' ? ': ' . $d['error'] : ''),
            // Spec 355: a table step's result, the source's name (never its link or key), the row and the number of matches.
            'table' => (TableStep::TYPES[$d['step'] ?? ''] ?? 'Table') . ' step ' . $node . ' → ' . str_replace('_', ' ', (string) ($d['result'] ?? ''))
                . (($d['row'] ?? '') !== '' ? ' row ' . $d['row'] : '') . (($d['matches'] ?? '') !== '' ? ' (' . $d['matches'] . ' match' . ($d['matches'] === '1' ? '' : 'es') . ')' : '')
                . (($d['source'] ?? '') !== '' ? ' in ' . $d['source'] : '') . (($d['error'] ?? '') !== '' ? ': ' . $d['error'] : ''),
            // Amendment 412-3: a booking step's exit, the booking's number and the reason of a refusal (never the customer's values).
            'booking' => (\App\Services\Bookings\BookingSteps::TYPES[$d['step'] ?? ''] ?? 'Booking') . ' step ' . $node . ' → ' . str_replace('_', ' ', (string) ($d['result'] ?? ''))
                . (($d['booking'] ?? '') !== '' ? ' (booking ' . $d['booking'] . ')' : '') . (($d['error'] ?? '') !== '' ? ': ' . $d['error'] : ''),
            'upload_skipped' => 'Upload to macro step ' . $node . ' → skipped: no open row of the customer',
            // Spec 325: ang tanda ng Missed replies (/chatbot/speed/missed) bago ang takbo ng customer.
            MissedReplies::EVENT => 'Missed replies: the Main Flow ran again for this customer' . (($d['by'] ?? '') !== '' ? ' (started by ' . $d['by'] . ')' : ''),
            'waiting' => 'Waiting for reply at step ' . $node . (($d['skip_after'] ?? '') !== '' ? ' (skips after ' . $d['skip_after'] . ')' : ''),
            'wait_skipped' => 'No reply in ' . ($d['after'] ?? '?') . ' → skipped at step ' . $node,
            'run_ended' => 'Run ended (' . ($d['reason'] ?? 'end') . ')',
            'skipped' => 'Skipped: ' . ($d['reason'] ?? '') . ($node ? ' (' . $node . ')' : ''),
            'sequence' => self::sequenceText($d),
            'ignored' => 'Ignored: ' . ($d['attachment'] ?? 'attachment') . ' only (the bot does not answer attachments)',
            'order' => 'Counted as an order at step ' . $node,
            default => $type,
        };
    }
}
