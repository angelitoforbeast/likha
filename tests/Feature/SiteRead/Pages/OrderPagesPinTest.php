<?php

namespace Tests\Feature\SiteRead\Pages;

require_once __DIR__ . '/../../Company/368b/B/SliceBTestCase.php';
require_once __DIR__ . '/OrderPagesData.php';

use Tests\Feature\Company\Slice368bB\SliceBTestCase;

/**
 * Spec 393 pin: the six order pages answer exactly as before their queries moved into services the page read also calls.
 * The view data of each page for the made-up rows (OrderPagesData) was recorded from the pages at base aad91c4c, before
 * the move, in fixtures/order-pages-pin.json; the pages must still give exactly that.
 */
class OrderPagesPinTest extends SliceBTestCase
{
    use OrderPagesData;

    public const FIXTURE = __DIR__ . '/fixtures/order-pages-pin.json';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(\Carbon\Carbon::parse('2026-12-12 10:00:00', 'Asia/Manila'));
        $this->orderPagesData();
    }

    /** @return array<string, array{0: string, 1: list<string>}> page => [url, view data names] (address search: its JSON) */
    public static function pages(): array
    {
        return [
            'order summary' => ['/encoder/summary?start_date=2026-12-10&end_date=2026-12-11', ['summary', 'totalCounts', 'start', 'end']],
            'order summary, one page' => ['/encoder/summary?start_date=2026-12-10&end_date=2026-12-11&PAGE=Shop+M', ['summary', 'totalCounts']],
            'order summary, default today' => ['/encoder/summary', ['summary', 'totalCounts', 'start', 'end']],
            'pending rate' => ['/encoder/pending-rate?start_date=2026-12-11&end_date=2026-12-09', ['data', 'start_date', 'end_date']],
            'pending rate, default' => ['/encoder/pending-rate', ['data', 'start_date', 'end_date']],
            'timetable' => ['/encoder/timetable?date_from=2026-12-09&date_to=2026-12-11', ['rows', 'summary', 'from', 'to', 'error', 'oldestDay']],
            'timetable, default' => ['/encoder/timetable', ['rows', 'summary', 'from', 'to', 'error']],
            'address search' => ['/jnt/address/search?q=abra+dolores&limit=5', []],
            'address search, short' => ['/jnt/address/search?q=ab', []],
            'purchases' => ['/ads_manager/pancake-subscription-checker?from=2026-12-10&to=2026-12-11', ['rows', 'totals', 'from', 'to']],
            'macro orders' => ['/macro/orders?q=&date_range=2026-12-09+to+2026-12-11', ['pivotRows', 'dateKeys', 'colTotals', 'grandTotal', 'grandAvg', 'monthGroups', 'dayLabels', 'numDays', 'by']],
            'macro orders, full names, search' => ['/macro/orders?q=lamp&date_range=2026-12-10+to+2026-12-11&by=name_full', ['pivotRows', 'colTotals', 'grandTotal', 'grandAvg']],
        ];
    }

    public function test_S_393_1_each_order_page_answers_exactly_as_before(): void
    {
        $user = $this->userOf('likha');
        $got = [];
        foreach (self::pages() as $name => [$url, $names]) {
            $res = $this->actingAs($user)->get($url)->assertOk();
            $got[$name] = $names === [] ? $res->json() : array_map(fn ($n) => self::plain($res->viewData($n)), array_combine($names, $names));
        }
        if (!is_file(self::FIXTURE)) {
            @mkdir(dirname(self::FIXTURE), 0777, true);
            file_put_contents(self::FIXTURE, json_encode($got, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
            $this->markTestIncomplete('pin recorded');
        }
        $this->assertSame(json_decode(file_get_contents(self::FIXTURE), true), json_decode(json_encode($got), true));
    }

    /** Collections and objects as plain arrays, so the JSON fixture holds exactly what the view got. */
    public static function plain(mixed $v): mixed
    {
        return json_decode(json_encode($v), true);
    }
}
