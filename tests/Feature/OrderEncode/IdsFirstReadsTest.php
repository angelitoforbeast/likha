<?php

namespace Tests\Feature\OrderEncode;

use App\Models\BotcakeChat;
use App\Models\OrderEncode;
use App\Services\Chatbot\LiveFeed;
use App\Services\OrderEncode\Conversation;
use App\Services\OrderEncode\Input;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Spec 335, S-335.3: Conversation::build() and base() and LiveFeed::amounts() get the ids first, then load the rows by id.
 * Each gives the same rows as the read before it (copied here), with and without the two indexes.
 */
class IdsFirstReadsTest extends UploadEncodeTestCase
{
    use ChecksIdsFirst;

    private function encode(array $attrs = []): int
    {
        return DB::table('order_encodes')->insertGetId($attrs + [
            'page' => self::PAGE, 'psid' => self::PSID, 'chat_id' => 13, 'flow_id' => 5, 'run_id' => bin2hex(random_bytes(4)), 'spreadsheet_id' => 'flow-node', 'tab' => 'All Orders',
            'mode' => 'live', 'status' => 'done', 'macro_output_id' => null, 'input' => '{}', 'outputs' => null, 'created_at' => '2026-10-23 09:00:00', 'updated_at' => '2026-10-23 09:00:00',
        ]);
    }

    private function cellOf(string $text): string
    {
        return json_encode(['row' => $this->withCxd('', [4 => $text]), 'fields' => ['input' => $text, 'cxd' => '']]);
    }

    private function asking(array $attrs, int $id): OrderEncode
    {
        $o = new OrderEncode($attrs + ['page' => self::PAGE, 'psid' => self::PSID, 'macro_output_id' => null, 'input' => []]);
        $o->id = $id;

        return $o;
    }

    private function read(string $method, OrderEncode $o): ?OrderEncode
    {
        return (new \ReflectionMethod(Conversation::class, $method))->invoke(app(Conversation::class), $o);
    }

    private function build(OrderEncode $o, string $text): string
    {
        return app(Conversation::class)->build($o, Input::fromRow($this->withCxd('', [4 => $text])))->get('input');
    }

    // ---- the reads before this change (only here) ------------------------------------------------------------------

    private function oldPrior(OrderEncode $o): ?OrderEncode
    {
        return OrderEncode::where('mode', 'live')->where('page', $o->page)->where('psid', $o->psid)->where('id', '<', $o->id)->orderByDesc('id')->first();
    }

    private function oldBase(OrderEncode $o): ?OrderEncode
    {
        return OrderEncode::where('macro_output_id', $o->macro_output_id)->where('id', '<', $o->id)->orderByDesc('id')->limit(20)->get()
            ->first(fn (OrderEncode $e) => isset($e->input['fields']));
    }

    private function oldEncodes(array $pages, string $from, array $psids): Collection
    {
        return DB::table('order_encodes as e')->leftJoin('macro_output as m', 'm.id', '=', 'e.macro_output_id')
            ->where('e.mode', 'live')->whereIn('e.page', $pages)->where('e.created_at', '>=', $from)
            ->whereIn('e.psid', $psids)
            ->orderBy('e.created_at')->orderBy('e.id')
            ->get(['e.page', 'e.psid', 'e.run_id', 'e.status', 'e.macro_output_id', 'e.created_at', 'e.input->not_accepted as not_accepted', 'm.COD as cod'])
            ->filter(fn ($e) => $e->not_accepted === null);
    }

    // ---- Conversation::build(): the customer's previous order ------------------------------------------------------

