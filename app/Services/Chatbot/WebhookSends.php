<?php

namespace App\Services\Chatbot;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The record of the Webhook step's posts (spec 321, flow_webhook_sends): one row per order row and destination, the state,
 * the HTTP code, a short cleaned reason and the times; never the body or the key. For a saved destination the row is
 * the guard that the order is posted at most once on success (claim()). For the built-in TeleSMS the guard stays
 * macro_output_telesms; the row here marks the order as the step's (byStep()), for a page whose switch is off.
 */
class WebhookSends
{
    public const TABLE = 'flow_webhook_sends';
    public const SENDING = 'sending';
    public const SENT = 'sent';
    public const FAILED = 'failed';
    /** A post still "sending" after this long was cut off (a crash, a killed worker): it may be taken again. */
    public const STALE_SECONDS = 120;
    private const READY_KEY = 'flow-webhook-sends:ready';
    private const REASON_LENGTH = 120;

    /** The table is there (only true is remembered, 10 minutes: a deploy whose code came before the migration tries again). */
    public static function ready(): bool
    {
        if (Cache::get(self::READY_KEY)) return true;
        $ok = Schema::hasTable(self::TABLE);
        if ($ok) Cache::put(self::READY_KEY, true, now()->addMinutes(10));

        return $ok;
    }

    public static function get(int $rowId, string $destination): ?object
    {
        return DB::table(self::TABLE)->where('macro_output_id', $rowId)->where('destination', $destination)->first();
    }

    /**
     * Take the order for a post to $destination. claimed = this caller posts now; sent = posted before (no post); busy =
     * another run is posting it now. A failed post, or one cut off past STALE_SECONDS, is taken again by a conditional
     * UPDATE on the state and time it had, so two runs never both take it.
     * @return string claimed | sent | busy
     */
    public static function claim(int $rowId, string $destination, ?int $flowId, ?string $nodeId): string
    {
        $made = DB::table(self::TABLE)->insertOrIgnore(['macro_output_id' => $rowId, 'destination' => $destination, 'state' => self::SENDING,
            'flow_id' => $flowId, 'node_id' => $nodeId, 'created_at' => now(), 'updated_at' => now()]);
        if ($made === 1) return 'claimed';

        $old = self::get($rowId, $destination);
        if (!$old) return 'busy';
        if ($old->state === self::SENT) return 'sent';
        if ($old->state === self::SENDING && $old->updated_at && now()->subSeconds(self::STALE_SECONDS)->lt(\Carbon\Carbon::parse($old->updated_at))) return 'busy';
        $n = DB::table(self::TABLE)->where('id', $old->id)->where('state', $old->state)->where('updated_at', $old->updated_at)
            ->update(['state' => self::SENDING, 'http_code' => null, 'reason' => null, 'flow_id' => $flowId, 'node_id' => $nodeId, 'updated_at' => now()]);

        return $n === 1 ? 'claimed' : 'busy';
    }

    /** The built-in TeleSMS: the order is the step's (insert, or back to sending), the guard being macro_output_telesms. */
    public static function mark(int $rowId, string $destination, ?int $flowId, ?string $nodeId): void
    {
        $made = DB::table(self::TABLE)->insertOrIgnore(['macro_output_id' => $rowId, 'destination' => $destination, 'state' => self::SENDING,
            'flow_id' => $flowId, 'node_id' => $nodeId, 'created_at' => now(), 'updated_at' => now()]);
        if ($made !== 1) {
            DB::table(self::TABLE)->where('macro_output_id', $rowId)->where('destination', $destination)
                ->update(['state' => self::SENDING, 'flow_id' => $flowId, 'node_id' => $nodeId, 'updated_at' => now()]);
        }
    }

    /** The outcome of the post: the state, the HTTP code (null = no answer) and a short cleaned reason. */
    public static function finish(int $rowId, string $destination, string $state, ?int $code, ?string $reason): void
    {
        DB::table(self::TABLE)->where('macro_output_id', $rowId)->where('destination', $destination)->where('state', self::SENDING)->update([
            'state' => mb_substr($state, 0, 20), 'http_code' => $code, 'reason' => $reason !== null && $reason !== '' ? mb_substr($reason, 0, self::REASON_LENGTH) : null,
            'updated_at' => now(),
        ] + ($state === self::SENT ? ['sent_at' => now()] : []));
    }

    /** The order was taken by the flow's Webhook step for the built-in TeleSMS. */
    public static function byStep(int $rowId): bool
    {
        return self::ready() && DB::table(self::TABLE)->where('macro_output_id', $rowId)->where('destination', WebhookDestinations::TELESMS)->exists();
    }
}
