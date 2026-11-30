<?php

namespace Tests\Feature\OrderEncode;

use App\Http\Controllers\OrderEncodeFinalController;
use App\Models\MacroOutput;
use App\Models\OrderEncode;
use App\Services\OrderEncode\FinalComparer;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * Spec 335, S-335.3: the final report (/order-encode/final) and order-encode:compare-final get the ids first, then load the
 * rows by id. Each gives the same rows and results as before (the old reads are copied here), with and without the two indexes.
 */
class IdsFirstFinalTest extends FinalTestCase
{
    use ChecksIdsFirst;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-10-23 12:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Orders that the reads take and those they must leave out; $many more that they take. */
    private function seedOrders(int $many = 0): void
    {
        $this->encoded($this->macro());
        $this->encoded($this->macro(['PROVINCE' => 'BOHOL', 'edited_province' => true]), [], ['mode' => 'shadow', 'created_at' => '2026-10-20 08:00:00']);
        $this->encoded($this->macro(['PAGE' => 'Page Dos', 'STATUS' => 'HOLD', 'APP SCRIPT CHECKER' => '❌']), ['final' => '❌', 'proceed' => false], ['page' => 'Page Dos']);
        $this->encoded($this->macro(['STATUS' => null, 'APP SCRIPT CHECKER' => null, 'PROVINCE' => null])); // no final order yet
        $this->encoded($this->macro(['STATUS' => null, 'APP SCRIPT CHECKER' => null, 'PROVINCE' => null]), [], ['created_at' => '2026-10-19 11:00:00']); // and never will
        $this->encoded($this->macro())->forceFill(['macro_output_id' => 99999])->save(); // its macro row is gone
        $this->encoded($this->macro(), [], ['input' => [], 'usage' => null, 'steps' => null]);
        $this->encoded($this->macro())->forceFill(['outputs' => null])->save();
        $this->encoded($this->macro(), [], ['final_compare' => ['state' => 'sheet_never_finished']]);
        $this->encoded($this->macro(), [], ['status' => 'failed']);
        $this->encoded(null);
        $this->encoded($this->macro(), [], ['mode' => 'live', 'psid' => 7001]);
        $this->encoded($this->macro(), [], ['created_at' => '2026-08-01 08:00:00']);
        $this->encoded($this->macro())->delete();
        $macro = $this->macro()->id;
        $row = DB::table('order_encodes')->where('macro_output_id', '<', 99999)->orderBy('id')->first();
        for ($i = 0; $i < $many; $i++) {
            DB::table('order_encodes')->insert(['id' => null, 'row_number' => 20_000_000 + $i, 'macro_output_id' => $macro, 'final_compare' => null] + (array) $row);
        }
    }

    // ---- the command -----------------------------------------------------------------------------------------------

    /** The command before this change (only here). */
    private function oldCompare(): string
    {
        $giveUp = now()->subHours((int) config('order_encode.final_give_up_hours', 72));
        $counts = ['done' => 0, 'waiting' => 0, 'never' => 0];
        OrderEncode::whereIn('mode', ['import', 'shadow'])->whereNotNull('macro_output_id')->where('status', 'done')->whereNull('final_compare')
            ->chunkById(200, function ($orders) use ($giveUp, &$counts) {
                $macros = MacroOutput::whereIn('id', $orders->pluck('macro_output_id'))->get()->keyBy('id');
                foreach ($orders as $o) {
                    $m = $macros[$o->macro_output_id] ?? null;
                    if ($m && FinalComparer::filled($m)) {
                        $o->update(['final_compare' => FinalComparer::compare($o, $m)]);
                        $counts['done']++;
                    } elseif ($o->created_at <= $giveUp) {
                        $o->update(['final_compare' => ['state' => 'sheet_never_finished', 'at' => now()->toIso8601String()]]);
                        $counts['never']++;
                    } else {
                        $counts['waiting']++;
                    }
                }
            });

        return sprintf('compared %d, waiting %d, sheet never finished %d', $counts['done'], $counts['waiting'], $counts['never']);
    }

    private function compare(): string
    {
        Artisan::call('order-encode:compare-final');

        return trim(Artisan::output());
    }

    /** @return array<int, array<string, mixed>> every order_encodes row, with every column */
    private function table(): array
    {
        return DB::table('order_encodes')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
    }

    /** Runs $run, gives its result and the table after it, and puts the table back as it was. */
    private function undone(callable $run): array
    {
        DB::beginTransaction();
        $out = [$run(), $this->table()];
        DB::rollBack();

        return $out;
    }