    public function test_S_335_3_1_the_previous_order_is_the_same_row_as_before(): void
    {
        $first = $this->encode(['input' => $this->cellOf('una')]);
        $second = $this->encode(['input' => '{"row": null}', 'run_id' => null, 'outputs' => '{"final":"x"}']); // no cells
        $empty = $this->encode(['psid' => 7010, 'input' => '{}', 'chat_id' => null, 'flow_id' => null, 'status' => 'failed']); // one row, no JSON fields
        $this->encode(['mode' => 'shadow', 'input' => $this->cellOf('shadow')]);
        $this->encode(['mode' => 'import', 'input' => $this->cellOf('import')]);
        $this->encode(['page' => 'Page Dos', 'input' => $this->cellOf('ibang page')]);
        $this->encode(['psid' => 7002, 'input' => $this->cellOf('ibang customer')]);
        $this->encode(['psid' => null, 'input' => $this->cellOf('walang customer')]);
        $gone = $this->encode(['input' => $this->cellOf('binura')]);
        DB::table('order_encodes')->where('id', $gone)->delete();

        $asks = [
            'several' => [[], 1000, $second], 'an older one' => [[], $second, $first], 'none before it' => [[], $first, null],
            'one row' => [['psid' => 7010], 1000, $empty], 'another page' => [['psid' => 7010, 'page' => 'Page Dos'], 1000, null], 'no customer row' => [['psid' => 7999], 1000, null],
        ];
        $this->withoutAndWithIndexes(function (string $how) use ($asks) {
            foreach ($asks as $what => [$attrs, $id, $expected]) {
                $o = $this->asking($attrs, $id);
                $old = $this->oldPrior($o);
                $new = $this->read('prior', $o);
                $this->assertSame($expected, $old?->id, "$what, $how");
                $this->assertSame($old?->getAttributes(), $new?->getAttributes(), "$what, $how: the same row and columns");
                $this->assertSame($old?->toArray(), $new?->toArray(), "$what, $how");
            }
        });
    }

    public function test_S_335_3_1_build_sorts_only_ids_and_loads_one_row(): void
    {
        $this->encode(['input' => $this->cellOf('luma')]);
        $this->encode(['input' => $this->cellOf('una')]);

        $this->withoutAndWithIndexes(function (string $how) {
            [$text, $selects] = $this->selects(fn () => $this->build($this->asking([], 1000), "una\nikalawa"));
            $this->assertSame('ikalawa', $text, $how);
            $this->assertIdsFirst($selects, 1, 1, $how);

            [$text, $selects] = $this->selects(fn () => $this->build($this->asking(['psid' => 7999], 1000), "una\nikalawa"));
            $this->assertSame("una\nikalawa", $text, $how);
            $this->assertIdsFirst($selects, 1, 0, "no previous order, $how");
        });
    }

    public function test_S_335_3_1_a_previous_order_deleted_between_the_steps_is_no_previous_order(): void
    {
        $this->encode(['input' => $this->cellOf('una')]);
        $this->deleteAfterIds($this->encode(['input' => $this->cellOf("una\nikalawa")]));

        $this->assertSame("una\nikalawa\nikatlo", $this->build($this->asking([], 1000), "una\nikalawa\nikatlo"));
    }

    // ---- Conversation::base(): the last encode of the linked row with a conversation -------------------------------

    /** Macro row $macro gets $count encodes (modes in turn); only the $n-th newest has fields, the others none or null. */
    private function encodesOf(int $macro, int $count, ?int $n): ?int
    {
        $found = null;
        for ($i = $count; $i >= 1; $i--) {
            $id = $this->encode(['macro_output_id' => $macro, 'mode' => ['live', 'shadow', 'import'][$i % 3], 'psid' => $i % 2 ? self::PSID : null,
                'input' => $i === $n ? $this->cellOf("ika-$n") : ['{}', '{"fields": null}', '{"row": []}'][$i % 3]]);
            if ($i === $n) $found = $id;
        }

        return $found;
    }

    public function test_S_335_3_2_the_base_is_the_same_row_as_before_in_the_same_order_and_limit(): void
    {
        $asks = [];
        // [encodes, the newest one with fields, found?]: the first, second and last chunk, and past the 20 that are read.
        foreach ([[1, 1, true], [1, null, false], [5, 5, true], [6, 6, true], [12, 7, true], [25, 20, true], [25, 21, false], [25, null, false]] as $i => [$count, $n, $found]) {
            $id = $this->encodesOf(800 + $i, $count, $n);
            $asks["$count encodes, number $n"] = [800 + $i, 1000, $found ? $id : null];
        }
        // Several with fields: the newest one before the asking row.
        $a = $this->encode(['macro_output_id' => 900, 'input' => $this->cellOf('a')]);
        $b = $this->encode(['macro_output_id' => 900, 'input' => $this->cellOf('b'), 'mode' => 'import']);
        $this->encode(['macro_output_id' => 901, 'input' => $this->cellOf('other row')]);
        $noRow = $this->encode(['macro_output_id' => null, 'input' => $this->cellOf('no macro row')]);
        $asks += ['several' => [900, 1000, $b], 'before the newest' => [900, $b, $a], 'before all' => [900, $a, null], 'no encode' => [999, 1000, null], 'no macro row' => [null, 1000, $noRow]];

        $this->withoutAndWithIndexes(function (string $how) use ($asks) {
            foreach ($asks as $what => [$macro, $id, $expected]) {
                $o = $this->asking(['macro_output_id' => $macro], $id);
                $old = $this->oldBase($o);
                [$new, $selects] = $this->selects(fn () => $this->read('base', $o));
                $this->assertSame($expected, $old?->id, "$what, $how");
                $this->assertSame($old?->getAttributes(), $new?->getAttributes(), "$what, $how: the same row and columns");
                $this->assertSame($old?->toArray(), $new?->toArray(), "$what, $how");
                $this->assertLessThanOrEqual(5, count($selects), "$what, $how: the ids and at most four chunks");
            }
        });
    }

