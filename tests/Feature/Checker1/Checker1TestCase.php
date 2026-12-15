<?php

namespace Tests\Feature\Checker1;

require_once __DIR__ . '/../Company/368b/B/SliceBTestCase.php';

use Illuminate\Support\Facades\DB;
use Tests\Feature\Company\Slice368bB\SliceBTestCase;

/**
 * Spec 394: Checker 1 (/encoder/checker_1) for the web page and the signed gateway. One sqlite database from every
 * migration (as 368b slice B), likha the server's default company; Shop L is likha's, Shop I incepxion's. The clock is
 * 2026-12-11 09:00 Manila, so the page's default date is 2026-12-10, the day of the made-up orders.
 */
abstract class Checker1TestCase extends SliceBTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(\Carbon\Carbon::parse('2026-12-11 09:00:00', 'Asia/Manila'));
    }

    /** The made-up day: rows of two pages with every status and checker value the page filters on. */
    protected function madeUpDay(): array
    {
        $ids = [];
        $ids['proceed'] = $this->order(self::L, ['STATUS' => 'PROCEED', 'APP SCRIPT CHECKER' => '✅']);
        $ids['cannot'] = $this->order(self::L, ['STATUS' => 'CANNOT PROCEED', 'APP SCRIPT CHECKER' => 'PROVINCE']);
        $ids['odz'] = $this->order('Shop M', ['STATUS' => 'ODZ', 'APP SCRIPT CHECKER' => ' ']);
        $ids['blank'] = $this->order('Shop M', ['STATUS' => null, 'APP SCRIPT CHECKER' => null]);
        $ids['incomplete'] = $this->order(self::L, ['STATUS' => '', 'ADDRESS' => '', 'all_user_input' => 'Ana, Cebu, 0917']);
        $ids['other_day'] = $this->order(self::L, ['ts_date' => '2026-12-09']);

        return $ids;
    }

    /** The columns that a Checker 1 write may change, the logs included (the row as an assertion compares it). */
    protected function written(int $id): array
    {
        $row = (array) DB::table('macro_output')->where('id', $id)->first();
        unset($row['id'], $row['created_at'], $row['updated_at']);

        return $row;
    }

    /** The staff events of $ids as [kind, source, ref, user_id]. */
    protected function events(): array
    {
        return DB::table('staff_events')->orderBy('id')->get()->map(fn ($e) => [$e->kind, $e->source, $e->ref, (int) $e->user_id])->all();
    }
}
