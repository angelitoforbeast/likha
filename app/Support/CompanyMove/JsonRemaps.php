<?php

namespace App\Support\CompanyMove;

/**
 * Spec 372 (plan 3.2): ids stored inside a column's value. Each method takes the raw column value and returns the raw
 * value to write; a value it does not recognise is returned unchanged, and a value that did not change is returned
 * byte for byte (no re-encoding).
 */
class JsonRemaps
{
    /** chatbot_events.detail: the keys that hold one of our ids (ChatbotEvents::store/write and the flow runners). */
    public const EVENT_KEYS = [
        'flow' => 'chatbot_flows', 'flow_id' => 'chatbot_flows', 'sequence_id' => 'chatbot_sequences', 'reply_id' => 'chatbot_replies',
        'chat_id' => 'botcake_chats', 'row' => 'macro_output', 'macro_output_id' => 'macro_output', 'flow_version_id' => 'chatbot_flow_versions',
        'setting_id' => 'page_settings', 'campaign_id' => 'chatblast_campaigns', 'user_id' => 'users', 'message_id' => 'botcake_messages',
    ];

    /**
     * Objects become arrays, except an empty one and one whose keys are 0, 1, 2…: those stay objects, so a value a remap
     * writes back keeps `{}` as `{}` (372m F6; an array would encode as `[]`).
     */
    private static function decode(mixed $raw): mixed
    {
        if (!is_string($raw) || $raw === '') return null;
        $v = json_decode($raw, false);

        return json_last_error() === JSON_ERROR_NONE ? self::arrays($v) : null;
    }

    private static function arrays(mixed $v): mixed
    {
        if ($v instanceof \stdClass) {
            $a = [];
            foreach (get_object_vars($v) as $k => $x) $a[$k] = self::arrays($x);
            if ($a !== [] && !array_is_list($a)) return $a;
            $o = new \stdClass();
            foreach ($a as $k => $x) $o->{$k} = $x;

            return $o;
        }

        return is_array($v) ? array_map(fn ($x) => self::arrays($x), $v) : $v;
    }

