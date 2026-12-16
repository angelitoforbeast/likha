<?php

namespace Tests\Feature\SiteRead\Pages;

require_once __DIR__ . '/PageReadTestCase.php';

use Carbon\Carbon;

/**
 * Spec 393 S-393.1: each key answers the same rows, totals and order as its site page for the same made-up rows and
 * filters (the page's view data, read in the same test), and never another company's rows.
 */
class PageReadSameNumbersTest extends PageReadTestCase
{
    private function pageView(string $url, string $name): mixed
    {
        return json_decode(json_encode($this->actingAs($this->ceo)->get($url)->assertOk()->viewData($name)), true);
    }

    public function test_S_393_1_order_summary_is_the_pages_table_and_total_line(): void
    {
        foreach (['start_date=2026-12-10&end_date=2026-12-11' => '', 'start_date=2026-12-10&end_date=2026-12-11&page=Shop%20M' => '&PAGE=Shop+M'] as $q => $extra) {
            $j = $this->okPage($this->pageRead('order-summary', $q), 'order-summary');
            $url = '/encoder/summary?start_date=2026-12-10&end_date=2026-12-11' . $extra;
            $rows = [];
            foreach ($this->pageView($url, 'summary') as $date => $pages) {
                foreach ($pages as $page => $c) {
                    $rows[] = ['date' => $date, 'page' => $page, 'total' => $c['TOTAL'], 'proceed' => $c['PROCEED'], 'cannot_proceed' => $c['CANNOT PROCEED'],
                        'odz' => $c['ODZ'], 'blank' => $c['BLANK'], 'downloaded_by' => $c['downloaded_by'],
                        'downloaded_at' => $c['downloaded_at'] ? Carbon::parse($c['downloaded_at'])->format('Y-m-d H:i') : null,
                        'scanned_waybills' => $c['SCANNED_WAYBILLS'], 'matched_waybills' => $c['MATCHED_WAYBILLS'], 'no_waybill' => max($c['PROCEED'] - $c['MATCHED_WAYBILLS'], 0)];
                }
            }
            $t = $this->pageView($url, 'totalCounts');
            $this->assertSame($rows, $j['data']['rows']);
            $this->assertSame(['total' => $t['TOTAL'], 'proceed' => $t['PROCEED'], 'cannot_proceed' => $t['CANNOT PROCEED'], 'odz' => $t['ODZ'], 'blank' => $t['BLANK'],
                'scanned_waybills' => $t['SCANNED_WAYBILLS'], 'matched_waybills' => $t['MATCHED_WAYBILLS'], 'no_waybill' => max($t['PROCEED'] - $t['MATCHED_WAYBILLS'], 0)], $j['data']['total']);
            $this->assertSame(['rows' => count($rows), 'capped' => false], $j['meta']);
        }
        // The made-up numbers themselves: Shop L on Dec 10 (2 PROCEED, WB-1 scanned of 2 matched, downloaded last by Encoder B).
        $j = $this->okPage($this->pageRead('order-summary', 'start_date=2026-12-10&end_date=2026-12-11'), 'order-summary');
        $this->assertSame(['date' => '2026-12-10', 'page' => 'Shop L', 'total' => 4, 'proceed' => 2, 'cannot_proceed' => 1, 'odz' => 0, 'blank' => 1,
            'downloaded_by' => 'Encoder B', 'downloaded_at' => '2026-12-11 09:45', 'scanned_waybills' => 1, 'matched_waybills' => 2, 'no_waybill' => 0], $j['data']['rows'][0]);
        $this->assertSame(['2026-12-10', '2026-12-10', '2026-12-11', '2026-12-11'], array_column($j['data']['rows'], 'date'));
        $this->assertSame(9, $j['data']['total']['total']);
        $this->assertStringNotContainsString('Shop I', json_encode($j));
        // No dates: today, as the page.
        $this->assertSame(['2026-12-12', '2026-12-12', []], (fn ($d) => [$d['start_date'], $d['end_date'], $d['rows']])($this->okPage($this->pageRead('order-summary'), 'order-summary')['data']));
    }

