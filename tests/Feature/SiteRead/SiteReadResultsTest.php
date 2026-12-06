<?php

namespace Tests\Feature\SiteRead;

use App\Services\Chatbot\ChatbotResults;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Spec 357, cases 357.8 and 357.9: Results come only from the stored copy, with the staff screen's key for the default
 * view; the dates are checked before ChatbotResults clamps them; a request never builds a report; and queueing a
 * missing or old copy stays within one want per set per minute, 5 new sets per hour, a list that is never pushed, and
 * 3 seconds of lock waiting.
 */
class SiteReadResultsTest extends SiteReadTestCase
{
    use RunsRaceChildren;

    private function key(array $in): string
    {
        return 'chatbot-results:copy:v3:' . ChatbotResults::requestId($in);
    }

    private function wanted(): array
    {
        return app(ChatbotResults::class)->wanted();
    }

    /** Spies on every method of ChatbotResults that builds a report: none may run during a request. */
    private function forbidBuilding(): void
    {
        $spy = Mockery::mock(ChatbotResults::class)->makePartial();
        foreach (['report', 'output', 'buildCopy', 'warm', 'compare', 'want'] as $m) $spy->shouldNotReceive($m);
        $this->app->instance(ChatbotResults::class, $spy);
    }

    #[DataProvider('sites')]
    public function test_357_8_the_default_view_uses_the_staff_screen_key(string $site): void
    {
        $this->onSite($site);
        // The staff screen calls stored($request->query()) with an empty query, and warm() builds request([]).
        $this->assertSame(ChatbotResults::requestId([]), ChatbotResults::requestId(ChatbotResults::request([])));
        $this->assertSame(ChatbotResults::requestId([]), ChatbotResults::requestId(['from' => '2026-11-29', 'to' => '2026-12-05']));
        Cache::put($this->key([]), SiteReadFieldsTest::markedCopy(), 3600);
        $this->forbidBuilding();
        $this->assertSame('2026-12-05T09:55:00+08:00', $this->okData($this->read('results'))['built_at']);
        $this->assertSame('2026-12-05T09:55:00+08:00', $this->okData($this->read('results', 'from=2026-11-29&to=2026-12-05'))['built_at']);
    }

    #[DataProvider('sites')]
    public function test_357_8_one_seven_and_ninety_two_days_pass_and_bad_ranges_are_refused_first(string $site): void
    {
        $this->onSite($site);
        $this->forbidBuilding();
        foreach (['from=2026-12-05&to=2026-12-05', 'from=2026-11-29&to=2026-12-05', 'from=2026-09-05&to=2026-12-05', 'to=2026-12-05&from=2026-12-01'] as $q) {
            $this->assertSame(202, $this->read('results', $q)->getStatusCode(), $q);
        }
        // From here on, ChatbotResults must not even be asked: refusals come before it.
        $untouched = Mockery::mock(ChatbotResults::class);
        $untouched->shouldNotReceive('stored', 'wanted', 'wantIfRoom', 'want', 'report', 'output', 'buildCopy', 'warm', 'compare');
        $this->app->instance(ChatbotResults::class, $untouched);
        RecordingStore::$written = [];
        foreach (['from=2026-09-04&to=2026-12-05' /* 93 */, 'from=2026-12-05&to=2026-12-04' /* reversed */, 'from=2026-12-05', 'to=2026-12-05',
            'from=2026-12-01&to=2026-12-06' /* future end */, 'from=2026-02-30&to=2026-03-01', 'from=2026-12-1&to=2026-12-05', 'from=&to=',
            'from=2026-12-01&to=2026-12-05&page_id=1', 'from=2026-12-01&to=2026-12-05&flow_id=1', 'via=botcake', 'version_id=1', 'compare=flow&a=1&b=2',
            'from=2026-12-01&to=2026-12-05&from2=x'] as $q) {
            $this->assertError($this->read('results', $q), 422, 'filters');
        }
        $this->assertSame([], array_filter($this->writtenKeys(), fn ($k) => !str_starts_with($k, 'site-read:nonce:')), 'only nonces were written');
    }

    #[DataProvider('sites')]
    public function test_357_9_an_old_copy_is_queued_at_most_once_a_minute(string $site): void
    {
        $this->onSite($site);
        $id = ChatbotResults::requestId([]);
        Cache::put($this->key([]), SiteReadFieldsTest::markedCopy('2026-12-05T06:00:00+08:00'), 3600);
        $this->okData($this->read('results'));
        $this->assertSame([$id], array_keys($this->wanted()));
        // The warm run takes it off the list; within the minute the API doesn't ask again.
        Cache::put(ChatbotResults::WANTED, [], 3600);
        $this->travel(30)->seconds();
        $this->okData($this->read('results'));
        $this->assertSame([], $this->wanted());
        // After the minute it does (and a set already queued once in the hour still uses a new slot only if it is new).
        $this->travel(31)->seconds();
        $this->okData($this->read('results'));
        $this->assertSame([$id], array_keys($this->wanted()));
        // A missing copy within its minute: not on the list → try_later, never "building".
        $in = 'from=2026-11-01&to=2026-11-02';
        $this->assertSame(['status' => 'building'], $this->okData($this->read('results', $in), 202));
        Cache::put(ChatbotResults::WANTED, [], 3600);
        $this->assertSame(['status' => 'try_later'], $this->okData($this->read('results', $in), 202));
    }

