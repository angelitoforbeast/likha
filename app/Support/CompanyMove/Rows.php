<?php

namespace App\Support\CompanyMove;

use App\Support\Company;

/**
 * Spec 372: rewrites that need the whole row. Each takes the row already remapped ($row), the source row ($src) and the
 * context, and returns the row to write.
 */
class Rows
{
    /**
     * page_settings: the flow a page or an ad group uses (chatbot/flow_id, adgroup/g<N>.flow_id) and the reserved page
     * `_all`, which becomes the moved company's `_all@<co>` (spec 368 1.8).
     */
    public static function pageSettingValue(array $row, array $src, Context $ctx): array
    {
        $provider = (string) ($src['provider'] ?? '');
        $key = (string) ($src['key'] ?? '');
        if ((($provider === 'chatbot' && $key === 'flow_id') || ($provider === 'adgroup' && preg_match('/^g\d+\.flow_id$/', $key)))
            && is_string($src['value'] ?? null) && ctype_digit(trim($src['value'])) && (int) $src['value'] > 0) {
            $row['value'] = (string) $ctx->id('chatbot_flows', (int) trim($src['value']));
        }
        if (($src['page_name'] ?? null) === Company::ALL_PAGE) $row['page_name'] = Company::allPage($ctx->co);

        return $row;
    }

    /** br_groups: a moved group stays the default only when the target has no default group of its own. */
    public static function brGroupDefault(array $row, array $src, Context $ctx): array
    {
        if (!empty($row['is_default']) && $ctx->own('br_groups')->where('is_default', true)->exists()) $row['is_default'] = 0;

        return $row;
    }

    /** chat_conversations.direct_key: `a:b` (two user ids, smaller first) or `ai:<name>:<user id>`. */
    public static function directKey(array $row, array $src, Context $ctx): array
    {
        $k = $src['direct_key'] ?? null;
        if (!is_string($k)) return $row;
        if (preg_match('/^(\d+):(\d+)$/', $k, $m)) {
            $a = (int) $ctx->id('users', (int) $m[1]);
            $b = (int) $ctx->id('users', (int) $m[2]);
            $row['direct_key'] = min($a, $b) . ':' . max($a, $b);
        } elseif (preg_match('/^(ai:.*:)(\d+)$/', $k, $m)) {
            $row['direct_key'] = $m[1] . $ctx->id('users', (int) $m[2]);
        }

        return $row;
    }

    /**
     * jnt_track_sync_runs.kind (spec 368b, JntAutoTrackSync::kindOf): on its own server the moved company was the default
     * company, so its runs say 'auto' (hourly) or NULL (manual). Here they belong to another company: 'auto@<co>' and
     * 'manual@<co>'. A kind that already names a company is kept.
     */
    public static function trackSyncKind(array $row, array $src, Context $ctx): array
    {
        $kind = $src['kind'] ?? null;
        if ($kind === null || $kind === '') $row['kind'] = 'manual@' . $ctx->co;
        elseif (!str_contains((string) $kind, '@')) $row['kind'] = $kind . '@' . $ctx->co;

        return $row;
    }

    /** botcake_messages.dedupe_key `broadcast:<campaign id>:<page id>:<psid>` (Services/Broadcast.php dedupeKey). */
    public static function broadcastDedupe(array $row, array $src, Context $ctx): array
    {
        $k = $src['dedupe_key'] ?? null;
        if (is_string($k) && preg_match('/^broadcast:(\d+):(.*)$/s', $k, $m)) {
            $row['dedupe_key'] = 'broadcast:' . $ctx->id('chatblast_campaigns', (int) $m[1]) . ':' . $m[2];
        }

        return $row;
    }
}
