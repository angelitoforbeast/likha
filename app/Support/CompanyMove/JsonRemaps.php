<?php

namespace App\Support\CompanyMove;

/**
 * Spec 372 (plan 3.2): ids stored inside a column's value. Each method takes the raw column value and returns the raw
 * value to write; a value it does not recognise is returned unchanged, and a value that did not change is returned
 * byte for byte (no re-encoding).
 *
 * Decoded JSON objects become arrays, except an empty object and one whose keys are 0, 1, 2…: those stay objects
 * (stdClass), so a value written back keeps `{}` as `{}` (372m F6). The walkers go into both (372n N5: `each()`).
 */
class JsonRemaps
{
    /** chatbot_events.detail: the keys that hold one of our ids (ChatbotEvents::store/write and the flow runners). */
    public const EVENT_KEYS = [
        'flow' => 'chatbot_flows', 'flow_id' => 'chatbot_flows', 'sequence_id' => 'chatbot_sequences', 'reply_id' => 'chatbot_replies',
        'chat_id' => 'botcake_chats', 'row' => 'macro_output', 'macro_output_id' => 'macro_output', 'flow_version_id' => 'chatbot_flow_versions',
        'setting_id' => 'page_settings', 'campaign_id' => 'chatblast_campaigns', 'user_id' => 'users', 'message_id' => 'botcake_messages',
    ];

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

    /** An array or an object kept as one. */
    private static function container(mixed $v): bool
    {
        return is_array($v) || $v instanceof \stdClass;
    }

    /** $fn($value, $key) over an array's items or an object's members; the container keeps its kind. */
    private static function each(mixed $v, \Closure $fn): mixed
    {
        if ($v instanceof \stdClass) {
            $o = new \stdClass();
            foreach (get_object_vars($v) as $k => $x) $o->{$k} = $fn($x, $k);

            return $o;
        }
        if (!is_array($v)) return $v;
        $out = [];
        foreach ($v as $k => $x) $out[$k] = $fn($x, $k);

        return $out;
    }

    /** Unchanged: the raw value byte for byte; else compact JSON. */
    private static function encode(mixed $raw, mixed $old, mixed $new): mixed
    {
        $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
        $enc = json_encode($new, $flags);

        return $enc === json_encode($old, $flags) ? $raw : $enc;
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

    /** Each item of a list (or of an object keyed 0, 1, 2…) is an id of $table. */
    private static function idList(mixed $raw, Context $ctx, string $table): mixed
    {
        $v = self::decode($raw);
        if (!self::container($v)) return $raw;

        return self::encode($raw, $v, self::each($v, fn ($id) => self::shift($id, $ctx, $table)));
    }

    /** Flow graphs: every `sequence_id` above 0 (sequence nodes; 0 = all sequences). */
    public static function flowGraph(mixed $raw, Context $ctx): mixed
    {
        $v = self::decode($raw);
        if (!self::container($v)) return $raw;
        $walk = function ($node) use (&$walk, $ctx) {
            if (!self::container($node)) return $node;

            return self::each($node, fn ($child, $k) => $k === 'sequence_id' ? self::shift($child, $ctx, 'chatbot_sequences') : $walk($child));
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
        return self::idList($raw, $ctx, 'macro_output');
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
        return self::idList($raw, $ctx, 'chatblast_messages');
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
        return self::idList($raw, $ctx, 'nav_links');
    }

    /** tasks / everyday_tasks.collaborators: a JSON list or a comma list; numeric entries are user ids, names stay. */
    public static function userIdList(mixed $raw, Context $ctx): mixed
    {
        $v = self::decode($raw);
        if (self::container($v)) return self::encode($raw, $v, self::each($v, fn ($id) => self::shift($id, $ctx, 'users')));
        if (!is_string($raw) || !preg_match('/^\s*\d+(\s*,\s*\d+)*\s*$/', $raw)) return $raw;

        return implode(',', array_map(fn ($id) => (string) $ctx->id('users', (int) trim($id)), explode(',', $raw)));
    }

    /** astra_messages.attachments: a list of {id, ...}. */
    public static function astraAttachments(mixed $raw, Context $ctx): mixed
    {
        return self::listOf($raw, $ctx, 'id', 'astra_attachments');
    }

    /** booking_staff.services (spec 412): a list of booking_services ids. */
    public static function bookingServiceIds(mixed $raw, Context $ctx): mixed
    {
        return self::idList($raw, $ctx, 'booking_services');
    }

    /** br_rounds.agent_ids. */
    public static function agentIds(mixed $raw, Context $ctx): mixed
    {
        return self::idList($raw, $ctx, 'br_agents');
    }

    /** br_meetings.agents_snapshot: a list of Agent::snapshot() arrays (agent_id). */
    public static function agentsSnapshot(mixed $raw, Context $ctx): mixed
    {
        return self::listOf($raw, $ctx, 'agent_id', 'br_agents');
    }

    /** A list (or an object keyed 0, 1, 2…) of objects whose $key is an id of $table. */
    private static function listOf(mixed $raw, Context $ctx, string $key, string $table): mixed
    {
        $v = self::decode($raw);
        if (!self::container($v)) return $raw;

        return self::encode($raw, $v, self::each($v, function ($a) use ($ctx, $key, $table) {
            if (is_array($a) && array_key_exists($key, $a)) $a[$key] = self::shift($a[$key], $ctx, $table);

            return $a;
        }));
    }

    /** jnt_batch_runs.filters: an `ids` list of macro_output ids, when the run was for chosen rows. */
    public static function jntFilters(mixed $raw, Context $ctx): mixed
    {
        $v = self::decode($raw);
        if (!is_array($v) || !self::container($v['ids'] ?? null)) return $raw;
        $new = $v;
        $new['ids'] = self::each($v['ids'], fn ($id) => self::shift($id, $ctx, 'macro_output'));

        return self::encode($raw, $v, $new);
    }
}