    public function test_S_393_1_pending_rate_is_the_pages_rows_and_total_line(): void
    {
        foreach (['start_date=2026-12-11&end_date=2026-12-09' => '?start_date=2026-12-11&end_date=2026-12-09', '' => ''] as $q => $pageQ) {
            $j = $this->okPage($this->pageRead('pending-rate', $q), 'pending-rate');
            $data = $this->pageView('/encoder/pending-rate' . $pageQ, 'data');
            $this->assertSame(array_map(fn ($r) => ['date' => $r['ts_date'], 'proceed' => $r['proceed'], 'cannot_proceed' => $r['cannot_proceed'], 'odz' => $r['odz'],
                'blank' => $r['blank'], 'total' => $r['total'], 'pending_rate' => (float) $r['pending_rate'], 'total_pending_rate' => (float) $r['total_pending_rate']], $data), $j['data']['rows']);
            $this->assertSame($this->pageView('/encoder/pending-rate' . $pageQ, 'start_date'), $j['data']['start_date']);
        }
        // The page's TOTAL line: 9 orders, 1 Cannot Proceed, 1 ODZ.
        $this->assertSame(['proceed' => 2, 'cannot_proceed' => 1, 'odz' => 1, 'blank' => 1, 'total' => 9, 'pending_rate' => 100 / 9, 'total_pending_rate' => 200 / 9], $j['data']['total']);
    }

    public function test_S_393_1_encoding_timetable_is_the_pages_rows_and_summary(): void
    {
        $j = $this->okPage($this->pageRead('encoding-timetable', 'date_from=2026-12-09&date_to=2026-12-11'), 'encoding-timetable');
        $rows = $this->pageView('/encoder/timetable?date_from=2026-12-09&date_to=2026-12-11', 'rows');
        $this->assertSame(array_column($rows, 'date'), array_column($j['data']['rows'], 'date'));
        $dec10 = $j['data']['rows'][1];
        $this->assertSame(['start_text' => '07:10', 'finish_text' => '08:05', 'orders' => $rows[1]['encoding']['orders'], 'finisher' => 'Encoder A'], $dec10['encoding']);
        $this->assertSame(['finish_text' => '08:50', 'runs' => 1, 'done' => 1, 'failed' => 0], $dec10['jnt']);
        $this->assertSame(['at_text' => '09:45', 'by' => 'Encoder B'], $dec10['excel']);
        $this->assertSame([$rows[1]['gap_enc_jnt'], null], [$dec10['gap_enc_jnt'], $dec10['gap_jnt_waybill']]);
        $this->assertSame([['page' => 'Shop L', 'encoding_finish_text' => '08:05', 'encoding_orders' => 3, 'jnt_finish_text' => '08:50', 'jnt_runs' => 1, 'jnt_done' => 1]], $dec10['pages']);
        $this->assertSame([false, true], [$j['data']['rows'][0]['no_record'], $j['data']['rows'][2]['no_record']]);
        $summary = $this->pageView('/encoder/timetable?date_from=2026-12-09&date_to=2026-12-11', 'summary');
        $this->assertSame(array_map(fn ($s) => [$s['label'], $s['days'], $s['avg'], $s['worst_date']], array_values($summary)),
            array_map(fn ($s) => [$s['label'], $s['days'], $s['avg'], $s['worst_date']], $j['data']['summary']));
        $this->assertSame(['2026-12-09', '2026-12-11', null], [$j['data']['from'], $j['data']['to'], $j['data']['notice']]);
        // Over 62 days: the last 62, as the page, with the notice.
        $long = $this->okPage($this->pageRead('encoding-timetable', 'date_from=2026-01-01&date_to=2026-12-11'), 'encoding-timetable')['data'];
        $this->assertSame(['2026-10-11', '2026-12-11', 'clamped', 62], [$long['from'], $long['to'], $long['notice'], count($long['rows'])]);
        $this->assertStringNotContainsString('Shop I', json_encode($j));
    }