    public function test_S_335_3_5_the_command_gives_the_same_results_for_no_order_one_and_several_chunks(): void
    {
        $this->withoutAndWithIndexes(function (string $how) {
            $this->assertSame($this->undone(fn () => $this->oldCompare()), $this->undone(fn () => $this->compare()), "no order, $how");
        });

        $this->seedOrders(420);
        $this->withoutAndWithIndexes(function (string $how) {
            $old = $this->undone(fn () => $this->oldCompare());
            $this->assertMatchesRegularExpression('/^compared 4\d\d, waiting [1-9]\d*, sheet never finished [1-9]/', $old[0]);
            $this->assertSame($old, $this->undone(fn () => $this->compare()), $how);
        });
    }

    public function test_S_335_3_5_the_command_sorts_only_ids_and_loads_each_chunk_of_200_once(): void
    {
        $this->seedOrders(420);

        $this->withoutAndWithIndexes(function (string $how) {
            [, $selects] = $this->selects(fn () => $this->undone(fn () => $this->compare()));
            // undone() reads the whole table afterwards.
            $selects = array_values(array_filter($selects, fn ($q) => $q !== 'select * from "order_encodes" order by "id" asc'));
            $this->assertIdsFirst($selects, 3, 3, $how);
        });
    }

    public function test_S_335_3_5_an_order_deleted_between_the_steps_is_passed_over(): void
    {
        $gone = $this->encoded($this->macro())->id;
        $kept = $this->encoded($this->macro());
        $this->deleteAfterIds($gone);

        $this->assertSame('compared 1, waiting 0, sheet never finished 0', $this->compare());
        $this->assertSame('done', $kept->fresh()->final_compare['state']);
    }

    // ---- the report ------------------------------------------------------------------------------------------------

    private function query(?string $page): Builder
    {
        return OrderEncode::whereIn('mode', ['import', 'shadow'])->whereNotNull('macro_output_id')->where('created_at', '>=', '2026-10-17 00:00:00')->where('created_at', '<=', '2026-10-23 23:59:59')
            ->when($page !== null, fn ($q) => $q->where('page', $page));
    }

    /** @return array<int, array<string, mixed>> the rows of OrderEncodeFinalController::inIdOrder(), in order */
    private function inIdOrder(Builder $q): array
    {
        $rows = [];
        foreach ((new \ReflectionMethod(OrderEncodeFinalController::class, 'inIdOrder'))->invoke(null, $q) as $o) $rows[] = $o->getAttributes();

        return $rows;
    }

    public function test_S_335_3_4_the_report_reads_the_same_rows_in_the_same_order(): void
    {
        $this->seedOrders(230);
        $this->withoutAndWithIndexes(function (string $how) {
            foreach ([[null, 200], [self::PAGE, 200], ['Page Dos', 1], ['Page Tres', 0]] as [$page, $atLeast]) {
                $old = [];
                foreach ($this->query($page)->orderBy('id')->cursor() as $o) $old[] = $o->getAttributes();
                $this->assertGreaterThanOrEqual($atLeast, count($old));
                $this->assertSame($old, $this->inIdOrder($this->query($page)), ($page ?? 'all pages') . ", $how");
            }
        });
    }

    public function test_S_335_3_4_the_report_page_sorts_only_ids_and_loads_at_most_100_rows_at_a_time(): void
    {
        $this->seedOrders(230);
        $this->compare();
        $this->actingAs($this->user('CEO', 'ceo@example.test'));

        $this->withoutAndWithIndexes(function (string $how) {
            [$r, $selects] = $this->selects(fn () => $this->get('/order-encode/final')->assertOk());
            $orders = $r->viewData('tiles')['orders'];
            $this->assertSame($this->query(null)->count(), $orders, $how);
            // Not part of this read: the list of pages, today's count and the disagreements shown on this page (by id, as before).
            $selects = array_values(array_filter($selects, fn ($q) => !preg_match('/^select (distinct "page"|count\(|\* from "order_encodes" where "id" in)/', $q)));
            $this->assertIdsFirst($selects, 1, (int) ceil($orders / 100), $how);
        });
    }

    public function test_S_335_3_4_an_order_deleted_between_the_steps_is_left_out_of_the_report(): void
    {
        $this->seedOrders();
        $all = $this->inIdOrder($this->query(null));
        $this->deleteAfterIds((int) $all[1]['id']);

        $this->assertSame([$all[0], ...array_slice($all, 2)], $this->inIdOrder($this->query(null)));
    }
}
