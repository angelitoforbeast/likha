<?php

namespace Tests\Feature\CompanyMove;

use App\Support\CompanyMove\Catalog;
use App\Support\CompanyMove\Compare;
use App\Support\CompanyMove\Context;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * Spec 372 rehearsal at 9b63b33c (372l): setup and recent, then a catchup with no change on the source, writes nothing
 * on any table, and --verify finds no difference. MySQL hands a JSON column back in its own form (`[8, 49]`, `{"a": 1}`)
 * while a remap writes compact JSON (`[8,49]`): both sides' JSON values are put in MySQL's form here, as a MySQL
 * server stores them.
 */
class CatchupInvariantTest extends MoveTestCase
{
    private const O = self::OFFSET;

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

    /** Every JSON array or object value of both databases, in MySQL's form. */
    private function asMysqlStores(): void
    {
        foreach ([$this->src(), $this->tgt()] as $db) {
            foreach (array_keys(Catalog::tables()) as $table) {
                if (!$db->getSchemaBuilder()->hasTable($table) || ($pk = Catalog::pk($table)) === null) continue;
                foreach ($db->table($table)->get() as $row) {
                    $set = [];
                    foreach ((array) $row as $col => $v) {
                        if (!is_string($v) || !in_array($v[0] ?? '', ['[', '{'], true) || !is_array($d = json_decode($v, true))) continue;
                        $m = self::mysqlJson(json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                        if ($m !== $v) $set[$col] = $m;
                    }
                    if ($set !== []) $db->table($table)->where($pk, $row->{$pk})->update($set);
                }
            }
        }
    }

    private function run_(array $args): array
    {
        $code = Artisan::call('company:move', ['--from' => 'likha', '--target-is-copy' => true] + $args);

        return [$code, str_replace("\r", '', Artisan::output())];
    }

    public function test_recent_then_catchup_with_no_source_change_writes_nothing_on_any_table(): void
    {
        // a nav link whose id differs on the two servers (the rehearsal: chatbot 63 -> 49, ads_daily_output 68 -> 52)
        $this->src()->table('nav_links')->insert(['id' => 900, 'key' => 'probe_link', 'label' => 'Probe', 'route_url' => '/probe']);
        $this->tgt()->table('nav_links')->insert(['id' => 800, 'key' => 'probe_link', 'label' => 'Probe', 'route_url' => '/probe']);
        $this->user($this->src(), 1, 'one@likha.test', ['nav_pins' => json_encode([3, 900, 4])]);
        $this->user($this->src(), 2, 'two@likha.test', ['nav_pins' => json_encode([3, 4])]);
        $this->page($this->src(), 'Likha Shop', 'botcake', 'page_id', '111');
        foreach (range(1, 6) as $id) {
            $this->src()->table('macro_output')->insert(['id' => $id, 'PAGE' => 'Likha Shop', 'FULL NAME' => 'Buyer ' . $id,
                'created_at' => now()->subDays(2)->toDateTimeString(), 'updated_at' => now()->subDays(2)->toDateTimeString()]);
            $this->src()->table('order_encodes')->insert(['id' => $id, 'page' => 'Likha Shop', 'spreadsheet_id' => 's', 'tab' => 't', 'row_number' => $id,
                'mode' => 'live', 'status' => 'done', 'input' => json_encode(['name' => 'Buyer ' . $id, 'price' => 1.5]),
                'outputs' => json_encode(['final' => 'x', 'proceed' => true]), 'macro_output_id' => $id,
                'forbeast' => json_encode(['ref' => 'LK-' . $id, 'row' => $id, 'stage' => 'sent', 'tries' => 1]),
                'created_at' => now()->subDays(2)->toDateTimeString(), 'updated_at' => now()->subDays(2)->toDateTimeString()]);
        }
        foreach (['setup', 'recent'] as $phase) $this->assertSame(0, $this->run_(['--phase' => $phase])[0], $phase);
        $this->assertSame([3, 800, 4], json_decode((string) $this->tgt()->table('users')->where('id', self::O + 1)->value('nav_pins'), true));
        $this->assertSame(self::O + 2, json_decode((string) $this->tgt()->table('order_encodes')->where('id', self::O + 2)->value('forbeast'), true)['row']);
        $this->asMysqlStores();

        [$code, $out] = $this->run_(['--phase' => 'catchup']);
        $this->assertSame(0, $code, $out);
        $lines = array_filter(explode("\n", $out), fn ($l) => preg_match('/^\S+\s+inserted /', $l));
        $this->assertNotEmpty($lines);
        foreach ($lines as $l) {
            $this->assertMatchesRegularExpression('/^\S+\s+inserted 0, updated 0, deleted 0,/', $l);
        }
        foreach (['users', 'order_encodes', 'macro_output', 'page_settings'] as $t) $this->assertMatchesRegularExpression("/^$t\s+inserted 0, updated 0, deleted 0,/m", $out);

        [$code, $out] = $this->run_(['--verify' => true]);
        $this->assertSame(0, $code, $out);
        $this->assertStringNotContainsString('DIFF', $out);
    }

    public function test_json_values_compare_by_content_and_other_text_by_bytes(): void
    {
        $ctx = new Context('likha');
        // a JSON column (a remap's column): MySQL's form equals the compact one; key order inside an object does not count
        $this->assertSame([], Compare::rows($ctx, 'users', ['nav_pins' => '[8,49,9]'], ['nav_pins' => '[8, 49, 9]']));
        $this->assertSame([], Compare::rows($ctx, 'order_encodes', ['forbeast' => '{"row":5,"ref":"a"}'], ['forbeast' => '{"ref": "a", "row": 5}']));
        $this->assertSame(['nav_pins'], Compare::rows($ctx, 'users', ['nav_pins' => '[8,49,9]'], ['nav_pins' => '[8, 9, 49]']), 'a list keeps its order');
        $this->assertSame(['forbeast'], Compare::rows($ctx, 'order_encodes', ['forbeast' => '{"row":5}'], ['forbeast' => '{"row": 6}']));
        // not a JSON column: text compares byte for byte
        $this->assertSame(['name'], Compare::rows($ctx, 'users', ['name' => '[1,2]'], ['name' => '[1, 2]']));
    }
}