    public function test_S_335_3_2_base_sorts_only_ids_and_loads_at_most_five_rows_at_a_time(): void
    {
        $this->encodesOf(801, 25, 1);
        $this->encodesOf(802, 25, 7);
        $this->encodesOf(803, 25, null);

        $this->withoutAndWithIndexes(function (string $how) {
            // The number of chunks: found in the first, in the second, and nothing in all 20.
            foreach ([801 => 1, 802 => 2, 803 => 4, 999 => 0] as $macro => $loads) {
                [, $selects] = $this->selects(fn () => $this->read('base', $this->asking(['macro_output_id' => $macro], 1000)));
                $this->assertIdsFirst($selects, 1, $loads, "row $macro, $how");
                foreach ($selects as $q) if (preg_match('/ in \(([^)]*)\)/', $q, $m)) $this->assertLessThanOrEqual(5, count(explode(',', $m[1])), $q);
            }
        });
    }

    public function test_S_335_3_2_build_joins_the_linked_row_and_a_base_deleted_between_the_steps_is_passed_over(): void
    {
        $old = $this->encode(['psid' => 7002, 'macro_output_id' => 900, 'input' => $this->cellOf('luma')]);
        $new = $this->encode(['psid' => 7002, 'macro_output_id' => 900, 'input' => $this->cellOf('bago')]);
        $o = $this->asking(['macro_output_id' => 900, 'input' => ['linked' => true]], 1000);
        $this->assertSame("bago\nsagot", $this->build($o, 'sagot'));

        $base = $this->asking(['macro_output_id' => 900], 1000);
        $this->deleteAfterIds($new);
        $this->assertSame($old, $this->read('base', $base)?->id);
    }

    // ---- LiveFeed::amounts(): the encodes of the customers with an order --------------------------------------------

    private function liveRows(): void
    {
        $macro = DB::table('macro_output')->insertGetId(['PAGE' => self::PAGE, 'COD' => '1,149', 'botcake_psid' => '7001']);
        $blank = DB::table('macro_output')->insertGetId(['PAGE' => self::PAGE, 'COD' => null, 'botcake_psid' => '7001']);
        // Not in id order by time, ties at 10:00:00 among two customers and pages, no macro row, a macro row that is gone, and a blank COD.
        foreach ([['11:00:00', 7001, $macro], ['10:00:00', 7002, $blank], ['10:00:00', 7001, null], ['10:00:00', 7002, 99999], ['09:30:00', 7001, $macro], ['10:00:00', 7001, $macro]] as $i => [$at, $psid, $m]) {
            $this->encode(['psid' => $psid, 'macro_output_id' => $m, 'run_id' => "run$i", 'page' => $i === 3 ? 'Page Dos' : self::PAGE, 'status' => $i % 2 ? 'done' : 'uploaded',
                'created_at' => "2026-10-23 $at", 'input' => ['{}', '{"not_accepted": null}', '{"fields": {}}'][$i % 3]]);
        }
        $this->encode(['input' => '{"not_accepted": 99}', 'created_at' => '2026-10-23 10:00:00']);
        $this->encode(['mode' => 'shadow', 'created_at' => '2026-10-23 10:00:00']);
        $this->encode(['page' => 'Page Tres', 'created_at' => '2026-10-23 10:00:00']);
        $this->encode(['psid' => 7009, 'created_at' => '2026-10-23 10:00:00']);
        $this->encode(['psid' => null, 'created_at' => '2026-10-23 10:00:00']);
        $this->encode(['created_at' => null]);
        $this->encode(['created_at' => '2026-10-23 08:59:59']);
    }

