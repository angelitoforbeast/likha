<?php

namespace Tests\Feature\OwnerPrivate;

use App\Services\OwnerPrivate\SummaryDays;
use Illuminate\Cache\Events\ForgettingKey;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Cache\Events\RetrievingKey;
use Illuminate\Cache\Events\WritingManyKeys;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;

/**
 * Spec 334, S-334.2: an older result never replaces a newer one, in the cache or in the file; a day marked as changed
 * during its read stays marked; a lost mark never makes an old result look current. The second read runs inside the
 * first one (right after its query), so the order is exact.
 */
class SavedDaysOrderTest extends SavedDaysTestCase
{
    private const ADS_DAY = '2026-11-20';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['owner_private.files' => true]);
    }

    private function adsNeed(): array
    {
        return ['ads' => [self::ADS_DAY]];
    }

    private function spend(): float
    {
        return array_sum(array_map('floatval', Cache::get(self::entryKey('ads', self::ADS_DAY))['rows']));
    }

    /** The rows of the day's file. */
    private function fileSpend(): float
    {
        $lines = explode("\n", Storage::disk('local')->get('owner-private-days/v2-ads-' . self::ADS_DAY . '.json'));

        return array_sum(array_map('floatval', json_decode($lines[1], true)));
    }

    private function addSpend(int $amount): void
    {
        DB::table('ads_manager_reports')->insert(['day' => self::ADS_DAY, 'page_name' => 'Pahina Beta', 'amount_spent_php' => (string) $amount]);
    }

    /** Reads the day when it needs it, as the warm does. */
    private function read(): array
    {
        return (new SummaryDays())->load($this->adsNeed(), 60.0, PHP_INT_MAX);
    }

    public function test_S_334_2_1_a_slow_reader_that_started_first_never_replaces_the_newer_result(): void
    {
        $this->ready();
        $before = $this->spend();
        $this->later(16);   // old, so that both readers read it; no mark changes

        $this->after('ads_manager_reports', function () {
            // The slow reader has its data and hasn't saved it. Now a second one starts, reads newer data and saves.
            $this->addSpend(5000);
            $this->assertSame(1, $this->read()['computed']);
        });
        $slow = $this->read();

        $this->assertEquals($before + 5000, $this->spend(), 'the cache');
        $this->assertEquals($before + 5000, $this->fileSpend(), 'the file');
        $this->assertEquals($before + 5000, array_sum(array_map('floatval', $slow['parts']['ads'][self::ADS_DAY])), 'the slow reader answers with the newer result too');
    }

    public function test_S_334_2_1_not_even_when_the_cache_was_lost_in_between(): void
    {
        $this->ready();
        $before = $this->spend();
        $this->later(16);

        $this->after('ads_manager_reports', function () {
            $this->addSpend(5000);
            $this->read();
            Cache::flush();   // entries, marks and the counter are gone; only the newer file is left
        });
        $this->read();

        $this->assertEquals($before + 5000, $this->fileSpend());
        $this->assertNotEquals($before, Cache::get(self::entryKey('ads', self::ADS_DAY)) ? $this->spend() : null, 'the older one is not in the cache either');
        // A read that starts afterwards replaces it.
        $this->addSpend(100);
        $this->read();
        $this->assertEquals($before + 5100, $this->spend());
        $this->assertEquals($before + 5100, $this->fileSpend());
    }

    public function test_S_334_2_1_a_result_under_replaced_marks_never_replaces_a_current_one(): void
    {
        $this->ready();
        $before = $this->spend();
        $this->later(16);

        // The first reader has read its marks but has no ticket yet. The day is marked, and a second reader reads
        // and saves it. The first one then gets the higher ticket, but its marks are the old ones.
        $done = false;
        Event::listen(RetrievingKey::class, function ($e) use (&$done) {
            if ($done || $e->key !== 'owner_private:days:ticket') return;
            $done = true;
            $this->addSpend(5000);
            SummaryDays::adsChanged([self::ADS_DAY]);
            $this->assertSame(1, $this->read()['computed']);
        });
        $first = Cache::get(self::entryKey('ads', self::ADS_DAY));
        $this->read();
        $this->assertTrue($done);

        $saved = Cache::get(self::entryKey('ads', self::ADS_DAY));
        $this->assertNotSame($first['t'], $saved['t'], 'the result with the current marks stays');
        $this->assertEquals($before + 5000, $this->spend());
        $this->assertSame([], (new SummaryDays())->load($this->adsNeed(), 0.0)['stale']);
    }

    public function test_S_334_2_1_tickets_stay_in_order_when_the_counter_or_the_clock_is_lost(): void
    {
        $this->ready();
        $n = fn () => Cache::get(self::entryKey('ads', self::ADS_DAY))['n'];
        $last = $n();

        // The counter is dropped (also between its creation and its use, when the store starts it again at 1).
        foreach ([fn () => Cache::forget('owner_private:days:ticket'), fn () => Cache::forever('owner_private:days:ticket', 3)] as $lose) {
            $lose();
            SummaryDays::adsChanged([self::ADS_DAY]);
            $this->read();
            $this->assertGreaterThan($last, $n());
            $last = $n();
        }

        // A saved ticket from a wrong clock, far ahead: the next result is still above it.
        $e = Cache::get(self::entryKey('ads', self::ADS_DAY));
        $ahead = $e['n'] + 10 ** 12;
        Cache::forever(self::entryKey('ads', self::ADS_DAY), ['n' => $ahead] + $e);
        $this->addSpend(70);
        SummaryDays::adsChanged([self::ADS_DAY]);
        $before = $this->spend();
        $this->read();
        $this->assertGreaterThan($ahead, $n());
        $this->assertEquals($before + 70, $this->spend());
    }

    public function test_S_334_2_1_a_save_that_cannot_have_its_lock_saves_nothing(): void
    {
        $this->ready();
        $before = $this->spend();
        config(['owner_private.save_wait' => 0]);
        $this->addSpend(5000);
        SummaryDays::adsChanged([self::ADS_DAY]);
        $lock = Cache::lock('owner_private:days:save:ads', 60);
        $this->assertTrue($lock->get());
        $this->assertNotEmpty($this->warnings(fn () => $this->read()));
        $this->assertEquals($before, $this->spend());
        $this->assertEquals($before, $this->fileSpend());
        $lock->release();

        $this->read();
        $this->assertEquals($before + 5000, $this->spend());
    }

    public function test_S_334_2_2_a_day_marked_during_its_read_stays_marked_and_is_read_again(): void
    {
        $query = $this->ready();
        SummaryDays::adsChanged([self::ADS_DAY]);
        $since = $this->open($query)->assertOk()->json('update.since');
        $this->after('ads_manager_reports', function () {
            $this->addSpend(5000);
            SummaryDays::adsChanged([self::ADS_DAY]);
        });
        $this->assertStringContainsString(': 1 read', $this->warm()[0]);

        $this->assertSame([self::ADS_DAY], (new SummaryDays())->load($this->adsNeed(), 0.0)['stale']['ads']);
        $res = $this->poll($query, $since)->assertOk();
        $this->assertSame('newer', $res->json('update.state'), 'never up to date');
        $this->assertStringContainsString('nothing to do', $this->warm()[0], 'one update per open');
        $res = $this->open($query)->assertOk();
        $this->assertSame('updating', $res->json('update.state'));
        $this->assertStringContainsString(': 1 read', $this->warm()[0], 'read again after the next open');
        $res = $this->poll($query, $res->json('update.since'))->assertOk();
        $this->assertSame('fresh', $res->json('update.state'));
        $this->assertEquals($this->fullCompute($query), self::normal($res->json()));
    }

    public function test_S_334_2_2_also_on_the_request_that_calculates_the_first_numbers(): void
    {
        $query = $this->ready();
        Cache::forget(self::entryKey('ads', self::ADS_DAY));
        Storage::disk('local')->deleteDirectory('owner-private-days');
        $this->after('ads_manager_reports', function () {
            $this->addSpend(5000);
            SummaryDays::adsChanged([self::ADS_DAY]);
        });

        $res = $this->open($query)->assertOk();
        $this->assertSame('miss', $res->json('_cache'));
        $this->assertSame('updating', $res->json('update.state'));
        $this->assertSame([self::DEFAULT_LABEL], array_keys(SummaryDays::wanted()));
        $this->assertStringContainsString(': 1 read', $this->warm()[0]);
        $this->assertSame('fresh', $this->open($query)->assertOk()->json('update.state'));
    }

    public function test_S_334_2_2_marks_are_read_again_before_every_run_of_days(): void
    {
        $this->ready();
        $need = ['ads' => [self::ADS_DAY], 'projection' => [self::ADS_DAY]];
        SummaryDays::touch(['ads', 'projection'], [self::ADS_DAY]);
        // The projection is marked while the ad spend, read before it, is being read: its own read starts later and is current.
        $this->after('ads_manager_reports', fn () => SummaryDays::touch(['projection'], [self::ADS_DAY]));

        $this->assertSame([], (new SummaryDays())->load($need, 60.0, PHP_INT_MAX)['stale']);
    }

    public function test_S_334_2_3_refresh_shows_the_old_numbers_and_reads_every_day_of_its_range_again(): void
    {
        $query = $this->ready();
        $this->changeNov28Orders();
        $this->addSpend(5000);   // nobody marked these

        $res = null;
        $this->assertSame([], $this->heavy(function () use (&$res, $query) { $res = $this->open($query + ['refresh' => 1]); }));
        $this->assertEquals(self::fixture('ceo-30'), self::normal($res->assertOk()->json()));
        $this->assertSame(['updating', '2026-11-29 10:00', 'refresh'], [$res->json('update.state'), $res->json('update.as_of'), $res->json('_cache')]);

        $total = array_sum(array_map('count', SummaryDays::need(self::START, self::END)));
        $this->assertSame(151, $total, '30 days of orders, ads and projection, 60 of J&T, and the main items before the range');
        $this->assertStringContainsString(": $total read, 0 missing", $this->warm()[0]);
        $new = $this->poll($query, $res->json('update.since'))->assertOk();
        $this->assertSame('fresh', $new->json('update.state'));
        $this->assertEquals($this->fullCompute($query), self::normal($new->json()));
    }

    public function test_S_334_2_3_touch_all_marks_every_day_of_the_part(): void
    {
        $query = $this->ready();
        SummaryDays::touchAll(['ads']);

        $res = $this->open($query)->assertOk();
        $this->assertSame('updating', $res->json('update.state'));
        $this->assertSame($res->json('update.total') - 30, $res->json('update.ready'));
        $this->assertStringContainsString(': 30 read, 0 missing', $this->warm()[0]);
        $this->assertSame('fresh', $this->open($query)->assertOk()->json('update.state'));
    }

    public function test_S_334_2_3_an_entry_or_file_of_another_version_is_never_shown(): void
    {
        $query = $this->ready('ceo-1');
        config(['owner_private.inline_seconds' => 0]);
        $new = Cache::get(self::entryKey('ads', self::END));
        $this->assertSame('v2', $new['v']);
        $disk = Storage::disk('local');
        $name = 'owner-private-days/v2-ads-' . self::END . '.json';
        $file = $disk->get($name);

        Cache::forget(self::entryKey('ads', self::END));
        $disk->delete($name);
        // The entry as the code before spec 334 saved it, and this one's content under the old name and version.
        Cache::forever('owner_private:day:v1:ads:' . self::END, ['t' => 'v1.0.0', 'at' => now()->timestamp, 'rows' => ['pahina alpha' => 1]]);
        $disk->put('owner-private-days/v1-ads-' . self::END . '.json', $file);
        $this->assertSame('calculating', $this->open($query)->assertStatus(202)->json('status'));
        // The old content under the present key or name.
        Cache::forever(self::entryKey('ads', self::END), ['v' => 'v1'] + $new);
        $disk->put($name, str_replace('"v":"v2"', '"v":"v1"', $file));
        $this->open($query)->assertStatus(202);
    }

    public function test_S_334_2_3_a_lost_mark_never_makes_an_old_result_current(): void
    {
        $query = $this->ready();
        $this->addSpend(5000);
        SummaryDays::adsChanged([self::ADS_DAY]);
        Cache::forget('owner_private:daytok:ads:' . self::ADS_DAY);   // the cache dropped the mark, but not the old entry

        $res = $this->open($query)->assertOk();
        $this->assertSame('updating', $res->json('update.state'));
        $this->assertStringContainsString(': 1 read', $this->warm()[0]);
        $res = $this->poll($query, $res->json('update.since'))->assertOk();
        $this->assertSame('fresh', $res->json('update.state'));
        $this->assertEquals($this->fullCompute($query), self::normal($res->json()));

        // The mark of a whole part, too.
        Cache::forget('owner_private:daygen:ads');
        $res = $this->open($query)->assertOk();
        $this->assertSame('updating', $res->json('update.state'));
        $this->assertSame($res->json('update.total') - 30, $res->json('update.ready'));
    }

    public function test_S_334_2_3_numbers_read_without_a_mark_are_never_current(): void
    {
        $query = $this->ready();
        // The cache drops the day's mark as soon as a read has made it, so the read has none, and later there is none.
        $mark = 'owner_private:daytok:ads:' . self::ADS_DAY;
        Cache::forget($mark);
        $drops = 0;
        Event::listen(KeyWritten::class, function ($e) use ($mark, &$drops) {
            if ($e->key === $mark && ++$drops) Cache::forget($mark);
        });
        $this->open($query)->assertOk();
        $this->assertStringContainsString(': 1 read', $this->warm()[0]);
        $this->assertSame(1, $drops);
        $this->assertNull(Cache::get($mark));

        $this->addSpend(5000);   // a change whose mark is lost as well
        $res = $this->open($query)->assertOk();
        $this->assertSame('updating', $res->json('update.state'));
        $this->assertNull(Cache::get(self::entryKey('ads', self::ADS_DAY))['t']);
    }

    public function test_S_334_2_3_a_mark_the_cache_refused_makes_every_day_be_read_again(): void
    {
        $query = $this->ready();
        $this->addSpend(5000);
        $down = true;
        Event::listen(WritingManyKeys::class, function ($e) use (&$down) {
            if ($down && str_contains((string) ($e->keys[0] ?? ''), 'daytok')) throw new \RuntimeException('the cache is away');
        });
        $this->assertNotEmpty($this->warnings(fn () => SummaryDays::adsChanged([self::ADS_DAY])), 'the writer goes on');
        $down = false;

        $res = $this->open($query)->assertOk();
        $this->assertSame('updating', $res->json('update.state'));
        $this->assertSame(0, $res->json('update.ready'), 'no saved day is trusted');
        $this->warm();
        $res = $this->poll($query, $res->json('update.since'))->assertOk();
        $this->assertSame('fresh', $res->json('update.state'));
        $this->assertEquals($this->fullCompute($query), self::normal($res->json()));
    }

    public function test_S_334_2_4_after_a_cache_write_that_failed_the_older_entry_is_removed(): void
    {
        $this->ready();
        $before = $this->spend();
        $this->addSpend(5000);
        SummaryDays::adsChanged([self::ADS_DAY]);
        $down = true;
        Event::listen(WritingManyKeys::class, function ($e) use (&$down) {
            if ($down && str_contains((string) ($e->keys[0] ?? ''), ':day:v2:ads')) throw new \RuntimeException('too big');
        });
        $this->assertNotEmpty($this->warnings(fn () => $this->read()));
        $down = false;

        $this->assertNull(Cache::get(self::entryKey('ads', self::ADS_DAY)), 'the older entry is gone');
        $this->assertEquals($before + 5000, $this->fileSpend());
        $l = (new SummaryDays())->load($this->adsNeed(), 0.0);
        $this->assertSame([], $l['stale'], 'the newer file is used, and it is current');
        $this->assertEquals($before + 5000, array_sum(array_map('floatval', $l['parts']['ads'][self::ADS_DAY])));
    }

    public function test_S_334_2_4_when_the_older_entry_cannot_be_removed_the_newer_file_is_used(): void
    {
        $this->ready();
        $before = $this->spend();
        // Old by age only: the older entry's marks stay the current ones.
        $this->later(16);
        $this->addSpend(5000);
        $down = true;
        Event::listen(WritingManyKeys::class, function ($e) use (&$down) {
            if ($down && str_contains((string) ($e->keys[0] ?? ''), ':day:v2:ads')) throw new \RuntimeException('read only');
        });
        Event::listen(ForgettingKey::class, function ($e) use (&$down) {
            if ($down && str_contains($e->key, ':day:v2:ads')) throw new \RuntimeException('read only');
        });
        $this->assertNotEmpty($this->warnings(fn () => $this->read()));
        $down = false;
        $this->assertEquals($before, $this->spend(), 'the older entry is still there');
        $this->assertEquals($before + 5000, $this->fileSpend());

        // Whatever the clock says, the older entry is never used, nor called current.
        foreach ([0, -20, 60] as $minutes) {
            $this->later($minutes);
            $l = (new SummaryDays())->load($this->adsNeed(), 0.0);
            $this->assertEquals($before + 5000, array_sum(array_map('floatval', $l['parts']['ads'][self::ADS_DAY])), "$minutes minutes");
            $this->assertSame([self::ADS_DAY], $l['stale']['ads'], 'it is read again');
        }
        $this->read();
        $this->assertEquals($before + 5000, $this->spend());
    }

    public function test_S_334_2_4_a_save_that_stopped_between_the_file_and_the_cache_gives_the_newer_file(): void
    {
        $this->ready();
        $older = Cache::get(self::entryKey('ads', self::ADS_DAY));
        $before = $this->spend();
        $this->addSpend(5000);
        SummaryDays::adsChanged([self::ADS_DAY]);
        $this->read();
        Cache::forever(self::entryKey('ads', self::ADS_DAY), $older);   // as if the process had ended before its cache write

        $l = (new SummaryDays())->load($this->adsNeed(), 0.0);
        $this->assertEquals($before + 5000, array_sum(array_map('floatval', $l['parts']['ads'][self::ADS_DAY])));
        $this->assertSame([], $l['stale']);
    }
}
