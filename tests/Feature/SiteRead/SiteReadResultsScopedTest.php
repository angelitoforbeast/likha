<?php

namespace Tests\Feature\SiteRead;

use App\Services\Chatbot\ChatbotResults;
use App\Services\SiteRead\ResultsRead;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Spec 360 P1 "Results scoped" at the API: a list reads only its own copy (never the whole-site one), answers 202 per
 * filter set, and its queueing stays within the approved caps: 2 new sets per actor per hour, 200 days of data per hour
 * per site, scoped sets only while the wanted list has fewer than 40 entries, and an old copy is refreshed without a slot.
 */
class SiteReadResultsScopedTest extends SiteReadTestCase
{
    private const RANGE = 'from=2026-11-29&to=2026-12-05';
    private const LONG = 'from=2026-09-05&to=2026-12-05'; // 92 days

    private static function key(array $in): string
    {
        return 'chatbot-results:copy:v3:' . ChatbotResults::requestId($in);
    }

    private function wanted(): array
    {
        return app(ChatbotResults::class)->wanted();
    }

    private function answer(string $query, string $actor): string
    {
        $r = $this->read('results', $query, ['actor' => $actor]);

        return $r->getStatusCode() . ' ' . ($this->okData($r, $r->getStatusCode())['status'] ?? 'copy');
    }

    #[DataProvider('sites')]
    public function test_360_a_list_reads_its_own_copy_never_the_whole_site_one(string $site): void
    {
        $this->onSite($site);
        $this->actors('forbeast:*,forbeast:42');
        Cache::put(self::key([]), SiteReadFieldsTest::markedCopy(), 3600);
        Cache::put(self::key(['from' => '2026-11-29', 'to' => '2026-12-05']), SiteReadFieldsTest::markedCopy(), 3600);
        foreach (['42', '77'] as $actor) {
            $this->assertSame('202 building', $this->answer('pages=1001', $actor));
            $this->assertSame('202 building', $this->answer(self::RANGE . '&pages=1001', $actor));
        }
        // The exact pair without a list still reads the whole-site copy, as in 357.
        $this->assertSame('200 copy', $this->answer(self::RANGE, '42'));

        Cache::put(self::key(['page_ids' => '1001']), SiteReadFieldsTest::markedCopy('2026-12-05T09:58:00+08:00'), 3600);
        $data = $this->okData($this->read('results', 'pages=1001', ['actor' => '77']));
        $this->assertSame('2026-12-05T09:58:00+08:00', $data['built_at']);
        // The list is part of the key: another list doesn't get that copy.
        $this->assertSame('202 building', $this->answer('pages=1001%2C1002', '77'));
    }

    #[DataProvider('sites')]
    public function test_360_two_new_sets_per_actor_per_hour(string $site): void
    {
        $this->onSite($site);
        $this->actors('forbeast:*');
        $this->assertSame('202 building', $this->answer('pages=1001', '77'));
        $this->assertSame('202 building', $this->answer('pages=1002', '77'));
        $this->assertSame('202 try_later', $this->answer('pages=1003', '77'));
        $this->assertArrayNotHasKey(ChatbotResults::requestId(['page_ids' => '1003']), $this->wanted());
        // Another viewer has their own two.
        $this->assertSame('202 building', $this->answer('pages=1003', '78'));
        // A set already listed uses no slot (after its minute).
        $this->travel(61)->seconds();
        $this->assertSame('202 building', $this->answer('pages=1001', '77'));
        // An hour later the viewer may add again.
        $this->travel(3600)->seconds();
        $this->assertSame('202 building', $this->answer('pages=1004', '77'));
    }

    #[DataProvider('sites')]
    public function test_360_two_hundred_days_of_data_per_hour_per_site(string $site): void
    {
        $this->onSite($site);
        $this->actors('forbeast:*');
        $this->assertSame('202 building', $this->answer(self::LONG . '&pages=1001', '81')); // 92
        $this->assertSame('202 building', $this->answer(self::LONG . '&pages=1002', '82')); // 184
        $this->assertSame('202 try_later', $this->answer(self::LONG . '&pages=1003', '83')); // 276: refused, not counted
        // The refused set took neither the site's days nor the viewer's slot: 7 more days fit (191), twice for 83 (198).
        $this->assertSame('202 building', $this->answer(self::RANGE . '&pages=1004', '83'));
        $this->assertSame('202 building', $this->answer(self::RANGE . '&pages=1005', '83'));
        $this->assertSame('202 try_later', $this->answer(self::RANGE . '&pages=1006', '84')); // 205
        $this->assertSame('202 building', $this->answer('from=2026-12-04&to=2026-12-05&pages=1006', '84')); // 200
        $this->travel(3601)->seconds();
        $this->assertSame('202 building', $this->answer(self::LONG . '&pages=1007', '85'));
        // Whole-site sets keep 357's own limit, untouched by the scoped days.
        $this->actors('forbeast:42');
        $this->assertSame('202 building', $this->answer(self::LONG, '42'));
    }

    #[DataProvider('sites')]
    public function test_360_an_old_copy_is_refreshed_without_a_slot(string $site): void
    {
        $this->onSite($site);
        $this->actors('forbeast:*');
        $this->answer('pages=1001', '77');
        $this->answer('pages=1002', '77');
        $this->assertSame('202 try_later', $this->answer('pages=1003', '77'));
        Cache::put(self::key(['page_ids' => '1003']), SiteReadFieldsTest::markedCopy('2026-12-05T06:00:00+08:00'), 3600);
        $this->assertSame('200 copy', $this->answer('pages=1003', '77'));
        $this->assertArrayHasKey(ChatbotResults::requestId(['page_ids' => '1003']), $this->wanted(), 'queued for a refresh without a slot');
    }

    #[DataProvider('sites')]
    public function test_360_scoped_sets_stop_at_forty_wanted_entries(string $site): void
    {
        $this->onSite($site);
        $this->actors('forbeast:*,forbeast:42');
        $results = app(ChatbotResults::class);
        for ($i = 1; $i <= 40; $i++) $results->want(['from' => '2026-11-01', 'to' => '2026-11-20', 'flow_id' => (string) $i]);
        $this->assertSame('202 try_later', $this->answer('pages=1001', '77'));
        $this->assertCount(40, $this->wanted());
        // 357's whole-site path keeps the full 50.
        $this->assertSame('202 building', $this->answer(self::RANGE, '42'));
        $this->assertCount(41, $this->wanted());
    }

    #[DataProvider('sites')]
    public function test_360_one_want_per_list_per_minute(string $site): void
    {
        $this->onSite($site);
        $this->actors('forbeast:*');
        $spy = \Mockery::mock(ChatbotResults::class)->makePartial();
        $spy->shouldReceive('wantIfRoom')->once()->passthru();
        $this->app->instance(ChatbotResults::class, $spy);
        foreach (['77', '78', '79'] as $actor) $this->assertSame('202 building', $this->answer('pages=1001', $actor));
    }

    public function test_360_the_scoped_caps_are_the_approved_numbers(): void
    {
        $this->assertSame(2, ResultsRead::SCOPED_NEW_PER_ACTOR);
        $this->assertSame(200, ResultsRead::SCOPED_DAYS_PER_HOUR);
        $this->assertSame(40, ResultsRead::SCOPED_ROOM);
        $this->assertSame(5, ResultsRead::NEW_SETS_PER_HOUR);
    }
}