    private static function encode(mixed $raw, mixed $old, mixed $new): mixed
    {
        return $old === $new ? $raw : json_encode($new, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private static function isId(mixed $v): bool
    {
        return (is_int($v) || (is_string($v) && ctype_digit($v))) && (int) $v > 0;
    }

    /** Keeps the type: an int stays an int, a numeric string stays a string. */
    private static function shift(mixed $v, Context $ctx, string $table): mixed
    {
        if (!self::isId($v)) return $v;
        $n = $ctx->id($table, (int) $v);

        return is_string($v) ? (string) $n : $n;
    }

    /** Flow graphs: every `sequence_id` above 0 (sequence nodes; 0 = all sequences). */
    public static function flowGraph(mixed $raw, Context $ctx): mixed
    {
        $v = self::decode($raw);
        if (!is_array($v)) return $raw;
        $walk = function ($node) use (&$walk, $ctx) {
            if (!is_array($node)) return $node;
            foreach ($node as $k => $child) {
                $node[$k] = $k === 'sequence_id' ? self::shift($child, $ctx, 'chatbot_sequences') : $walk($child);
            }

            return $node;
        };

        return self::encode($raw, $v, $walk($v));
    }

    public static function eventDetail(mixed $raw, Context $ctx): mixed
    {
        $v = self::decode($raw);
        if (!is_array($v)) return $raw;
        $new = $v;
        foreach (self::EVENT_KEYS as $k => $table) if (array_key_exists($k, $new)) $new[$k] = self::shift($new[$k], $ctx, $table);

        return self::encode($raw, $v, $new);
    }

    /** address_notes.order_ids: a list of macro_output ids. */
    public static function orderIds(mixed $raw, Context $ctx): mixed
    {
        $v = self::decode($raw);
        if (!is_array($v)) return $raw;

        return self::encode($raw, $v, array_map(fn ($id) => self::shift($id, $ctx, 'macro_output'), $v));
    }

    /** address_notes.ledger: {macro_output id: "hash:delivered"}. */
    public static function ledger(mixed $raw, Context $ctx): mixed
    {
        $v = self::decode($raw);
        if (!is_array($v)) return $raw;
        $new = [];
        foreach ($v as $id => $entry) $new[self::isId($id) ? $ctx->id('macro_output', (int) $id) : $id] = $entry;

        return self::encode($raw, $v, $new);
    }

    /** order_encodes.forbeast: `row` is the macro_output id; `ref` stays (it is the ref Forbeast knows). */
    public static function forbeastRow(mixed $raw, Context $ctx): mixed
    {
        $v = self::decode($raw);
        if (!is_array($v) || !array_key_exists('row', $v)) return $raw;
        $new = $v;
        $new['row'] = self::shift($v['row'], $ctx, 'macro_output');

        return self::encode($raw, $v, $new);
    }

    /** chatblast_campaigns.step_messages: chatblast_messages ids (through the map). */
    public static function stepMessages(mixed $raw, Context $ctx): mixed
    {
        $v = self::decode($raw);
        if (!is_array($v)) return $raw;

        return self::encode($raw, $v, array_map(fn ($id) => self::shift($id, $ctx, 'chatblast_messages'), $v));
    }

    /** chat_messages.reactions: {user id: reaction}. */
    public static function reactionKeys(mixed $raw, Context $ctx): mixed
    {
        $v = self::decode($raw);
        if (!is_array($v) || array_is_list($v)) return $raw;
        $new = [];
        foreach ($v as $uid => $r) $new[self::isId($uid) ? $ctx->id('users', (int) $uid) : $uid] = $r;

        return self::encode($raw, $v, $new);
    }

    /** users.nav_pins: nav_links ids (through the map). */
    public static function navPins(mixed $raw, Context $ctx): mixed
    {
        $v = self::decode($raw);
        if (!is_array($v)) return $raw;

        return self::encode($raw, $v, array_map(fn ($id) => self::shift($id, $ctx, 'nav_links'), $v));
    }

    /** tasks / everyday_tasks.collaborators: a JSON list or a comma list; numeric entries are user ids, names stay. */
    public static function userIdList(mixed $raw, Context $ctx): mixed
    {
        $v = self::decode($raw);
        if (is_array($v)) return self::encode($raw, $v, array_map(fn ($id) => self::shift($id, $ctx, 'users'), $v));
        if (!is_string($raw) || !preg_match('/^\s*\d+(\s*,\s*\d+)*\s*$/', $raw)) return $raw;

        return implode(',', array_map(fn ($id) => (string) $ctx->id('users', (int) trim($id)), explode(',', $raw)));
    }

    /** astra_messages.attachments: a list of {id, ...}. */
    public static function astraAttachments(mixed $raw, Context $ctx): mixed
    {
        $v = self::decode($raw);
        if (!is_array($v)) return $raw;
        $new = array_map(function ($a) use ($ctx) {
            if (is_array($a) && array_key_exists('id', $a)) $a['id'] = self::shift($a['id'], $ctx, 'astra_attachments');

            return $a;
        }, $v);

        return self::encode($raw, $v, $new);
    }

    /** br_rounds.agent_ids. */
    public static function agentIds(mixed $raw, Context $ctx): mixed
    {
        $v = self::decode($raw);
        if (!is_array($v)) return $raw;

        return self::encode($raw, $v, array_map(fn ($id) => self::shift($id, $ctx, 'br_agents'), $v));
    }

    /** br_meetings.agents_snapshot: a list of Agent::snapshot() arrays (agent_id). */
    public static function agentsSnapshot(mixed $raw, Context $ctx): mixed
    {
        $v = self::decode($raw);
        if (!is_array($v)) return $raw;
        $new = array_map(function ($a) use ($ctx) {
            if (is_array($a) && array_key_exists('agent_id', $a)) $a['agent_id'] = self::shift($a['agent_id'], $ctx, 'br_agents');

            return $a;
        }, $v);

        return self::encode($raw, $v, $new);
    }

    /** jnt_batch_runs.filters: an `ids` list of macro_output ids, when the run was for chosen rows. */
    public static function jntFilters(mixed $raw, Context $ctx): mixed
    {
        $v = self::decode($raw);
        if (!is_array($v) || !is_array($v['ids'] ?? null)) return $raw;
        $new = $v;
        $new['ids'] = array_map(fn ($id) => self::shift($id, $ctx, 'macro_output'), $v['ids']);

        return self::encode($raw, $v, $new);
    }
}
