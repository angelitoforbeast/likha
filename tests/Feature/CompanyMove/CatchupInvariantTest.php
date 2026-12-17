<?php

namespace Tests\Feature\CompanyMove;

use App\Support\CompanyMove\Catalog;
use App\Support\CompanyMove\Compare;
use App\Support\CompanyMove\Context;
use App\Support\CompanyMove\Phases;
use Illuminate\Support\Facades\Artisan;

/**
 * Spec 372 (372l, 372m): after setup, recent and history, a catchup with no change on the source writes nothing on any
 * table, and --verify finds no difference. The fixture has a row in every Catalog table with a json, rows, enc or differ
 * option (the values a move rewrites). MySQL hands a json-typed column back in its own form (`[8, 49]`, `{"a": 1}`, its
 * own key order) while a remap writes compact JSON: the json-typed columns (read from the migrations) of both sides are
 * put in that form, as a MySQL server stores them.
 */
class CatchupInvariantTest extends MoveTestCase
{
    private const O = self::OFFSET;

    /** The fixture rows' source id. */
    private const ID = 5000;

    /** One sample per JsonRemaps method, holding ids of the fixture rows and an empty object. */
    private const SAMPLES = [
        'navPins' => '[3, 900]',
        'flowGraph' => '{"nodes": [{"id": "n1", "type": "sequence", "sequence_id": 5000, "data": {}}], "edges": []}',
        'stepMessages' => '[5000]',
        'astraAttachments' => '[{"id": 5000, "meta": {}}]',
        'agentsSnapshot' => '[{"agent_id": 5000, "handle": "fx-agent"}]',
        'agentIds' => '[5000]',
        'bookingServiceIds' => '[5000]',
        'reactionKeys' => '{"5000": "like"}',
        'userIdList' => '[1, 5000]',
        'forbeastRow' => '{"ref": "LK-5000", "row": 5000, "meta": {}, "tries": 1}',
        'jntFilters' => '{"ids": [5000], "opts": {}}',
        'eventDetail' => '{"flow_id": 5000, "row": 5000, "meta": {}}',
        'orderIds' => '[5000]',
        'ledger' => '{"5000": "h:1"}',
    ];

    /** Values a generic one would not fit (a rewrite reads them, or a filter would leave the row out). */
    private const VALUES = [
        'chat_conversations' => ['direct_key' => '1:5000'],
        'jnt_track_sync_runs' => ['kind' => 'auto'],
        'botcake_messages' => ['dedupe_key' => 'broadcast:5000:111:p1'],
        'page_settings' => ['page_name' => 'Likha Shop', 'provider' => 'chatbot', 'key' => 'flow_id', 'value' => '5000'],
        'br_agents' => ['handle' => 'fx-agent'],
        'br_groups' => ['is_default' => 1],
        'br_credentials' => ['agent_id' => 5000],
        'chatbot_events' => ['page_id' => '111'],
    ];

    /** @return array<string, array<int, string>> the json-typed columns per table, from the migrations */
    private static function jsonTyped(): array
    {
        $out = [];
        foreach (glob(base_path('database/migrations/*.php')) as $file) {
            $php = (string) file_get_contents($file);
            preg_match_all("/Schema::(?:create|table)\\(\\s*'(\\w+)'/", $php, $tables, PREG_OFFSET_CAPTURE);
            foreach ($tables[1] as $i => [$table, $at]) {
                $end = $tables[0][$i + 1][1] ?? strlen($php);
                preg_match_all("/->jsonb?\\(\\s*'(\\w+)'/", substr($php, $at, $end - $at), $cols);
                foreach ($cols[1] as $c) $out[$table][$c] = $c;
            }
        }

        return array_map('array_values', $out);
    }

    /** MySQL's JSON text: ", " between items, ": " after keys, no other spaces. */
    private static function mysqlJson(string $compact): string
    {
        $out = '';
        $in = false;
        for ($i = 0, $n = strlen($compact); $i < $n; $i++) {
            $c = $compact[$i];
            $out .= $c;
            if ($in) {
                if ($c === '\\') $out .= $compact[++$i];
                elseif ($c === '"') $in = false;
            } elseif ($c === '"') {
                $in = true;
            } elseif ($c === ',' || $c === ':') {
                $out .= ' ';
            }
        }

        return $out;
    }

