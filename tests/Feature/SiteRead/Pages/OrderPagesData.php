<?php

namespace Tests\Feature\SiteRead\Pages;

use Illuminate\Support\Facades\DB;

/**
 * Spec 393: one set of made-up rows for the six order pages, shared by the pin tests (the pages' own view data) and the
 * same-numbers tests (the page read against the page). Shop L and Shop M are likha's, Shop I incepxion's; the clock is
 * 2026-12-12 10:00 Manila. Use in a SliceBTestCase.
 */
trait OrderPagesData
{
    protected function orderPagesData(): void
    {
        $this->twoCompanies();
        $this->pageOf('Shop M', 'likha');
        // sqlite has no STR_TO_DATE (macro orders): the MySQL function, enough for "HH:MM DD-MM-YYYY".
        DB::connection()->getPdo()->sqliteCreateFunction('STR_TO_DATE', function ($s) {
            $d = \DateTime::createFromFormat('H:i d-m-Y', (string) $s);

            return $d ? $d->format('Y-m-d H:i:s') : null;
        }, 2);

        // Dec 10: Shop L 2 PROCEED (WB-1 scanned, WB-2 not), 1 CANNOT PROCEED, 1 blank; Shop M 1 ODZ.
        $l1 = $this->order('Shop L', ['STATUS' => 'PROCEED', 'waybill' => 'WB-1', 'ITEM_NAME' => '1 x GLOW SERUM']);
        $l2 = $this->order('Shop L', ['STATUS' => 'PROCEED', 'waybill' => 'WB-2', 'ITEM_NAME' => '2 x GLOW SERUM']);
        $l3 = $this->order('Shop L', ['STATUS' => 'CANNOT PROCEED', 'ITEM_NAME' => '1 x FAN']);
        $this->order('Shop L', ['STATUS' => null, 'ITEM_NAME' => '1 x FAN']);
        $this->order('Shop M', ['STATUS' => 'ODZ', 'ITEM_NAME' => '1 x LAMP']);
        // Dec 11: Shop L 1 PROCEED; Shop M 2 Proceed (the pending rate's spelling) and 1 Cannot Proceed.
        $this->order('Shop L', ['ts_date' => '2026-12-11', 'STATUS' => 'PROCEED', 'ITEM_NAME' => '1 x FAN']);
        $this->order('Shop M', ['ts_date' => '2026-12-11', 'STATUS' => 'Proceed', 'ITEM_NAME' => '1 x LAMP']);
        $this->order('Shop M', ['ts_date' => '2026-12-11', 'STATUS' => 'Proceed', 'ITEM_NAME' => '1 x LAMP']);
        $this->order('Shop M', ['ts_date' => '2026-12-11', 'STATUS' => 'Cannot Proceed', 'ITEM_NAME' => '2 x LAMP']);
        // Incepxion's orders on the same days: never on a likha page or read.
        $i1 = $this->order('Shop I', ['STATUS' => 'PROCEED', 'waybill' => 'WB-9', 'ITEM_NAME' => '1 x SECRET ITEM']);
        $this->order('Shop I', ['ts_date' => '2026-12-11', 'STATUS' => 'Proceed', 'ITEM_NAME' => '1 x SECRET ITEM']);

        DB::table('from_jnts')->insert([
            ['waybill_number' => 'WB-1', 'sender' => 'Sender L', 'status' => 'Delivered', 'item_name' => 'GLOW', 'province' => 'CEBU', 'city' => 'CEBU CITY', 'barangay' => 'LAHUG', 'host_scope' => null],
            ['waybill_number' => 'WB-9', 'sender' => 'Sender I', 'status' => 'Delivered', 'item_name' => 'SECRET', 'province' => 'CEBU', 'city' => 'CEBU CITY', 'barangay' => 'LAHUG', 'host_scope' => 'incepxion'],
        ]);
        DB::table('downloaded_macro_output_logs')->insert([
            ['timestamp' => '2026-12-10', 'page' => 'Shop L', 'downloaded_by' => 'Encoder A', 'downloaded_at' => '2026-12-11 08:30:00'],
            ['timestamp' => '2026-12-10', 'page' => 'Shop L', 'downloaded_by' => 'Encoder B', 'downloaded_at' => '2026-12-11 09:45:00'],
        ]);

        // Ads purchases.
        DB::table('ads_manager_reports')->insert([
            ['day' => '2026-12-10', 'page_name' => 'Shop L', 'purchases' => 4],
            ['day' => '2026-12-11', 'page_name' => 'Shop L', 'purchases' => 1],
            ['day' => '2026-12-11', 'page_name' => 'Shop N', 'purchases' => 2],
            ['day' => '2026-12-10', 'page_name' => 'Shop I', 'purchases' => 9],
        ]);

        // Encoding: Checker 1 actions on Dec 11 for the Dec 10 orders; a J&T run per page.
        $user = DB::table('users')->insertGetId(['name' => 'Encoder A', 'email' => 'enc-a@example.test', 'password' => 'x']);
        foreach ([[$l1, '2026-12-11 07:10:00'], [$l2, '2026-12-11 07:40:00'], [$l3, '2026-12-11 08:05:00'], [$i1, '2026-12-11 09:30:00']] as [$id, $at]) {
            DB::table('staff_events')->insert(['user_id' => $user, 'role' => 'Data Encoder', 'kind' => 'checker.validate', 'source' => 'checker_1',
                'method' => 'POST', 'status' => 200, 'ref' => (string) $id, 'created_at' => $at]);
        }
        DB::table('jnt_batch_runs')->insert([
            'filters' => json_encode(['date' => '2026-12-10', 'page' => 'Shop L']), 'total' => 3, 'processed' => 3, 'success_count' => 3, 'fail_count' => 0,
            'status' => 'finished', 'started_at' => '2026-12-11 08:30:00', 'finished_at' => '2026-12-11 08:50:00', 'created_by' => null,
            'created_at' => '2026-12-11 08:30:00', 'updated_at' => '2026-12-11 08:50:00',
        ]);
    }
}