    #[DataProvider('sites')]
    public function test_357_8_recent_old_and_missing_copies(string $site): void
    {
        $this->onSite($site);
        // Recent: 200, nothing queued.
        Cache::put($this->key([]), SiteReadFieldsTest::markedCopy('2026-12-05T09:59:00+08:00'), 3600);
        $this->okData($this->read('results'));
        $this->assertSame([], $this->wanted());
        // Old (over 15 minutes): still 200 with its own built_at, and queued once.
        Cache::put($this->key([]), SiteReadFieldsTest::markedCopy('2026-12-05T06:00:00+08:00'), 3600);
        $this->assertSame('2026-12-05T06:00:00+08:00', $this->okData($this->read('results'))['built_at']);
        $this->assertSame([ChatbotResults::requestId([])], array_keys($this->wanted()));
        // Missing: 202 building (queued) - never zeros.
        $in = ['from' => '2026-12-01', 'to' => '2026-12-03'];
        $d = $this->okData($this->read('results', 'from=2026-12-01&to=2026-12-03'), 202);
        $this->assertSame(['status' => 'building'], $d);
        $this->assertArrayHasKey(ChatbotResults::requestId($in), $this->wanted());
        $this->assertSame($in, $this->wanted()[ChatbotResults::requestId($in)]['in']);
    }

    #[DataProvider('sites')]
    public function test_357_8_a_request_never_builds_a_report(string $site): void
    {
        $this->onSite($site);
        $this->forbidBuilding();
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->okData($this->read('results'), 202);
        $this->okData($this->read('results', 'from=2026-11-01&to=2026-11-30'), 202);
        Cache::put($this->key([]), SiteReadFieldsTest::markedCopy('2026-12-05T06:00:00+08:00'), 3600);
        $this->okData($this->read('results'));
        $queries = implode("\n", array_column(DB::getQueryLog(), 'query'));
        foreach (['chatbot_replies', 'chatbot_reply_tags', 'botcake_chats', 'chatbot_events', 'macro_output', 'from_jnts', 'chatbot_sequence', 'ads_manager_reports'] as $t) {
            $this->assertStringNotContainsString($t, $queries);
        }
    }

    #[DataProvider('sites')]
    public function test_357_9_one_want_per_set_per_minute_and_five_new_sets_an_hour(string $site): void
    {
        $this->onSite($site);
        $this->actors('forbeast:42,forbeast:43');
        $sets = [];
        for ($d = 1; $d <= 7; $d++) $sets[] = sprintf('from=2026-11-%02d&to=2026-11-%02d', $d, $d);
        // 5 new sets: building. The 6th and 7th: try_later (not queued).
        foreach ($sets as $i => $q) {
            $this->assertSame(['status' => $i < 5 ? 'building' : 'try_later'], $this->okData($this->read('results', $q), 202), $q);
        }
        $this->assertCount(5, $this->wanted());
        // A set already listed uses no slot and still answers building (within the minute, without calling wantIfRoom).
        $this->assertSame(['status' => 'building'], $this->okData($this->read('results', $sets[0]), 202));
        // After the minute, the 6th is still capped: the hour isn't over.
        $this->travel(61)->seconds();
        $this->assertSame(['status' => 'try_later'], $this->okData($this->read('results', $sets[5]), 202));
        // The warm run takes a set off the list; asking again within the hour is a new set and has no slot.
        $list = $this->wanted();
        unset($list[array_key_first($list)]);
        Cache::put(ChatbotResults::WANTED, $list, 3600);
        $this->travel(61)->seconds();
        $this->assertSame(['status' => 'try_later'], $this->okData($this->read('results', $sets[0]), 202));
        // An hour after the slots were taken, new sets can be queued again.
        $this->travel(60)->minutes();
        $this->assertSame(['status' => 'building'], $this->okData($this->read('results', $sets[6]), 202));
    }

    #[DataProvider('sites')]
    public function test_357_9_a_full_list_is_never_pushed(string $site): void
    {
        $this->onSite($site);
        $staff = [];
        for ($i = 0; $i < ChatbotResults::WANTED_MAX; $i++) $staff['staff' . $i] = ['in' => ['from' => '2026-10-01', 'to' => '2026-10-02'], 'at' => 1];
        Cache::put(ChatbotResults::WANTED, $staff, 3600);
        $this->assertSame(['status' => 'try_later'], $this->okData($this->read('results', 'from=2026-11-01&to=2026-11-02'), 202));
        $this->assertSame(array_keys($staff), array_keys($this->wanted()));
        // No slot was used for a set that couldn't be added.
        $this->assertNull(Cache::get('site-read:results:new:0'));
    }