    public function test_S_393_1_address_search_is_the_pages_search(): void
    {
        $j = $this->okPage($this->pageRead('address-search', 'q=abra%20dolores&limit=5'), 'address-search');
        $this->assertSame($this->actingAs($this->ceo)->get('/jnt/address/search?q=abra+dolores&limit=5')->json('results'), $j['data']['results']);
        $this->assertSame(['rows' => 5, 'capped' => false], $j['meta']);
        $this->assertSame([], $this->okPage($this->pageRead('address-search', 'q=ab'), 'address-search')['data']['results']);
    }

    public function test_S_393_1_purchases_is_the_pages_table_and_total(): void
    {
        $j = $this->okPage($this->pageRead('purchases', 'from=2026-12-10&to=2026-12-11'), 'purchases');
        $rows = $this->pageView('/ads_manager/pancake-subscription-checker?from=2026-12-10&to=2026-12-11', 'rows');
        $this->assertSame(array_map(fn ($r) => $r + ['diff_pct' => (float) ($r['orders'] > 0 ? abs($r['purchases'] - $r['orders']) / $r['orders'] * 100 : ($r['purchases'] > 0 ? 100 : 0))], $rows), $j['data']['rows']);
        $this->assertSame($this->pageView('/ads_manager/pancake-subscription-checker?from=2026-12-10&to=2026-12-11', 'totals'), $j['data']['total']);
        $this->assertSame([['page' => 'Shop L', 'purchases' => 5, 'orders' => 5, 'diff_pct' => 0.0], ['page' => 'Shop M', 'purchases' => 0, 'orders' => 4, 'diff_pct' => 100.0]], $j['data']['rows']);
        $this->assertStringNotContainsString('Shop I', json_encode($j));
    }

    public function test_S_393_1_macro_orders_is_the_pages_pivot(): void
    {
        foreach (['from=2026-12-09&to=2026-12-11' => 'q=&date_range=2026-12-09+to+2026-12-11', 'from=2026-12-10&to=2026-12-11&q=lamp&by=name_full' => 'q=lamp&date_range=2026-12-10+to+2026-12-11&by=name_full'] as $q => $pageQ) {
            $j = $this->okPage($this->pageRead('macro-orders', $q), 'macro-orders');
            $url = '/macro/orders?' . $pageQ;
            $dates = $this->pageView($url, 'dateKeys');
            $this->assertSame($dates, $j['data']['dates']);
            $this->assertSame(array_map(fn ($r) => ['label' => $r['label'], 'total' => $r['total'], 'avg' => (float) $r['avg'], 'active_days' => $r['active_days'],
                'counts' => array_map(fn ($d) => $r['dates'][$d], $dates)], $this->pageView($url, 'pivotRows')), $j['data']['rows']);
            $this->assertSame(array_values($this->pageView($url, 'colTotals')), $j['data']['col_totals']);
            $this->assertSame([$this->pageView($url, 'grandTotal'), (float) $this->pageView($url, 'grandAvg')], [$j['data']['grand_total'], $j['data']['grand_avg']]);
            $this->assertSame(array_values($this->pageView($url, 'monthGroups')), $j['data']['months']);
        }
        $j = $this->okPage($this->pageRead('macro-orders', 'from=2026-12-09&to=2026-12-11'), 'macro-orders');
        $this->assertSame(['LAMP', 'FAN', 'GLOW SERUM'], array_column($j['data']['rows'], 'label'));
        $this->assertStringNotContainsString('SECRET', json_encode($j));
        // No dates: the 7 days before today, as the page's first visit.
        $d = $this->okPage($this->pageRead('macro-orders'), 'macro-orders')['data'];
        $this->assertSame(['2026-12-05', '2026-12-11', 7], [$d['from'], $d['to'], $d['days']]);
    }
}