    /** LiveFeed::encodes(), each row as an array without the id, which the old read did not give. */
    private function encodes(array $pages, string $from, array $psids): array
    {
        $rows = (new \ReflectionMethod(LiveFeed::class, 'encodes'))->invoke(app(LiveFeed::class), $pages, $from, $psids);

        return $rows->map(fn ($e) => array_diff_key((array) $e, ['id' => 1]))->values()->all();
    }

    private function amounts(array $orders): array
    {
        Cache::put(BotcakeChat::PAGE_MAP_CACHE, ['1001' => self::PAGE, '1002' => 'Page Dos']);

        return (new \ReflectionMethod(LiveFeed::class, 'amounts'))->invoke(app(LiveFeed::class), $orders);
    }

    public function test_S_335_3_3_the_live_feed_reads_the_same_rows_in_the_same_order(): void
    {
        $this->liveRows();
        $asks = [
            'two customers, two pages' => [[self::PAGE, 'Page Dos'], '2026-10-23 09:00:00', [7001, 7002], 6], 'one page' => [[self::PAGE], '2026-10-23 09:00:00', [7001, 7002], 5],
            'one customer' => [[self::PAGE, 'Page Dos'], '2026-10-23 10:00:00', [7002], 2], 'one row' => [[self::PAGE], '2026-10-23 10:30:00', [7001], 1],
            'none' => [[self::PAGE], '2026-10-24 00:00:00', [7001], 0], 'no such customer' => [[self::PAGE], '2026-10-23 00:00:00', [7999], 0],
        ];
        $this->withoutAndWithIndexes(function (string $how) use ($asks) {
            foreach ($asks as $what => [$pages, $from, $psids, $count]) {
                $old = $this->oldEncodes($pages, $from, $psids)->map(fn ($e) => (array) $e)->values()->all();
                $this->assertCount($count, $old, "$what, $how");
                $this->assertSame($old, $this->encodes($pages, $from, $psids), "$what, $how");
            }
        });
    }

    public function test_S_335_3_3_amounts_sorts_only_ids_and_loads_at_most_500_rows_at_a_time(): void
    {
        $macro = DB::table('macro_output')->insertGetId(['PAGE' => self::PAGE, 'COD' => '1149', 'botcake_psid' => '7001']);
        $order = fn (int $psid) => ['page_id' => '1001', 'psid' => (string) $psid, 'at' => '2026-10-23 10:00:00', 'run' => "run$psid"];
        foreach ([[7001, 3], [7002, 1101]] as [$psid, $count]) {
            for ($i = 0; $i < $count; $i++) $this->encode(['psid' => $psid, 'run_id' => $i === $count - 1 ? "run$psid" : "other$i", 'macro_output_id' => $macro, 'created_at' => sprintf('2026-10-23 10:%02d:00', $i % 7)]);
        }

        $this->withoutAndWithIndexes(function (string $how) use ($order) {
            foreach ([[[1 => $order(7001)], 1], [[1 => $order(7001), 2 => $order(7002)], 3], [[3 => $order(7999)], 0]] as [$orders, $loads]) {
                [$amounts, $selects] = $this->selects(fn () => $this->amounts($orders));
                $this->assertSame(array_map(fn ($o) => $o['psid'] === '7999' ? null : 1149, $orders), $amounts, $how);
                $this->assertIdsFirst($selects, 1, $loads, "$loads chunks, $how");
            }
            $old = $this->oldEncodes([self::PAGE], '2026-10-23 09:50:00', [7001, 7002])->map(fn ($e) => (array) $e)->values()->all();
            $this->assertSame($old, $this->encodes([self::PAGE], '2026-10-23 09:50:00', [7001, 7002]), "1,104 rows with ties, $how");
        });
    }

    public function test_S_335_3_3_a_row_deleted_between_the_steps_is_left_out(): void
    {
        $this->liveRows();
        $tie = (int) DB::table('order_encodes')->where('run_id', 'run2')->value('id');
        $expected = array_values(array_filter($this->encodes([self::PAGE], '2026-10-23 09:00:00', [7001, 7002]), fn ($e) => $e['run_id'] !== 'run2'));
        $this->assertCount(4, $expected);

        $this->deleteAfterIds($tie);
        $this->assertSame($expected, $this->encodes([self::PAGE], '2026-10-23 09:00:00', [7001, 7002]));
    }
}