    #[DataProvider('sites')]
    public function test_357_9_a_busy_lock_or_a_failing_cache_answers_503_within_three_seconds(string $site): void
    {
        $this->onSite($site);
        $lock = Cache::lock('chatbot-results:wanted-lock', 30);
        $this->assertTrue($lock->get());
        $t = microtime(true);
        $this->assertError($this->read('results', 'from=2026-11-01&to=2026-11-02'), 503, 'unavailable');
        $elapsed = microtime(true) - $t;
        $this->assertGreaterThanOrEqual(2.9, $elapsed);
        $this->assertLessThan(3.6, $elapsed);
        $this->assertSame([], $this->wanted(), 'a failed attempt is never queued');
        // An old copy is still answered (200) when queueing it is busy.
        Cache::put($this->key([]), SiteReadFieldsTest::markedCopy('2026-12-05T06:00:00+08:00'), 3600);
        $this->okData($this->read('results'));
        $lock->release();

        // The cache failing on the wanted list: 503, never "building".
        $failing = new class extends \Illuminate\Cache\ArrayStore {
            public function get($key)
            {
                if ($key === ChatbotResults::WANTED || str_starts_with($key, 'chatbot-results:copy:')) throw new \RuntimeException('cache down');

                return parent::get($key);
            }
        };
        config(['cache.stores.failing' => ['driver' => 'failing'], 'cache.default' => 'failing', 'cache.limiter' => 'failing']);
        $this->app->forgetInstance('cache');
        $this->app->forgetInstance('cache.store');
        $this->app->forgetInstance(\Illuminate\Cache\RateLimiter::class);
        Cache::clearResolvedInstances();
        Cache::extend('failing', fn () => Cache::repository($failing));
        $this->assertError($this->read('results', 'from=2026-11-03&to=2026-11-04'), 503, 'unavailable');
    }

    #[DataProvider('sites')]
    public function test_357_9_a_failed_attempt_gives_back_its_minute_so_the_next_request_tries_again(string $site): void
    {
        $this->onSite($site);
        $in = ['from' => '2026-11-01', 'to' => '2026-11-02'];
        $q = 'from=2026-11-01&to=2026-11-02';
        $slot = 'site-read:results:want:' . ChatbotResults::requestId($in);
        $results = Mockery::mock(ChatbotResults::class)->makePartial();
        $results->shouldReceive('wantIfRoom')->times(3)->andReturnUsing(
            fn () => 'busy',
            fn () => throw new \RuntimeException('cache down'),
            fn () => 'added',
        );
        $this->app->instance(ChatbotResults::class, $results);
        // Busy, then an exception: 503 each time, and the minute's slot is free again right after.
        $this->assertError($this->read('results', $q), 503, 'unavailable');
        $this->assertFalse(Cache::has($slot));
        $this->assertError($this->read('results', $q), 503, 'unavailable');
        $this->assertFalse(Cache::has($slot));
        // Within the same minute the next request really tries again (not "try_later" from a slot nobody used).
        $this->assertSame(['status' => 'building'], $this->okData($this->read('results', $q), 202));
        $this->assertTrue(Cache::has($slot));
        // A real attempt keeps its slot: the next one inside the minute is not tried (wantIfRoom has no 4th call).
        $this->assertSame(['status' => 'try_later'], $this->okData($this->read('results', $q), 202));
    }

    public function test_357_9_many_processes_at_once_never_queue_more_than_the_limits(): void
    {
        $this->raceSetup('forbeast:42');
        // 8 processes take hour slots at once: exactly 5 succeed.
        $got = array_merge(...$this->race('slots', array_fill(0, 8, ['tries' => 1])));
        $this->assertSame(5, count(array_filter($got)));

        // A list with 49 staff entries; 4 processes each add a different new set at once: one fits, nothing is pushed out.
        $this->raceSetup('forbeast:42');
        $staff = [];
        for ($i = 0; $i < 49; $i++) $staff['staff' . $i] = ['in' => ['from' => '2026-10-01', 'to' => '2026-10-02'], 'at' => 1];
        $this->runChild('prefill', ['wanted' => $staff]);
        $results = array_merge(...$this->race('want', array_map(fn ($d) => ['sets' => [['from' => "2026-11-0$d", 'to' => "2026-11-0$d"]]], [1, 2, 3, 4])));
        sort($results);
        $this->assertSame(['added', 'full', 'full', 'full'], $results);
        $keys = $this->runChild('wanted', []);
        $this->assertCount(50, $keys);
        foreach (array_keys($staff) as $k) $this->assertContains($k, $keys);
    }
}