    /** Every json-typed column of both databases in MySQL's form (objects keep being objects). */
    private function asMysqlStores(): int
    {
        $n = 0;
        foreach ([$this->src(), $this->tgt()] as $db) {
            foreach (self::jsonTyped() as $table => $cols) {
                if (!$db->getSchemaBuilder()->hasTable($table) || ($pk = Catalog::pk($table)) === null) continue;
                $cols = array_values(array_intersect($cols, array_column($db->getSchemaBuilder()->getColumns($table), 'name')));
                if ($cols === []) continue;
                foreach ($db->table($table)->get([$pk, ...$cols]) as $row) {
                    $set = [];
                    foreach ($cols as $col) {
                        $v = $row->{$col};
                        if (!is_string($v) || ($d = json_decode($v)) === null) continue;
                        $m = self::mysqlJson(json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                        if ($m !== $v) $set[$col] = $m;
                    }
                    if ($set !== []) {
                        $db->table($table)->where($pk, $row->{$pk})->update($set);
                        $n++;
                    }
                }
            }
        }

        return $n;
    }

    /** @return array<string, array> the tables a move rewrites values of => their Catalog entry */
    private static function rewritten(): array
    {
        return array_filter(Catalog::tables(), fn ($e) => array_intersect(array_keys($e[3] ?? []), ['json', 'rows', 'enc', 'differ']) !== []);
    }

    /** One source row of $table with id ID: the values above, a sample per remap, and a value for every required column. */
    private function fixture(string $table, array $entry): void
    {
        [, , $ids, $o] = $entry;
        $db = $this->src();
        $row = ['id' => self::ID] + (self::VALUES[$table] ?? []);
        foreach ($o['json'] ?? [] as $col => $fn) $row[$col] ??= self::SAMPLES[$fn];
        foreach ($o['enc'] ?? [] as $col) $row[$col] ??= $this->sourceEncrypt("secret $table.$col");
        foreach ($ids as $col => $ref) $row[$col] ??= $ref === 'users' ? 1 : self::ID;
        foreach ($db->getSchemaBuilder()->getColumns($table) as $c) {
            $name = $c['name'];
            if (array_key_exists($name, $row)) continue;
            if (in_array($name, ['created_at', 'updated_at'], true)) {
                $row[$name] = now()->subDay()->toDateTimeString();
                continue;
            }
            if (in_array(strtolower($name), ['page', 'page_name'], true)) {
                $row[$name] = 'Likha Shop';
                continue;
            }
            if ($c['nullable'] || $c['default'] !== null || !empty($c['auto_increment'])) continue;
            $type = strtolower((string) $c['type_name']);
            $row[$name] = match (true) {
                str_contains($type, 'int') => 1,
                str_contains($type, 'real') || str_contains($type, 'float') || str_contains($type, 'double') || str_contains($type, 'numeric') || str_contains($type, 'decimal') => 1.5,
                str_contains($type, 'date') || str_contains($type, 'time') => now()->subDay()->toDateTimeString(),
                in_array($name, self::jsonTyped()[$table] ?? [], true) => '{"k": 1}',
                default => "fx $table $name",
            };
        }
        $db->table($table)->insert($row);
    }

    private function run_(array $args): array
    {
        $code = Artisan::call('company:move', ['--from' => 'likha', '--target-is-copy' => true] + $args);

        return [$code, str_replace("\r", '', Artisan::output())];
    }

    public function test_after_the_copy_a_catchup_with_no_source_change_writes_nothing_on_any_table(): void
    {
        $this->src()->statement('PRAGMA foreign_keys = OFF');
        $this->tgt()->statement('PRAGMA foreign_keys = OFF');
        // a nav link whose id differs on the two servers (the rehearsal: chatbot 63 -> 49, ads_daily_output 68 -> 52)
        $this->src()->table('nav_links')->insert(['id' => 900, 'key' => 'probe_link', 'label' => 'Probe', 'route_url' => '/probe']);
        $this->tgt()->table('nav_links')->insert(['id' => 800, 'key' => 'probe_link', 'label' => 'Probe', 'route_url' => '/probe']);
        $this->user($this->src(), 1, 'one@likha.test');
        $this->user($this->src(), self::ID, 'fx@likha.test', ['nav_pins' => self::SAMPLES['navPins'], 'password_plain' => $this->sourceEncrypt('pw')]);
        $this->page($this->src(), 'Likha Shop', 'botcake', 'page_id', '111');
        $this->src()->table('macro_output')->insert(['id' => self::ID, 'PAGE' => 'Likha Shop', 'FULL NAME' => 'Buyer',
            'created_at' => now()->subDay()->toDateTimeString(), 'updated_at' => now()->subDay()->toDateTimeString()]);
        $tables = self::rewritten();
        foreach ($tables as $table => $entry) if ($table !== 'users') $this->fixture($table, $entry);
        foreach (array_keys($tables) as $table) $this->assertSame(1, $this->src()->table($table)->where('id', self::ID)->count(), "fixture $table");

        foreach (['setup', 'recent', 'history'] as $phase) {
            [$code, $out] = $this->run_(['--phase' => $phase]);
            $this->assertSame(0, $code, "$phase: $out");
        }
        $ctx = new Context('likha');
        foreach (array_keys($tables) as $table) {
            $this->assertSame(1, $this->tgt()->table($table)->where('id', $ctx->id($table, self::ID))->count(), "$table: the fixture row is moved");
        }
        $this->assertSame([3, 800], json_decode((string) $this->tgt()->table('users')->where('id', self::O + self::ID)->value('nav_pins'), true));
        $this->assertGreaterThan(0, $this->asMysqlStores());

        [$code, $out] = $this->run_(['--phase' => 'catchup']);
        $this->assertSame(0, $code, $out);
        $lines = array_values(array_filter(explode("\n", $out), fn ($l) => preg_match('/^\S+\s+inserted /', $l)));
        $this->assertCount(count(array_filter(Phases::all(), fn ($t) => in_array($t, Phases::setup(), true) || isset(Phases::RECENT[$t]))), $lines);
        foreach ($lines as $l) $this->assertMatchesRegularExpression('/^\S+\s+inserted 0, updated 0, deleted 0,/', $l);

        [$code, $out] = $this->run_(['--verify' => true]);
        $this->assertSame(0, $code, $out);
        $this->assertStringNotContainsString('DIFF', $out);
        // F6: a remap writes {} back as {} (as an array it would be [])
        $this->assertSame('{"ref": "LK-' . self::ID . '", "row": ' . (self::O + self::ID) . ', "meta": {}, "tries": 1}',
            $this->tgt()->table('order_encodes')->where('id', self::O + self::ID)->value('forbeast'), 'a remap keeps {} an object');
    }

    public function test_json_values_compare_by_content_objects_and_lists_apart_and_other_text_by_bytes(): void
    {
        $ctx = new Context('likha');
        // a JSON column (a remap's column): MySQL's form equals the compact one; key order inside an object does not count
        $this->assertSame([], Compare::rows($ctx, 'users', ['nav_pins' => '[8,49,9]'], ['nav_pins' => '[8, 49, 9]']));
        $this->assertSame([], Compare::rows($ctx, 'order_encodes', ['forbeast' => '{"row":5,"ref":"a","m":{"b":1,"a":{}}}'], ['forbeast' => '{"m": {"a": {}, "b": 1}, "ref": "a", "row": 5}']));
        $this->assertSame(['nav_pins'], Compare::rows($ctx, 'users', ['nav_pins' => '[8,49,9]'], ['nav_pins' => '[8, 9, 49]']), 'a list keeps its order');
        $this->assertSame(['forbeast'], Compare::rows($ctx, 'order_encodes', ['forbeast' => '{"row":5}'], ['forbeast' => '{"row": 6}']));
        // F6: {} is not [], 1 is not "1", 1 is not 1.0, and no number-as-text shortcut
        $this->assertSame(['forbeast'], Compare::rows($ctx, 'order_encodes', ['forbeast' => '{"m":{}}'], ['forbeast' => '{"m": []}']));
        $this->assertSame(['forbeast'], Compare::rows($ctx, 'order_encodes', ['forbeast' => '{"row":5}'], ['forbeast' => '{"row": "5"}']));
        $this->assertSame(['forbeast'], Compare::rows($ctx, 'order_encodes', ['forbeast' => '1'], ['forbeast' => '1.0']));
        $this->assertSame(['forbeast'], Compare::rows($ctx, 'order_encodes', ['forbeast' => null], ['forbeast' => '']));
        // not a JSON column: text compares byte for byte
        $this->assertSame(['name'], Compare::rows($ctx, 'users', ['name' => '[1,2]'], ['name' => '[1, 2]']));
    }
}
